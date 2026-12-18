<?php

namespace App\Services\EstadoResultados\Taxes;

use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\EstadoResultados\EstadoResultadosTaxRow;
use App\Models\EstadoResultados\EstadoResultadosTaxUpload;
use App\Models\EstadoResultados\EstadoResultadosUpload;
use App\Models\EstadoResultados\EstadoResultadosVersionSnapshot;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Comparatives\PeriodCalendar;
use App\Services\EstadoResultados\Import\MovementPeriodAllocator;
use App\Services\EstadoResultados\PeriodDataIds;
use App\Services\EstadoResultados\Reconciliation\ErpExpenseRepository;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment;
use Brick\Math\BigDecimal;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Impuestos pagados en el Estado de Resultados (01-dic-2026). FUENTE ÚNICA de lo fiscal para la
 * web (pestaña Impuestos), el dataset (bloque `taxes`), la línea ISR (overlay de Ajustes) y las
 * exportaciones (ErTaxSection).
 *
 * Reglas:
 *  - Cada renglón vigente se ubica en el periodo del ER que contiene su FECHA DE PAGO real.
 *  - Clasificación automática por catálogo (TaxRuleCatalog); manual SÓLO para lo que ninguna
 *    regla reconoce.
 *  - SÓLO el ISR propio alimenta la línea ISR, y sólo con el criterio aprobado
 *    (config estado_resultados.impuestos.isr_criterio[_aprobado]). Retenciones = obligaciones
 *    fiscales informativas; actualizaciones y recargos aparte (nunca se suman al ISR).
 *  - El TOTAL PAGADO no es gasto. Si el pago ya aparece como gasto en bancos o ERP se marca
 *    «doble reconocimiento» y ese ISR no se vuelve a reconocer.
 *  - Sin archivo o sin ISR propio ⇒ ISR «pendiente», nunca $0 confirmado.
 */
#[Scoped]
class TaxService
{
    public const CONSOLIDADO = 'CONSOLIDADO';

    /** Origen del ajuste ISR cuando lo alimenta el archivo de impuestos. */
    public const ORIGIN = 'impuestos';

    public const CRITERIO_PAGO = 'pago';

    public const CRITERIO_PERIODO_FISCAL = 'periodo_fiscal';

    public const CRITERIA = [
        self::CRITERIO_PAGO => 'Por fecha de pago (el ISR propio se reconoce en el periodo en que se pagó)',
        self::CRITERIO_PERIODO_FISCAL => 'Por periodo fiscal causado (mes fiscal sugerido o fijado)',
    ];

    public const ACCESSORIES = [
        'informativo' => 'Informativo: se muestran aparte y no cambian el resultado',
        'gasto_financiero' => 'Gasto financiero: línea propia entre EBIT y EBT',
    ];

    /** Estado de cada renglón frente a bancos / ERP. */
    public const EVIDENCE_LABELS = [
        'doble_reconocimiento' => 'Ya está como gasto (no se reconoce otra vez)',
        'conciliado' => 'Pago localizado',
        'por_revisar' => 'Pago localizado, por clasificar',
        'sin_evidencia' => 'Pago no localizado en bancos/ERP',
        'no_evaluado' => 'Se revisa en el periodo de su fecha',
    ];

    /** Nota fija: el total pagado no es gasto. */
    public const NOT_EXPENSE_NOTE = 'El total pagado al SAT no es un gasto: las retenciones son dinero de terceros (el gasto ya está bruto en nómina, honorarios o renta), el IVA es flujo y sólo el ISR propio afecta la utilidad neta.';

    /** Renglones vigentes memorizados. */
    private ?Collection $rows = null;

    /** Evidencia bancaria/ERP memorizada por periodo. */
    private array $evidence = [];

    public function __construct(
        private readonly TaxRuleCatalog $catalog,
        private readonly PeriodCalendar $calendar,
    ) {}

    /** ¿Existen las tablas (migración 2026_12_01_000301)? */
    public static function available(): bool
    {
        return Schema::hasTable('estado_resultados_tax_rows');
    }

    /** Olvida lo memorizado (después de cargar, clasificar o fijar periodo fiscal). */
    public function flush(): void
    {
        $this->rows = null;
        $this->evidence = [];
        $this->catalog->refresh();
    }

    /** Criterio vigente (config) con su etiqueta y si ya fue aprobado. */
    public static function criterion(): array
    {
        $isr = (string) config('estado_resultados.impuestos.isr_criterio', self::CRITERIO_PAGO);
        $isr = isset(self::CRITERIA[$isr]) ? $isr : self::CRITERIO_PAGO;
        $acc = (string) config('estado_resultados.impuestos.accesorios', 'informativo');
        $acc = isset(self::ACCESSORIES[$acc]) ? $acc : 'informativo';
        $approved = (bool) config('estado_resultados.impuestos.isr_criterio_aprobado', false);

        return [
            'isr' => $isr,
            'isr_label' => self::CRITERIA[$isr],
            'approved' => $approved,
            'accessories' => $acc,
            'accessories_label' => self::ACCESSORIES[$acc],
            'tolerance' => TaxFileParser::tolerance(),
            'note' => $approved ? null : 'Criterio pendiente de aprobar por Finanzas: el ISR propio importado se muestra pero todavía no llena la línea ISR.',
        ];
    }

