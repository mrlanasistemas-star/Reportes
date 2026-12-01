<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Models\EstadoResultados\EstadoResultadosRefundApplication as A;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment as T;

/**
 * Resuelve SOLO (sin intervención) las devoluciones de requisiciones («DEVOLUCION REQ …») de un
 * periodo. Función pura: recibe las devoluciones, las requisiciones ERP con el mismo folio (de
 * cualquier periodo), los cargos bancarios candidatos y lo ya aplicado en otros periodos.
 *
 * Una devolución NUNCA es ingreso: es dinero de un gasto que no se concretó. Escenarios:
 *  A) ERP ya neto (Ajuste neto negativo que cubre las devoluciones) ⇒ «informativa»: conciliada,
 *     ajuste $0 (el gasto ERP ya viene neto).
 *  B) ERP bruto (Ajuste neto = 0) ⇒ «aplicada»: reduce el gasto UNA vez en el ER.
 *  C) devolución total (= gasto) ⇒ «aplicada», el gasto neto queda en $0.
 *  D) varias devoluciones del mismo folio ⇒ se acumulan; si superan el gasto ⇒ revisión.
 *  E) gasto de un periodo aprobado ⇒ revisión con sugerencia (ajuste documentado en este
 *     periodo; la versión aprobada no se toca).
 * Lo genuinamente ambiguo (sin folio, folio inexistente, varios candidatos, sin desglose del ERP,
 * ajuste del ERP distinto, gasto no reconocido) queda en «revision» explicando QUÉ dato falta.
 */
class RequisitionRefundResolver
{
    /**
     * @param  list<array{fingerprint:string, date:string, folio_normalized:?string, folio_raw:?string, abono:string, manual?:?string}>  $refunds
     *                                                                                                                                             devoluciones del periodo (manual = tratamiento de una clasificación manual vigente)
     * @param  array<string, list<array<string,mixed>>>  $erpByFolio  folio ⇒ filas ERP (ErpExpenseRepository + breakdown + in_period, locked, period_code, er_treatment, er_suggested)
     * @param  array<string, list<array{fingerprint:string, amount:string}>>  $bankByFolio  folio ⇒ cargos bancarios sin conciliar con ese folio
     * @param  array<string, list<array{movement_fingerprint:string, date:?string, status:string, refund_amount:string, applied_amount:string}>>  $prior  folio ⇒ aplicaciones de OTROS movimientos
     * @return array<string, array<string,mixed>> huella ⇒ resolución
     */
    public function resolve(array $refunds, array $erpByFolio, array $bankByFolio, array $prior): array
    {
        $out = [];
        $byFolio = [];
        foreach ($refunds as $r) {
            if (! $r['folio_normalized']) {
                $out[$r['fingerprint']] = $this->withManual($r, $this->review('sin_folio', T::RECUPERABLE,
                    'La devolución no trae folio de requisición (REQ-…): no se sabe qué gasto reduce.', null), null);

                continue;
            }
            $byFolio[$r['folio_normalized']][] = $r;
        }

        foreach ($byFolio as $folio => $group) {
            usort($group, fn ($a, $b) => [$a['date'], $a['fingerprint']] <=> [$b['date'], $b['fingerprint']]);
            $priorRows = $prior[$folio] ?? [];
            $erp = $this->uniqueRequisitions($erpByFolio[$folio] ?? []);
            $bank = $bankByFolio[$folio] ?? [];

            if ($erp === []) {
                foreach ($this->withoutErp($folio, $group, $bank, $priorRows) as $fp => $res) {
                    $out[$fp] = $res;
                }

                continue;
            }
            if (count($erp) > 1) {
                $amounts = implode(', ', array_map(fn ($e) => '$'.number_format((float) $e['amount'], 2).' ('.($e['period_code'] ?? '—').')', $erp));
                foreach ($group as $r) {
                    $out[$r['fingerprint']] = $this->withManual($r, $this->review('varios_candidatos', null,
                        "El folio {$folio} aparece en ".count($erp)." requisiciones distintas del ERP ({$amounts}): indique cuál reduce.", null), null);
                }

                continue;
            }

            foreach ($this->withErp($folio, $group, $erp[0], $priorRows) as $fp => $res) {
                $out[$fp] = $res;
            }
        }

        return $out;
    }

