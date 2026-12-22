<?php

namespace App\Services\EstadoResultados\Assets;

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\EstadoResultados\EstadoResultadosAssetLog;
use App\Models\EstadoResultados\EstadoResultadosAssetSource;
use App\Models\EstadoResultados\EstadoResultadosUpload;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ErpOutsideClassifier;
use App\Services\EstadoResultados\Import\MovementPeriodAllocator;
use App\Services\EstadoResultados\PeriodDataIds;
use App\Services\EstadoResultados\Reconciliation\ErpExpenseRepository;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment as T;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Activos del Estado de Resultados (02-dic-2026): alta/edición/baja con bitácora, movimientos
 * CAPEX «por registrar», calendario y el OVERLAY que alimenta D&A en Ajustes.
 *
 * Reglas:
 *  - El pago bancario sigue fuera del ER (tratamiento CAPEX); sólo la cuota periódica baja el EBIT.
 *  - Un movimiento CAPEX sólo puede ligarse a un activo (clave única por huella).
 *  - Overlay (sólo CONSOLIDADO, como los intereses de la tabla de amortización): si no hay
 *    captura manual de depreciación/amortización y existen activos de ese tipo, el concepto toma
 *    la suma del calendario del periodo (capturado; confirmado $0 si no cae nada) con origen
 *    «activos». La captura manual gana y se informa la diferencia.
 *  - Los activos son globales; un periodo APROBADO conserva su snapshot congelado (no cambia).
 */
class AssetService
{
    /** Origen del ajuste cuando lo alimentan los activos. */
    public const ORIGIN = 'activos';

    /** Alcance donde existen los activos. */
    public const CONSOLIDADO = 'CONSOLIDADO';

    /** Concepto de ajuste ⇒ tipo de activo que lo alimenta. */
    public const CONCEPT_KIND = [
        'depreciacion' => EstadoResultadosAsset::DEPRECIACION,
        'amortizacion' => EstadoResultadosAsset::AMORTIZACION,
    ];

    /** Memo por proceso de la existencia de las tablas. */
    private static ?bool $available = null;

    public function __construct(
        private readonly ClassificationService $classifications,
        private readonly AssetClassifier $classifier,
    ) {}

    /** ¿Ya se aplicó la migración de activos? (en pruebas no se memoriza). */
    public static function available(): bool
    {
        if (app()->runningUnitTests()) {
            return Schema::hasTable('estado_resultados_asset_sources');
        }

        return self::$available ??= Schema::hasTable('estado_resultados_asset_sources');
    }

    // ── Lectura ─────────────────────────────────────────────────────────

