<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Services\EstadoResultados\Control\ConciliationIndicators;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment as T;
use Brick\Math\BigDecimal;

/**
 * «Conciliación de devoluciones» del dataset (01-dic-2026): la MISMA fuente para web, Excel y PDF.
 *
 * Por devolución: folio, sucursal, importe, estado efectivo (aplicada / ya en ERP / en revisión /
 * fuera del ER), escenario, lo que reduce, gasto ERP bruto, ajuste del ERP, gasto neto y el dato
 * que falta. Cuadre por requisición: gasto bruto − devoluciones no consideradas por el ERP =
 * gasto neto (nunca negativo; una devolución nunca es ingreso).
 */
final class RefundConciliation
{
    /** Escenario ⇒ etiqueta corta en español. */
    public const SCENARIOS = [
        'erp_neteado' => 'ERP ya neto (informativa)',
        'erp_bruto' => 'ERP bruto: reduce el gasto',
        'devolucion_total' => 'Devolución total',
        'varias_devoluciones' => 'Varias devoluciones del folio',
        'banco' => 'Reduce el cargo bancario del folio',
        'manual' => 'Clasificada a mano',
        'sin_folio' => 'Sin folio',
        'sin_gasto' => 'Folio sin gasto',
        'varios_candidatos' => 'Varios gastos con el folio',
        'sin_desglose' => 'ERP sin desglose',
        'ajuste_erp_distinto' => 'Ajuste del ERP distinto',
        'acumulado_excede' => 'Devoluciones > gasto',
        'periodo_aprobado' => 'Gasto en periodo aprobado',
        'gasto_no_reconocido' => 'Gasto no reconocido',
        'gasto_otro_periodo' => 'Gasto de otro periodo',
    ];

    /** Estado efectivo ⇒ etiqueta. */
    public const STATES = [
        'aplicada' => 'Aplicada',
        'erp' => 'Ya en ERP',
        'ambigua' => 'En revisión',
        'fuera' => 'Fuera del ER',
    ];