    /**
     * Una requisición ERP: reconoce, concilia o deja en revisión cada devolución de su folio.
     *
     * @param  string  $folio  folio normalizado
     * @param  list<array>  $group  devoluciones del periodo con ese folio (orden por fecha)
     * @param  array  $e  requisición ERP única
     * @param  list<array>  $prior  aplicaciones de otros movimientos con ese folio
     * @return array<string, array<string,mixed>>
     */
    private function withErp(string $folio, array $group, array $e, array $prior): array
    {
        $out = [];
        $target = $this->target($e);
        $gasto = Money::cents($e['amount']);
        $priorApplied = array_sum(array_map(fn ($p) => $p['status'] === A::APLICADA ? Money::cents($p['applied_amount']) : 0, $prior));
        $allRefunds = array_sum(array_map(fn ($p) => $p['status'] !== A::ANULADA ? Money::cents($p['refund_amount']) : 0, $prior))
            + array_sum(array_map(fn ($r) => Money::cents($r['abono']), $group));
        $count = count($group) + count(array_filter($prior, fn ($p) => $p['status'] !== A::ANULADA));
        $treatment = $e['er_treatment'] ?? null;
        $other = ($e['in_period'] ?? true) ? '' : ' El gasto es del periodo '.($e['period_code'] ?? '—').': se reduce en el periodo de la devolución (ajuste de periodo anterior).';

        $running = $priorApplied;
        foreach ($group as $r) {
            $res = $this->decideErp($folio, $r, $e, $target, $running, $allRefunds, $count, $treatment, $gasto, $other);
            $out[$r['fingerprint']] = $this->withManual($r, $res, $target);
            $running += Money::cents($out[$r['fingerprint']]['manual']['applied'] ?? $res['applied']);
        }

        return $out;
    }