    /**
     * Panel de la pestaña «Activos (D&A)» para un periodo: catálogo, resumen del periodo, activos
     * con su avance y movimientos CAPEX por registrar.
     *
     * @return array<string, mixed>
     */
    public function panel(Period $period): array
    {
        $months = DepreciationSchedule::periodMonths($period);
        $cut = $months === [] ? now()->format('Y-m') : max($months);
        $assets = $this->assets();
        $rows = $assets->map(fn (EstadoResultadosAsset $a) => $this->payload($a, $months, $cut))->values();

        $sumKind = fn (string $kind) => Money::str2(Money::sum($rows->where('kind', $kind)->pluck('period_amount')->all()));
        $adj = app(AdjustmentService::class)->forPeriod($period->id, self::CONSOLIDADO);
        $pending = $this->capexMovements($period)->whereNull('asset_id')->values();

        return [
            'catalog' => AssetCatalog::forUi(),
            'period' => [
                'id' => $period->id,
                'label' => $period->label,
                'months' => array_map(fn ($m) => ['month' => $m, 'label' => DepreciationSchedule::label($m)], $months),
                'default_start' => $months[0] ?? now()->format('Y-m'),
                'locked' => app(PeriodLockGuard::class)->isLocked($period),
            ],
            'summary' => [
                'depreciation' => $sumKind(EstadoResultadosAsset::DEPRECIACION),
                'amortization' => $sumKind(EstadoResultadosAsset::AMORTIZACION),
                'total' => Money::str2(Money::sum($rows->pluck('period_amount')->all())),
                'book_value' => Money::str2(Money::sum($rows->filter(fn ($r) => $r['started'])->pluck('book_value')->all())),
                'cost' => Money::str2(Money::sum($rows->pluck('cost')->all())),
                'active' => $rows->where('status', EstadoResultadosAsset::ACTIVO)->count(),
                'contributing' => $rows->filter(fn ($r) => ! Money::isZeroCents($r['period_amount']))->count(),
                'pending' => $pending->count(),
                'pending_amount' => Money::str2(Money::sum($pending->pluck('amount')->all())),
                // Lo que el ER usa en Ajustes (la captura manual gana sobre los activos).
                'adjustments' => collect(self::CONCEPT_KIND)->map(fn ($kind, $concept) => [
                    'concept' => $concept,
                    'state' => $adj[$concept]['state'] ?? null,
                    'amount' => $adj[$concept]['amount'] ?? null,
                    'origin' => $adj[$concept]['origin'] ?? null,
                    'difference' => $adj[$concept]['assets']['difference'] ?? null,
                ])->values()->all(),
            ],
            'assets' => $rows->all(),
            'pending' => $pending->all(),
        ];
    }

    /**
     * Activos vigentes (sin eliminar) con sus movimientos ligados.
     *
     * @return Collection<int, EstadoResultadosAsset>
     */
    public function assets(): Collection
    {
        if (! self::available()) {
            return collect();
        }

        return EstadoResultadosAsset::query()->with(['sources', 'editor:id,name', 'creator:id,name'])
            ->orderByDesc('start_date')->orderByDesc('id')->get();
    }

    /**
     * Datos de un activo para la UI, con lo que reconoce en los meses del periodo y su avance al corte.
     *
     * @param  list<string>  $months  meses del periodo (Y-m)
     * @param  string  $cut  mes de corte (Y-m) para acumulado y valor en libros
     * @return array<string, mixed>
     */
    public function payload(EstadoResultadosAsset $a, array $months, string $cut): array
    {
        $s = DepreciationSchedule::forAsset($a);
        $asOf = DepreciationSchedule::asOf($s, $cut, $a->cost);
        $life = (int) $a->useful_life_months;
        $periodRows = array_values(array_filter($s['rows'], fn ($r) => in_array($r['month'], $months, true)));
        $pos = $periodRows === [] ? false : array_search($periodRows[0]['month'], array_column($s['rows'], 'month'), true);
        $index = $pos === false ? null : $pos + 1;

        return [
            'id' => $a->id,
            'name' => $a->name,
            'kind' => $a->kind,
            'kind_label' => AssetCatalog::kindLabel($a->kind),
            'category' => $a->category,
            'category_label' => AssetCatalog::categoryLabel($a->category),
            'cost' => Money::str2($a->cost),
            'residual_value' => Money::str2($a->residual_value),
            'base' => $s['base'],
            'quota' => $s['quota'],
            'useful_life_months' => $life,
            'start_month' => $s['start_month'],
            'start_label' => DepreciationSchedule::label($s['start_month']),
            'end_month' => $s['end_month'],
            'end_label' => DepreciationSchedule::label($s['end_month']),
            'status' => $a->status,
            'disposed_month' => $a->disposed_at?->format('Y-m'),
            'disposed_label' => $a->disposed_at ? DepreciationSchedule::label($a->disposed_at->format('Y-m')) : null,
            'notes' => $a->notes,
            'period_amount' => Money::str2(DepreciationSchedule::amountIn($s, $months)),
            'period_index' => $index,
            'started' => $asOf['months_elapsed'] > 0,
            'months_elapsed' => $asOf['months_elapsed'],
            'accumulated' => $asOf['accumulated'],
            'book_value' => $asOf['book_value'],
            'progress' => $life > 0 ? round(min(100, $asOf['months_elapsed'] / $life * 100), 1) : 0,
            'finished' => $asOf['months_elapsed'] >= count($s['rows']) && $s['rows'] !== [],
            'origin' => $a->sources->isEmpty() ? 'manual' : 'movimientos',
            'sources' => $a->sources->map(fn (EstadoResultadosAssetSource $src) => [
                'fingerprint' => $src->movement_fingerprint,
                'period_id' => (int) $src->period_id,
                'amount' => Money::str2($src->amount),
                'date' => $src->movement_date?->format('Y-m-d'),
                'description' => $src->description,
            ])->values()->all(),
            'updated_by' => $a->editor?->name ?? $a->creator?->name,
            'updated_at' => $a->updated_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
        ];
    }