    /**
     * @param  list<array>  $items  items internos del dataset (con impact y refund)
     * @return array<string, mixed>
     */
    public static function summary(array $items): array
    {
        $rows = [];
        $totals = array_fill_keys(['identificadas', 'aplicadas', 'en_erp', 'ambiguas', 'fuera'], ['count' => 0, 'amount' => BigDecimal::zero()]);
        $map = ['aplicada' => 'aplicadas', 'erp' => 'en_erp', 'ambigua' => 'ambiguas', 'fuera' => 'fuera'];
        $suggested = [];
        $byFolio = [];
        foreach ($items as $i) {
            $state = ConciliationIndicators::refundState($i);
            if ($state === null) {
                continue;
            }
            $abono = Money::of($i['abono']);
            $ref = $i['refund'] ?? null;
            $ev = (array) ($ref['evidence'] ?? []);
            $reduces = $state === 'aplicada' ? Money::of($i['impact']['amount'])->abs() : BigDecimal::zero();
            $totals['identificadas']['count']++;
            $totals['identificadas']['amount'] = $totals['identificadas']['amount']->plus($abono);
            $totals[$map[$state]]['count']++;
            $totals[$map[$state]]['amount'] = $totals[$map[$state]]['amount']->plus($state === 'aplicada' ? $reduces : $abono);
            if ($state === 'ambigua' && ($i['suggested_treatment'] ?? null) && T::isAssignable($i['suggested_treatment'])) {
                $suggested[] = $i['fingerprint'];
            }
            $scenario = $i['override'] ? 'manual' : ($ref['scenario'] ?? null);
            $rows[] = [
                'fingerprint' => $i['fingerprint'],
                'date' => $i['date'],
                'account' => $i['account_label'] ?? $i['account_slot'],
                'source_row' => $i['source_row'],
                'folio' => $i['folio'],
                'branch' => $i['branch_name'] ?? $i['sucursal_raw'],
                'amount' => Money::str2($abono),
                'state' => $state,
                'state_label' => self::STATES[$state],
                'scenario' => $scenario,
                'scenario_label' => $scenario ? (self::SCENARIOS[$scenario] ?? $scenario) : null,
                'origin' => $i['override'] ? 'manual' : ($ref['origin'] ?? 'auto'),
                'reduces' => Money::str2($reduces),
                'treatment_label' => T::label($i['treatment']),
                'suggested_label' => ($i['suggested_treatment'] ?? null) ? T::label($i['suggested_treatment']) : null,
                'gasto_erp' => $ref['target_amount'] ?? null,
                'ajuste_neto' => $ev['ajuste_neto'] ?? null,
                'total_items' => $ev['total_items'] ?? null,
                'target_period' => $ev['periodo_gasto'] ?? null,
                'missing' => $state === 'ambigua' ? ($ref['missing'] ?? $i['rule_reason']) : null,
            ];
            // Cuadre por requisición ERP (gasto bruto − devoluciones no consideradas = neto).
            if (($ref['target_type'] ?? null) === 'erp' && $ref['target_fingerprint']) {
                $k = $ref['target_fingerprint'];
                $byFolio[$k] ??= ['folio' => $ref['folio'] ?? $i['folio'], 'branch' => $ref['target_branch'], 'bruto' => Money::of($ref['target_amount'] ?? 0),
                    'antes' => Money::of($ev['aplicado_antes'] ?? 0), 'aplicadas' => BigDecimal::zero(), 'en_erp' => BigDecimal::zero(), 'count' => 0];
                $byFolio[$k]['count']++;
                if ($state === 'aplicada') {
                    $byFolio[$k]['aplicadas'] = $byFolio[$k]['aplicadas']->plus($reduces);
                } elseif ($state === 'erp') {
                    $byFolio[$k]['en_erp'] = $byFolio[$k]['en_erp']->plus($abono);
                }
                // Lo aplicado en OTROS periodos: el mínimo «aplicado antes» del folio en este periodo.
                $antes = Money::of($ev['aplicado_antes'] ?? 0);
                if ($antes->isLessThan($byFolio[$k]['antes'])) {
                    $byFolio[$k]['antes'] = $antes;
                }
            }
        }

        $cuadre = [];
        $bruto = BigDecimal::zero();
        $noConsideradas = BigDecimal::zero();
        foreach ($byFolio as $f) {
            $neto = $f['bruto']->minus($f['antes'])->minus($f['aplicadas']);
            $bruto = $bruto->plus($f['bruto']);
            $noConsideradas = $noConsideradas->plus($f['antes'])->plus($f['aplicadas']);
            $cuadre[] = [
                'folio' => $f['folio'], 'branch' => $f['branch'], 'devoluciones' => $f['count'],
                'gasto_bruto' => Money::str2($f['bruto']), 'aplicado_otros_periodos' => Money::str2($f['antes']),
                'aplicadas' => Money::str2($f['aplicadas']), 'ya_en_erp' => Money::str2($f['en_erp']),
                'gasto_neto' => Money::str2($neto), 'ok' => ! $neto->isNegative(),
            ];
        }
        usort($rows, fn ($a, $b) => [$a['date'], $a['folio'] ?? ''] <=> [$b['date'], $b['folio'] ?? '']);
        $neto = $bruto->minus($noConsideradas);

        return [
            'rows' => $rows,
            'totals' => array_map(fn ($t) => ['count' => $t['count'], 'amount' => Money::str2($t['amount'])], $totals),
            'reduccion' => Money::str2($totals['aplicadas']['amount']),
            'cuadre' => [
                'rows' => $cuadre,
                'gasto_bruto' => Money::str2($bruto),
                'devoluciones_no_consideradas' => Money::str2($noConsideradas),
                'gasto_neto' => Money::str2($neto),
                'ok' => ! $neto->isNegative() && collect($cuadre)->every(fn ($c) => $c['ok']),
            ],
            'suggested_fingerprints' => $suggested,
            'ingreso' => '0.00', // una devolución nunca es ingreso
        ];
    }
}
