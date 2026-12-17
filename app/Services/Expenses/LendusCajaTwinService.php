<?php

namespace App\Services\Expenses;

use Illuminate\Support\Facades\DB;

/**
 * Empareja la caja de Lendus: cada renglón del Excel de gastos con su gemelo del PDF.
 *
 * Son las MISMAS transacciones exportadas dos veces. Regla (17-dic-2026):
 * - El PDF manda en la SUCURSAL (el Excel no trae esa columna): el renglón del Excel toma
 *   la sucursal de su gemelo.
 * - El Excel manda en concepto, categoría y observación: el reporte clasifica el renglón
 *   del PDF con la clasificación de su gemelo (BranchRadiographyCalculator lo lee vía
 *   twin_expense_id). Nada se borra ni se suma dos veces.
 *
 * Emparejamiento: misma fecha y monto con diferencia ≤ $0.50 (el PDF redondea a pesos,
 * el Excel trae centavos), el más cercano primero; los que quedan, con ±1 día. Uno a uno.
 * Idempotente: recalcula todos los vínculos de los periodos dados cada vez.
 */
class LendusCajaTwinService
{
    private const TOLERANCE = 0.50;

    /**
     * @param  int[]  $dataIds  Periodos donde viven los gastos.
     * @return array{pdf: int, excel: int, paired: int, excel_without_twin: int, pdf_without_twin: int}
     */
    public function pairForPeriods(array $dataIds): array
    {
        $pdfSource = DB::table('data_sources')->where('code', 'gastos_lendus')->value('id');
        $excelSource = DB::table('data_sources')->where('code', 'gastos_lendus_excel')->value('id');
        if (! $pdfSource || ! $excelSource || $dataIds === []) {
            return ['pdf' => 0, 'excel' => 0, 'paired' => 0, 'excel_without_twin' => 0, 'pdf_without_twin' => 0];
        }

        $rows = fn (int $source) => DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'ru.id', '=', 'e.report_upload_id')
            ->whereIn('e.period_id', $dataIds)
            ->where('ru.data_source_id', $source)
            ->orderBy('e.id')
            ->get(['e.id', 'e.amount', 'e.expense_date', 'e.branch_id']);

        $pdf = $rows((int) $pdfSource);
        $excel = $rows((int) $excelSource);

        $pdfByDate = [];
        foreach ($pdf as $r) {
            $pdfByDate[(string) $r->expense_date][] = $r;
        }

        $used = [];
        $pairs = [];   // excel id => pdf row
        foreach ([0, 1] as $dayWindow) {
            foreach ($excel as $x) {
                if (isset($pairs[$x->id]) || ! $x->expense_date) {
                    continue;
                }
                $dates = [(string) $x->expense_date];
                if ($dayWindow === 1) {
                    $d = new \DateTimeImmutable((string) $x->expense_date);
                    $dates = [$d->modify('-1 day')->format('Y-m-d'), $d->modify('+1 day')->format('Y-m-d')];
                }
                $best = null;
                $bestDiff = INF;
                foreach ($dates as $date) {
                    foreach ($pdfByDate[$date] ?? [] as $p) {
                        if (isset($used[$p->id])) {
                            continue;
                        }
                        $diff = abs((float) $p->amount - (float) $x->amount);
                        if ($diff <= self::TOLERANCE && $diff < $bestDiff) {
                            $best = $p;
                            $bestDiff = $diff;
                        }
                    }
                }
                if ($best) {
                    $pairs[$x->id] = $best;
                    $used[$best->id] = true;
                }
            }
        }

        DB::transaction(function () use ($pdf, $excel, $pairs) {
            $ids = array_merge($pdf->pluck('id')->all(), $excel->pluck('id')->all());
            foreach (array_chunk($ids, 1000) as $chunk) {
                DB::table('fact_expenses')->whereIn('id', $chunk)->update(['twin_expense_id' => null]);
            }
            foreach ($pairs as $excelId => $p) {
                DB::table('fact_expenses')->where('id', $p->id)->update(['twin_expense_id' => $excelId]);
                $update = ['twin_expense_id' => $p->id];
                if ($p->branch_id) {
                    $update['branch_id'] = $p->branch_id;   // la sucursal la da el PDF
                }
                DB::table('fact_expenses')->where('id', $excelId)->update($update);
            }
        });

        return [
            'pdf' => $pdf->count(),
            'excel' => $excel->count(),
            'paired' => count($pairs),
            'excel_without_twin' => $excel->count() - count($pairs),
            'pdf_without_twin' => $pdf->count() - count($pairs),
        ];
    }
}
