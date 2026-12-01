<?php

namespace App\Services\EstadoResultados\FinancialExpenses;

use App\Models\EstadoResultados\EstadoResultadosAmortizationRow;
use App\Models\EstadoResultados\EstadoResultadosAmortizationUpload;
use App\Models\EstadoResultados\EstadoResultadosCredit;
use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\EstadoResultados\EstadoResultadosUpload;
use App\Models\EstadoResultados\EstadoResultadosVersionSnapshot;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Classification\MovementClassifier;
use App\Services\EstadoResultados\Import\EstadoResultadosUploadService;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment as T;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * GASTOS FINANCIEROS (entre EBIT y EBT) a partir de las tablas de amortización.
 *
 * Regla: de cada pago de crédito (LEROM diario en días hábiles, BBVA mensual) SÓLO el INTERÉS y la
 * COMISIÓN financiera son gasto financiero del ER; el capital es flujo de financiamiento y nunca
 * entra; el IVA siempre va aparte. Cuándo y cuánto se reconoce de cada componente lo decide la
 * POLÍTICA DEL CRÉDITO (CreditRecognitionPolicy: devengo por calendario, al pago conciliado o
 * informativa), explícita y auditable; el global `comisiones_en_resultado_financiero` sólo es el
 * respaldo de créditos sin política. El pago bancario completo sigue clasificado como
 * CAPITAL_DEUDA (fuera del ER) y aquí sólo sirve de EVIDENCIA.
 *
 * Programado del periodo = Σ componente de las cuotas de la tabla VIGENTE cuya fecha cae en
 * period.start_date..end_date (rango exacto del periodo, nunca mes calendario).
 *
 * Alimenta el concepto de ajuste del crédito (intereses_lerom / intereses_bbva / otros_intereses /
 * comisiones_financieras) SÓLO en el CONSOLIDADO:
 *   - captura manual (capturado / confirmado $0)  ⇒ GANA la captura; se informa la diferencia;
 *   - sin captura y la tabla cubre el periodo     ⇒ «capturado» con origen «tabla_amortizacion»
 *     (preliminar mientras la política no esté aprobada o falte evidencia de pago);
 *   - sin captura y sin tabla (o la tabla no cubre el periodo) ⇒ sigue «sin información».
 *
 * Además (panel()/allocation()), cada cosa por separado: aportaciones de sucursales (abonos
 * «DEPOSITO LEROM»), cobertura de fondos (indicador, no prueba de pago), pagos observados al
 * acreedor, cuotas conciliadas contra el calendario (incluye un cargo por varias cuotas), estado
 * derivado y prorrateo GERENCIAL del costo reconocido por sucursal (nunca toca Radiografía).
 */
class FinancialExpenseService
{
    /** Alcance donde se aplican los intereses (los créditos son de la empresa, no de sucursal). */
    public const CONSOLIDADO = 'CONSOLIDADO';

    /** Origen del ajuste cuando lo alimenta la tabla de amortización. */
    public const ORIGIN_TABLE = 'tabla_amortizacion';

    /** Origen del ajuste capturado a mano en «Ajustes». */
    public const ORIGIN_MANUAL = 'manual';

    /** Cobertura de la tabla sobre el periodo (ver creditPeriod()). */
    public const COBERTURA_COMPLETA = 'completo';

    public const COBERTURA_PARCIAL = 'parcial';

    public const SIN_TABLA = 'sin_tabla';

    public const FUERA_CALENDARIO = 'fuera_de_calendario';

    /**
     * rule_code de MovementClassifier para aportaciones de sucursales a un crédito. CONTRATO: los
     * usa el filtro «Aportaciones a créditos» del Control de movimientos; no renombrar.
     */
    public const RULE_APORTACION = 'aportacion_credito';

    public const RULE_APORTACION_SUGERIDA = 'aportacion_credito_sugerida';

    /** Llave del cubo «sin asignar» en el prorrateo (siempre al final del desempate). */
    public const SIN_ASIGNAR = '__sin_asignar__';

    private const SIMULACION = AmortizationUploadService::SIMULACION;

    /** Memo por proceso de la existencia de la tabla de renglones. */
    private static ?bool $available = null;

    /**
     * ¿Existe la tabla de renglones de amortización? (en pruebas no se memoriza).
     */
    public static function available(): bool
    {
        if (app()->runningUnitTests()) {
            return Schema::hasTable('estado_resultados_amortization_rows');
        }

        return self::$available ??= Schema::hasTable('estado_resultados_amortization_rows');
    }

    /**
     * Créditos activos con su carga vigente (y quién la subió).
     *
     * @return Collection<int, EstadoResultadosCredit>
     */
    public function credits(): Collection
    {
        if (! self::available()) {
            return collect();
        }

        return EstadoResultadosCredit::query()->where('active', true)->orderBy('id')
            ->with(['currentUpload.uploader:id,name'])->get();
    }

    /**
     * Créditos para MovementClassifier::useCredits() (una consulta por corrida, nunca por movimiento).
     *
     * @return list<array{key:string, name:string, creditor:?string, bank_pattern:?string, contribution_pattern:?string}>
     */
    public function classifierCredits(): array
    {
        if (! self::available()) {
            return [];
        }
        $hasContribution = Schema::hasColumn('estado_resultados_credits', 'contribution_pattern');

        return EstadoResultadosCredit::query()->where('active', true)->orderBy('id')->get()
            ->map(fn (EstadoResultadosCredit $c) => [
                'key' => (string) $c->key, 'name' => (string) $c->name, 'creditor' => $c->creditor,
                'bank_pattern' => $c->bank_pattern, 'contribution_pattern' => $hasContribution ? $c->contribution_pattern : null,
            ])->values()->all();
    }

    /**
     * Cálculo de un crédito en el periodo (sin evidencia bancaria).
     *
     * Rango: SIEMPRE el rango exacto del periodo (period.start_date..end_date), nunca el mes
     * calendario. Cobertura (`coverage.status`):
     *  - completo: la tabla tiene pagos antes/en el inicio y en/después del fin del periodo.
     *  - parcial: la tabla EMPIEZA o TERMINA dentro del periodo (primer / último pago). Es VÁLIDO
     *    (antes o después no hay pagos programados) y se usa igual que «completo».
     *  - sin_tabla: no hay tabla vigente.
     *  - fuera_de_calendario: el periodo queda antes del primer pago o después del último
     *    («sin pagos programados»; NUNCA significa «liquidado»). No alimenta el ER.
     * `covered` (compatibilidad) = completo | parcial.
     *
     * `context_before`: últimas cuotas ANTERIORES al periodo (hasta `max_cuotas_por_cargo`), sólo
     * para reconocer cargos del periodo que pagan cuotas de un periodo anterior (no cambian este
     * periodo). `policy`: política de reconocimiento del crédito (CreditRecognitionPolicy).
     *
     * @return array<string,mixed>
     */
    public function creditPeriod(EstadoResultadosCredit $credit, Period $period): array
    {
        $upload = $credit->currentUpload;
        $start = $period->start_date->format('Y-m-d');
        $end = $period->end_date->format('Y-m-d');
        $rows = $upload
            ? EstadoResultadosAmortizationRow::query()->where('upload_id', $upload->id)
                ->whereBetween('payment_date', [$start, $end])->orderBy('payment_date')->orderBy('id')->get()
            : collect();
        $before = $upload
            ? EstadoResultadosAmortizationRow::query()->where('upload_id', $upload->id)
                ->where('payment_date', '<', $start)->orderByDesc('payment_date')->orderByDesc('id')->limit(self::maxRun())->get()->reverse()->values()
            : collect();
        $coverage = self::coverage($upload, $start, $end);
        $covered = in_array($coverage['status'], [self::COBERTURA_COMPLETA, self::COBERTURA_PARCIAL], true);

        $sum = fn (string $col) => Money::str2(Money::sum($rows->pluck($col)->map(fn ($v) => $v ?? 0)->all()));
        $map = fn (EstadoResultadosAmortizationRow $r) => [
            'id' => $r->id, 'number' => $r->payment_number, 'date' => $r->payment_date->format('Y-m-d'),
            'payment' => Money::str2($r->payment_total ?? 0), 'principal' => Money::str2($r->principal),
            'interest' => Money::str2($r->interest), 'interest_vat' => $r->interest_vat === null ? null : Money::str2($r->interest_vat),
            'commission' => $r->commission === null ? null : Money::str2($r->commission),
            'commission_vat' => $r->commission_vat === null ? null : Money::str2($r->commission_vat),
            'balance' => $r->balance === null ? null : Money::str2($r->balance), 'origin' => $r->origin, 'source_row' => $r->source_row,
        ];

        return [
            'credit' => [
                'id' => $credit->id, 'key' => $credit->key, 'name' => $credit->name, 'creditor' => $credit->creditor,
                'periodicity' => $credit->periodicity, 'concept' => $credit->adjustment_concept,
                'concept_label' => AdjustmentService::CONCEPTS[$credit->adjustment_concept]['label'] ?? $credit->adjustment_concept,
                'commission_concept' => $credit->commission_concept ?? null,
                'commission_concept_label' => $credit->commission_concept ? (AdjustmentService::CONCEPTS[$credit->commission_concept]['label'] ?? $credit->commission_concept) : null,
            ],
            'policy' => CreditRecognitionPolicy::for($credit),
            'upload' => $upload ? self::uploadPayload($upload) : null,
            'has_table' => $upload !== null,
            'covered' => $covered,
            'coverage' => $coverage,
            'rows' => $rows->map($map)->values()->all(),
            'context_before' => $before->map($map)->values()->all(),
            'totals' => [
                'count' => $rows->count(),
                'payment' => $sum('payment_total'),
                'principal' => $sum('principal'),
                'interest' => $sum('interest'),
                'interest_vat' => $sum('interest_vat'),
                'commission' => $sum('commission'),
                'commission_vat' => $sum('commission_vat'),
            ],
            'first_date' => $rows->first()?->payment_date?->format('Y-m-d'),
            'last_date' => $rows->last()?->payment_date?->format('Y-m-d'),
        ];
    }

    /**
     * Cobertura de la tabla vigente sobre el periodo (ver creditPeriod()).
     *
     * @return array{status:string, position:?string, reason:string}
     */
    public static function coverage(?EstadoResultadosAmortizationUpload $u, string $start, string $end): array
    {
        if (! $u || ! $u->first_payment_date || ! $u->last_payment_date) {
            return ['status' => self::SIN_TABLA, 'position' => null, 'reason' => 'No hay tabla de amortización vigente para este crédito.'];
        }
        $first = $u->first_payment_date->format('Y-m-d');
        $last = $u->last_payment_date->format('Y-m-d');
        $fmt = fn (string $d) => CarbonImmutable::parse($d)->format('d/m/Y');
        if ($last < $start) {
            return ['status' => self::FUERA_CALENDARIO, 'position' => 'despues',
                'reason' => 'Sin pagos programados: el último pago de la tabla fue el '.$fmt($last).'. No significa que el crédito esté liquidado.'];
        }
        if ($first > $end) {
            return ['status' => self::FUERA_CALENDARIO, 'position' => 'antes',
                'reason' => 'Aún no inicia: el primer pago de la tabla es el '.$fmt($first).'.'];
        }
        if ($first <= $start && $last >= $end) {
            return ['status' => self::COBERTURA_COMPLETA, 'position' => null, 'reason' => 'La tabla cubre todo el periodo.'];
        }
        $why = [];
        if ($first > $start) {
            $why[] = 'la tabla inicia el '.$fmt($first).' (primer pago dentro del periodo)';
        }
        if ($last < $end) {
            $why[] = 'la tabla termina el '.$fmt($last).' (último pago dentro del periodo)';
        }

        return ['status' => self::COBERTURA_PARCIAL, 'position' => null,
            'reason' => ucfirst(implode(' y ', $why)).'. Es válido: fuera de esas fechas no hay pagos programados.'];
    }

