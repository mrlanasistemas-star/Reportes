<?php

namespace App\Services\Expenses;

use App\Services\OpexClassificationService;
use App\Services\Radiography\BranchRadiographyCalculator;
use App\Support\OpexProration;
use Illuminate\Support\Facades\DB;

/**
 * Prorrateo del OPEX de oficina entre la plantilla de cada sucursal (17-dic-2026).
 *
 * Fuente ÚNICA del gasto por persona: Rentabilidad individual, API, Pareto, tabla de
 * gestores y reporte por colaborador (web, Excel, PDF) llaman aquí; nadie suma por su cuenta.
 *
 * - OPEX de la sucursal = el mismo del reporte (BranchRadiographyCalculator).
 * - Se reparte en PARTES IGUALES entre la plantilla activa del periodo en esa sucursal
 *   (period_employee_rosters, is_active_for_period): gestores, coordinadora, subgerente y
 *   gerente. Sin plantilla, el monto se queda en la sucursal («sin personal»).
 * - Del ERP sólo se reparte lo de oficina (OpexProration::erpIsProrrateable); el resto se
 *   queda en la sucursal.
 * - Aparte, el gasto real de la persona que no es OPEX (motos, cascos, finiquito, gastos
 *   médicos) se le carga directo, SÓLO desde el Excel de caja: el PDF trae como «empleado»
 *   a la coordinadora que capturó, nunca al beneficiario.
 * - Invariante: Σ repartido + Σ sin personal + Σ no prorrateable = OPEX de sucursales.
 */
class OpexProrationService
{
    /** @var array<string, array> */
    private array $cache = [];

    public function __construct(
        private readonly BranchRadiographyCalculator $calculator,
        private readonly OpexClassificationService $classifier,
    ) {}

    /**
     * @param  int[]  $dataIds  Periodos de datos (el mensual y sus semanas).
     * @return array{branches: array<string, array>, by_employee: array<int, array>, totals: array<string, mixed>}
     */
    public function forDataIds(array $dataIds): array
    {
        $dataIds = array_values(array_unique(array_map('intval', $dataIds)));
        sort($dataIds);
        $key = implode(',', $dataIds);

        return $this->cache[$key] ??= $this->compute($dataIds);
    }

    /**
     * Parte de una persona (o identidad con varios employee_id) y su detalle.
     *
     * @param  int[]  $employeeIds
     * @return array{amount: float, items: list<array{concept: string, category: string, amount: float, fuente: string, branch: string, headcount: int, pool: float}>}
     */
    public function shareFor(array $dataIds, array $employeeIds): array
    {
        $p = $this->forDataIds($dataIds);
        $amount = 0.0;
        $items = [];
        foreach (array_unique(array_map('intval', $employeeIds)) as $id) {
            $s = $p['by_employee'][$id] ?? null;
            if (! $s) {
                continue;
            }
            $amount += $s['amount'];
            // Concepto por concepto (renta, luz, recargas…): cada uno ÷ plantilla. Los
            // conceptos suman exacto la parte de la persona (el centavo va al mayor).
            foreach ($s['conceptos'] as $label => $c) {
                $items[] = [
                    'concept' => sprintf('%s · $%s ÷ %d personas', $label, number_format($c['total'], 2), $s['headcount']),
                    'category' => 'OPEX de oficina '.$s['branch'].' (prorrateado)',
                    'amount' => $c['parte'],
                    'fuente' => 'prorrateo',
                    'branch' => $s['branch'],
                    'headcount' => $s['headcount'],
                    'pool' => $c['total'],
                ];
            }
        }

        return ['amount' => round($amount, 2), 'items' => $items];
    }

    /**
     * Gasto real de la persona que no es OPEX (motos, cascos, finiquito, médicos), cargado
     * directo. Sólo del Excel de caja (beneficiario real), nunca del PDF ni del ERP.
     *
     * @param  int[]  $employeeIds
     * @return list<array{employee_id: int, concept: string, category: string, amount: float, fuente: string}>
     */
    public function directItems(array $dataIds, array $employeeIds): array
    {
        if ($employeeIds === [] || $dataIds === []) {
            return [];
        }
        $excel = DB::table('data_sources')->where('code', 'gastos_lendus_excel')->value('id');
        if (! $excel) {
            return [];
        }
        $items = [];
        DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'ru.id', '=', 'e.report_upload_id')
            ->whereIn('e.period_id', $dataIds)
            ->where('ru.data_source_id', $excel)
            ->whereIn('e.employee_id', $employeeIds)
            ->selectRaw("e.employee_id, COALESCE(e.concept, 'Sin concepto') as concept, COALESCE(e.category, 'Sin categoría') as category, SUM(COALESCE(NULLIF(e.paid_amount,0), e.amount)) as total")
            ->groupBy('e.employee_id', 'e.concept', 'e.category')
            ->orderByDesc('total')
            ->get()
            ->each(function ($r) use (&$items) {
                $c = $this->classifier->classify($r->category, $r->concept, OpexClassificationService::SOURCE_LENDUS);
                if ($c['type'] !== OpexClassificationService::TYPE_NOMINA_EMPLEADO || ! $c['eligible_for_attribution']) {
                    return;
                }
                $items[] = ['employee_id' => (int) $r->employee_id, 'concept' => (string) $r->concept, 'category' => (string) $r->category, 'amount' => round((float) $r->total, 2), 'fuente' => 'automatico'];
            });