    /**
     * Calendario completo mes a mes de un activo (cuota, acumulado, valor en libros).
     *
     * @return array<string, mixed>
     */
    public function schedule(EstadoResultadosAsset $asset): array
    {
        $s = DepreciationSchedule::forAsset($asset->loadMissing(['sources', 'editor:id,name', 'creator:id,name']));

        return [
            'asset' => $this->payload($asset, [], now()->format('Y-m')),
            'schedule' => $s,
            'logs' => $this->logs($asset),
        ];
    }

    /**
     * Bitácora de un activo (más reciente primero).
     *
     * @return list<array<string, mixed>>
     */
    public function logs(EstadoResultadosAsset $asset): array
    {
        return EstadoResultadosAssetLog::query()->with('user:id,name')->where('asset_id', $asset->id)
            ->orderByDesc('id')->limit(100)->get()
            ->map(fn (EstadoResultadosAssetLog $l) => [
                'action' => $l->action,
                'before' => $l->before,
                'after' => $l->after,
                'notes' => $l->notes,
                'user' => $l->user?->name,
                'at' => $l->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            ])->all();
    }

    /**
     * Compras del periodo (banco y, desde el 22-dic-2026, ERP de Corporativo) con tratamiento FINAL «CAPEX» (clasificación manual vigente o, si no
     * hay, la automática del proceso), dentro del periodo y sin copias duplicadas. Cada uno trae la
     * sugerencia del clasificador y, si ya está ligado, el activo.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function capexMovements(Period $period): Collection
    {
        if (! self::available()) {
            return collect();
        }
        $overrides = $this->classifications->effectiveOverrides($period->id);
        $q = DB::table('estado_resultados_movements as m')
            ->join('estado_resultados_uploads as u', 'u.id', '=', 'm.upload_id')
            ->where('m.period_id', $period->id)
            ->where('m.in_period', true)
            ->where('u.status', '!=', EstadoResultadosUpload::STATUS_REPLACED);
        if (MovementPeriodAllocator::available()) {
            $q->where(fn ($w) => $w->whereNull('m.placement')->orWhere('m.placement', '!=', MovementPeriodAllocator::DUPLICADO));
        }
        $rows = $q->orderBy('m.movement_date')->orderBy('m.account_slot')->orderBy('m.source_row')
            ->get(['m.fingerprint', 'm.movement_date', 'm.account_slot', 'm.bank_reference', 'm.concept', 'm.beneficiary', 'm.observations',
                'm.branch_name', 'm.cargo', 'm.abono', 'm.auto_treatment', 'm.processed_at', 'u.account_label']);

        $capex = $rows->filter(function ($r) use ($overrides) {
            $treatment = $overrides[$r->fingerprint]['treatment'] ?? ($r->processed_at !== null ? (string) $r->auto_treatment : T::PENDIENTE);

            return $treatment === T::CAPEX;
        })->unique('fingerprint');
        $erpClassifier = app(ErpOutsideClassifier::class);
        foreach (app(ErpExpenseRepository::class)->forDataIds(app(PeriodDataIds::class)->for($period)) as $e) {
            if ($e['universe'] !== 'radiografia' && ($overrides[$e['fingerprint']]['treatment'] ?? $erpClassifier->classify($e)['treatment']) === T::CAPEX) {
                $capex->push((object) ['fingerprint' => $e['fingerprint'], 'movement_date' => $e['date'], 'account_slot' => 'erp', 'account_label' => 'ERP de gastos',
                    'bank_reference' => $e['folio'], 'concept' => $e['concept'], 'beneficiary' => null, 'observations' => $e['observations'],
                    'branch_name' => $e['branch_name'], 'cargo' => $e['amount'], 'abono' => '0.00']);
            }
        }
        $links = EstadoResultadosAssetSource::query()->with('asset:id,name,deleted_at')
            ->whereIn('movement_fingerprint', $capex->pluck('fingerprint')->all() ?: [''])->get()->keyBy('movement_fingerprint');

        return $capex->map(function ($r) use ($links) {
            $link = $links->get($r->fingerprint);

            return [
                'fingerprint' => $r->fingerprint,
                'date' => substr((string) $r->movement_date, 0, 10),
                'account_slot' => $r->account_slot,
                'account_label' => $r->account_label,
                'reference' => $r->bank_reference,
                'concept' => $r->concept,
                'beneficiary' => $r->beneficiary,
                'observations' => $r->observations,
                'branch_name' => $r->branch_name,
                'amount' => Money::str2(Money::of($r->cargo)->minus(Money::of($r->abono))),
                'suggestion' => $this->classifier->suggest([$r->concept, $r->observations, $r->beneficiary]),
                'asset_id' => $link?->asset_id,
                'asset_name' => $link?->asset?->name,
            ];
        })->values();
    }

    // ── Escritura ───────────────────────────────────────────────────────

    /**
     * Registra UN activo, opcionalmente pagado por uno o varios movimientos CAPEX del periodo
     * (agrupar = el costo por defecto es la suma de los movimientos).
     *
     * @param  Period|null  $period  periodo de los movimientos (null en alta manual sin movimientos)
     * @param  array<string, mixed>  $data  name, kind, category, cost?, residual_value?, start_month, useful_life_months, notes?
     * @param  list<string>  $fingerprints  huellas de los movimientos a ligar
     *
     * @throws \InvalidArgumentException datos no válidos o movimiento no disponible
     */
    public function create(?Period $period, array $data, array $fingerprints, ?int $userId): EstadoResultadosAsset
    {
        $movements = $this->pickMovements($period, $fingerprints);
        if (($data['cost'] ?? null) === null || $data['cost'] === '') {
            $data['cost'] = Money::str2(Money::sum($movements->pluck('amount')->all()));
        }
        $attrs = $this->validated($data);

        return $this->guardUnique(fn () => DB::transaction(function () use ($attrs, $movements, $period, $userId) {
            $asset = EstadoResultadosAsset::query()->create($attrs + ['created_by' => $userId, 'updated_by' => $userId]);
            $this->attach($asset, $period, $movements);
            $this->log($asset, 'alta', null, $this->snapshot($asset), $movements->isEmpty() ? 'Alta manual (sin movimiento bancario).' : 'Alta desde '.$movements->count().' movimiento(s) CAPEX.', $userId);

            return $asset;
        }));
    }