    /**
     * Superpone las tablas de amortización sobre los ajustes del CONSOLIDADO (lo llama
     * AdjustmentService::forPeriod). En sucursales no hace nada.
     *
     * Cada crédito alimenta DOS conceptos: el INTERÉS va a `adjustment_concept` y la COMISIÓN a
     * `commission_concept` (si lo tiene). El importe de cada componente sale de la POLÍTICA DEL
     * CRÉDITO (CreditRecognitionPolicy, ver recognition()): programado (cuotas con fecha en el
     * periodo) o pagado (sólo cuotas con pago al acreedor conciliado); «excluir» la deja
     * informativa (`in_result` = false: el dataset no la suma al EBT). Precedencia: la captura
     * manual gana y se informa la diferencia; sin captura y con tabla que cubre (completo/parcial)
     * ⇒ capturado desde la tabla (PRELIMINAR mientras la política no esté aprobada o falte evidencia
     * de pago); sin tabla, fuera de calendario o base «pagado» sin estados de cuenta ⇒ sigue «sin
     * información» (nunca un $0 confirmado).
     *
     * @param  array<string, array<string,mixed>>  $adjustments
     * @return array<string, array<string,mixed>>
     */
    public function overlay(int $periodId, string $scopeKey, array $adjustments): array
    {
        if ($scopeKey !== self::CONSOLIDADO || ! self::available()) {
            return $adjustments;
        }
        $credits = $this->credits();
        if ($credits->isEmpty()) {
            return $adjustments;
        }
        $period = Period::query()->find($periodId);
        if (! $period || ! $period->start_date || ! $period->end_date) {
            return $adjustments;
        }

        $calcs = [];
        $recs = [];
        $bank = null;
        $recognition = function (EstadoResultadosCredit $credit, array $calc) use (&$recs, &$bank, $period): array {
            if (! isset($recs[$credit->id])) {
                $payments = null;
                if ($calc['covered'] && $calc['totals']['count'] > 0) {
                    $bank ??= $this->bankContext($period);
                    $payments = $this->creditorPayments($credit, $calc, $bank['movements'], $bank['overrides'], $bank['locked']);
                }
                $recs[$credit->id] = self::recognition($calc, $payments, $bank['has_bank'] ?? $this->hasBank($period));
            }

            return $recs[$credit->id];
        };
        foreach (self::feeds($credits) as $concept => $feeds) {
            if (! isset($adjustments[$concept])) {
                continue;
            }
            $items = collect($feeds)->map(function (array $f) use (&$calcs, $period, $recognition) {
                $calcs[$f['credit']->id] ??= $this->creditPeriod($f['credit'], $period);
                $calc = $calcs[$f['credit']->id];

                return $calc + ['field' => $f['field'], 'rec' => $recognition($f['credit'], $calc)[$f['field']]];
            });
            $withTable = $items->where('has_table', true);
            if ($withTable->isEmpty()) {
                continue;
            }
            $covered = $withTable->where('covered', true);
            $isCommission = $feeds[0]['field'] === 'commission';
            $amount = Money::sum($covered->map(fn ($c) => $c['rec']['recognized'])->all());
            $inResult = $withTable->contains(fn ($c) => $c['rec']['in_result']);
            $available = $covered->isNotEmpty() && $covered->every(fn ($c) => $c['rec']['available']);
            $preliminary = $covered->contains(fn ($c) => $c['rec']['in_result'] && $c['rec']['preliminary'] && ! Money::of($c['rec']['scheduled'])->isZero());
            $sumRec = fn (string $k) => Money::str2(Money::sum($covered->map(fn ($c) => $c['rec'][$k] ?? 0)->all()));
            $info = [
                'kind' => $isCommission ? 'comision' : 'interes',
                'credits' => $withTable->map(fn ($c) => [
                    'key' => $c['credit']['key'], 'name' => $c['credit']['name'], 'covered' => $c['covered'], 'coverage' => $c['coverage']['status'],
                    'file' => $c['upload']['name'], 'uploaded_at' => $c['upload']['uploaded_at'], 'document_kind' => $c['upload']['document_kind'],
                    'payments' => $c['totals']['count'], 'first_date' => $c['first_date'], 'last_date' => $c['last_date'],
                    'payment' => $c['totals']['payment'], 'principal_excluded' => $c['totals']['principal'],
                    'interest' => $c['totals']['interest'], 'interest_vat' => $c['totals']['interest_vat'],
                    'commission' => $c['totals']['commission'], 'commission_vat' => $c['totals']['commission_vat'],
                    'policy' => ['basis' => $c['rec']['basis'], 'label' => $c['rec']['basis_label'], 'status' => $c['policy']['status'], 'status_label' => $c['policy']['status_label']],
                    'scheduled' => $c['rec']['scheduled'], 'paid' => $c['rec']['paid'], 'recognized' => $c['rec']['recognized'], 'pending' => $c['rec']['pending'],
                ])->values()->all(),
                'covered' => $covered->isNotEmpty(),
                'payments' => (int) $covered->sum('totals.count'),
                'payment' => Money::str2(Money::sum($covered->pluck('totals.payment')->all())),
                'principal_excluded' => Money::str2(Money::sum($covered->pluck('totals.principal')->all())),
                'interest' => Money::str2(Money::sum($covered->pluck('totals.interest')->all())),
                'commission' => Money::str2(Money::sum($covered->pluck('totals.commission')->all())),
                'vat_excluded' => Money::str2(Money::sum($covered->map(fn ($c) => Money::of($c['totals'][$c['field'] === 'commission' ? 'commission_vat' : 'interest_vat']))->all())),
                // Programado (tabla) · pagado (conciliado en banco) · reconocido (según política) · pendiente.
                'scheduled' => $sumRec('scheduled'),
                'paid' => $covered->contains(fn ($c) => $c['rec']['paid'] === null) ? null : $sumRec('paid'),
                'pending' => $sumRec('pending'),
                'amount' => Money::str2($amount),
                'in_result' => $inResult,
                'preliminary' => $preliminary,
                'difference' => null,
                'applied' => false,
            ];
            $adjustments[$concept]['in_result'] = $inResult;

            $adj = $adjustments[$concept];
            if (($adj['state'] ?? AdjustmentService::SIN_INFORMACION) !== AdjustmentService::SIN_INFORMACION) {
                // La captura manual gana; se muestra la diferencia contra la tabla.
                if ($info['covered']) {
                    $manual = $adj['state'] === AdjustmentService::CAPTURADO ? Money::of($adj['amount']) : BigDecimal::zero();
                    $info['difference'] = Money::str2($manual->minus($amount));
                }
                $adjustments[$concept]['origin'] = self::ORIGIN_MANUAL;
                $adjustments[$concept]['amortization'] = $info;

                continue;
            }
            if (! $info['covered'] || ! $available) {
                $adjustments[$concept]['amortization'] = $info; // sin cobertura o sin evidencia para la base «pagado» ⇒ sigue sin información

                continue;
            }
            $info['applied'] = true;
            $first = $covered->pluck('first_date')->filter()->min();
            $last = $covered->pluck('last_date')->filter()->max();
            $fmt = fn (?string $d) => $d ? CarbonImmutable::parse($d)->format('d/m/Y') : '';
            $money = fn (?string $v) => '$'.number_format((float) $v, 2);
            $uploads = $covered->pluck('upload');
            $simulation = $uploads->contains(fn ($u) => ($u['document_kind'] ?? self::SIMULACION) === AmortizationUploadService::SIMULACION);
            $basisLabel = $covered->pluck('rec.basis_label')->unique()->implode(' / ');
            $notes = $info['payments'] > 0
                ? 'Tabla de amortización: '.$info['payments'].' pago(s) del '.$fmt($first).' al '.$fmt($last).' · '
                    .($isCommission
                        ? 'comisión programada '.$money($info['scheduled']).' · IVA de comisión '.$money($info['vat_excluded']).' separado (no es gasto)'
                        : 'interés programado '.$money($info['scheduled']).' · capital excluido '.$money($info['principal_excluded']))
                    .' · reconocido '.$money($info['amount']).' ('.$basisLabel.')'
                    .($info['paid'] !== null ? ' · pagado conciliado '.$money($info['paid']) : '')
                : 'Tabla de amortización: sin pagos con fecha dentro del periodo ('.($isCommission ? 'comisión' : 'interés').' $0.00).';
            if (! $inResult) {
                $notes .= ' · Informativa: la política del crédito no la suma al resultado financiero.';
            } elseif ($preliminary) {
                $notes .= ' · PRELIMINAR: política pendiente de aprobar o pagos sin conciliar.';
            }
            $adjustments[$concept] = array_replace($adj, [
                'state' => AdjustmentService::CAPTURADO,
                'amount' => Money::str2($amount),
                'origin' => self::ORIGIN_TABLE,
                'notes' => $notes.($simulation ? ' · Documento de SIMULACIÓN (no vinculante).' : ''),
                'updated_by' => $uploads->pluck('uploaded_by')->filter()->implode(', ') ?: null,
                'updated_at' => $uploads->pluck('uploaded_at')->filter()->max(),
                'amortization' => $info,
                'in_result' => $inResult,
                'preliminary' => $preliminary,
            ]);
        }

        return $adjustments;
    }

    /**
     * Concepto de ajuste ⇒ créditos que lo alimentan y con qué campo de la tabla.
     *
     * @param  Collection<int, EstadoResultadosCredit>  $credits
     * @return array<string, list<array{credit:EstadoResultadosCredit, field:string}>>
     */
    private static function feeds(Collection $credits): array
    {
        $out = [];
        foreach ($credits as $c) {
            $out[$c->adjustment_concept][] = ['credit' => $c, 'field' => 'interest'];
            if (! empty($c->commission_concept)) {
                $out[$c->commission_concept][] = ['credit' => $c, 'field' => 'commission'];
            }
        }

        return $out;
    }

    /**
     * Evidencia bancaria: pagos esperados según la tabla vs. pagos «CREDITO LEROM/BBVA» del
     * banco en el periodo. NO cambia su tratamiento (CAPITAL_DEUDA, fuera del ER).
     *
     * @param  array<string,mixed>  $calc  creditPeriod()
     * @return array<string,mixed>
     */
    public function bankEvidence(EstadoResultadosCredit $credit, Period $period, array $calc): array
    {
        $tolDays = max(0, (int) config('estado_resultados.gastos_financieros.tolerancia_dias_banco', 3));
        $tolAmount = Money::of(config('estado_resultados.gastos_financieros.tolerancia_importe_banco', '1.00'));
        $pattern = $credit->bank_pattern ? '/'.str_replace('/', '\/', $credit->bank_pattern).'/iu' : null;

        $movements = collect();
        if ($pattern !== null && @preg_match($pattern, '') !== false) {
            $movements = EstadoResultadosMovement::query()
                ->where('period_id', $period->id)
                ->where('in_period', true)
                ->whereIn('upload_id', EstadoResultadosUpload::query()->active()->select('id'))
                ->where('cargo', '>', 0)
                ->orderBy('movement_date')->orderBy('id')
                ->get(['id', 'fingerprint', 'movement_date', 'cargo', 'concept', 'account_slot', 'auto_treatment'])
                ->filter(fn ($m) => preg_match($pattern, (string) $m->concept) === 1 && ! preg_match('/DEPOSITO/iu', (string) $m->concept))
                ->values();
        }

        $free = $movements->keyBy('id')->all();
        $expected = [];
        foreach ($calc['rows'] as $row) {
            $date = CarbonImmutable::parse($row['date']);
            $best = null;
            foreach ($free as $id => $m) {
                $diff = abs($date->diffInDays(CarbonImmutable::parse($m->movement_date->format('Y-m-d')), false));
                if ($diff > $tolDays || Money::of($m->cargo)->minus(Money::of($row['payment']))->abs()->isGreaterThan($tolAmount)) {
                    continue;
                }
                if ($best === null || $diff < $best[1]) {
                    $best = [$id, $diff];
                }
            }
            $match = null;
            if ($best !== null) {
                $m = $free[$best[0]];
                unset($free[$best[0]]);
                $match = ['fingerprint' => $m->fingerprint, 'date' => $m->movement_date->format('Y-m-d'), 'amount' => Money::str2($m->cargo),
                    'concept' => $m->concept, 'days' => (int) $best[1], 'difference' => Money::str2(Money::of($m->cargo)->minus(Money::of($row['payment'])))];
            }
            $expected[] = ['row_id' => $row['id'], 'number' => $row['number'], 'date' => $row['date'], 'payment' => $row['payment'],
                'status' => $match ? 'encontrado' : 'no_encontrado', 'match' => $match];
        }
        $unmatched = array_values(array_map(fn ($m) => [
            'fingerprint' => $m->fingerprint, 'date' => $m->movement_date->format('Y-m-d'), 'amount' => Money::str2($m->cargo), 'concept' => $m->concept,
        ], $free));

        $expectedTotal = Money::of($calc['totals']['payment']);
        $foundTotal = Money::sum($movements->pluck('cargo')->all());

        return [
            'pattern' => $credit->bank_pattern,
            'tolerance_days' => $tolDays,
            'tolerance_amount' => Money::str2($tolAmount),
            'expected' => $expected,
            'unmatched_bank' => $unmatched,
            'totals' => [
                'expected_count' => count($expected),
                'found_count' => $movements->count(),
                'matched_count' => count(array_filter($expected, fn ($e) => $e['status'] === 'encontrado')),
                'expected' => Money::str2($expectedTotal),
                'found' => Money::str2($foundTotal),
                'difference' => Money::str2($foundTotal->minus($expectedTotal)),
            ],
        ];
    }

