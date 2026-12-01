<?php

use App\Models\EstadoResultados\EstadoResultadosCredit;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Export\ErFinancingSection;
use App\Services\EstadoResultados\Export\EstadoResultadosExcelExporter;
use App\Services\EstadoResultados\Export\EstadoResultadosPdfExporter;
use App\Services\EstadoResultados\FinancialExpenses\AmortizationUploadService;
use App\Services\EstadoResultados\FinancialExpenses\FinancialExpenseService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/**
 * 21 · PDF y Excel con las MISMAS cifras que el backend (FinancialExpenseService ⇒
 * ErFinancingSection ⇒ exportadores) para la parte financiera. Datos 100 % SINTÉTICOS
 * (tabla proporcional construida en memoria con las cifras de referencia del pedido).
 */
function erxLeromXlsx(): string
{
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet()->setTitle('Amortización');
    $ws->fromArray([['Tabla de amortización proporcional (prueba)'], ['Total pagado por nosotros', 1621620], ['Total del contrato', 2686026.6], ['Proporción aplicada', 0.6037244754]], null, 'A1');
    $ws->fromArray(['Pago', 'Fecha', 'Amortización Capital', 'Importe Comisión', 'IVA Comisión', 'Pago Total', 'Saldo Insoluto'], null, 'A6');
    $skip = ['2026-04-17', '2026-05-01', '2026-09-16', '2026-11-16'];
    $r = 7;
    $n = 0;
    for ($d = new DateTimeImmutable('2026-03-24'); $d <= new DateTimeImmutable('2026-12-04'); $d = $d->modify('+1 day')) {
        if ((int) $d->format('N') > 5 || in_array($d->format('Y-m-d'), $skip, true)) {
            continue;
        }
        $n++;
        $ws->fromArray([$n, ExcelDate::PHPToExcel(new DateTime($d->format('Y-m-d'))), 8332.41, 583.27, 93.32, 9009, 9009 * (180 - $n)], null, 'A'.$r++, true);
    }
    $dir = storage_path('framework/testing/er');
    is_dir($dir) || mkdir($dir, 0775, true);
    $path = $dir.'/'.uniqid('erx_lerom_', true).'.xlsx';
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
}

function erxPeriod(): Period
{
    $p = F::period('2026-03-30', '2026-04-26');
    F::fakeRadiographyByPeriod([$p->id => ['CORDOBA' => [
        'interes_recuperado' => 1000000.00, 'gastos_operativos' => 400000.00, 'gastos_detalle' => ['Renta Oficina' => 400000.00], 'nomina_total' => 200000.00,
    ]]]);
    foreach (array_keys(AdjustmentService::CONCEPTS) as $concept) {
        if (! in_array($concept, ['intereses_lerom', 'comisiones_financieras'], true)) {
            app(AdjustmentService::class)->save($p, 'CONSOLIDADO', $concept, AdjustmentService::CONFIRMADO_CERO, null, 'prueba', null);
        }
    }

    return $p;
}