    /**
     * Registra UN ACTIVO POR MOVIMIENTO con los mismos datos (tipo, categoría, vida útil, inicio);
     * el costo de cada uno es el importe de su movimiento y el nombre, el indicado o el concepto.
     *
     * @param  array<string, mixed>  $data  datos comunes (name opcional = prefijo)
     * @param  list<string>  $fingerprints  huellas (≥ 1)
     * @return list<EstadoResultadosAsset>
     */
    public function createEach(Period $period, array $data, array $fingerprints, ?int $userId): array
    {
        $movements = $this->pickMovements($period, $fingerprints);
        if ($movements->isEmpty()) {
            throw new \InvalidArgumentException('Selecciona al menos un movimiento.');
        }
        $prepared = $movements->map(function (array $m) use ($data) {
            $name = trim((string) ($data['name'] ?? ''));
            $label = trim((string) ($m['concept'] ?: $m['observations'] ?: $m['beneficiary'] ?: 'Movimiento del '.$m['date']));

            return [$m, $this->validated(array_replace($data, [
                'name' => mb_substr($name !== '' ? $name.' · '.$label : $label, 0, 160),
                'cost' => $m['amount'],
            ]))];
        });

        return $this->guardUnique(fn () => DB::transaction(function () use ($prepared, $period, $userId) {
            $out = [];
            foreach ($prepared as [$m, $attrs]) {
                $asset = EstadoResultadosAsset::query()->create($attrs + ['created_by' => $userId, 'updated_by' => $userId]);
                $this->attach($asset, $period, collect([$m]));
                $this->log($asset, 'alta', null, $this->snapshot($asset), 'Alta en lote: un activo por movimiento CAPEX.', $userId);
                $out[] = $asset;
            }

            return $out;
        }));
    }