    /**
     * Decisión automática para UNA devolución con requisición ERP única ($running = lo ya
     * aplicado antes de ella, al centavo).
     */
    private function decideErp(string $folio, array $r, array $e, array $target, int $running, int $allRefunds, int $count, ?string $treatment, int $gasto, string $other): array
    {
        $fmt = fn (int $cents) => '$'.number_format($cents / 100, 2);
        $abono = Money::cents($r['abono']);
        $evidence = [
            'gasto_erp' => Money::str2($e['amount']), 'total_items' => $e['total_items'], 'ajuste_neto' => $e['ajuste_neto'],
            'desglose' => $e['breakdown_source'] ?? null, 'devoluciones_folio' => $count, 'suma_devoluciones' => Money::str2($allRefunds / 100),
            'aplicado_antes' => Money::str2($running / 100), 'periodo_gasto' => $e['period_code'] ?? null, 'gasto_en_periodo' => (bool) ($e['in_period'] ?? true),
        ];

        if ($e['total_items'] === null || $e['ajuste_neto'] === null) {
            return $this->review('sin_desglose', $treatment,
                "La requisición {$folio} del ERP no trae «Total items req.» ni «Ajuste neto» (carga anterior y archivo no disponible): no se sabe si el ERP ya descontó la devolución. Vuelva a cargar el ERP del periodo o confirme.", $target, $evidence);
        }
        $ajuste = Money::cents($e['ajuste_neto']);
        if ($ajuste < 0) {
            return $allRefunds <= -$ajuste
                ? $this->result(A::INFORMATIVA, 'erp_neteado', T::CONCILIADO_ERP, null, '0.00',
                    "El ERP ya descontó la devolución (Ajuste neto {$fmt($ajuste)} sobre {$fmt(Money::cents($e['total_items']))}; gasto final {$fmt($gasto)}): conciliada e informativa, ajuste \$0. No es ingreso.", null, $target, $evidence)
                : $this->review('ajuste_erp_distinto', null,
                    "El ERP descontó {$fmt(-$ajuste)} (Ajuste neto) y las devoluciones del folio {$folio} suman {$fmt($allRefunds)}: falta saber si la diferencia ya está descontada.", $target, $evidence);
        }
        if ($ajuste > 0) {
            return $this->review('ajuste_erp_distinto', null,
                "El ERP tiene un ajuste neto POSITIVO de {$fmt($ajuste)} en {$folio}: no se sabe si incluye la devolución.", $target, $evidence);
        }
        if ($treatment === null || ! T::affectsStatement($treatment) || $treatment === T::INGRESO_NO_OPERATIVO) {
            return $this->review('gasto_no_reconocido', $e['er_suggested'] ?? null,
                "La requisición {$folio} no está reconocida en el ER (".($treatment ? T::label($treatment) : 'sin clasificar').'): primero clasifique el gasto.', $target, $evidence);
        }
        if ($e['locked'] ?? false) {
            return $this->review('periodo_aprobado', $treatment,
                "El gasto {$folio} está en el periodo aprobado ".($e['period_code'] ?? '—').': la versión aprobada no se modifica. Confirme reducirlo en ESTE periodo como ajuste documentado.', $target, $evidence);
        }
        if (! ($e['in_period'] ?? true) && config('estado_resultados.devoluciones.otro_periodo', 'aplicar') === 'revision') {
            return $this->review('gasto_otro_periodo', $treatment,
                "El gasto {$folio} es del periodo ".($e['period_code'] ?? '—').': confirme reducirlo en el periodo de la devolución (ajuste de periodo anterior).', $target, $evidence);
        }
        if ($running + $abono > $gasto) {
            return $this->review('acumulado_excede', null,
                "Las devoluciones del folio {$folio} suman ".$fmt($running + $abono)." y el gasto ERP es {$fmt($gasto)}: el acumulado supera el gasto.", $target, $evidence);
        }
        $scenario = match (true) {
            $count > 1 => 'varias_devoluciones',
            $abono === $gasto => 'devolucion_total',
            default => 'erp_bruto',
        };

        return $this->result(A::APLICADA, $scenario, $treatment, null, Money::str2($abono / 100),
            "El ERP registra el gasto bruto ({$fmt($gasto)}, Ajuste neto \$0): la devolución lo reduce una sola vez en el ER a ".$fmt($gasto - $running - $abono).' (requisición '.$folio.', '.T::label($treatment).'). No es ingreso.'.$other,
            null, $target, $evidence + ['gasto_neto' => Money::str2(($gasto - $running - $abono) / 100)]);
    }

    /**
     * Sin requisición ERP: un cargo bancario único con el mismo folio es el gasto (reduce esa
     * línea, vía el procesador); si no hay ⇒ «sin gasto»; si hay varios ⇒ revisión.
     */
    private function withoutErp(string $folio, array $group, array $bank, array $prior): array
    {
        $out = [];
        if (count($bank) !== 1) {
            foreach ($group as $r) {
                $out[$r['fingerprint']] = $this->withManual($r, $bank === []
                    ? $this->review('sin_gasto', T::RECUPERABLE, "No hay requisición con el folio {$folio} en el ERP (ningún periodo) ni un cargo bancario con ese folio: no hay gasto que reducir.", null)
                    : $this->review('varios_candidatos', null, "El folio {$folio} coincide con ".count($bank).' cargos bancarios: indique cuál reduce.', null), null);
            }

            return $out;
        }
        $cargo = $bank[0];
        $target = ['type' => 'banco', 'fingerprint' => $cargo['fingerprint'], 'amount' => Money::str2($cargo['amount']), 'universe' => null, 'branch' => null,
            'erp_id' => null, 'period_id' => null, 'period_code' => null, 'in_period' => true, 'folio' => null];
        $running = array_sum(array_map(fn ($p) => $p['status'] === A::APLICADA ? Money::cents($p['applied_amount']) : 0, $prior));
        foreach ($group as $r) {
            $abono = Money::cents($r['abono']);
            $res = $running + $abono > Money::cents($cargo['amount'])
                ? $this->review('acumulado_excede', null, "Las devoluciones del folio {$folio} superan el cargo bancario vinculado.", $target)
                : $this->result(A::APLICADA, 'banco', null, null, Money::str2($abono / 100),
                    "Devolución del cargo bancario con el mismo folio ({$folio}): reduce la misma línea de ese gasto una sola vez. No es ingreso.", null, $target);
            $out[$r['fingerprint']] = $this->withManual($r, $res, $target);
            $running += Money::cents($out[$r['fingerprint']]['manual']['applied'] ?? $res['applied']);
        }

        return $out;
    }