it('21) la hoja «Financiamientos» y el PDF muestran exactamente las cifras del backend: pagado conciliado, cobertura de fondos, costo programado/pagado/reconocido y política', function () {
    foreach (['CORDOBA', 'ATLIXCO', 'CORPORATIVO'] as $b) {
        F::branch($b);
    }
    app(AmortizationUploadService::class)->importPath(EstadoResultadosCredit::query()->where('key', 'lerom')->firstOrFail(), erxLeromXlsx(), 'proporcional.xlsx', null);
    $p = erxPeriod();
    G::import($p, F::adminXlsx([
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'CORDOBA'],
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'ATLIXCO'],
        ['2026-04-06', 45045.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],
    ]));
    app(EstadoResultadosProcessor::class)->process($p);

    $dataset = app(EstadoResultadosDatasetBuilder::class)->build($p);
    $panel = app(FinancialExpenseService::class)->panel($p);
    $s = $panel['summary'];
    $lerom = collect($panel['credits'])->firstWhere('credit.key', 'lerom');
    expect($s)->toMatchArray(['paid_reconciled' => '45045.00', 'funds_coverage' => '45045.00', 'contributions_total' => '8190.00',
        'commission_recognized' => '11082.13', 'commission_paid' => '2916.35', 'ebt_effect' => '-11082.13', 'preliminary' => true]);

    // Sección compartida: mismo payload que el panel (no recalcula nada).
    $fin = app(ErFinancingSection::class)->build($dataset);
    $c = collect($fin['credits'])->firstWhere('key', 'lerom');
    expect($fin['summary'])->toBe($s)
        ->and($c['settlement'])->toBe($lerom['settlement'])
        ->and($c['policy_label'])->toBe('Comisión: Devengo por calendario · Pendiente de aprobar')
        ->and($c['document']['kind'])->toBe('proporcional')
        ->and($fin['preliminary'])->toBeTrue();

    // Excel.
    $dir = storage_path('framework/testing/er');
    $path = $dir.'/erx_'.uniqid().'.xlsx';
    app(EstadoResultadosExcelExporter::class)->export($dataset, $path);
    $ws = IOFactory::load($path)->getSheetByName('Financiamientos');
    expect($ws->getCell('G7')->getValue())->toBe((float) $s['ebt_effect'])
        ->and($ws->getCell('E7')->getValue())->toBe((float) $s['commission_recognized'])
        ->and($ws->getCell('B10')->getValue())->toContain('LEROM')
        ->and($ws->getCell('F9')->getValue())->toBe('CUOTAS PAGADAS (BANCO)')
        ->and($ws->getCell('F10')->getValue())->toBe($lerom['creditor_payments']['totals']['paid_count'])
        ->and($ws->getCell('G10')->getValue())->toBe((float) $lerom['application']['expected'])
        ->and($ws->getCell('H10')->getValue())->toBe((float) $lerom['application']['applied'])
        ->and($ws->getCell('K10')->getValue())->toBe((float) $lerom['recognized']['commission'])
        ->and($ws->getCell('M10')->getValue())->toBe((float) $lerom['settlement']['paid_reconciled']);
    // Tabla «Costo financiero por crédito»: la fila de la comisión LEROM con programado/pagado/reconocido/pendiente.
    $rows = $ws->toArray(null, true, false, true);
    $commissionRow = collect($rows)->first(fn ($r) => str_contains((string) ($r['B'] ?? ''), 'LEROM') && ($r['C'] ?? null) === 'Comisión financiera');
    $d = $lerom['recognized']['detail']['commission'];
    expect($commissionRow)->not->toBeNull()
        ->and($commissionRow['E'])->toBe('Pendiente de aprobar')
        ->and((float) $commissionRow['F'])->toBe((float) $d['scheduled'])
        ->and((float) $commissionRow['G'])->toBe((float) $d['paid'])
        ->and((float) $commissionRow['H'])->toBe((float) $lerom['recognized']['commission'])
        ->and((float) $commissionRow['I'])->toBe((float) $d['pending'])
        ->and($commissionRow['K'])->toBe('Sí');
    @unlink($path);

    // PDF (HTML del mismo dataset): mismas cifras y marca de preliminar.
    $html = app(EstadoResultadosPdfExporter::class)->html($dataset);
    $fmt = fn ($v) => number_format((float) $v, 2);
    expect($html)->toContain('Pagado conciliado')
        ->toContain($fmt($s['paid_reconciled']))
        ->toContain($fmt($s['commission_recognized']))
        ->toContain($fmt($s['commission_scheduled']))
        ->toContain('Preliminar')
        ->toContain('Comisión: Devengo por calendario · Pendiente de aprobar')
        ->toContain(ErFinancingSection::POLICY_NOTE);

    // El EBT del dataset (lo que exportan las hojas del ER) baja exactamente el costo reconocido.
    expect(bcsub($dataset['results']['ebit'], $dataset['results']['ebt'], 2))->toBe('11082.13');
});
