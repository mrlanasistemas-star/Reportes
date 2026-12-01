<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\EstadoResultados\EstadoResultadosRefundApplication as A;
use App\Models\EstadoResultados\EstadoResultadosVersion;
use App\Models\Period;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ErpOutsideClassifier;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Devoluciones de requisiciones al procesar un periodo (01-dic-2026): reúne los datos, resuelve
 * con RequisitionRefundResolver y persiste en el registro anti-doble-aplicación.
 *
 *  plan()    — ANTES de la transacción del procesamiento: devoluciones del periodo (abonos con
 *              texto de reembolso, no reversados), requisiciones ERP del mismo folio de CUALQUIER
 *              periodo (con desglose Total items / Ajuste neto), cargos bancarios con ese folio,
 *              lo ya aplicado en otros periodos y las clasificaciones manuales vigentes.
 *  persist() — DENTRO de la transacción: guarda la decisión de las devoluciones que el
 *              clasificador dejó como «reembolso_sin_vinculo» (las que reclama una regla del
 *              catálogo, un reverso, etc. no se tocan) y anula las que ya no existen.
 */
class RequisitionRefundService
{
    public function __construct(
        private readonly ErpExpenseRepository $erp,
        private readonly ErpRequisitionBreakdown $breakdown,
        private readonly RefundApplicationRegistry $registry,
    ) {}

    /**
     * @param  Period  $period  periodo que se procesa
     * @param  Collection<int, EstadoResultadosMovement>  $movements  movimientos del periodo
     * @param  list<array<string,mixed>>  $erpRows  ERP del universo del periodo (para marcar «en periodo»)
     * @param  array<string, mixed>  $reversals  huellas en par de reverso (no son devoluciones de gasto)
     * @param  list<array{fingerprint:string, folio_normalized:?string, cargo:string}>  $bankCargos  cargos sin conciliar con ERP
     * @return array{refunds: array<string, array>, resolutions: array<string, array>}
     */
    public function plan(Period $period, Collection $movements, array $erpRows, array $reversals, array $bankCargos): array
    {
        $matcher = RefundMatcher::fromConfig();
        $refunds = [];
        foreach ($movements as $m) {
            if (! $m->in_period || isset($reversals[$m->fingerprint])) {
                continue;
            }
            $row = ['abono' => $m->abono, 'concept' => $m->concept, 'observations' => $m->observations];
            if ($matcher->isRefund($row)) {
                $refunds[$m->fingerprint] = [
                    'fingerprint' => $m->fingerprint, 'date' => $m->movement_date->format('Y-m-d'),
                    'folio_normalized' => $m->folio_normalized, 'folio_raw' => $m->folio_raw, 'abono' => (string) $m->abono,
                ];
            }
        }
        if ($refunds === []) {
            return ['refunds' => [], 'resolutions' => []];
        }

        $manual = Schema::hasTable('estado_resultados_classifications')
            ? app(ClassificationService::class)->effectiveOverrides($period->id) : [];
        foreach ($refunds as $fp => &$r) {
            $r['manual'] = $manual[$fp]['treatment'] ?? null;
        }
        unset($r);

        $folios = array_values(array_unique(array_filter(array_column($refunds, 'folio_normalized'))));
        $inPeriod = array_flip(array_column($erpRows, 'id'));
        $erpByFolio = [];
        if ($folios !== []) {
            $rows = $this->breakdown->complete($this->erp->byFolios($folios));
            $codes = Period::query()->whereIn('id', array_unique(array_column($rows, 'period_id')) ?: [0])->get(['id', 'code', 'start_date', 'end_date'])->keyBy('id');
            $locked = $this->lockedPeriods();
            $classifier = app(ErpOutsideClassifier::class);
            foreach ($rows as $e) {
                $p = $codes[$e['period_id']] ?? null;
                $e['in_period'] = isset($inPeriod[$e['id']]);
                $e['period_code'] = $p?->code;
                $e['locked'] = ! $e['in_period'] && $this->inLocked($e, $locked);
                if ($e['universe'] === 'radiografia') {
                    // Gasto de sucursal ya dentro de Radiografía: la devolución reduce el OPEX de
                    // sucursales en el ER (línea propia), sin tocar Radiografía.
                    $e['er_treatment'] = T::OPEX_SUCURSAL;
                    $e['er_suggested'] = null;
                } else {
                    $c = $classifier->classify($e);
                    $e['er_treatment'] = $c['treatment'];
                    $e['er_suggested'] = $c['suggested'] ?? null;
                }
                $erpByFolio[$e['folio_normalized']][] = $e;
            }
        }

        $bankByFolio = [];
        foreach ($bankCargos as $c) {
            if ($c['folio_normalized'] && in_array($c['folio_normalized'], $folios, true)) {
                $bankByFolio[$c['folio_normalized']][] = ['fingerprint' => $c['fingerprint'], 'amount' => (string) $c['cargo']];
            }
        }

        $prior = $this->registry->prior($folios, array_keys($refunds));
        $resolutions = (new RequisitionRefundResolver)->resolve(array_values($refunds), $erpByFolio, $bankByFolio, $prior);

        return ['refunds' => $refunds, 'resolutions' => $resolutions];
    }

    /**
     * Persiste la decisión (manual si la hay, si no la automática) de las devoluciones resueltas
     * por esta regla. Idempotente.
     *
     * @param  array{refunds: array, resolutions: array}  $plan  resultado de plan()
     * @param  list<string>  $handled  huellas que el clasificador dejó como devolución
     */
    public function persist(Period $period, ?int $runId, array $plan, array $handled): void
    {
        $keep = array_flip($handled);
        $resolutions = [];
        foreach ($plan['resolutions'] as $fp => $res) {
            if (isset($keep[$fp])) {
                $resolutions[$fp] = $res['manual'] ?? $res;
            }
        }
        $this->registry->sync($period, $runId, $plan['refunds'], $resolutions);
    }

    /**
     * Periodos con versión aprobada vigente (id ⇒ [inicio, fin]).
     *
     * @return array<int, array{0:string, 1:string}>
     */
    private function lockedPeriods(): array
    {
        if (! Schema::hasTable('estado_resultados_versions')) {
            return [];
        }
        $latest = EstadoResultadosVersion::query()->orderBy('period_id')->orderByDesc('version')->get()->unique('period_id');
        $ids = $latest->filter(fn ($v) => $v->isLocked())->pluck('period_id')->all();

        return Period::query()->whereIn('id', $ids ?: [0])->get(['id', 'start_date', 'end_date'])
            ->mapWithKeys(fn ($p) => [$p->id => [$p->start_date->format('Y-m-d'), $p->end_date->format('Y-m-d')]])->all();
    }

    /**
     * ¿La requisición pertenece a un periodo aprobado? Su periodo de carga está aprobado o su
     * fecha cae dentro de un periodo aprobado.
     */
    private function inLocked(array $e, array $locked): bool
    {
        if (isset($locked[$e['period_id']])) {
            return true;
        }
        $date = $e['date'] ?? null;
        foreach ($locked as [$start, $end]) {
            if ($date !== null && $date >= $start && $date <= $end) {
                return true;
            }
        }

        return false;
    }

    /** Estado de conciliación del movimiento según la decisión sobre la devolución. */
    public const RECONCILIATION_STATUS = [
        A::APLICADA => 'devolucion_aplicada',
        A::INFORMATIVA => 'devolucion_conciliada',
        A::REVISION => 'devolucion_revision',
    ];
}