    /**
     * Todo lo que necesita la pestaña «Gastos financieros» del periodo (consolidado). Contrato
     * documentado en resources/js/components/estado-resultados/financialExpenses.ts.
     *
     * @return array<string,mixed>
     */
    public function panel(Period $period): array
    {
        $ctx = $this->compute($period);
        $adjustments = $ctx['adjustments'];
        $locked = $ctx['locked'];
        $frozen = $locked ? $this->frozenAdjustments($locked->id) : null;

        $credits = [];
        $totals = ['payment' => BigDecimal::zero(), 'principal' => BigDecimal::zero(), 'interest' => BigDecimal::zero(), 'interest_vat' => BigDecimal::zero(),
            'commission' => BigDecimal::zero(), 'commission_vat' => BigDecimal::zero()];
        foreach ($ctx['credits'] as $item) {
            $credit = $item['model'];
            $calc = $item['calc'];
            unset($calc['context_before']);
            $calc['bank'] = $this->bankEvidence($credit, $period, $calc); // compatibilidad (UI actual)
            $calc['creditor_payments'] = $item['creditor_payments'];
            $calc['application'] = $item['application'];
            $calc['settlement'] = $item['settlement'];
            $calc['contributions'] = $ctx['contributions']['by_credit'][$credit->key] ?? self::emptyContributions();
            $calc['status'] = $item['status'];
            $calc['recognized'] = $item['recognized'];
            $calc['adjustment'] = self::adjustmentPayload($adjustments[$credit->adjustment_concept] ?? null);
            $calc['commission_adjustment'] = $credit->commission_concept ? self::adjustmentPayload($adjustments[$credit->commission_concept] ?? null) : null;
            if ($frozen !== null) {
                $f = $frozen[$credit->adjustment_concept] ?? null;
                $adj = $adjustments[$credit->adjustment_concept] ?? null;
                $approved = $f && $f['state'] !== AdjustmentService::SIN_INFORMACION ? Money::str2($f['amount'] ?? 0) : null;
                $live = $adj && $adj['state'] !== AdjustmentService::SIN_INFORMACION ? Money::str2($adj['amount'] ?? 0) : null;
                $calc['frozen'] = [
                    'version' => $locked->version,
                    'state' => $f['state'] ?? null,
                    'amount' => $approved,
                    'live_amount' => $live,
                    'outdated' => $approved !== $live,
                ];
            }
            $calc['history'] = $credit->uploads()->with('uploader:id,name')->orderByDesc('id')->limit(10)->get()
                ->map(fn ($u) => self::uploadPayload($u))->all();
            if ($calc['covered']) {
                foreach (array_keys($totals) as $k) {
                    $totals[$k] = $totals[$k]->plus(Money::of($calc['totals'][$k]));
                }
            }
            $credits[] = $calc;
        }

        return [
            'period' => ['id' => $period->id, 'label' => $period->label, 'start' => $period->start_date->format('Y-m-d'), 'end' => $period->end_date->format('Y-m-d')],
            'locked' => $locked ? ['version' => $locked->version] : null,
            'credits' => $credits,
            'totals' => array_map(fn ($v) => Money::str2($v), $totals),
            'summary' => $ctx['summary'],
            'contributions_unassigned' => $ctx['contributions']['unassigned'],
            'allocation' => $ctx['allocation'],
            'rules' => [
                'extensions' => AmortizationUploadService::EXTENSIONS,
                'accept' => '.'.implode(',.', AmortizationUploadService::EXTENSIONS),
                'columns' => AmortizationColumnMap::TEMPLATE_HEADERS,
                'tolerance' => AmortizationScheduleParser::tolerance(),
                'document_kinds' => AmortizationUploadService::DOCUMENT_KINDS,
                'tolerance_days' => self::tolDays(),
                'tolerance_amount' => Money::str2(self::tolAmount()),
                'late_window_days' => self::lateWindow(),
                'max_installments_per_charge' => self::maxRun(),
                'commissions_in_financial_result' => (bool) $ctx['summary']['commissions_in_financial_result'],
                'allocation_method' => self::allocationMethod(),
                'policy_bases' => CreditRecognitionPolicy::LABELS,
            ],
        ];
    }

    /**
     * Prorrateo GERENCIAL del costo financiero por sucursal (mismo cálculo que la web; lo usarán
     * PDF/Excel). ANALÍTICO: no crea ajustes ni cambia el ER consolidado ni Radiografía.
     *
     * Por crédito: participación = aportación identificada de la sucursal / total aportado al
     * crédito en el periodo (identificado + pendiente); asignado = (interés + comisión reconocidos)
     * × participación. Reparto exacto a centavos por residuo mayor (desempate: nombre de sucursal;
     * «sin asignar» al final). La parte de aportaciones pendientes, o todo si no hubo aportaciones,
     * queda en `sin_asignar` con motivo. Nunca partes iguales. Invariante: Σ asignado + sin_asignar
     * = reconocido. El capital se atribuye con la misma participación sólo como dato INFORMATIVO.
     *
     * SERVICIO DE DEUDA (25-nov-2026): con la misma participación se reparte lo que se DEBÍA
     * PAGAR en el periodo (application.expected) ⇒ por sucursal `due` («le toca»), `contributed`
     * («aportó»), `difference` = aportó − le toca y `standing` (cubierto · a_favor · debe). Sin
     * aportaciones con sucursal, todo queda en «sin asignar». Σ due + unassigned.due = expected.
     *
     * @return array<string,mixed>
     */
    public function allocation(Period $period): array
    {
        return $this->compute($period)['allocation'];
    }

    /**
     * Cálculo compartido por panel() y allocation(): créditos del periodo, pagos al acreedor,
     * aportaciones, cobertura de fondos, estado derivado, importes reconocidos según la política
     * de cada crédito, liquidación separada (settlement), prorrateo y resumen.
     *
     * @return array<string,mixed>
     */
    private function compute(Period $period): array
    {
        $adjustments = app(AdjustmentService::class)->forPeriod($period->id, self::CONSOLIDADO);
        $locked = app(PeriodLockGuard::class)->lockedVersion($period);
        $credits = $this->credits();
        $movements = $this->periodMovements($period);
        $overrides = app(ClassificationService::class)->effectiveOverrides($period->id);
        $hasBank = $this->hasBank($period);
        $contributions = $this->contributions($credits, $movements, $overrides);

        // Concepto ⇒ cuántos créditos lo alimentan (si es uno solo, el ajuste del ER es SU importe).
        $feedCount = array_map('count', self::feeds($credits));

        $items = [];
        $keys = ['observed', 'principal', 'interest', 'commission', 'vat', 'unreconciled', 'expected', 'applied', 'shortfall',
            'paid', 'confirmed', 'reversals', 'other_period', 'paid_principal', 'paid_interest', 'paid_commission', 'paid_vat',
            'scheduled_interest', 'scheduled_commission', 'pending_commission', 'pending_interest', 'commission_informative'];
        $summary = array_fill_keys($keys, BigDecimal::zero()) + ['unreconciled_count' => 0];
        $preliminary = false;
        $policies = [];
        foreach ($credits as $credit) {
            $calc = $this->creditPeriod($credit, $period);
            $payments = $this->creditorPayments($credit, $calc, $movements, $overrides, $locked !== null);
            $contrib = $contributions['by_credit'][$credit->key] ?? self::emptyContributions();
            [$payments, $application] = self::applyFunds($payments, $contrib);
            $rec = self::recognition($calc, $payments, $hasBank);
            $recognized = [
                'interest' => self::recognizedAmount($adjustments[$credit->adjustment_concept] ?? null, $feedCount[$credit->adjustment_concept] ?? 0, $rec['interest']),
                'commission' => $credit->commission_concept && $rec['commission']['in_result']
                    ? self::recognizedAmount($adjustments[$credit->commission_concept] ?? null, $feedCount[$credit->commission_concept] ?? 0, $rec['commission'])
                    : '0.00',
            ];
            $recognized['total'] = Money::str2(Money::of($recognized['interest'])->plus(Money::of($recognized['commission'])));
            $recognized['commission_informative'] = $credit->commission_concept && ! $rec['commission']['in_result'] ? $rec['commission']['scheduled'] : null;
            $recognized['preliminary'] = ($rec['interest']['preliminary'] && ! Money::of($recognized['interest'])->isZero())
                || ($rec['commission']['in_result'] && $rec['commission']['preliminary'] && ! Money::of($recognized['commission'])->isZero());
            $recognized['detail'] = $rec;
            $preliminary = $preliminary || $recognized['preliminary'];
            $policies[] = ['credit_key' => $credit->key, 'credit_name' => $credit->name] + $calc['policy'];

            $items[] = [
                'model' => $credit, 'calc' => $calc, 'creditor_payments' => $payments, 'recognized' => $recognized, 'application' => $application,
                'settlement' => self::settlement($calc, $payments, $application, $contrib, $recognized),
                'status' => $this->derivedStatus($credit, $period, $calc, $payments, $hasBank, $application),
            ];
            $t = $payments['totals'];
            if ($calc['covered']) {
                $summary['expected'] = $summary['expected']->plus(Money::of($application['expected']));
                $summary['applied'] = $summary['applied']->plus(Money::of($application['applied']));
                $summary['shortfall'] = $summary['shortfall']->plus(Money::of($application['shortfall']));
                $summary['principal'] = $summary['principal']->plus(Money::of($calc['totals']['principal']));
                $summary['vat'] = $summary['vat']->plus(Money::of($calc['totals']['interest_vat']))->plus(Money::of($calc['totals']['commission_vat']));
            }
            foreach (['paid' => 'paid_amount', 'confirmed' => 'confirmed_amount', 'reversals' => 'reversals', 'other_period' => 'other_period',
                'paid_principal' => 'paid_principal', 'paid_interest' => 'paid_interest', 'paid_commission' => 'paid_commission', 'paid_vat' => 'paid_vat'] as $k => $src) {
                $summary[$k] = $summary[$k]->plus(Money::of($t[$src]));
            }
            $summary['observed'] = $summary['observed']->plus(Money::of($t['detected']));
            $summary['interest'] = $summary['interest']->plus(Money::of($recognized['interest']));
            $summary['commission'] = $summary['commission']->plus(Money::of($recognized['commission']));
            $summary['scheduled_interest'] = $summary['scheduled_interest']->plus(Money::of($rec['interest']['scheduled']));
            $summary['scheduled_commission'] = $summary['scheduled_commission']->plus(Money::of($rec['commission']['scheduled']));
            $summary['pending_interest'] = $summary['pending_interest']->plus(Money::of($rec['interest']['pending']));
            $summary['pending_commission'] = $summary['pending_commission']->plus(Money::of($rec['commission']['pending']));
            $summary['commission_informative'] = $summary['commission_informative']->plus(Money::of($recognized['commission_informative'] ?? 0));
            $summary['unreconciled_count'] += $t['unreconciled_count'];
            $summary['unreconciled'] = $summary['unreconciled']->plus(Money::of($t['unreconciled_amount']));
        }

        $allocation = $this->buildAllocation($items, $contributions);
        $cost = $summary['interest']->plus($summary['commission']);
        $s = fn (string $k) => Money::str2($summary[$k]);

        return [
            'adjustments' => $adjustments,
            'locked' => $locked,
            'credits' => $items,
            'contributions' => $contributions,
            'allocation' => $allocation,
            'summary' => [
                // 1 Aportaciones internas · 2 cobertura de fondos (indicador) · 3 pagos observados al
                // acreedor · 4 conciliados contra calendario · 5 confirmados · 6 capital · 7 costo · 8 diferencias.
                'contributions_total' => $contributions['total'],
                'contributions_identified' => $contributions['identified'],
                'contributions_pending' => $contributions['pending'],
                'expected_payment' => $s('expected'),
                // Compatibilidad: «applied_payment» ES la cobertura de fondos (no es pago).
                'applied_payment' => $s('applied'),
                'funds_coverage' => $s('applied'),
                'shortfall' => $s('shortfall'),
                'observed_payment' => $s('observed'),
                'reversals' => $s('reversals'),
                'paid_reconciled' => $s('paid'),
                'paid_confirmed' => $s('confirmed'),
                'paid_other_period' => $s('other_period'),
                'principal_informative' => $s('principal'),
                'principal_paid' => $s('paid_principal'),
                'interest_scheduled' => $s('scheduled_interest'),
                'interest_paid' => $s('paid_interest'),
                'interest_pending' => $s('pending_interest'),
                'interest_recognized' => $s('interest'),
                'commission_scheduled' => $s('scheduled_commission'),
                'commission_paid' => $s('paid_commission'),
                'commission_pending' => $s('pending_commission'),
                'commission_recognized' => $s('commission'),
                'commission_informative' => $s('commission_informative'),
                'vat_separated' => $s('vat'),
                'vat_paid' => $s('paid_vat'),
                'financial_cost' => Money::str2($cost),
                'ebt_effect' => Money::str2($cost->negated()),
                'unpaid_scheduled' => Money::str2($summary['expected']->minus($summary['paid'])),
                'unreconciled' => ['count' => $summary['unreconciled_count'], 'amount' => $s('unreconciled')],
                'preliminary' => $preliminary,
                'policies' => $policies,
                // Compatibilidad: true si ALGÚN crédito suma su comisión al resultado financiero.
                'commissions_in_financial_result' => collect($items)->contains(fn ($i) => $i['recognized']['detail']['commission']['in_result'] && $i['model']->commission_concept),
                'commission_criterion' => 'por_credito',
                'notes' => [
                    'Aportación de sucursal ≠ pago al acreedor: una cuota sólo está pagada si su cargo al acreedor está conciliado en banco.',
                    'El capital y el IVA nunca son gasto: sólo el interés y la comisión financiera reconocidos reducen el EBT (una vez, en el consolidado).',
                    'Cada crédito tiene su política de reconocimiento (devengo por calendario o al pago); mientras no esté aprobada, el importe es preliminar.',
                ],
            ],
        ];
    }