    /**
     * Liga movimientos CAPEX a un activo existente (p. ej. otra mensualidad de una compra a MSI).
     *
     * @param  bool  $addToCost  sumar los importes al costo del activo
     */
    public function link(Period $period, EstadoResultadosAsset $asset, array $fingerprints, bool $addToCost, ?int $userId): EstadoResultadosAsset
    {
        $movements = $this->pickMovements($period, $fingerprints);
        if ($movements->isEmpty()) {
            throw new \InvalidArgumentException('Selecciona al menos un movimiento.');
        }

        return $this->guardUnique(fn () => DB::transaction(function () use ($asset, $movements, $period, $addToCost, $userId) {
            $before = $this->snapshot($asset);
            $this->attach($asset, $period, $movements);
            if ($addToCost) {
                $asset->cost = Money::str2(Money::of($asset->cost)->plus(Money::sum($movements->pluck('amount')->all())));
            }
            $asset->updated_by = $userId;
            $asset->save();
            $this->log($asset, 'ligar', $before, $this->snapshot($asset), $movements->count().' movimiento(s) ligados'.($addToCost ? ' y sumados al costo.' : ' (el costo no cambia).'), $userId);

            return $asset;
        }));
    }

    /**
     * Edita los datos de un activo (nombre, tipo, categoría, costo, residual, inicio, vida útil, notas).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(EstadoResultadosAsset $asset, array $data, ?string $notes, ?int $userId): EstadoResultadosAsset
    {
        $attrs = $this->validated($data);

        return DB::transaction(function () use ($asset, $attrs, $notes, $userId) {
            $before = $this->snapshot($asset);
            $asset->fill($attrs + ['updated_by' => $userId])->save();
            $this->log($asset, 'edicion', $before, $this->snapshot($asset), $notes, $userId);

            return $asset;
        });
    }

    /**
     * Da de baja un activo: se reconoce hasta el mes de la baja inclusive.
     *
     * @param  string  $month  mes de la baja (Y-m)
     */
    public function dispose(EstadoResultadosAsset $asset, string $month, ?string $notes, ?int $userId): EstadoResultadosAsset
    {
        $date = self::monthDate($month, 'el mes de la baja');
        if ($date < $asset->start_date->format('Y-m-d')) {
            throw new \InvalidArgumentException('La baja no puede ser antes del mes de inicio del activo.');
        }

        return DB::transaction(function () use ($asset, $date, $notes, $userId) {
            $before = $this->snapshot($asset);
            $asset->fill(['status' => EstadoResultadosAsset::BAJA, 'disposed_at' => $date, 'updated_by' => $userId])->save();
            $this->log($asset, 'baja', $before, $this->snapshot($asset), $notes, $userId);

            return $asset;
        });
    }