        return $items;
    }

    /**
     * Parte de una persona en cada concepto (total ÷ plantilla), ajustada al centavo para
     * que la suma sea exactamente su parte del total.
     *
     * @param  array<string, float>  $conceptos
     * @return array<string, array{total: float, parte: float}>
     */
    private function conceptShares(array $conceptos, int $headcount, float $amount): array
    {
        if ($headcount < 1 || $conceptos === []) {
            return [];
        }
        $out = [];
        foreach ($conceptos as $label => $total) {
            $out[$label] = ['total' => $total, 'parte' => round($total / $headcount, 2)];
        }
        $diff = round($amount - array_sum(array_column($out, 'parte')), 2);
        if (abs($diff) >= 0.005) {
            $first = array_key_first($out);
            $out[$first]['parte'] = round($out[$first]['parte'] + $diff, 2);
        }

        return $out;
    }

    private function compute(array $dataIds): array
    {
        $opex = $dataIds === [] ? [] : $this->calculator->opexByBranchForProration($dataIds);
        $operative = $this->calculator->buildBranchMap()['operative'];

        // Plantilla del periodo por sucursal real (una persona cuenta una vez por sucursal).
        $people = [];
        if ($dataIds !== []) {
            DB::table('period_employee_rosters')
                ->whereIn('period_id', $dataIds)
                ->where('is_active_for_period', true)
                ->whereNotNull('branch_id')
                ->orderBy('employee_id')
                ->get(['employee_id', 'branch_id'])
                ->each(function ($r) use (&$people, $operative) {
                    $suc = $operative[(int) $r->branch_id] ?? null;
                    if ($suc !== null) {
                        $people[$suc][(int) $r->employee_id] = true;
                    }
                });
        }

        // Una persona en dos sucursales el mismo periodo: cuenta sólo en la primera (orden alfabético).
        ksort($people);
        $seen = [];
        foreach ($people as $suc => $ids) {
            foreach (array_keys($ids) as $id) {
                if (isset($seen[$id])) {
                    unset($people[$suc][$id]);
                }
                $seen[$id] = true;
            }
        }

        $branches = [];
        $byEmployee = [];
        $t = ['opex' => 0.0, 'prorrateable' => 0.0, 'repartido' => 0.0, 'no_prorrateable' => 0.0, 'sin_personal' => 0.0, 'headcount' => 0];
        foreach ($opex as $suc => $o) {
            $pool = round($o['opex'] - $o['no_prorrateable'], 2);
            $ids = array_keys($people[$suc] ?? []);
            $shares = OpexProration::split($pool, $ids);
            $repartido = round(array_sum($shares), 2);
            $sinPersonal = $ids === [] ? $pool : 0.0;

            $branches[$suc] = [
                'opex' => $o['opex'],
                'no_prorrateable' => $o['no_prorrateable'],
                'no_prorrateable_detalle' => array_map(fn ($v) => round((float) $v, 2), $o['no_prorrateable_detalle']),
                'prorrateable' => $pool,
                'headcount' => count($ids),
                'por_persona' => $ids === [] ? 0.0 : round($pool / count($ids), 2),
                'repartido' => $repartido,
                'sin_personal' => $sinPersonal,
                'cuadra' => abs($repartido + $sinPersonal + $o['no_prorrateable'] - $o['opex']) < 0.005,
                'people' => $shares,
            ];
            // Conceptos repartibles = detalle de la sucursal − lo que se queda (ERP no de oficina).
            $conceptos = [];
            foreach ($o['detalle'] as $label => $v) {
                $neto = round((float) $v - (float) ($o['no_prorrateable_detalle'][$label] ?? 0.0), 2);
                if (abs($neto) >= 0.005) {
                    $conceptos[$label] = $neto;
                }
            }
            arsort($conceptos);
            foreach ($shares as $id => $amount) {
                $byEmployee[$id] = ['branch' => $suc, 'amount' => $amount, 'headcount' => count($ids), 'pool' => $pool,
                    'conceptos' => $this->conceptShares($conceptos, count($ids), $amount)];
            }

            $t['opex'] += $o['opex'];
            $t['prorrateable'] += $pool;
            $t['repartido'] += $repartido;
            $t['no_prorrateable'] += $o['no_prorrateable'];
            $t['sin_personal'] += $sinPersonal;
            $t['headcount'] += count($ids);
        }
        $t = array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $t);
        $t['cuadra'] = abs($t['repartido'] + $t['sin_personal'] + $t['no_prorrateable'] - $t['opex']) < 0.01;

        return ['branches' => $branches, 'by_employee' => $byEmployee, 'totals' => $t];
    }
}