    /**
     * Importe reconocido en el ER de un componente (interés/comisión) de un crédito: si el
     * concepto lo alimenta sólo este crédito y tiene dato, es el importe del ajuste (la captura
     * manual gana); si lo comparten varios créditos, el reconocido según la política del crédito
     * (recognition()) o $0 si no se puede medir.
     *
     * @param  array<string,mixed>|null  $adj  ajuste del concepto
     * @param  int  $feeders  créditos que alimentan el concepto
     * @param  array<string,mixed>  $rec  recognition()[campo]
     */
    private static function recognizedAmount(?array $adj, int $feeders, array $rec): string
    {
        if ($adj !== null && $feeders === 1) {
            return match ($adj['state']) {
                AdjustmentService::CAPTURADO => Money::str2($adj['amount']),
                default => '0.00',
            };
        }

        return $rec['available'] ? $rec['recognized'] : '0.00';
    }

    /**
     * Movimientos bancarios del periodo (archivos activos, dentro del periodo) con el texto ya
     * normalizado y la cuenta ENMASCARADA (sólo los últimos 4 dígitos). Una consulta por panel.
     *
     * @return list<array<string,mixed>>
     */
    private function periodMovements(Period $period): array
    {
        $uploads = EstadoResultadosUpload::query()->active()->where('period_id', $period->id)->get(['id', 'account_slot', 'account_label'])->keyBy('id');
        if ($uploads->isEmpty()) {
            return [];
        }

        return EstadoResultadosMovement::query()
            ->where('period_id', $period->id)
            ->where('in_period', true)
            ->whereIn('upload_id', $uploads->keys()->all())
            ->orderBy('movement_date')->orderBy('id')
            ->get(['id', 'upload_id', 'fingerprint', 'movement_date', 'cargo', 'abono', 'concept', 'observations', 'bank_reference', 'account_slot',
                'branch_name', 'branch_kind', 'auto_treatment', 'rule_code'])
            ->map(function (EstadoResultadosMovement $m) use ($uploads) {
                $u = $uploads->get($m->upload_id);

                return [
                    'id' => $m->id, 'fingerprint' => $m->fingerprint, 'date' => $m->movement_date->format('Y-m-d'),
                    'cargo' => Money::str2($m->cargo), 'abono' => Money::str2($m->abono), 'concept' => $m->concept,
                    'text' => ConceptCatalogService::normalize(trim($m->concept.' '.$m->observations.' '.$m->bank_reference)),
                    'account' => self::maskAccount($u?->account_label, $m->account_slot),
                    'branch' => $m->branch_name, 'branch_kind' => $m->branch_kind,
                    'treatment' => $m->auto_treatment, 'rule' => $m->rule_code,
                ];
            })->all();
    }

    /**
     * Cuenta enmascarada: «****1234» con los últimos 4 dígitos; sin dígitos, el nombre de la cuenta.
     */
    public static function maskAccount(?string $label, ?string $slot): string
    {
        $digits = preg_replace('/\D+/', '', (string) $label) ?? '';
        if (strlen($digits) >= 4) {
            return '****'.substr($digits, -4);
        }

        return (string) (EstadoResultadosUploadService::SLOTS[$slot] ?? $slot ?? 'Cuenta');
    }

    /**
     * Regex de BD lista para preg_match sobre texto normalizado (null si vacía o inválida).
     */
    public static function compilePattern(?string $pattern): ?string
    {
        if ($pattern === null || trim($pattern) === '') {
            return null;
        }
        $re = '/'.str_replace('/', '\/', $pattern).'/iu';

        return @preg_match($re, '') === false ? null : $re;
    }

    /**
     * A) APORTACIONES del periodo: abonos de sucursales para el servicio de deuda (rule_code
     * aportacion_credito / aportacion_credito_sugerida, o texto con DEPÓSITO/APORTACIÓN… + el
     * acreedor). Una clasificación manual distinta de «transferencia interna»/«pendiente» la
     * descarta. «identificada» = transferencia interna + un solo crédito + sucursal operativa
     * identificada; lo demás queda «pendiente» (no cuenta para la participación de nadie).
     *
     * @param  Collection<int, EstadoResultadosCredit>  $credits
     * @param  list<array<string,mixed>>  $movements  periodMovements()
     * @param  array<string,array<string,mixed>>  $overrides  ClassificationService::effectiveOverrides()
     * @return array{by_credit:array<string,array<string,mixed>>, unassigned:list<array<string,mixed>>, total:string, identified:string, pending:string}
     */
    private function contributions(Collection $credits, array $movements, array $overrides): array
    {
        $patterns = $credits->mapWithKeys(fn ($c) => [$c->key => self::compilePattern($c->contribution_pattern ?? null)])->filter()->all();
        $byCredit = [];
        $unassigned = [];
        foreach ($movements as $m) {
            if (Money::of($m['abono'])->isZero()) {
                continue;
            }
            $isRule = in_array($m['rule'], [self::RULE_APORTACION, self::RULE_APORTACION_SUGERIDA], true);
            $matched = array_keys(array_filter($patterns, fn ($re) => preg_match($re, $m['text']) === 1));
            if (! $isRule && ($matched === [] || ! preg_match(MovementClassifier::CONTRIBUTION_KEYWORDS, $m['text']))) {
                continue;
            }
            $treatment = $overrides[$m['fingerprint']]['treatment'] ?? $m['treatment'];
            if (! in_array($treatment, [T::TRANSFERENCIA_INTERNA, T::PENDIENTE], true)) {
                continue; // reclasificado a mano como otra cosa: ya no es aportación
            }
            $creditKey = count($matched) === 1 ? $matched[0] : null;
            $branchOk = $m['branch'] && in_array($m['branch_kind'], ['operativa', 'agrupado'], true);
            $identified = $treatment === T::TRANSFERENCIA_INTERNA && $creditKey !== null && $branchOk;
            $entry = [
                'fingerprint' => $m['fingerprint'], 'date' => $m['date'], 'branch' => $m['branch'], 'account' => $m['account'],
                'concept' => $m['concept'], 'amount' => $m['abono'], 'credit_key' => $creditKey, 'rule' => $m['rule'],
                'manual' => isset($overrides[$m['fingerprint']]),
                'status' => $identified ? 'identificada' : 'pendiente',
                'reason' => $identified ? null : match (true) {
                    $creditKey === null && count($matched) > 1 => 'Menciona más de un acreedor: elige a qué crédito corresponde.',
                    $creditKey === null => 'No menciona un acreedor registrado: confirma a qué crédito corresponde.',
                    ! $branchOk => 'Falta identificar la sucursal que hizo la aportación.',
                    default => 'Pendiente de confirmar como aportación (transferencia interna).',
                },
            ];
            if ($creditKey === null) {
                $unassigned[] = $entry;
            } else {
                $byCredit[$creditKey]['items'][] = $entry;
            }
        }

        $all = BigDecimal::zero();
        $identifiedAll = BigDecimal::zero();
        foreach ($byCredit as $key => $group) {
            $branches = [];
            $ident = BigDecimal::zero();
            $pend = BigDecimal::zero();
            foreach ($group['items'] as $e) {
                if ($e['status'] === 'identificada') {
                    $branches[$e['branch']] = ($branches[$e['branch']] ?? BigDecimal::zero())->plus(Money::of($e['amount']));
                    $ident = $ident->plus(Money::of($e['amount']));
                } else {
                    $pend = $pend->plus(Money::of($e['amount']));
                }
            }
            ksort($branches, SORT_STRING);
            $byCredit[$key] = [
                'items' => $group['items'],
                'by_branch' => array_map(fn ($b, $v) => ['branch' => $b, 'amount' => Money::str2($v)], array_keys($branches), array_values($branches)),
                'identified' => Money::str2($ident),
                'pending' => Money::str2($pend),
                'total' => Money::str2($ident->plus($pend)),
                'count' => count($group['items']),
            ];
            $all = $all->plus($ident)->plus($pend);
            $identifiedAll = $identifiedAll->plus($ident);
        }
        $unassignedTotal = Money::sum(array_column($unassigned, 'amount'));

        return [
            'by_credit' => $byCredit,
            'unassigned' => $unassigned,
            'total' => Money::str2($all->plus($unassignedTotal)),
            'identified' => Money::str2($identifiedAll),
            'pending' => Money::str2($all->minus($identifiedAll)->plus($unassignedTotal)),
        ];
    }

    /** Estructura vacía de aportaciones de un crédito. */
    private static function emptyContributions(): array
    {
        return ['items' => [], 'by_branch' => [], 'identified' => '0.00', 'pending' => '0.00', 'total' => '0.00', 'count' => 0];
    }