    /** Revierte la baja: el activo vuelve a reconocerse hasta completar su vida útil. */
    public function reactivate(EstadoResultadosAsset $asset, ?int $userId): EstadoResultadosAsset
    {
        return DB::transaction(function () use ($asset, $userId) {
            $before = $this->snapshot($asset);
            $asset->fill(['status' => EstadoResultadosAsset::ACTIVO, 'disposed_at' => null, 'updated_by' => $userId])->save();
            $this->log($asset, 'reactivacion', $before, $this->snapshot($asset), null, $userId);

            return $asset;
        });
    }

    /**
     * Elimina un activo registrado por error: deja de reconocerse y sus movimientos vuelven a
     * «por registrar». Queda en la bitácora (borrado lógico).
     */
    public function delete(EstadoResultadosAsset $asset, ?string $notes, ?int $userId): void
    {
        DB::transaction(function () use ($asset, $notes, $userId) {
            $before = $this->snapshot($asset);
            $asset->sources()->delete();
            $asset->updated_by = $userId;
            $asset->save();
            $asset->delete();
            $this->log($asset, 'eliminacion', $before, null, $notes, $userId);
        });
    }

    // ── Overlay y firma ────────────────────────────────────────────────

    /**
     * Alimenta depreciación/amortización del CONSOLIDADO desde el calendario de los activos cuando
     * no hay captura manual (la captura manual gana; se informa la diferencia en `assets`).
     *
     * @param  array<string, array<string,mixed>>  $adjustments  salida parcial de AdjustmentService::forPeriod
     * @return array<string, array<string,mixed>>
     */
    public function overlay(int $periodId, string $scopeKey, array $adjustments): array
    {
        if ($scopeKey !== self::CONSOLIDADO || ! self::available()) {
            return $adjustments;
        }
        $period = Period::query()->find($periodId);
        if (! $period) {
            return $adjustments;
        }
        $months = DepreciationSchedule::periodMonths($period);
        $assets = $this->assets();
        if ($assets->isEmpty() || $months === []) {
            return $adjustments;
        }
        foreach (self::CONCEPT_KIND as $concept => $kind) {
            $ofKind = $assets->where('kind', $kind);
            if (! isset($adjustments[$concept]) || $ofKind->isEmpty()) {
                continue; // sin activos de ese tipo: el concepto se queda como esté
            }
            $items = $ofKind->map(function (EstadoResultadosAsset $a) use ($months) {
                $s = DepreciationSchedule::forAsset($a);
                $amount = DepreciationSchedule::amountIn($s, $months);
                $pos = array_search($months[0], array_column($s['rows'], 'month'), true);

                return $amount->isZero() ? null : [
                    'id' => $a->id, 'name' => $a->name, 'category' => AssetCatalog::categoryLabel($a->category),
                    'amount' => Money::str2($amount), 'base' => $s['base'], 'quota' => $s['quota'],
                    'month_index' => $pos === false ? null : $pos + 1, 'useful_life_months' => (int) $a->useful_life_months,
                ];
            })->filter()->values();
            $amount = Money::sum($items->pluck('amount')->all());
            $info = [
                'kind' => $kind,
                'registered' => $ofKind->count(),
                'count' => $items->count(),
                'amount' => Money::str2($amount),
                'items' => $items->all(),
                'applied' => false,
                'difference' => null,
            ];
            $adj = $adjustments[$concept];
            if (($adj['state'] ?? AdjustmentService::SIN_INFORMACION) !== AdjustmentService::SIN_INFORMACION) {
                $manual = $adj['state'] === AdjustmentService::CAPTURADO ? Money::of($adj['amount']) : BigDecimal::zero();
                $info['difference'] = Money::str2($manual->minus($amount));
                $adjustments[$concept]['assets'] = $info;

                continue;
            }
            $info['applied'] = true;
            $money = fn ($v) => '$'.number_format((float) $v, 2);
            $notes = $items->isEmpty()
                ? 'Desde Activos: '.$ofKind->count().' activo(s) registrado(s), ninguno reconoce '.mb_strtolower(AssetCatalog::kindLabel($kind)).' en este periodo ($0.00).'
                : 'Desde Activos: '.$items->count().' activo(s) · '.$items->take(3)->map(fn ($i) => $i['name'].' '.$money($i['amount']))->implode(', ')
                    .($items->count() > 3 ? ' y '.($items->count() - 3).' más' : '').'. Línea recta según la vida útil capturada.';
            $adjustments[$concept] = array_replace($adj, [
                'state' => $amount->isZero() ? AdjustmentService::CONFIRMADO_CERO : AdjustmentService::CAPTURADO,
                'amount' => Money::str2($amount),
                'origin' => self::ORIGIN,
                'notes' => $notes,
                'updated_by' => $ofKind->sortByDesc('updated_at')->first()?->editor?->name,
                'updated_at' => $ofKind->max('updated_at')?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                'assets' => $info,
            ]);
        }

        return $adjustments;
    }