    /**
     * Requisiciones distintas: la misma requisición importada en dos cargas (mismo folio, importe y
     * fechas) cuenta una vez; se prefiere la del periodo.
     *
     * @param  list<array>  $rows  filas ERP con el folio
     * @return list<array>
     */
    private function uniqueRequisitions(array $rows): array
    {
        $unique = [];
        foreach ($rows as $e) {
            $key = Money::cents($e['amount']).'|'.($e['fecha_pago'] ?? '').'|'.($e['fecha_captura'] ?? '');
            if (! isset($unique[$key]) || (($e['in_period'] ?? false) && ! ($unique[$key]['in_period'] ?? false))) {
                $unique[$key] = $e;
            }
        }

        return array_values($unique);
    }

    /** Destino (requisición ERP) con lo necesario para la evidencia y el alcance por sucursal. */
    private function target(array $e): array
    {
        return [
            'type' => 'erp', 'fingerprint' => $e['fingerprint'], 'erp_id' => $e['id'] ?? null, 'amount' => Money::str2($e['amount']),
            'universe' => $e['universe'] ?? null, 'branch' => $e['branch_name'] ?? null, 'period_id' => $e['period_id'] ?? null,
            'period_code' => $e['period_code'] ?? null, 'in_period' => (bool) ($e['in_period'] ?? true), 'folio' => $e['folio'] ?? null,
        ];
    }

    /**
     * Agrega a la decisión automática la clasificación manual vigente de la devolución (si la
     * hay): ésa es la que cuenta para el registro y para el acumulado del folio. Reduce
     * (aplicada) si su tratamiento afecta el estado; si no, queda resuelta sin reducir.
     *
     * @param  array  $r  devolución (manual = tratamiento manual vigente o null)
     * @param  array  $auto  decisión automática
     * @param  array|null  $target  destino
     */
    private function withManual(array $r, array $auto, ?array $target): array
    {
        $t = $r['manual'] ?? null;
        if ($t === null || $t === T::PENDIENTE) {
            return $auto;
        }
        $reduces = T::affectsStatement($t) && $t !== T::INGRESO_NO_OPERATIVO;
        $auto['manual'] = ['origin' => 'manual'] + $this->result($reduces ? A::APLICADA : A::INFORMATIVA, 'manual', $t, null,
            $reduces ? Money::str2($r['abono']) : '0.00', 'Clasificada a mano: '.T::label($t).'.', null, $target, $auto['evidence'] ?? []);

        return $auto;
    }

    /** Resolución en revisión (no suma; explica qué dato falta). */
    private function review(string $scenario, ?string $suggested, string $missing, ?array $target, array $evidence = []): array
    {
        return $this->result(A::REVISION, $scenario, T::PENDIENTE, $suggested, '0.00',
            'Devolución de requisición en revisión: '.$missing.' No es ingreso.', $missing, $target, $evidence);
    }

    /** Forma común de la resolución. */
    private function result(string $status, string $scenario, ?string $treatment, ?string $suggested, string $applied, string $reason, ?string $missing, ?array $target, array $evidence = []): array
    {
        return [
            'status' => $status, 'scenario' => $scenario, 'treatment' => $treatment, 'suggested' => $suggested,
            'applied' => $applied, 'reason' => $reason, 'missing' => $missing, 'target' => $target,
            'evidence' => $evidence, 'origin' => 'auto',
        ];
    }
}