    /**
     * Renglones que cuentan: de cargas vigentes y que no son copia de otro renglón.
     *
     * @return Collection<int,EstadoResultadosTaxRow>
     */
    public function activeRows(): Collection
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        if (! self::available()) {
            return $this->rows = collect();
        }

        return $this->rows = EstadoResultadosTaxRow::query()
            ->whereIn('upload_id', EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->select('id'))
            ->whereNull('duplicate_of_row_id')
            ->orderBy('payment_date')->orderBy('upload_id')->orderBy('source_row')
            ->get();
    }

    /** ¿Hay algún archivo de impuestos vigente? */
    public function hasData(): bool
    {
        return self::available() && EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->exists();
    }

    /**
     * Categoría efectiva de un renglón: regla (usuario o base) y, sólo si ninguna regla lo
     * reconoce, la clasificación manual.
     *
     * @return array{category:string, source:string, rule:?string, can_classify:bool}
     *                                                                                source = regla | manual | pendiente
     */
    public function categoryOf(EstadoResultadosTaxRow $row): array
    {
        $c = $this->catalog->classify($row->concept_normalized ?: $row->concept_raw);
        if ($c['category'] !== TaxCategory::PENDIENTE) {
            return ['category' => $c['category'], 'source' => 'regla', 'rule' => $c['label'].($c['source'] === 'usuario' ? ' (catálogo)' : ''), 'can_classify' => false];
        }
        if ($row->category_manual && TaxCategory::exists($row->category_manual)) {
            return ['category' => $row->category_manual, 'source' => 'manual', 'rule' => null, 'can_classify' => true];
        }

        return ['category' => TaxCategory::PENDIENTE, 'source' => 'pendiente', 'rule' => null, 'can_classify' => true];
    }

    /** Periodo mensual del ER que contiene la fecha (null = ningún periodo la cubre). */
    public function erPeriodFor(string $date): ?Period
    {
        return $this->calendar->monthly()->first(fn (Period $p) => $p->start_date && $p->end_date
            && $p->start_date->format('Y-m-d') <= $date && $p->end_date->format('Y-m-d') >= $date);
    }

    /**
     * Renglones vigentes con FECHA DE PAGO dentro del rango exacto del periodo.
     *
     * @return Collection<int,EstadoResultadosTaxRow>
     */
    public function rowsForPeriod(Period $period): Collection
    {
        [$from, $to] = [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')];

        return $this->activeRows()->filter(fn ($r) => ($d = $r->payment_date->format('Y-m-d')) >= $from && $d <= $to)->values();
    }

    /**
     * Renglones de ISR propio que el criterio ubica en el periodo, con su exclusión por doble
     * reconocimiento.
     *
     * @return array{criterion:string, approved:bool, count:int, rows:list<int>, amount:string, excluded_double:string, excluded_count:int, unknown_fiscal:int}
     */
    public function isrCandidate(Period $period): array
    {
        $crit = self::criterion();
        $unknown = 0;
        if ($crit['isr'] === self::CRITERIO_PERIODO_FISCAL) {
            $rows = $this->activeRows()->filter(function ($r) use ($period, &$unknown) {
                if ($this->categoryOf($r)['category'] !== TaxCategory::ISR_PROPIO) {
                    return false;
                }
                if (! $r->fiscal_period) {
                    $unknown++;

                    return false;
                }
                [$y, $m] = array_map('intval', explode('-', $r->fiscal_period));
                $target = $this->calendar->byYearMonth($y, $m);

                return $target !== null && $target->id === $period->id;
            })->values();
        } else {
            $rows = $this->rowsForPeriod($period)->filter(fn ($r) => $this->categoryOf($r)['category'] === TaxCategory::ISR_PROPIO)->values();
        }
        // La evidencia se busca en el periodo de la FECHA DE PAGO de cada renglón.
        $double = $rows->filter(function ($r) {
            $p = $this->erPeriodFor($r->payment_date->format('Y-m-d'));

            return $p !== null && (($this->evidenceFor($p)[$r->id]['status'] ?? null) === 'doble_reconocimiento');
        });
        $kept = $rows->reject(fn ($r) => $double->contains('id', $r->id));

        return [
            'criterion' => $crit['isr'],
            'approved' => $crit['approved'],
            'count' => $kept->count(),
            'rows' => $kept->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'amount' => Money::str2(Money::sum($kept->pluck('principal')->all())),
            'excluded_double' => Money::str2(Money::sum($double->pluck('principal')->all())),
            'excluded_count' => $double->count(),
            'unknown_fiscal' => $unknown,
        ];
    }

    /**
     * Alimenta el ajuste «isr» del CONSOLIDADO con el ISR propio del archivo SÓLO si el criterio
     * está aprobado y no hay captura manual (la captura manual gana; se informa la diferencia).
     * Agrega `taxes` (detalle) al ajuste para que la web y las exportaciones lo expliquen.
     *
     * @param  array<string,array<string,mixed>>  $adjustments  ajustes de AdjustmentService::forPeriod
     * @return array<string,array<string,mixed>>
     */
    public function overlay(int $periodId, string $scopeKey, array $adjustments): array
    {
        if ($scopeKey !== self::CONSOLIDADO || ! isset($adjustments['isr'])) {
            return $adjustments;
        }
        try {
            if (! $this->hasData()) {
                return $adjustments;
            }
            $period = Period::query()->find($periodId);
            if (! $period || ! $period->start_date || ! $period->end_date) {
                return $adjustments;
            }
            $cand = $this->isrCandidate($period);
        } catch (\Throwable $e) {
            Log::warning('estado_resultados.impuestos.overlay_fallo', ['period_id' => $periodId, 'error' => $e->getMessage()]);

            return $adjustments;
        }
        $info = $cand + ['applied' => false, 'difference' => null];
        $adj = $adjustments['isr'];
        if (($adj['state'] ?? AdjustmentService::SIN_INFORMACION) !== AdjustmentService::SIN_INFORMACION) {
            if ($cand['count'] > 0) {
                $manual = $adj['state'] === AdjustmentService::CAPTURADO ? Money::of($adj['amount']) : BigDecimal::zero();
                $info['difference'] = Money::str2($manual->minus($cand['amount']));
            }
            $adjustments['isr']['taxes'] = $info;

            return $adjustments;
        }
        // 18-dic-2026 (decisión del usuario): con el archivo de impuestos cargado, un mes SIN pago de
        // ISR propio es ISR $0 (las deducciones lo absorben; las retenciones a terceros no son ISR
        // de la empresa). Nunca queda «pendiente» si el archivo ya está.
        if ($cand['count'] === 0) {
            $info['applied'] = true;
            $adjustments['isr'] = array_merge($adj, [
                'state' => AdjustmentService::CAPTURADO,
                'amount' => '0.00',
                'origin' => self::ORIGIN,
                'notes' => 'Sin pago de ISR propio en el archivo de impuestos del periodo: ISR $0 (las retenciones de IVA/ISR a terceros no son ISR de la empresa).',
                'updated_by' => null,
                'taxes' => $info,
            ]);

            return $adjustments;
        }
        if (! $cand['approved']) {
            $adjustments['isr']['taxes'] = $info; // ISR propio sin criterio aprobado: candidato

            return $adjustments;
        }
        $info['applied'] = true;
        $adjustments['isr'] = array_merge($adj, [
            'state' => AdjustmentService::CAPTURADO,
            'amount' => $cand['amount'],
            'origin' => self::ORIGIN,
            'notes' => 'ISR propio del archivo de impuestos: '.$cand['count'].' pago(s), criterio «'.($cand['criterion'] === self::CRITERIO_PAGO ? 'por fecha de pago' : 'por periodo fiscal').'». Actualizaciones y recargos no se suman.',
            'updated_by' => null,
            'taxes' => $info,
        ]);

        return $adjustments;
    }

    /**
     * Actualizaciones + recargos del periodo como gasto financiero, SÓLO si el criterio
     * `accesorios` = gasto_financiero (default: informativo ⇒ null). Excluye lo que ya está como gasto.
     */
    public function accessoriesExpense(Period $period): ?BigDecimal
    {
        if (self::criterion()['accessories'] !== 'gasto_financiero' || ! $this->hasData()) {
            return null;
        }
        $ev = $this->evidenceFor($period);
        $total = BigDecimal::zero();
        foreach ($this->rowsForPeriod($period) as $r) {
            if (($ev[$r->id]['status'] ?? null) === 'doble_reconocimiento') {
                continue;
            }
            $total = $total->plus($this->accessoriesOf($r));
        }

        return $total;
    }

    /** Actualización + recargos de un renglón (incluye el principal si el renglón ES una actualización o recargo). */
    private function accessoriesOf(EstadoResultadosTaxRow $r): BigDecimal
    {
        $cat = $this->categoryOf($r)['category'];
        $amount = Money::of($r->update_amount)->plus(Money::of($r->surcharge));

        return in_array($cat, [TaxCategory::ACTUALIZACIONES, TaxCategory::RECARGOS], true) ? $amount->plus(Money::of($r->principal)) : $amount;
    }

    /**
     * Bloque `taxes` del dataset (consolidado). Mismo contenido en web, PDF y Excel.
     *
     * @param  Period  $period  periodo
     * @param  array|null  $isrAdj  ajuste «isr» ya resuelto (AdjustmentService::forPeriod + overlay)
     * @return array<string,mixed>
     */
    public function summary(Period $period, ?array $isrAdj = null): array
    {
        $crit = self::criterion();
        $base = [
            'version' => 'er-impuestos/1',
            'available' => self::available(),
            'has_file' => false,
            'criterion' => $crit,
            'period' => ['start' => $period->start_date->format('Y-m-d'), 'end' => $period->end_date->format('Y-m-d')],
            'not_expense_note' => self::NOT_EXPENSE_NOTE,
        ];
        if (! $this->hasData()) {
            return $base + [
                'upload' => null, 'totals' => self::emptyTotals(), 'by_category' => [], 'kpis' => null,
                'isr' => ['state' => 'sin_archivo', 'label' => 'Pendiente: no hay archivo de impuestos', 'recognized' => null, 'candidate' => '0.00', 'count' => 0],
                'double_recognition' => ['count' => 0, 'amount' => '0.00'], 'evidence' => ['localizados' => 0, 'sin_evidencia' => 0, 'por_revisar' => 0],
                'pending_classification' => 0, 'pending_classification_total' => 0, 'unknown_fiscal_period' => 0,
                'rows' => [], 'checks' => [], 'differences' => [],
            ];
        }

        $rows = $this->rowsForPeriod($period);
        $ev = $this->evidenceFor($period);
        $cats = [];
        foreach (TaxCategory::ORDER as $k) {
            $cats[$k] = ['key' => $k, 'label' => TaxCategory::label($k), 'nature' => TaxCategory::nature($k), 'count' => 0, 'principal' => BigDecimal::zero(), 'update' => BigDecimal::zero(), 'surcharge' => BigDecimal::zero(), 'total' => BigDecimal::zero()];
        }
        $t = ['count' => 0, 'principal' => BigDecimal::zero(), 'update' => BigDecimal::zero(), 'surcharge' => BigDecimal::zero(), 'total' => BigDecimal::zero()];
        $double = ['count' => 0, 'amount' => BigDecimal::zero()];
        $evCount = ['localizados' => 0, 'sin_evidencia' => 0, 'por_revisar' => 0];
        $pending = 0;
        $presented = [];
        foreach ($rows as $r) {
            $c = $this->categoryOf($r);
            $k = $c['category'];
            foreach (['principal' => 'principal', 'update' => 'update_amount', 'surcharge' => 'surcharge', 'total' => 'total_paid'] as $f => $col) {
                $cats[$k][$f] = $cats[$k][$f]->plus(Money::of($r->{$col}));
                $t[$f] = $t[$f]->plus(Money::of($r->{$col}));
            }
            $cats[$k]['count']++;
            $t['count']++;
            $pending += $k === TaxCategory::PENDIENTE ? 1 : 0;
            $e = $ev[$r->id] ?? ['status' => 'sin_evidencia'];
            if ($e['status'] === 'doble_reconocimiento') {
                $double['count']++;
                $double['amount'] = $double['amount']->plus(Money::of($r->total_paid));
            }
            $evCount[match ($e['status']) {
                'sin_evidencia' => 'sin_evidencia', 'por_revisar' => 'por_revisar', default => 'localizados'
            }]++;
            $presented[] = $this->presentRow($r, $c, $e, $period);
        }
        $sum = fn (array $keys, string $f) => Money::sum(array_map(fn ($k) => $cats[$k][$f], $keys));
        $updates = $t['update']->plus($cats[TaxCategory::ACTUALIZACIONES]['principal']);
        $surcharges = $t['surcharge']->plus($cats[TaxCategory::RECARGOS]['principal']);

        $cand = $this->isrCandidate($period);
        $isr = $this->isrState($cand, $isrAdj);
        $all = $this->activeRows();

        $differences = [];
        if ($isr['difference'] !== null && ! Money::isZeroCents($isr['difference'])) {
            $differences[] = ['key' => 'isr_manual', 'label' => 'ISR capturado en Ajustes vs ISR propio del archivo', 'amount' => $isr['difference']];
        }
        if ($double['count'] > 0) {
            $differences[] = ['key' => 'doble_reconocimiento', 'label' => 'Pagos de impuestos que ya están como gasto en bancos/ERP (no se reconocen otra vez)', 'amount' => Money::str2($double['amount'])];
        }
        $cuadreDiff = $t['principal']->plus($t['update'])->plus($t['surcharge'])->minus($t['total']);

        return array_merge($base, [
            'has_file' => true,
            'upload' => $this->currentUploadPayload(),
            'totals' => array_map(fn ($v) => $v instanceof BigDecimal ? Money::str2($v) : $v, $t),
            'by_category' => array_values(array_map(fn ($c) => array_map(fn ($v) => $v instanceof BigDecimal ? Money::str2($v) : $v, $c), array_filter($cats, fn ($c) => $c['count'] > 0))),
            'kpis' => [
                'total_paid' => Money::str2($t['total']),
                'isr_propio_reconocido' => $isr['recognized'],
                'isr_propio_archivo' => Money::str2($cats[TaxCategory::ISR_PROPIO]['principal']),
                'retenciones' => Money::str2($sum([TaxCategory::ISR_RETENIDO, TaxCategory::IVA_RETENIDO], 'principal')),
                'isr_retenido' => Money::str2($cats[TaxCategory::ISR_RETENIDO]['principal']),
                'iva_retenido' => Money::str2($cats[TaxCategory::IVA_RETENIDO]['principal']),
                'iva_propio' => Money::str2($cats[TaxCategory::IVA_PROPIO]['principal']),
                'otros' => Money::str2($cats[TaxCategory::OTROS]['principal']),
                'actualizaciones' => Money::str2($updates),
                'recargos' => Money::str2($surcharges),
                'pendiente' => Money::str2($cats[TaxCategory::PENDIENTE]['total']),
            ],
            'isr' => $isr,
            'double_recognition' => ['count' => $double['count'], 'amount' => Money::str2($double['amount'])],
            'evidence' => $evCount,
            'pending_classification' => $pending,
            'pending_classification_total' => $all->filter(fn ($r) => $this->categoryOf($r)['category'] === TaxCategory::PENDIENTE)->count(),
            'unknown_fiscal_period' => $rows->where('fiscal_period_status', EstadoResultadosTaxRow::FISCAL_DESCONOCIDO)->count(),
            'rows' => $presented,
            'checks' => [
                ['key' => 'cuadre_total', 'label' => 'Impuesto + actualización + recargos = total pagado', 'difference' => Money::str2($cuadreDiff), 'ok' => $cuadreDiff->abs()->isLessThanOrEqualTo(Money::of(TaxFileParser::tolerance())->multipliedBy(max(1, $t['count'])))],
                ['key' => 'isr_no_es_total', 'label' => 'ISR propio reconocido ≠ total pagado (retenciones, IVA y accesorios no son ISR)', 'difference' => null, 'ok' => $isr['recognized'] === null || Money::of($isr['recognized'])->isLessThanOrEqualTo($cats[TaxCategory::ISR_PROPIO]['principal'])],
            ],
            'differences' => $differences,
        ]);
    }

    /**
     * Estado de la línea ISR frente al archivo.
     *
     * @param  array  $cand  isrCandidate()
     * @param  array|null  $adj  ajuste «isr» resuelto
     */
    private function isrState(array $cand, ?array $adj): array
    {
        $state = $adj['state'] ?? AdjustmentService::SIN_INFORMACION;
        $origin = $adj['origin'] ?? null;
        $out = ['candidate' => $cand['amount'], 'count' => $cand['count'], 'excluded_double' => $cand['excluded_double'], 'excluded_count' => $cand['excluded_count'], 'unknown_fiscal' => $cand['unknown_fiscal'], 'difference' => null];
        if ($state !== AdjustmentService::SIN_INFORMACION && $origin === self::ORIGIN) {
            return $out + ['state' => 'reconocido', 'label' => 'Reconocido desde el archivo de impuestos', 'recognized' => Money::str2($adj['amount'])];
        }
        if ($state !== AdjustmentService::SIN_INFORMACION) {
            $manual = $state === AdjustmentService::CAPTURADO ? Money::str2($adj['amount']) : '0.00';
            $out['difference'] = $cand['count'] > 0 ? Money::str2(Money::of($manual)->minus($cand['amount'])) : null;

            return array_merge($out, ['state' => 'manual', 'label' => 'Capturado en Ajustes (la captura gana)', 'recognized' => $manual]);
        }
        if ($cand['count'] > 0 && ! $cand['approved']) {
            return $out + ['state' => 'pendiente_criterio', 'label' => 'Pendiente: criterio de reconocimiento por aprobar', 'recognized' => null];
        }

        return $out + ['state' => 'sin_isr_propio', 'label' => 'Pendiente: el archivo no trae ISR propio en este periodo', 'recognized' => null];
    }

    /**
     * Renglón para la UI / exportes.
     *
     * @param  array  $c  categoryOf()
     * @param  array  $e  evidencia del renglón
     */
    public function presentRow(EstadoResultadosTaxRow $r, array $c, array $e, ?Period $erPeriod = null): array
    {
        $date = $r->payment_date->format('Y-m-d');
        $erPeriod ??= $this->erPeriodFor($date);

        return [
            'id' => (int) $r->id,
            'upload_id' => (int) $r->upload_id,
            'source_row' => $r->source_row !== null ? (int) $r->source_row : null,
            'concept' => $r->concept_raw,
            'category' => $c['category'],
            'category_label' => TaxCategory::label($c['category']),
            'category_source' => $c['source'],
            'rule' => $c['rule'],
            'nature' => TaxCategory::nature($c['category']),
            'can_classify' => $c['can_classify'],
            'payment_date' => $date,
            'er_period' => $erPeriod ? ['id' => (int) $erPeriod->id, 'label' => (string) $erPeriod->label] : null,
            'month_raw' => $r->month_raw,
            'fiscal_period' => $r->fiscal_period,
            'fiscal_status' => $r->fiscal_period_status,
            'principal' => Money::str2($r->principal),
            'update' => Money::str2($r->update_amount),
            'surcharge' => Money::str2($r->surcharge),
            'total' => Money::str2($r->total_paid),
            'evidence' => $e['status'] === 'sin_evidencia' ? null : $e,
            'evidence_status' => $e['status'],
            'evidence_label' => self::EVIDENCE_LABELS[$e['status']] ?? $e['status'],
        ];
    }

    /**
     * Busca cada pago de impuestos del periodo en los cargos bancarios (estados de cuenta del ER)
     * y en el ERP: primero un cargo que iguale la SUMA de los impuestos pagados el mismo día (el
     * SAT cobra una sola línea de captura), si no, renglón por renglón. Fecha ± tolerancia e importe
     * ± tolerancia (config). Sólo lectura.
     *
     * @return array<int, array{status:string, source?:string, date?:string, amount?:string, concept?:string, treatment?:string, treatment_label?:string, grouped?:bool}>
     */
    public function evidenceFor(Period $period): array
    {
        if (isset($this->evidence[$period->id])) {
            return $this->evidence[$period->id];
        }
        $rows = $this->rowsForPeriod($period);
        if ($rows->isEmpty()) {
            return $this->evidence[$period->id] = [];
        }
        $candidates = $this->paymentCandidates($period);
        $days = max(0, (int) config('estado_resultados.impuestos.tolerancia_dias_banco', 3));
        $tol = Money::of(config('estado_resultados.impuestos.tolerancia_importe_banco', '1.00'));
        $used = [];
        $out = [];
        $near = function (string $date, BigDecimal $amount) use (&$candidates, &$used, $days, $tol): ?int {
            $best = null;
            $bestGap = PHP_INT_MAX;
            foreach ($candidates as $i => $c) {
                if (isset($used[$i]) || Money::of($c['amount'])->minus($amount)->abs()->isGreaterThan($tol)) {
                    continue;
                }
                $gap = (int) abs((strtotime($c['date']) - strtotime($date)) / 86400);
                if ($gap <= $days && $gap < $bestGap) {
                    [$best, $bestGap] = [$i, $gap];
                }
            }

            return $best;
        };
        $mark = function (EstadoResultadosTaxRow $r, array $c, bool $grouped) use (&$out) {
            $status = $c['expense'] ? 'doble_reconocimiento' : ($c['treatment'] === Treatment::PENDIENTE ? 'por_revisar' : 'conciliado');
            $out[$r->id] = ['status' => $status, 'source' => $c['source'], 'date' => $c['date'], 'amount' => $c['amount'], 'concept' => $c['concept'],
                'treatment' => $c['treatment'], 'treatment_label' => $c['treatment_label'], 'grouped' => $grouped];
        };
        foreach ($rows->groupBy(fn ($r) => $r->payment_date->format('Y-m-d')) as $date => $group) {
            $sum = Money::sum($group->pluck('total_paid')->all());
            if ($group->count() > 1 && ($i = $near((string) $date, $sum)) !== null) {
                $used[$i] = true;
                foreach ($group as $r) {
                    $mark($r, $candidates[$i], true);
                }

                continue;
            }
            foreach ($group as $r) {
                if (($i = $near((string) $date, Money::of($r->total_paid))) !== null) {
                    $used[$i] = true;
                    $mark($r, $candidates[$i], false);
                }
            }
        }
        foreach ($rows as $r) {
            $out[$r->id] ??= ['status' => 'sin_evidencia'];
        }

        return $this->evidence[$period->id] = $out;
    }

    /**
     * Cargos bancarios del periodo y gastos ERP cuyo texto parece un pago de impuestos.
     *
     * @return list<array{source:string, date:string, amount:string, concept:string, treatment:string, treatment_label:string, expense:bool}>
     */
    private function paymentCandidates(Period $period): array
    {
        $pattern = '/'.str_replace('/', '\/', (string) config('estado_resultados.impuestos.patron_banco')).'/u';
        $out = [];
        $q = EstadoResultadosMovement::query()
            ->where('period_id', $period->id)
            ->where('in_period', true)
            ->where('cargo', '>', 0)
            ->whereIn('upload_id', EstadoResultadosUpload::query()->active()->select('id'));
        if (MovementPeriodAllocator::available()) {
            $q->where(fn ($w) => $w->whereNull('placement')->orWhere('placement', '!=', MovementPeriodAllocator::DUPLICADO));
        }
        $overrides = null;
        foreach ($q->get(['id', 'fingerprint', 'movement_date', 'cargo', 'concept', 'beneficiary', 'bank_reference', 'concept_gasto', 'auto_treatment', 'processed_at']) as $m) {
            $text = TaxRuleCatalog::normalize(implode(' ', [$m->concept, $m->beneficiary, $m->bank_reference, $m->concept_gasto]));
            if (@preg_match($pattern, $text) !== 1) {
                continue;
            }
            $overrides ??= app(ClassificationService::class)->effectiveOverrides($period->id);
            $treatment = (string) ($overrides[$m->fingerprint]['treatment'] ?? ($m->processed_at ? $m->auto_treatment : Treatment::PENDIENTE));
            $out[] = [
                'source' => 'banco', 'date' => $m->movement_date->format('Y-m-d'), 'amount' => Money::str2($m->cargo),
                'concept' => mb_substr((string) $m->concept, 0, 120), 'treatment' => $treatment,
                'treatment_label' => Treatment::exists($treatment) ? Treatment::label($treatment) : $treatment,
                'expense' => Treatment::exists($treatment) && Treatment::affectsStatement($treatment),
            ];
        }
        try {
            $erp = app(ErpExpenseRepository::class)->forDataIds(app(PeriodDataIds::class)->for($period));
        } catch (\Throwable $e) {
            Log::warning('estado_resultados.impuestos.erp_fallo', ['period_id' => $period->id, 'error' => $e->getMessage()]);
            $erp = [];
        }
        foreach ($erp as $e) {
            $text = TaxRuleCatalog::normalize(($e['concept'] ?? '').' '.($e['category'] ?? ''));
            if (empty($e['date']) || @preg_match($pattern, $text) !== 1) {
                continue;
            }
            // Un gasto ERP ya es OPEX (Radiografía o ER): pagar el impuesto desde ahí es reconocerlo.
            $out[] = ['source' => 'erp', 'date' => substr((string) $e['date'], 0, 10), 'amount' => Money::str2($e['amount']),
                'concept' => mb_substr((string) ($e['concept'] ?? ''), 0, 120), 'treatment' => 'erp', 'treatment_label' => 'Gasto ERP', 'expense' => true];
        }

        return $out;
    }

    /** Carga vigente más reciente (para el encabezado). */
    public function currentUploadPayload(): ?array
    {
        $u = EstadoResultadosTaxUpload::query()->with('uploader:id,name')->where('status', EstadoResultadosTaxUpload::VIGENTE)->orderByDesc('id')->first();

        return $u ? self::uploadPayload($u) + ['vigentes' => EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->count()] : null;
    }

    /** Forma pública de una carga. */
    public static function uploadPayload(EstadoResultadosTaxUpload $u): array
    {
        return [
            'id' => (int) $u->id,
            'name' => $u->original_name,
            'status' => $u->status,
            'mode' => $u->mode,
            'rows' => (int) $u->rows_count,
            'duplicates' => (int) $u->duplicate_rows,
            'first_date' => $u->first_payment_date?->format('Y-m-d'),
            'last_date' => $u->last_payment_date?->format('Y-m-d'),
            'total_paid' => Money::str2($u->total_paid),
            'hash' => substr((string) $u->file_hash, 0, 12),
            'uploaded_by' => $u->uploader?->name,
            'uploaded_at' => $u->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            'superseded_at' => $u->superseded_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            'warnings' => array_values((array) ($u->warnings ?? [])),
        ];
    }

    /**
     * Panel de la pestaña Impuestos: resumen del periodo (vivo), todos los renglones vigentes,
     * bitácora de cargas, catálogo y, si el periodo está aprobado, la diferencia contra su versión.
     *
     * @return array<string,mixed>
     */
    public function panel(Period $period): array
    {
        $isrAdj = app(AdjustmentService::class)->forPeriod($period->id, self::CONSOLIDADO)['isr'] ?? null;
        $summary = $this->summary($period, $isrAdj);
        $periodRows = collect($summary['rows'])->keyBy('id');
        $all = $this->activeRows()->map(function ($r) use ($periodRows) {
            if ($periodRows->has($r->id)) {
                return $periodRows->get($r->id);
            }

            return $this->presentRow($r, $this->categoryOf($r), ['status' => 'no_evaluado']);
        })->values()->all();

        $locked = app(PeriodLockGuard::class)->lockedVersion($period);
        $approved = null;
        if ($locked) {
            $frozen = $this->frozenTaxes($locked->id);
            $approved = [
                'version' => (int) $locked->version,
                'has_taxes' => $frozen !== null,
                'total_paid' => $frozen['totals']['total'] ?? null,
                'isr_recognized' => $frozen['isr']['recognized'] ?? null,
                'differences' => $this->diffFrozen($frozen, $summary),
                'note' => 'La versión aprobada v'.$locked->version.' no cambia. Si los impuestos vigentes difieren, abre una nueva versión o documenta un ajuste.',
            ];
        }
        $uploads = self::available() ? EstadoResultadosTaxUpload::query()->with('uploader:id,name')->orderByDesc('id')->limit(50)->get()->map(fn ($u) => self::uploadPayload($u))->all() : [];

        return [
            'available' => self::available(),
            'period' => ['id' => (int) $period->id, 'label' => (string) $period->label, 'start' => $period->start_date->format('Y-m-d'), 'end' => $period->end_date->format('Y-m-d')],
            'summary' => $summary,
            'all_rows' => $all,
            'all_totals' => [
                'count' => count($all),
                'total' => Money::str2(Money::sum(array_column($all, 'total'))),
                'pending' => count(array_filter($all, fn ($r) => $r['category'] === TaxCategory::PENDIENTE)),
                'unknown_fiscal' => count(array_filter($all, fn ($r) => $r['fiscal_status'] === EstadoResultadosTaxRow::FISCAL_DESCONOCIDO)),
                'without_period' => count(array_filter($all, fn ($r) => $r['er_period'] === null)),
            ],
            'uploads' => $uploads,
            'locked' => $locked ? ['version' => (int) $locked->version] : null,
            'approved' => $approved,
            'categories' => TaxCategory::catalog(),
            'assignable' => TaxCategory::assignable(),
            'rules' => $this->catalog->catalog(),
            'upload_rules' => ['extensions' => TaxImportService::EXTENSIONS, 'accept' => implode(',', array_map(fn ($e) => '.'.$e, TaxImportService::EXTENSIONS))],
        ];
    }

    /** Bloque `taxes` congelado en el snapshot consolidado de una versión (null si no lo tiene). */
    private function frozenTaxes(int $versionId): ?array
    {
        try {
            $snap = EstadoResultadosVersionSnapshot::query()->where('version_id', $versionId)->where('scope_key', self::CONSOLIDADO)->first();

            return $snap ? ($snap->datasetVerified()['taxes'] ?? null) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Diferencias entre lo congelado y lo vigente.
     *
     * @return list<array{key:string,label:string,approved:?string,current:?string}>
     */
    private function diffFrozen(?array $frozen, array $live): array
    {
        $pairs = [
            'total' => ['Total pagado del periodo', $frozen['totals']['total'] ?? null, $live['totals']['total'] ?? null],
            'isr' => ['ISR propio reconocido', $frozen['isr']['recognized'] ?? null, $live['isr']['recognized'] ?? null],
            'retenciones' => ['Retenciones enteradas', $frozen['kpis']['retenciones'] ?? null, $live['kpis']['retenciones'] ?? null],
        ];
        $out = [];
        foreach ($pairs as $k => [$label, $a, $b]) {
            if (($a === null) !== ($b === null) || ($a !== null && ! Money::equalsCents($a, $b))) {
                $out[] = ['key' => $k, 'label' => $label, 'approved' => $a, 'current' => $b];
            }
        }

        return $out;
    }

    /**
     * Firma de los insumos fiscales del periodo (null sin archivos: no altera firmas previas).
     * Cubre cargas vigentes, renglones del periodo (por fecha de pago o mes fiscal), catálogo del
     * usuario y criterios de config.
     */
    public function signature(Period $period): ?array
    {
        if (! self::available() || ! EstadoResultadosTaxUpload::query()->exists()) {
            return null;
        }
        $ym = sprintf('%04d-%02d', (int) $period->year, (int) $period->month);
        $rows = EstadoResultadosTaxRow::query()
            ->whereIn('upload_id', EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->select('id'))
            ->whereNull('duplicate_of_row_id')
            ->where(fn ($q) => $q->whereBetween('payment_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])->orWhere('fiscal_period', $ym))
            ->selectRaw('COUNT(*) AS n, MAX(id) AS m, SUM(total_paid) AS t, SUM(principal) AS p, MAX(updated_at) AS u')->first();
        $crit = self::criterion();

        return [
            'uploads' => EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->orderBy('id')->get(['id', 'file_hash', 'updated_at'])
                ->map(fn ($u) => [$u->id, $u->file_hash, (string) $u->updated_at])->all(),
            'rows' => array_map(fn ($v) => $v === null ? null : (string) $v, array_values((array) $rows?->getAttributes())),
            'rules' => $this->catalog->signature(),
            'criterion' => [$crit['isr'], $crit['approved'], $crit['accessories']],
        ];
    }

    /** Totales vacíos. */
    private static function emptyTotals(): array
    {
        return ['count' => 0, 'principal' => '0.00', 'update' => '0.00', 'surcharge' => '0.00', 'total' => '0.00'];
    }
}