    /**
     * Componente de la firma de insumos (InputSignature / ApprovalInputSignature): qué activos
     * reconocen algo en el periodo, con cuánto, y si hay activos de cada tipo. null si nunca se
     * registró un activo (las firmas de versiones previas no cambian).
     *
     * @return array<string, mixed>|null
     */
    public function signature(Period $period): ?array
    {
        if (! self::available() || ! EstadoResultadosAsset::withTrashed()->exists()) {
            return null;
        }
        $months = DepreciationSchedule::periodMonths($period);
        $out = [];
        foreach ($this->assets()->groupBy('kind') as $kind => $list) {
            $out[$kind] = ['n' => $list->count(), 'items' => $list->map(function (EstadoResultadosAsset $a) use ($months) {
                $amount = DepreciationSchedule::amountIn(DepreciationSchedule::forAsset($a), $months);

                return $amount->isZero() ? null : [$a->id, Money::str2($amount)];
            })->filter()->sortBy(fn ($x) => $x[0])->values()->all()];
        }
        ksort($out);

        return $out;
    }

    // ── Internos ────────────────────────────────────────────────────────

    /**
     * Movimientos CAPEX disponibles (del periodo, sin ligar) para las huellas pedidas.
     *
     * @param  list<string>  $fingerprints
     * @return Collection<int, array<string,mixed>>
     *
     * @throws \InvalidArgumentException si alguna huella no es CAPEX del periodo o ya está ligada
     */
    private function pickMovements(?Period $period, array $fingerprints): Collection
    {
        $fingerprints = array_values(array_unique(array_filter(array_map('strval', $fingerprints))));
        if ($fingerprints === []) {
            return collect();
        }
        if ($period === null) {
            throw new \InvalidArgumentException('Indica el periodo de los movimientos.');
        }
        $byFp = $this->capexMovements($period)->keyBy('fingerprint');
        $out = collect();
        foreach ($fingerprints as $fp) {
            $m = $byFp->get($fp);
            if ($m === null) {
                throw new \InvalidArgumentException('Uno de los movimientos ya no está como CAPEX en este periodo. Recarga la pestaña.');
            }
            if ($m['asset_id'] !== null) {
                throw new \InvalidArgumentException('El movimiento del '.$m['date'].' ya está ligado al activo «'.($m['asset_name'] ?? '#'.$m['asset_id']).'». Un movimiento sólo puede pagar un activo.');
            }
            $out->push($m);
        }

        return $out;
    }

    /**
     * Inserta los vínculos movimiento → activo.
     *
     * @param  Collection<int, array<string,mixed>>  $movements
     */
    private function attach(EstadoResultadosAsset $asset, ?Period $period, Collection $movements): void
    {
        foreach ($movements as $m) {
            EstadoResultadosAssetSource::query()->create([
                'asset_id' => $asset->id,
                'movement_fingerprint' => $m['fingerprint'],
                'period_id' => $period?->id,
                'amount' => $m['amount'],
                'movement_date' => $m['date'] ?: null,
                'description' => mb_substr(trim(implode(' · ', array_filter([$m['concept'], $m['beneficiary'], $m['observations']]))), 0, 255) ?: null,
            ]);
        }
    }