    /**
     * B) PAGOS AL ACREEDOR: cada cuota prevista del periodo (rango exacto del periodo) contra los
     * CARGOS bancarios que coinciden con el patrón del crédito (bank_pattern). Una aportación
     * (abono de sucursal) NUNCA marca una cuota como pagada. Orden de conciliación:
     *  1. un cargo por el importe de UNA cuota a ≤ tolerancia de días (pares únicos por distancia);
     *  2. un cargo que paga VARIAS cuotas consecutivas (p. ej. LEROM: 5 pagos diarios en un cargo
     *     semanal de $45,045 = 5 × $9,009). Se toman las cuotas pendientes MÁS ANTIGUAS (como aplica
     *     el acreedor) y sólo si ya vencían a la fecha del cargo (+ tolerancia); si el mismo cargo
     *     también cuadra con las últimas cuotas del periodo ANTERIOR, es ambiguo y no se asocia;
     *  3. varios cargos que juntos suman la cuota (subconjunto único);
     *  4. pago parcial: un solo cargo menor dentro de la tolerancia de días;
     *     (en 3 y 4 cada cargo sólo cuenta para la cuota pendiente más cercana a su fecha);
     *  5. atrasado / adelantado: importe exacto fuera de la tolerancia, dentro de la ventana;
     *  6. cargos que pagan cuotas del periodo ANTERIOR (dentro de la ventana) ⇒ `unscheduled` con
     *     kind «otro_periodo» (no cambian este periodo).
     * Con varios cargos posibles no se asocia ninguno (`ambiguous` + `candidates`). Los cargos
     * restantes quedan en `unscheduled` (kind: ambiguo | extraordinario | sin_referencia); los
     * abonos del acreedor (reversos) en `reversals` y se restan del pagado neto.
     * Por cuota: `status` (conciliación), `paid_state` (pagada | parcial | sin_pago, SÓLO por
     * banco), `stage` (previsto · observado · confirmado: periodo aprobado o cargos clasificados a
     * mano), `detected_payment` (parte del cargo atribuida a la cuota) y `group` si un cargo pagó
     * varias cuotas.
     *
     * @param  array<string,mixed>  $calc  creditPeriod()
     * @param  list<array<string,mixed>>  $movements  periodMovements()
     * @param  array<string,array<string,mixed>>  $overrides  clasificaciones manuales vigentes
     * @return array<string,mixed>
     */
    private function creditorPayments(EstadoResultadosCredit $credit, array $calc, array $movements, array $overrides, bool $locked): array
    {
        $re = self::compilePattern($credit->bank_pattern);
        $tolDays = self::tolDays();
        $tolAmount = self::tolAmount();
        $window = max($tolDays, self::lateWindow());
        $maxRun = self::maxRun();
        $isContribution = fn ($m) => in_array($m['rule'], [self::RULE_APORTACION, self::RULE_APORTACION_SUGERIDA], true);

        $cargos = [];
        $reversals = [];
        foreach ($movements as $m) {
            if ($re === null || preg_match($re, $m['text']) !== 1 || $isContribution($m) || str_contains($m['text'], 'DEPOSITO')) {
                continue;
            }
            if (Money::of($m['cargo'])->isPositive()) {
                $cargos[$m['id']] = $m;
            } elseif (Money::of($m['abono'])->isPositive()) {
                $reversals[] = self::movementRef($m, $m['abono']);
            }
        }

        $rows = $calc['rows'];
        $before = $calc['context_before'] ?? [];
        $days = fn (array $row, array $m) => (int) CarbonImmutable::parse($row['date'])->diffInDays(CarbonImmutable::parse($m['date']), false);
        $sameAmount = fn (array $row, array $m) => ! Money::of($m['cargo'])->minus(Money::of($row['payment']))->abs()->isGreaterThan($tolAmount);
        $assigned = []; // índice cuota ⇒ [status, ids]
        $detected = []; // índice cuota ⇒ parte de los cargos atribuida a la cuota
        $groups = [];   // índice cuota ⇒ datos del cargo que pagó varias cuotas
        $candidates = [];
        $free = $cargos;
        $otherPeriod = [];
        $ambiguousCharges = [];

        // 1) Un cargo por el importe exacto de una cuota, por niveles de distancia; sólo pares únicos.
        for ($d = 0; $d <= $tolDays; $d++) {
            do {
                $changed = false;
                $claims = [];
                $byRow = [];
                foreach ($rows as $i => $row) {
                    if (isset($assigned[$i])) {
                        continue;
                    }
                    foreach ($free as $id => $m) {
                        if (abs($days($row, $m)) === $d && $sameAmount($row, $m)) {
                            $byRow[$i][] = $id;
                            $claims[$id][] = $i;
                        }
                    }
                }
                foreach ($byRow as $i => $ids) {
                    if (count($ids) === 1 && count($claims[$ids[0]]) === 1) {
                        $assigned[$i] = ['conciliado', [$ids[0]]];
                        $detected[$i] = Money::of($free[$ids[0]]['cargo']);
                        unset($free[$ids[0]], $candidates[$i]);
                        $changed = true;
                    } elseif (! isset($candidates[$i])) {
                        $candidates[$i] = $ids;
                    }
                }
            } while ($changed);
        }

        // 2) Un cargo que paga VARIAS cuotas consecutivas (las pendientes más antiguas).
        $byDate = $free;
        uasort($byDate, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        foreach ($byDate as $id => $m) {
            $amount = Money::of($m['cargo']);
            $chargeDate = CarbonImmutable::parse($m['date']);
            $open = array_values(array_filter(array_keys($rows), fn ($i) => ! isset($assigned[$i])));
            $runA = self::run($rows, $open, $amount, $tolAmount, $maxRun, false);
            $okA = $runA !== null
                && CarbonImmutable::parse($rows[$runA[0]]['date'])->lessThanOrEqualTo($chargeDate->addDays($tolDays))
                && CarbonImmutable::parse($rows[end($runA)]['date'])->lessThanOrEqualTo($chargeDate->addDays($tolDays));
            $runB = $before === [] ? null : self::run($before, array_keys($before), $amount, $tolAmount, $maxRun, true);
            $okB = $runB !== null && CarbonImmutable::parse($before[end($runB)]['date'])->greaterThanOrEqualTo($chargeDate->subDays($window));
            if ($okA && $okB) {
                $ambiguousCharges[$id] = 'Cuadra con '.count($runA).' cuota(s) del periodo y con '.count($runB).' del periodo anterior: confirma a cuáles corresponde.';
                foreach ($runA as $i) {
                    $candidates[$i] = array_values(array_unique(array_merge($candidates[$i] ?? [], [$id])));
                }

                continue;
            }
            if ($okA) {
                $left = $amount;
                $numbers = array_map(fn ($i) => $rows[$i]['number'], $runA);
                foreach ($runA as $k => $i) {
                    $part = $k === count($runA) - 1 ? $left : Money::of($rows[$i]['payment']);
                    $left = $left->minus($part);
                    $assigned[$i] = ['conciliado', [$id]];
                    $detected[$i] = $part;
                    $groups[$i] = ['size' => count($runA), 'amount' => Money::str2($amount), 'numbers' => $numbers];
                    unset($candidates[$i]);
                }
                unset($free[$id]);
            }
        }

        // Cuota pendiente MÁS CERCANA a un cargo (empate: la más antigua): un cargo sólo se considera
        // para su cuota más cercana, así una cuota anterior no «se roba» los cargos de la siguiente.
        $nearest = function (array $m) use ($rows, &$assigned, $days): ?int {
            $best = null;
            foreach ($rows as $k => $r) {
                if (! isset($assigned[$k]) && ($best === null || abs($days($r, $m)) < abs($days($rows[$best], $m)))) {
                    $best = $k;
                }
            }

            return $best;
        };
        foreach ($rows as $i => $row) {
            if (isset($assigned[$i]) || isset($candidates[$i])) {
                continue;
            }
            $near = array_filter($free, fn ($m) => abs($days($row, $m)) <= $tolDays && Money::of($m['cargo'])->isLessThan(Money::of($row['payment'])) && $nearest($m) === $i);
            // 3) Varios cargos que juntos suman la cuota (subconjunto único).
            if (count($near) >= 2 && count($near) <= 6) {
                $subsets = self::subsetsSumming($near, Money::of($row['payment']), $tolAmount);
                if (count($subsets) === 1) {
                    $assigned[$i] = ['conciliado', $subsets[0]];
                    $detected[$i] = Money::sum(array_map(fn ($sid) => $free[$sid]['cargo'], $subsets[0]));
                    foreach ($subsets[0] as $sid) {
                        unset($free[$sid]);
                    }

                    continue;
                }
                if (count($subsets) > 1) {
                    $candidates[$i] = array_values(array_unique(array_merge(...$subsets)));

                    continue;
                }
            }
            // 4) Pago parcial: un solo cargo menor dentro de la tolerancia de días.
            if (count($near) === 1) {
                $pid = array_key_first($near);
                $assigned[$i] = ['parcial', [$pid]];
                $detected[$i] = Money::of($near[$pid]['cargo']);
                unset($free[$pid]);

                continue;
            }
            if (count($near) > 1) {
                $candidates[$i] = array_keys($near);

                continue;
            }
            // 5) Atrasado / adelantado: importe exacto fuera de la tolerancia, dentro de la ventana.
            $late = array_filter($free, fn ($m) => abs($days($row, $m)) > $tolDays && abs($days($row, $m)) <= $window && $sameAmount($row, $m));
            if (count($late) === 1) {
                $lid = array_key_first($late);
                $assigned[$i] = [$days($row, $late[$lid]) > 0 ? 'atrasado' : 'adelantado', [$lid]];
                $detected[$i] = Money::of($late[$lid]['cargo']);
                unset($free[$lid]);
            } elseif (count($late) > 1) {
                $candidates[$i] = array_keys($late);
            }
        }

        // 6) Cargos que pagan cuotas del periodo ANTERIOR (una o varias, dentro de la ventana).
        foreach ($free as $id => $m) {
            if (isset($ambiguousCharges[$id]) || $before === [] || in_array($id, array_merge([], ...array_values($candidates)), true)) {
                continue;
            }
            $run = self::run($before, array_keys($before), Money::of($m['cargo']), $tolAmount, $maxRun, true);
            if ($run !== null && CarbonImmutable::parse($before[end($run)]['date'])->greaterThanOrEqualTo(CarbonImmutable::parse($m['date'])->subDays($window))) {
                $otherPeriod[$id] = array_map(fn ($k) => $before[$k]['number'], $run);
            }
        }

        $today = now('America/Mexico_City')->format('Y-m-d');
        $out = [];
        $paidStates = ['pagada' => 0, 'parcial' => 0, 'sin_pago' => 0];
        $sum = ['detected' => BigDecimal::zero(), 'paid' => BigDecimal::zero(), 'confirmed' => BigDecimal::zero(), 'unreconciled' => BigDecimal::zero(),
            'principal' => BigDecimal::zero(), 'interest' => BigDecimal::zero(), 'commission' => BigDecimal::zero(), 'vat' => BigDecimal::zero()];
        $unreconciled = 0;
        foreach ($rows as $i => $row) {
            [$status, $ids] = $assigned[$i] ?? ['no_localizado', []];
            $ms = array_map(fn ($id) => $cargos[$id], $ids);
            $det = $detected[$i] ?? BigDecimal::zero();
            $paidState = match ($status) {
                'conciliado', 'atrasado', 'adelantado' => 'pagada',
                'parcial' => 'parcial',
                default => 'sin_pago',
            };
            $paidStates[$paidState]++;
            $sum['detected'] = $sum['detected']->plus($det);
            $confirmed = $ms !== [] && ($locked || count(array_filter($ms, fn ($m) => isset($overrides[$m['fingerprint']]))) === count($ms));
            $vat = Money::of($row['interest_vat'] ?? 0)->plus(Money::of($row['commission_vat'] ?? 0));
            if ($paidState === 'pagada') {
                $sum['paid'] = $sum['paid']->plus($det);
                $sum['principal'] = $sum['principal']->plus(Money::of($row['principal']));
                $sum['interest'] = $sum['interest']->plus(Money::of($row['interest']));
                $sum['commission'] = $sum['commission']->plus(Money::of($row['commission'] ?? 0));
                $sum['vat'] = $sum['vat']->plus($vat);
            } elseif ($paidState === 'parcial') {
                $sum['paid'] = $sum['paid']->plus($det);
            }
            if ($confirmed) {
                $sum['confirmed'] = $sum['confirmed']->plus($det);
            }
            $cands = array_values(array_filter($candidates[$i] ?? [], fn ($id) => isset($free[$id])));
            if ($status !== 'conciliado') {
                $unreconciled++;
                $sum['unreconciled'] = $sum['unreconciled']->plus(Money::of($row['payment'])->minus($det)->abs());
            }
            $out[] = [
                'row_id' => $row['id'], 'number' => $row['number'], 'scheduled_date' => $row['date'],
                'bank_date' => $ms === [] ? null : max(array_column($ms, 'date')),
                'expected_payment' => $row['payment'], 'detected_payment' => Money::str2($det),
                'principal' => $row['principal'], 'interest' => $row['interest'], 'commission' => $row['commission'] ?? '0.00',
                'vat' => Money::str2($vat),
                'difference' => Money::str2($det->minus(Money::of($row['payment']))),
                'status' => $status,
                'paid_state' => $paidState,
                'stage' => $ms === [] ? 'previsto' : ($confirmed ? 'confirmado' : 'observado'),
                'due' => $row['date'] <= $today,
                'days' => $ms === [] ? null : $days($row, $ms[count($ms) - 1]),
                'movements' => array_map(fn ($m) => self::movementRef($m, $m['cargo']), $ms),
                'group' => $groups[$i] ?? null,
                'ambiguous' => $status === 'no_localizado' && count($cands) > 0 && (count($cands) > 1 || isset($ambiguousCharges[$cands[0]])),
                'candidates' => $status === 'no_localizado' ? array_map(fn ($id) => self::movementRef($cargos[$id], $cargos[$id]['cargo']), $cands) : [],
            ];
        }
        $maxPayment = collect($rows)->map(fn ($r) => Money::of($r['payment']))->reduce(fn ($c, $v) => $c === null || $v->isGreaterThan($c) ? $v : $c);
        $extra = [];
        foreach ($free as $id => $m) {
            [$kind, $reason] = match (true) {
                isset($otherPeriod[$id]) => ['otro_periodo', 'Paga cuota(s) '.implode(', ', $otherPeriod[$id]).' del periodo anterior: no cambia este periodo.'],
                isset($ambiguousCharges[$id]) => ['ambiguo', $ambiguousCharges[$id]],
                in_array($id, array_merge([], ...array_values($candidates)), true) => ['ambiguo', 'Cuadra con más de una cuota: elige a cuál corresponde.'],
                $maxPayment !== null && Money::of($m['cargo'])->isGreaterThan($maxPayment) => ['extraordinario', 'Mayor que cualquier cuota del periodo: posible pago extraordinario o anticipado a capital. Confírmalo con el acreedor.'],
                default => ['sin_referencia', 'No coincide con ninguna cuota de la tabla (importe o fecha).'],
            };
            $extra[] = self::movementRef($m, $m['cargo']) + ['status' => 'no_previsto', 'kind' => $kind, 'reason' => $reason, 'numbers' => $otherPeriod[$id] ?? []];
        }
        $extraTotal = Money::sum(array_column($extra, 'amount'));
        $otherTotal = Money::sum(array_map(fn ($e) => $e['kind'] === 'otro_periodo' ? $e['amount'] : 0, $extra));
        $expectedTotal = Money::of($calc['totals']['payment']);
        $reversalsTotal = Money::sum(array_column($reversals, 'amount'));
        $observed = Money::sum(array_column($cargos, 'cargo'));
        $unknownExtra = array_filter($extra, fn ($e) => $e['kind'] !== 'otro_periodo');

        return [
            'pattern' => $credit->bank_pattern,
            'tolerance_days' => $tolDays,
            'tolerance_amount' => Money::str2($tolAmount),
            'rows' => $out,
            'unscheduled' => $extra,
            'reversals' => $reversals,
            'totals' => [
                'expected_count' => count($out),
                'reconciled_count' => count(array_filter($out, fn ($r) => $r['status'] === 'conciliado')),
                'paid_count' => $paidStates['pagada'],
                'partial_count' => $paidStates['parcial'],
                'unpaid_count' => $paidStates['sin_pago'],
                'expected' => Money::str2($expectedTotal),
                // Todo lo que salió al acreedor en el periodo (cuotas, otros periodos y no previstos).
                'detected' => Money::str2($observed),
                'detected_scheduled' => Money::str2($sum['detected']),
                'paid_amount' => Money::str2($sum['paid']),
                'confirmed_amount' => Money::str2($sum['confirmed']),
                'paid_principal' => Money::str2($sum['principal']),
                'paid_interest' => Money::str2($sum['interest']),
                'paid_commission' => Money::str2($sum['commission']),
                'paid_vat' => Money::str2($sum['vat']),
                'unscheduled' => Money::str2($extraTotal),
                'other_period' => Money::str2($otherTotal),
                'reversals' => Money::str2($reversalsTotal),
                'net_paid' => Money::str2($observed->minus($reversalsTotal)),
                'difference' => Money::str2($observed->minus($expectedTotal)),
                // Sin conciliar SÓLO por banco: cuotas no conciliadas + cargos sin cuota (no cuenta otro periodo).
                'unreconciled_count' => $unreconciled + count($unknownExtra),
                'unreconciled_amount' => Money::str2($sum['unreconciled']->plus(Money::sum(array_column($unknownExtra, 'amount')))),
            ],
        ];
    }

    /**
     * INDICADOR DE COBERTURA DE FONDOS (antes «pago aplicado»). NO prueba que se haya pagado al
     * acreedor: eso sólo lo dice la conciliación bancaria (`paid_state` de cada cuota).
     *
     * cobertura = MÁX(aportaciones de las sucursales, cargos al acreedor observados):
     *  - las aportaciones («DEPOSITO … LEROM», identificadas o pendientes de sucursal) son dinero
     *    APARTADO para el crédito; el cargo al acreedor es ESE MISMO dinero saliendo. Sumarlos
     *    contaría dos veces lo mismo, por eso se toma el mayor;
     *  - sólo indica cuánto de lo programado tenía fondos; nunca marca una cuota como pagada.
     * Reparto FIFO al centavo sobre las cuotas del periodo: cada una queda cubierto / parcial /
     * sin_cubrir (fondos), con `applied` y `shortfall`; el sobrante es excedente. No toca el ER ni
     * la conciliación banco ↔ cuota. `totals.covered_count` = cuotas con fondos completos.
     * Las llaves `applied` / `application` se conservan por compatibilidad (web, PDF, Excel).
     *
     * @param  array<string,mixed>  $payments  creditorPayments()
     * @param  array<string,mixed>  $contrib  aportaciones del crédito (contributions()['by_credit'][key])
     * @return array{0:array<string,mixed>, 1:array<string,mixed>} [pagos con applied/shortfall/coverage, indicador]
     */
    public static function applyFunds(array $payments, array $contrib): array
    {
        $contributed = Money::cents($contrib['total'] ?? 0);
        $paid = Money::cents($payments['totals']['detected'] ?? 0);
        $applied = max($contributed, $paid);
        $left = $applied;
        $expected = 0;
        $counts = ['cubierto' => 0, 'parcial' => 0, 'sin_cubrir' => 0];
        $dueShort = 0;
        foreach ($payments['rows'] as &$row) {
            $exp = Money::cents($row['expected_payment']);
            $take = min($left, $exp);
            $left -= $take;
            $expected += $exp;
            $row['applied'] = self::c2($take);
            $row['shortfall'] = self::c2($exp - $take);
            $row['coverage'] = $take >= $exp ? 'cubierto' : ($take > 0 ? 'parcial' : 'sin_cubrir');
            $counts[$row['coverage']]++;
            if ($row['due'] ?? false) {
                $dueShort += $exp - $take;
            }
        }
        unset($row);
        $shortfall = $expected - min($applied, $expected);
        $payments['totals']['covered_count'] = $counts['cubierto'];

        return [$payments, [
            'rule' => 'indicador_cobertura_fondos',
            'label' => 'Cobertura de fondos (indicador)',
            'basis' => match (true) {
                $applied === 0 => 'sin_fondos',
                $contributed >= $paid => 'aportaciones',
                default => 'pagos_acreedor',
            },
            'expected' => self::c2($expected),
            'contributed' => self::c2($contributed),
            'paid_to_creditor' => self::c2($paid),
            'applied' => self::c2($applied),
            'difference' => self::c2($applied - $expected),
            'shortfall' => self::c2($shortfall),
            'excess' => self::c2($left),
            'due_shortfall' => self::c2($dueShort),
            'expected_count' => count($payments['rows']),
            'covered_count' => $counts['cubierto'],
            'partial_count' => $counts['parcial'],
            'uncovered_count' => $counts['sin_cubrir'],
            'note' => 'Cobertura de fondos = lo mayor entre lo aportado por las sucursales y lo cargado al acreedor (es el mismo dinero: no se suma dos veces). Es un indicador: una cuota sólo está pagada si su cargo al acreedor está conciliado.',
        ]];
    }

    /**
     * Subconjuntos (≥2) de cargos cuya suma es la cuota dentro de la tolerancia.
     *
     * @param  array<int,array<string,mixed>>  $cargos  id ⇒ movimiento
     * @return list<list<int>>
     */
    private static function subsetsSumming(array $cargos, BigDecimal $target, BigDecimal $tol): array
    {
        $ids = array_keys($cargos);
        $n = count($ids);
        $out = [];
        for ($mask = 1; $mask < (1 << $n); $mask++) {
            if (substr_count(decbin($mask), '1') < 2) {
                continue;
            }
            $sum = BigDecimal::zero();
            $pick = [];
            for ($b = 0; $b < $n; $b++) {
                if ($mask & (1 << $b)) {
                    $sum = $sum->plus(Money::of($cargos[$ids[$b]]['cargo']));
                    $pick[] = $ids[$b];
                }
            }
            if (! $sum->minus($target)->abs()->isGreaterThan($tol)) {
                $out[] = $pick;
            }
        }

        return $out;
    }

    /** Referencia pública de un movimiento (cuenta enmascarada). */
    private static function movementRef(array $m, string $amount): array
    {
        return ['fingerprint' => $m['fingerprint'], 'date' => $m['date'], 'amount' => Money::str2($amount), 'concept' => $m['concept'],
            'account' => $m['account'], 'branch' => $m['branch']];
    }

    /**
     * Estado DERIVADO del crédito en el periodo (no se guarda): vigente · por_iniciar (antes del
     * primer pago: primer pago y monto del crédito según la tabla) · sin_pagos_programados
     * (fuera de calendario) · posible_liquidacion (ya pasó el último pago previsto y no hay cargos
     * al acreedor; NO es «liquidado», que sólo lo confirma un usuario) · pago_no_localizado (cuotas
     * vencidas SIN cargo al acreedor en el banco) · pago_incompleto (hay cargos, pero no concilian
     * todas las cuotas vencidas). Ambos se basan SÓLO en la conciliación bancaria; las aportaciones
     * de sucursales se mencionan como cobertura de fondos, nunca como pago. Requieren estados de
     * cuenta en el periodo. Más: último pago previsto, próximo pago, pagos restantes y saldo SEGÚN
     * LA TABLA (no saldo bancario).
     *
     * @return array<string,mixed>
     */
    private function derivedStatus(EstadoResultadosCredit $credit, Period $period, array $calc, array $payments, bool $hasBank, array $application): array
    {
        $end = $period->end_date->format('Y-m-d');
        $upload = $credit->currentUpload;
        $all = $upload ? EstadoResultadosAmortizationRow::query()->where('upload_id', $upload->id)->orderBy('payment_date')->orderBy('id')
            ->get(['payment_number', 'payment_date', 'payment_total', 'principal', 'balance']) : collect();
        $first = $all->first();
        $last = $all->last();
        $next = $all->first(fn ($r) => $r->payment_date->format('Y-m-d') > $end);
        $atEnd = $all->filter(fn ($r) => $r->payment_date->format('Y-m-d') <= $end)->last();
        $hasCargos = (float) $payments['totals']['detected'] > 0;
        $dueRows = array_filter($payments['rows'], fn ($r) => ($r['due'] ?? false));
        $dueUnpaid = array_filter($dueRows, fn ($r) => ($r['paid_state'] ?? 'sin_pago') !== 'pagada');
        $dueExpected = Money::sum(array_column($dueRows, 'expected_payment'));
        $duePaid = Money::sum(array_map(fn ($r) => $r['detected_payment'], $dueRows));
        $dueMissing = Money::sum(array_map(fn ($r) => Money::of($r['expected_payment'])->minus(Money::of($r['detected_payment'])), $dueUnpaid));
        $coverage = $calc['coverage'];
        $notStarted = $coverage['status'] === self::FUERA_CALENDARIO && $coverage['position'] === 'antes' && $first !== null;
        // Antes del primer pago: el saldo es el monto del crédito (saldo de la fila 1 + su capital).
        $opening = $notStarted && $first->balance !== null ? Money::of($first->balance)->plus(Money::of($first->principal ?? 0)) : null;
        $funds = Money::of($application['contributed'] ?? 0)->isPositive()
            ? ' Las sucursales aportaron '.self::fmt($application['contributed']).' (cobertura de fondos: no prueba el pago).'
            : '';

        [$status, $reason] = match (true) {
            $notStarted => ['por_iniciar', 'Aún no inicia: primer pago el '.$first->payment_date->format('d/m/Y').' por '.self::fmt(Money::str2($first->payment_total ?? 0)).'.'],
            $coverage['status'] === self::FUERA_CALENDARIO && $coverage['position'] === 'despues' && ! $hasCargos => ['posible_liquidacion', 'Ya pasó el último pago previsto ('.$last?->payment_date->format('d/m/Y').') y no hay cargos al acreedor en el periodo. Confirma con el acreedor antes de darlo por liquidado.'],
            $coverage['status'] === self::FUERA_CALENDARIO && $coverage['position'] === 'despues' => ['sin_pagos_programados', 'La tabla ya no tiene pagos programados, pero hay cargos al acreedor en el periodo: revisa si la tabla está completa.'],
            $coverage['status'] === self::FUERA_CALENDARIO => ['sin_pagos_programados', $coverage['reason']],
            $hasBank && $dueUnpaid !== [] && ! $hasCargos => ['pago_no_localizado', 'Hay '.count($dueUnpaid).' cuota(s) vencida(s) sin cargo al acreedor en los estados de cuenta.'.$funds],
            $hasBank && $dueUnpaid !== [] => ['pago_incompleto', 'Pagado y conciliado '.self::fmt(Money::str2($duePaid)).' de '.self::fmt(Money::str2($dueExpected)).' vencidos: faltan '.self::fmt(Money::str2($dueMissing))
                .' ('.(count($dueRows) - count($dueUnpaid)).' de '.count($dueRows).' cuotas pagadas).'.$funds],
            default => ['vigente', $coverage['status'] === self::SIN_TABLA ? 'Sin tabla de amortización cargada.' : 'Crédito con pagos programados.'],
        };

        return [
            'status' => $status,
            'reason' => $reason,
            'last_scheduled' => $last ? ['number' => $last->payment_number, 'date' => $last->payment_date->format('Y-m-d')] : null,
            'next_payment' => $next ? ['number' => $next->payment_number, 'date' => $next->payment_date->format('Y-m-d'), 'payment' => Money::str2($next->payment_total ?? 0)] : null,
            'first_payment' => $first ? ['number' => $first->payment_number, 'date' => $first->payment_date->format('Y-m-d'), 'payment' => Money::str2($first->payment_total ?? 0)] : null,
            'remaining_payments' => $all->filter(fn ($r) => $r->payment_date->format('Y-m-d') > $end)->count(),
            'document_balance' => $opening !== null ? Money::str2($opening) : ($atEnd?->balance === null ? null : Money::str2($atEnd->balance)),
            'document_balance_note' => $opening !== null
                ? 'Monto del crédito según la tabla (aún no hay pagos; no es saldo bancario).'
                : 'Saldo según la tabla del acreedor al cierre del periodo (no es saldo bancario; en LEROM incluye comisión e IVA por pagar).',
            'document_kind' => $calc['upload']['document_kind'] ?? null,
        ];
    }

    /**
     * Prorrateo por crédito (ver allocation()).
     *
     * @param  list<array<string,mixed>>  $items  créditos calculados en compute()
     * @param  array<string,mixed>  $contributions  contributions()
     * @return array<string,mixed>
     */
    private function buildAllocation(array $items, array $contributions): array
    {
        $method = self::allocationMethod();
        $credits = [];
        $byBranch = [];
        $unassignedTotal = 0;
        $unassignedDue = 0;
        $unassignedContributed = 0;
        $recognizedTotal = 0;
        $dueTotal = 0;
        $contributedTotal = 0;
        foreach ($items as $item) {
            $key = $item['model']->key;
            $rec = $item['recognized'];
            $recCents = Money::cents($rec['total']);
            $intCents = Money::cents($rec['interest']);
            $capCents = $item['calc']['covered'] ? Money::cents($item['calc']['totals']['principal']) : 0;
            $contrib = $contributions['by_credit'][$key] ?? self::emptyContributions();

            $weights = [];
            foreach ($contrib['by_branch'] as $b) {
                $weights[$b['branch']] = Money::cents($b['amount']);
            }
            $pendingCents = Money::cents($contrib['pending']);
            $reason = null;
            if ($method !== 'aportaciones') {
                $weights = [];
                $reason = 'Método de prorrateo «'.$method.'» no soportado: todo queda sin asignar.';
            } elseif ($weights === [] && $pendingCents === 0) {
                $reason = 'No hay aportaciones de sucursales a este crédito en el periodo: el costo financiero queda sin asignar (nunca se reparte en partes iguales).';
            } elseif ($pendingCents > 0) {
                $reason = 'Parte de las aportaciones está pendiente de identificar (sucursal o crédito): esa proporción queda sin asignar.';
            }
            $w = $weights + ($pendingCents > 0 || $weights === [] ? [self::SIN_ASIGNAR => $weights === [] && $pendingCents === 0 ? 1 : $pendingCents] : []);
            $cost = self::largestRemainder($recCents, $w);
            $interest = self::largestRemainder($intCents, $w);
            $capital = self::largestRemainder($capCents, $w);
            // Servicio de deuda del periodo («debía pagar» de la tabla) repartido con la MISMA participación.
            $dueCents = Money::cents($item['application']['expected'] ?? '0.00');
            $due = self::largestRemainder($dueCents, $w);
            $sumW = array_sum($w);

            $rows = [];
            foreach ($weights as $branch => $cents) {
                $rows[] = [
                    'branch' => $branch,
                    'contributed' => Money::str2(BigDecimal::ofUnscaledValue($cents, 2)),
                    'share' => (string) BigDecimal::of($cents)->dividedBy($sumW, 6, RoundingMode::HALF_UP),
                    'due' => self::c2($due[$branch]),
                    'difference' => self::c2($cents - $due[$branch]),
                    'standing' => self::standing($cents - $due[$branch]),
                    'interest' => self::c2($interest[$branch]),
                    'commission' => self::c2($cost[$branch] - $interest[$branch]),
                    'assigned' => self::c2($cost[$branch]),
                    'principal_informative' => self::c2($capital[$branch]),
                ];
                $byBranch[$branch]['assigned'] = ($byBranch[$branch]['assigned'] ?? 0) + $cost[$branch];
                $byBranch[$branch]['interest'] = ($byBranch[$branch]['interest'] ?? 0) + $interest[$branch];
                $byBranch[$branch]['due'] = ($byBranch[$branch]['due'] ?? 0) + $due[$branch];
                $byBranch[$branch]['contributed'] = ($byBranch[$branch]['contributed'] ?? 0) + $cents;
            }
            $un = $cost[self::SIN_ASIGNAR] ?? 0;
            $unDue = $due[self::SIN_ASIGNAR] ?? 0;
            $unassignedTotal += $un;
            $unassignedDue += $unDue;
            $unassignedContributed += $pendingCents;
            $recognizedTotal += $recCents;
            $dueTotal += $dueCents;
            $contributedTotal += Money::cents($contrib['total']);
            $credits[] = [
                'credit_key' => $key,
                'credit_name' => $item['model']->name,
                'recognized' => ['interest' => $rec['interest'], 'commission' => $rec['commission'], 'total' => $rec['total']],
                'principal_informative' => self::c2($capCents),
                'contributions' => ['identified' => $contrib['identified'], 'pending' => $contrib['pending'], 'total' => $contrib['total']],
                // Servicio de deuda: lo que le toca pagar a cada sucursal vs. lo que aportó.
                'debt_service' => [
                    'expected' => self::c2($dueCents),
                    'contributed' => $contrib['total'],
                    'difference' => self::c2(Money::cents($contrib['total']) - $dueCents),
                    'ok' => array_sum($due) === $dueCents,
                ],
                'branches' => $rows,
                'unassigned' => [
                    'amount' => self::c2($un),
                    'interest' => self::c2($interest[self::SIN_ASIGNAR] ?? 0),
                    'commission' => self::c2($un - ($interest[self::SIN_ASIGNAR] ?? 0)),
                    'principal_informative' => self::c2($capital[self::SIN_ASIGNAR] ?? 0),
                    'due' => self::c2($unDue),
                    'contributed' => self::c2($pendingCents),
                    'difference' => self::c2($pendingCents - $unDue),
                    'reason' => $reason,
                ],
                'check' => ['assigned_plus_unassigned' => self::c2(array_sum($cost)), 'recognized' => $rec['total'], 'ok' => array_sum($cost) === $recCents],
            ];
        }
        ksort($byBranch, SORT_STRING);

        return [
            'method' => $method,
            'analytic' => true,
            'note' => 'Reparto gerencial por participación en las aportaciones: a cada sucursal le toca esa parte de lo que se debía pagar en el periodo (y del interés, si lo hay). No crea ajustes ni modifica el Estado de Resultados consolidado ni Radiografía.',
            'credits' => $credits,
            'by_branch' => array_map(fn ($b, $c) => [
                'branch' => $b, 'assigned' => self::c2($c['assigned']), 'interest' => self::c2($c['interest']),
                'due' => self::c2($c['due']), 'contributed' => self::c2($c['contributed']),
                'difference' => self::c2($c['contributed'] - $c['due']), 'standing' => self::standing($c['contributed'] - $c['due']),
            ], array_keys($byBranch), array_values($byBranch)),
            'unassigned' => self::c2($unassignedTotal),
            'unassigned_due' => self::c2($unassignedDue),
            'unassigned_contributed' => self::c2($unassignedContributed),
            'recognized' => self::c2($recognizedTotal),
            'expected' => self::c2($dueTotal),
            'contributed' => self::c2($contributedTotal),
        ];
    }

    /** Situación de una sucursal frente a lo que le toca: cubierto (exacto) · a_favor · debe. */
    private static function standing(int $diffCents): string
    {
        return match (true) {
            $diffCents < 0 => 'debe',
            $diffCents > 0 => 'a_favor',
            default => 'cubierto',
        };
    }

    /**
     * Reparto exacto a centavos por residuo mayor: piso de total·w/Σw y los centavos que faltan
     * a los residuos mayores; desempate por orden de las llaves (sucursales por nombre y
     * «sin asignar» al final). Determinista. Σ resultado = total.
     *
     * @param  int  $total  centavos a repartir (≥ 0)
     * @param  array<string,int>  $weights  llave ⇒ peso en centavos (≥ 0), en orden de desempate
     * @return array<string,int> llave ⇒ centavos
     */
    public static function largestRemainder(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum <= 0) {
            return array_map(fn () => 0, $weights);
        }
        $out = [];
        $rem = [];
        $order = array_flip(array_keys($weights));
        foreach ($weights as $k => $w) {
            $prod = BigInteger::of($total)->multipliedBy($w);
            $out[$k] = $prod->quotient($sum)->toInt();
            $rem[$k] = $prod->remainder($sum)->toInt();
        }
        $left = $total - array_sum($out);
        $keys = array_keys($weights);
        usort($keys, fn ($a, $b) => [$rem[$b], $order[$a]] <=> [$rem[$a], $order[$b]]);
        for ($i = 0; $i < $left; $i++) {
            $out[$keys[$i % count($keys)]]++;
        }

        return $out;
    }

