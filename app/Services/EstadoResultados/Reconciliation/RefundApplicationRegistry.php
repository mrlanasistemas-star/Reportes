<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Models\EstadoResultados\EstadoResultadosRefundApplication as A;
use App\Models\Period;
use App\Services\EstadoResultados\Support\Money;
use Illuminate\Support\Facades\Schema;

/**
 * Registro persistente de aplicación de devoluciones (tabla estado_resultados_refund_applications).
 *
 * Mecanismo anti-doble-aplicación: UNA fila por movimiento bancario (clave única por huella).
 * Reprocesar el periodo actualiza la misma fila (idempotente); otra devolución del mismo folio
 * en otro periodo ve lo ya aplicado (prior) y nunca reduce el gasto por encima de su importe.
 * Las filas de movimientos que dejaron de existir quedan «anulada» (se conserva la evidencia).
 */
class RefundApplicationRegistry
{
    /** ¿Ya se aplicó la migración 2026_12_01_000201? (lectura tolerante). */
    public function available(): bool
    {
        return Schema::hasTable('estado_resultados_refund_applications');
    }

    /**
     * Aplicaciones de OTROS movimientos con esos folios (vigentes, no anuladas), por folio.
     *
     * @param  list<string>  $folios  folios normalizados
     * @param  list<string>  $excludeFingerprints  huellas de las devoluciones que se están resolviendo
     * @return array<string, list<array{movement_fingerprint:string, date:?string, status:string, refund_amount:string, applied_amount:string, period_id:int}>>
     */
    public function prior(array $folios, array $excludeFingerprints): array
    {
        $folios = array_values(array_unique(array_filter($folios)));
        if ($folios === [] || ! $this->available()) {
            return [];
        }
        $out = [];
        A::query()->whereIn('folio_normalized', $folios)
            ->whereNotIn('movement_fingerprint', $excludeFingerprints ?: [''])
            ->where('status', '!=', A::ANULADA)
            ->orderBy('movement_date')->orderBy('id')
            ->get()
            ->each(function (A $a) use (&$out) {
                $out[$a->folio_normalized][] = [
                    'movement_fingerprint' => $a->movement_fingerprint, 'date' => $a->movement_date?->format('Y-m-d'),
                    'status' => $a->status, 'refund_amount' => Money::str2($a->refund_amount), 'applied_amount' => Money::str2($a->applied_amount),
                    'period_id' => (int) $a->period_id,
                ];
            });

        return $out;
    }

    /**
     * Guarda la resolución de cada devolución del periodo (upsert por huella) y anula las filas del
     * periodo cuyo movimiento ya no es una devolución vigente. Debe llamarse DENTRO de la
     * transacción del procesamiento.
     *
     * @param  Period  $period  periodo de la devolución
     * @param  int|null  $runId  corrida
     * @param  array<string, array{date:string, folio_raw:?string, folio_normalized:?string, abono:string}>  $refunds  huella ⇒ datos del movimiento
     * @param  array<string, array<string,mixed>>  $resolutions  huella ⇒ resolución (RequisitionRefundResolver)
     */
    public function sync(Period $period, ?int $runId, array $refunds, array $resolutions): void
    {
        if (! $this->available()) {
            return;
        }
        $now = now();
        foreach ($resolutions as $fp => $res) {
            $m = $refunds[$fp];
            $t = $res['target'] ?? null;
            $existing = A::query()->where('movement_fingerprint', $fp)->first();
            $values = [
                'period_id' => $period->id, 'run_id' => $runId, 'movement_date' => $m['date'],
                'folio_raw' => $m['folio_raw'] !== null ? mb_substr((string) $m['folio_raw'], 0, 80) : null, 'folio_normalized' => $m['folio_normalized'],
                'refund_amount' => Money::str2($m['abono']), 'applied_amount' => Money::str2($res['applied']),
                'status' => $res['status'], 'scenario' => $res['scenario'], 'origin' => $res['origin'] ?? 'auto',
                'target_type' => $t['type'] ?? null, 'target_fingerprint' => $t['fingerprint'] ?? null, 'erp_expense_id' => $t['erp_id'] ?? null,
                'target_period_id' => $t['period_id'] ?? null, 'target_universe' => $t['universe'] ?? null,
                'target_branch' => isset($t['branch']) ? mb_substr((string) $t['branch'], 0, 120) : null,
                'target_amount' => isset($t['amount']) ? Money::str2($t['amount']) : null,
                'treatment' => $res['treatment'], 'suggested_treatment' => $res['suggested'], 'missing' => $res['missing'],
                'evidence' => ($res['evidence'] ?? []) + ['periodo_devolucion' => $period->code, 'motivo' => $res['reason']],
            ];
            // La fecha de aplicación se conserva mientras la decisión no cambie (evidencia estable).
            $same = $existing && $existing->status === $values['status'] && Money::equalsCents($existing->applied_amount, $values['applied_amount'])
                && $existing->target_fingerprint === $values['target_fingerprint'];
            $values['applied_at'] = $res['status'] === A::APLICADA ? ($same && $existing->applied_at ? $existing->applied_at : $now) : null;

            $existing ? $existing->forceFill($values)->save() : A::query()->create(['movement_fingerprint' => $fp] + $values);
        }

        A::query()->where('period_id', $period->id)
            ->whereNotIn('movement_fingerprint', array_keys($resolutions) ?: [''])
            ->where('status', '!=', A::ANULADA)
            ->update(['status' => A::ANULADA, 'applied_amount' => 0, 'applied_at' => null, 'updated_at' => $now]);
    }

    /**
     * Aplicaciones vigentes del periodo por huella del movimiento (para el dataset).
     *
     * @param  int  $periodId  periodo
     * @return array<string, array<string,mixed>>
     */
    public function forPeriod(int $periodId): array
    {
        if (! $this->available()) {
            return [];
        }

        return A::query()->where('period_id', $periodId)->where('status', '!=', A::ANULADA)->orderBy('id')->get()
            ->mapWithKeys(fn (A $a) => [$a->movement_fingerprint => [
                'status' => $a->status, 'scenario' => $a->scenario, 'origin' => $a->origin,
                'folio' => $a->folio_raw, 'folio_normalized' => $a->folio_normalized,
                'refund_amount' => Money::str2($a->refund_amount), 'applied_amount' => Money::str2($a->applied_amount),
                'target_type' => $a->target_type, 'target_fingerprint' => $a->target_fingerprint,
                'target_period_id' => $a->target_period_id, 'target_universe' => $a->target_universe,
                'target_branch' => $a->target_branch, 'target_amount' => $a->target_amount !== null ? Money::str2($a->target_amount) : null,
                'treatment' => $a->treatment, 'suggested_treatment' => $a->suggested_treatment, 'missing' => $a->missing,
                'evidence' => (array) $a->evidence, 'applied_at' => $a->applied_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            ]])->all();
    }
}