    /**
     * Ejecuta y traduce el choque de la clave única (dos personas ligando el mismo movimiento).
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $fn
     * @return TReturn
     */
    private function guardUnique(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if (str_contains(mb_strtolower($e->getMessage()), 'unique') || in_array((string) ($e->errorInfo[0] ?? ''), ['23000', '23505'], true)) {
                throw new \InvalidArgumentException('Uno de los movimientos ya quedó ligado a otro activo. Recarga la pestaña.');
            }
            throw $e;
        }
    }

    /**
     * Valida y normaliza los datos de un activo.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> atributos para el modelo
     *
     * @throws \InvalidArgumentException
     */
    private function validated(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Escribe el nombre del activo.');
        }
        $kind = (string) ($data['kind'] ?? '');
        if (! isset(AssetCatalog::KINDS[$kind])) {
            throw new \InvalidArgumentException('Elige si es depreciación (bien físico) o amortización (intangible).');
        }
        $category = (string) ($data['category'] ?? '');
        if (! AssetCatalog::fits($category, $kind)) {
            throw new \InvalidArgumentException('La categoría no corresponde al tipo elegido.');
        }
        $cost = Money::tryOf($data['cost'] ?? null);
        if ($cost === null || ! $cost->isPositive()) {
            throw new \InvalidArgumentException('El costo debe ser mayor a $0.');
        }
        $residual = Money::tryOf($data['residual_value'] ?? 0) ?? BigDecimal::zero();
        if ($residual->isNegative() || $residual->isGreaterThanOrEqualTo($cost)) {
            throw new \InvalidArgumentException('El valor residual debe ser $0 o mayor y menor que el costo.');
        }
        $months = (int) ($data['useful_life_months'] ?? 0);
        if ($months < 1 || $months > AssetCatalog::MAX_LIFE_MONTHS) {
            throw new \InvalidArgumentException('La vida útil debe ser de 1 mes a '.(AssetCatalog::MAX_LIFE_MONTHS / 12).' años.');
        }

        return [
            'name' => mb_substr($name, 0, 160),
            'kind' => $kind,
            'category' => $category,
            'cost' => Money::str2($cost),
            'residual_value' => Money::str2($residual),
            'start_date' => self::monthDate((string) ($data['start_month'] ?? ''), 'el mes de inicio'),
            'useful_life_months' => $months,
            'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? mb_substr(trim((string) $data['notes']), 0, 2000) : null,
        ];
    }

    /** «2026-04» ⇒ «2026-04-01» (valida el formato). */
    private static function monthDate(string $month, string $what): string
    {
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month)) {
            throw new \InvalidArgumentException('Elige '.$what.' (mes y año).');
        }

        return $month.'-01';
    }

    /**
     * Datos del activo que se guardan en la bitácora.
     *
     * @return array<string, mixed>
     */
    private function snapshot(EstadoResultadosAsset $a): array
    {
        return [
            'name' => $a->name, 'kind' => $a->kind, 'category' => $a->category,
            'cost' => Money::str2($a->cost), 'residual_value' => Money::str2($a->residual_value),
            'start_month' => $a->start_date?->format('Y-m'), 'useful_life_months' => (int) $a->useful_life_months,
            'status' => $a->status, 'disposed_month' => $a->disposed_at?->format('Y-m'),
            'sources' => $a->sources()->pluck('movement_fingerprint')->all(),
        ];
    }

    /** Agrega una fila a la bitácora (append-only). */
    private function log(EstadoResultadosAsset $a, string $action, ?array $before, ?array $after, ?string $notes, ?int $userId): void
    {
        EstadoResultadosAssetLog::query()->create([
            'asset_id' => $a->id, 'action' => $action, 'before' => $before, 'after' => $after,
            'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 2000) : null,
            'user_id' => $userId,
        ]);
    }
}