    /** Centavos ⇒ «1234.56». */
    /** $1,234.56 (texto corto para motivos). */
    private static function fmt(string $amount): string
    {
        return '$'.number_format((float) $amount, 2);
    }

    private static function c2(int $cents): string
    {
        return Money::str2(BigDecimal::ofUnscaledValue($cents, 2));
    }

    /** Resumen del ajuste del ER de un concepto para el panel. */
    private static function adjustmentPayload(?array $adj): ?array
    {
        return $adj ? [
            'key' => $adj['key'], 'label' => $adj['label'], 'state' => $adj['state'], 'amount' => $adj['amount'],
            'origin' => $adj['origin'] ?? null, 'difference' => $adj['amortization']['difference'] ?? null,
            'updated_by' => $adj['updated_by'] ?? null, 'notes' => $adj['notes'] ?? null,
        ] : null;
    }

    private static function tolDays(): int
    {
        return max(0, (int) config('estado_resultados.gastos_financieros.tolerancia_dias_banco', 3));
    }

    private static function tolAmount(): BigDecimal
    {
        return Money::of(config('estado_resultados.gastos_financieros.tolerancia_importe_banco', '1.00'));
    }

    private static function lateWindow(): int
    {
        return max(0, (int) config('estado_resultados.gastos_financieros.ventana_dias_atraso', 10));
    }

    /** RESPALDO global para créditos SIN política propia (CreditRecognitionPolicy). Default false. */
    public static function commissionsInResult(): bool
    {
        return (bool) config('estado_resultados.gastos_financieros.comisiones_en_resultado_financiero', false);
    }

    private static function allocationMethod(): string
    {
        return (string) config('estado_resultados.gastos_financieros.prorrateo.metodo', 'aportaciones');
    }

    /**
     * Componente de la firma de insumos (ApprovalInputSignature / caché de comparativas):
     * tablas vigentes + renglones del periodo. null si no hay ninguna tabla cargada (las
     * firmas de periodos sin tablas no cambian). La comisión y el concepto de comisión sólo se
     * agregan cuando existen (las firmas previas sin comisiones no cambian por esto).
     */
    public function signature(Period $period): ?array
    {
        if (! self::available() || ! EstadoResultadosAmortizationUpload::query()->exists()) {
            return null;
        }
        $current = EstadoResultadosAmortizationUpload::query()->where('status', EstadoResultadosAmortizationUpload::VIGENTE)
            ->orderBy('credit_id')->orderBy('id')->get(['id', 'credit_id', 'file_hash', 'updated_at']);
        $base = EstadoResultadosAmortizationRow::query()->whereIn('upload_id', $current->pluck('id')->all() ?: [0])
            ->whereBetween('payment_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')]);
        $rows = (clone $base)->selectRaw('COUNT(*) AS n, MAX(id) AS m, SUM(interest) AS i, SUM(principal) AS c')->first();
        $rowsSig = array_map(fn ($v) => $v === null ? null : (string) $v, array_values((array) $rows?->getAttributes()));
        $withCommission = AmortizationUploadService::hasDocumentKind();
        if ($withCommission) {
            $commission = (clone $base)->sum('commission');
            if ((float) $commission !== 0.0) {
                $rowsSig[] = 'k:'.Money::str2($commission);
            }
        }

        return [
            'uploads' => $current->map(fn ($u) => [$u->id, $u->credit_id, $u->file_hash, (string) $u->updated_at])->all(),
            'rows' => $rowsSig,
            'credits' => EstadoResultadosCredit::query()->orderBy('id')->get()
                ->map(fn ($c) => array_merge([$c->id, $c->adjustment_concept, (int) $c->active, (string) $c->updated_at], empty($c->commission_concept) ? [] : [$c->commission_concept],
                    // Política de reconocimiento (01-dic-2026): cambiarla cambia el EBT ⇒ cambia la firma.
                    CreditRecognitionPolicy::migrated() ? array_values(array_filter([$c->interest_policy, $c->commission_policy, $c->policy_status])) : []))->all(),
        ];
    }

    /**
     * Ajustes congelados en el snapshot CONSOLIDADO de una versión (para mostrar lo que quedó
     * aprobado). null si no hay snapshot o no pasa la verificación de hash.
     *
     * @param  int  $versionId  versión aprobada
     * @return array<string, array{state:string, amount:?string}>|null
     */
    private function frozenAdjustments(int $versionId): ?array
    {
        $snapshot = EstadoResultadosVersionSnapshot::query()->where('version_id', $versionId)->where('scope_key', self::CONSOLIDADO)->first();
        if (! $snapshot) {
            return null;
        }
        try {
            $dataset = $snapshot->datasetVerified();
        } catch (\Throwable) {
            return null;
        }
        $out = [];
        foreach ((array) ($dataset['adjustments'] ?? []) as $a) {
            $out[(string) ($a['key'] ?? '')] = ['state' => (string) ($a['state'] ?? ''), 'amount' => $a['amount'] ?? null];
        }

        return $out;
    }

    /**
     * Resumen público de una carga de tabla de amortización (totales, rango de fechas, avisos).
     *
     * @param  EstadoResultadosAmortizationUpload  $u  carga
     * @return array<string,mixed>
     */
    public static function uploadPayload(EstadoResultadosAmortizationUpload $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->original_name,
            'hash' => substr((string) $u->file_hash, 0, 12),
            'status' => $u->status,
            'rows' => $u->rows_count,
            'first_date' => $u->first_payment_date?->format('Y-m-d'),
            'last_date' => $u->last_payment_date?->format('Y-m-d'),
            'total_payment' => Money::str2($u->total_payment),
            'total_principal' => Money::str2($u->total_principal),
            'total_interest' => Money::str2($u->total_interest),
            'total_interest_vat' => Money::str2($u->total_interest_vat ?? 0),
            'total_commission' => Money::str2($u->total_commission ?? 0),
            'total_commission_vat' => Money::str2($u->total_commission_vat ?? 0),
            // simulacion = documento NO vinculante del acreedor · definitivo = tabla confirmada.
            'document_kind' => $u->document_kind ?? AmortizationUploadService::SIMULACION,
            'columns' => (array) ($u->column_map['columns'] ?? []),
            // Encabezado del documento (tabla proporcional LEROM: total pagado por nosotros, total del
            // contrato, proporción) y cuadre del renglón TOTAL; null en tablas sin encabezado.
            'document' => $u->column_map['document'] ?? null,
            'warnings' => array_values(array_map(fn ($w) => is_array($w) ? (string) ($w['message'] ?? '') : (string) $w, (array) $u->warnings)),
            'uploaded_by' => $u->uploader?->name,
            'uploaded_at' => $u->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            'superseded_at' => $u->superseded_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
        ];
    }

    /**
     * Insumos bancarios del periodo para conciliar pagos al acreedor (una consulta por cálculo).
     *
     * @return array{movements:list<array<string,mixed>>, overrides:array<string,array<string,mixed>>, locked:bool, has_bank:bool}
     */
    private function bankContext(Period $period): array
    {
        return [
            'movements' => $this->periodMovements($period),
            'overrides' => app(ClassificationService::class)->effectiveOverrides($period->id),
            'locked' => app(PeriodLockGuard::class)->lockedVersion($period) !== null,
            'has_bank' => $this->hasBank($period),
        ];
    }

    /**
     * ¿El concepto de comisión entra al resultado financiero? Lo decide la POLÍTICA DEL CRÉDITO
     * que lo alimenta (overlay() deja `in_result` en el ajuste); sin crédito con tabla que lo
     * alimente, el global `comisiones_en_resultado_financiero` (respaldo). Lo usa el dataset.
     *
     * @param  array<string,mixed>  $adj  ajuste del concepto (AdjustmentService::forPeriod)
     */
    public static function commissionInResult(array $adj): bool
    {
        return array_key_exists('in_result', $adj) ? (bool) $adj['in_result'] : self::commissionsInResult();
    }

    /** ¿El periodo tiene estados de cuenta activos? */
    private function hasBank(Period $period): bool
    {
        return EstadoResultadosUpload::query()->active()->where('period_id', $period->id)->exists();
    }

    /** Máximo de cuotas consecutivas que un solo cargo puede pagar (p. ej. 5 pagos diarios en un cargo semanal). */
    private static function maxRun(): int
    {
        return max(2, (int) config('estado_resultados.gastos_financieros.max_cuotas_por_cargo', 10));
    }

    /**
     * Costo financiero del crédito en el periodo POR COMPONENTE (interés / comisión) según su
     * política (CreditRecognitionPolicy). Distingue:
     *  - scheduled: programado/devengado según la tabla (cuotas con fecha en el periodo);
     *  - paid: componente de las cuotas PAGADAS y conciliadas contra el banco (null = sin evidencia
     *    calculada); una cuota parcial no se cuenta como pagada;
     *  - recognized: lo que entra al resultado financiero (programado o pagado según la base; con
     *    «excluir» el importe se calcula como programado pero `in_result` = false);
     *  - pending: programado − pagado (lo que aún no tiene evidencia de pago);
     *  - difference: reconocido − pagado;
     *  - preliminary: política pendiente de aprobar, o base «programado» sin todas las cuotas
     *    pagadas, o base «pagado» sin estados de cuenta;
     *  - available: false sólo con base «pagado» sin estados de cuenta (no hay con qué medirlo).
     * Nunca incluye capital ni IVA.
     *
     * @param  array<string,mixed>  $calc  creditPeriod()
     * @param  array<string,mixed>|null  $payments  creditorPayments() (null si no aplica)
     * @param  bool  $hasBank  el periodo tiene estados de cuenta activos
     * @return array{interest:array<string,mixed>, commission:array<string,mixed>}
     */
    public static function recognition(array $calc, ?array $payments, bool $hasBank): array
    {
        $policy = $calc['policy'] ?? CreditRecognitionPolicy::for(new EstadoResultadosCredit);
        $out = [];
        foreach (['interest', 'commission'] as $field) {
            $basis = CreditRecognitionPolicy::basis($policy, $field);
            $scheduled = $calc['covered'] ? Money::of($calc['totals'][$field] ?? 0) : BigDecimal::zero();
            $paid = null;
            if ($payments !== null) {
                $paid = Money::sum(array_map(fn ($r) => ($r['paid_state'] ?? null) === 'pagada' ? ($r[$field] ?? 0) : 0, $payments['rows']));
            } elseif ($calc['covered'] && (int) $calc['totals']['count'] === 0) {
                $paid = BigDecimal::zero(); // sin cuotas en el periodo: nada que pagar
            }
            $available = ! ($basis === CreditRecognitionPolicy::PAGADO && (! $hasBank || $paid === null));
            $recognized = $basis === CreditRecognitionPolicy::PAGADO ? ($paid ?? BigDecimal::zero()) : $scheduled;
            $evidence = $paid !== null && $paid->isEqualTo($scheduled);
            $out[$field] = [
                'basis' => $basis,
                'basis_label' => CreditRecognitionPolicy::LABELS[$basis],
                'in_result' => CreditRecognitionPolicy::inResult($policy, $field),
                'scheduled' => Money::str2($scheduled),
                'paid' => $paid === null ? null : Money::str2($paid),
                'recognized' => Money::str2($recognized),
                'pending' => Money::str2($scheduled->minus($paid ?? BigDecimal::zero())),
                'difference' => $paid === null ? null : Money::str2($recognized->minus($paid)),
                'available' => $available,
                'preliminary' => $policy['status'] !== CreditRecognitionPolicy::APROBADA
                    || ($basis === CreditRecognitionPolicy::PROGRAMADO && ! $evidence)
                    || ! $available,
            ];
        }

        return $out;
    }

    /**
     * Cuotas CONSECUTIVAS cuya suma es el cargo (± tolerancia): desde la más antigua pendiente
     * (`$fromEnd` = false) o terminando en la más reciente (`$fromEnd` = true, cuotas anteriores al
     * periodo). Con `$fromEnd` admite una sola cuota; desde el inicio exige al menos dos.
     *
     * @param  array<int,array<string,mixed>>  $rows  cuotas
     * @param  list<int>  $keys  índices disponibles, en orden de fecha
     * @return list<int>|null índices de la corrida o null si ninguna cuadra
     */
    private static function run(array $rows, array $keys, BigDecimal $amount, BigDecimal $tol, int $max, bool $fromEnd): ?array
    {
        $keys = $fromEnd ? array_reverse($keys) : $keys;
        $acc = BigDecimal::zero();
        $picked = [];
        foreach (array_slice($keys, 0, $max) as $k) {
            $acc = $acc->plus(Money::of($rows[$k]['payment']));
            $picked[] = $k;
            if (! $acc->minus($amount)->abs()->isGreaterThan($tol)) {
                if (! $fromEnd && count($picked) < 2) {
                    continue;
                }

                return $fromEnd ? array_reverse($picked) : $picked;
            }
            if ($acc->isGreaterThan($amount->plus($tol))) {
                return null;
            }
        }

        return null;
    }

    /**
     * Liquidación del crédito en el periodo, con cada concepto SEPARADO (nada se infiere de otro):
     * 1 aportaciones internas · 2 cobertura de fondos (indicador) · 3 pagos observados al acreedor
     * (y reversos) · 4 conciliados contra calendario · 5 confirmados · 6 capital programado y
     * amortizado · 7 interés/comisión programados, pagados y reconocidos · 8 diferencias.
     * `checks.breakdown`: pago programado = capital + interés + comisión + IVA (tolerancia por cuota).
     *
     * @return array<string,mixed>
     */
    private static function settlement(array $calc, array $payments, array $application, array $contrib, array $recognized): array
    {
        $t = $payments['totals'];
        $tot = $calc['totals'];
        $covered = (bool) $calc['covered'];
        $z = fn (string $v) => $covered ? $v : '0.00';
        $vat = Money::of($tot['interest_vat'] ?? 0)->plus(Money::of($tot['commission_vat'] ?? 0));
        $parts = Money::of($tot['principal'])->plus(Money::of($tot['interest']))->plus(Money::of($tot['commission'] ?? 0))->plus($vat);
        $breakDiff = $parts->minus(Money::of($tot['payment']));
        $tol = Money::of(AmortizationScheduleParser::tolerance())->multipliedBy(max(1, (int) $tot['count']));
        $paidCost = Money::of($t['paid_interest'])->plus(Money::of($t['paid_commission']));
        $rec = $recognized['detail'];

        return [
            'scheduled' => [
                'count' => (int) $tot['count'], 'payment' => $z($tot['payment']), 'principal' => $z($tot['principal']),
                'interest' => $z($tot['interest']), 'commission' => $z($tot['commission'] ?? '0.00'), 'vat' => $z(Money::str2($vat)),
            ],
            'contributions' => ['identified' => $contrib['identified'], 'pending' => $contrib['pending'], 'total' => $contrib['total']],
            'funds_coverage' => $application['applied'],
            'paid_observed' => $t['detected'],
            'reversals' => $t['reversals'],
            'paid_net' => $t['net_paid'],
            'paid_reconciled' => $t['paid_amount'],
            'paid_confirmed' => $t['confirmed_amount'],
            'paid_other_period' => $t['other_period'],
            'unscheduled' => $t['unscheduled'],
            'counts' => ['paid' => $t['paid_count'], 'partial' => $t['partial_count'], 'unpaid' => $t['unpaid_count'], 'expected' => $t['expected_count']],
            'principal_amortized' => $t['paid_principal'],
            'interest' => ['scheduled' => $rec['interest']['scheduled'], 'paid' => $t['paid_interest'], 'recognized' => $recognized['interest'], 'pending' => $rec['interest']['pending'], 'basis' => $rec['interest']['basis']],
            'commission' => ['scheduled' => $rec['commission']['scheduled'], 'paid' => $t['paid_commission'], 'recognized' => $recognized['commission'],
                'pending' => $rec['commission']['pending'], 'basis' => $rec['commission']['basis'], 'in_result' => $rec['commission']['in_result']],
            'vat_paid' => $t['paid_vat'],
            'differences' => [
                'paid_vs_scheduled' => Money::str2(Money::of($t['paid_amount'])->minus(Money::of($z($tot['payment'])))),
                'observed_vs_contributions' => Money::str2(Money::of($t['detected'])->minus(Money::of($contrib['total']))),
                'contributions_vs_scheduled' => Money::str2(Money::of($contrib['total'])->minus(Money::of($z($tot['payment'])))),
                'recognized_vs_paid_cost' => Money::str2(Money::of($recognized['total'])->minus($paidCost)),
            ],
            'preliminary' => $recognized['preliminary'],
            'checks' => [
                'breakdown' => ['difference' => Money::str2($breakDiff), 'tolerance' => Money::str2($tol), 'ok' => ! $breakDiff->abs()->isGreaterThan($tol)],
            ],
        ];
    }
}
