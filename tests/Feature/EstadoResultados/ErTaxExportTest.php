<?php

use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Export\ErTaxSection;
use App\Services\EstadoResultados\Export\EstadoResultadosExcelExporter;
use App\Services\EstadoResultados\Export\EstadoResultadosPdfExporter;
use App\Services\EstadoResultados\Taxes\TaxImportService;
use App\Services\EstadoResultados\Taxes\TaxService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;

/**
 * Prueba 21 (parte fiscal): la hoja «Impuestos» del Excel y el resumen fiscal del PDF muestran
 * EXACTAMENTE el bloque `taxes` del dataset (el de la web). Datos 100 % SINTÉTICOS.
 */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
});

function erTaxExpPeriod(): Period
{
    $p = F::period('2026-09-01', '2026-09-28');
    F::fakeRadiographyByPeriod([$p->id => ['CORDOBA' => [
        'interes_recuperado' => 1000000.00, 'gastos_operativos' => 400000.00, 'gastos_detalle' => ['Renta Oficina' => 400000.00], 'nomina_total' => 200000.00,
    ]]]);
    foreach (array_keys(AdjustmentService::CONCEPTS) as $concept) {
        if ($concept !== 'isr') {
            app(AdjustmentService::class)->save($p, 'CONSOLIDADO', $concept, AdjustmentService::CONFIRMADO_CERO, null, 'prueba', null);
        }
    }
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet()->setTitle('RESUMEN');
    $ws->fromArray(['MES', 'IMPUESTO', 'FECHA DE PAGO', 'IMPUESTO PAGADO', 'ACTUALIZACIÓN', 'RECARGOS', 'TOTAL PAGADO'], null, 'A1');
    $d = fn ($s) => Date::PHPToExcel(new DateTime($s));
    $ws->fromArray([
        [$d('2026-09-03'), 'RETENCIÓN IVA', $d('2026-09-03'), 1000, 0, 20, 1020],
        [$d('2026-09-03'), 'RETENCIÓN ISR ARRENDAMIENTO', $d('2026-09-03'), 800, 4, 16, 820],
        [$d('2026-09-17'), 'ISR PROPIO PAGO PROVISIONAL', $d('2026-09-17'), 5000, 50, 100, 5150],
    ], null, 'A2');
    $dir = storage_path('framework/testing/er');
    is_dir($dir) || mkdir($dir, 0775, true);
    $path = $dir.'/'.uniqid('impuestos_exp_', true).'.xlsx';
    (new Xlsx($book))->save($path);
    $svc = app(TaxImportService::class);
    $prev = $svc->preview($p, $path, 'impuestos.xlsx');
    $svc->confirm($p, $prev['token'], 'sustituir', 'impuestos.xlsx', null, null);
    app(TaxService::class)->flush();

    return $p;
}

it('21 · la hoja «Impuestos» del Excel trae las mismas cifras que el bloque fiscal del dataset (web)', function () {
    config(['estado_resultados.impuestos.isr_criterio_aprobado' => true]);
    $p = erTaxExpPeriod();
    $d = app(EstadoResultadosDatasetBuilder::class)->build($p);
    $t = $d['taxes'];
    $path = storage_path('framework/testing/er/tax_'.uniqid().'.xlsx');
    app(EstadoResultadosExcelExporter::class)->export($d, $path);
    $ws = IOFactory::load($path)->getSheetByName(ErTaxSection::TITLE);

    expect($ws)->not->toBeNull();
    $values = [];
    foreach ($ws->getRowIterator() as $row) {
        $r = $row->getRowIndex();
        $label = (string) $ws->getCell('B'.$r)->getValue();
        if ($label !== '') {
            $values[$label] = $ws->getCell('E'.$r)->getValue();
        }
    }
    expect($values['Total de pagos fiscales'])->toBe((float) $t['kpis']['total_paid'])
        ->and($values['Total de pagos fiscales'])->toBe(6990.0)
        ->and($values['ISR propio reconocido'])->toBe((float) $t['isr']['recognized'])
        ->and($values['ISR propio reconocido'])->toBe(5000.0)
        ->and((float) $d['results']['isr'])->toBe(5000.0)
        ->and($values['Retenciones enteradas (ISR + IVA)'])->toBe((float) $t['kpis']['retenciones'])
        ->and($values['Actualizaciones'])->toBe((float) $t['kpis']['actualizaciones'])
        ->and($values['Recargos'])->toBe((float) $t['kpis']['recargos']);
    // Detalle: un renglón por pago del periodo, importe total igual al del dataset.
    $concepts = [];
    foreach ($ws->getRowIterator() as $row) {
        $c = (string) $ws->getCell('C'.$row->getRowIndex())->getValue();
        if (in_array($c, array_column($t['rows'], 'concept'), true)) {
            $concepts[$c] = $ws->getCell('J'.$row->getRowIndex())->getValue();
        }
    }
    expect($concepts)->toHaveCount(3)
        ->and(array_sum($concepts))->toBe((float) $t['totals']['total']);

    // Sucursal: sin hoja de impuestos.
    $path2 = storage_path('framework/testing/er/tax_suc_'.uniqid().'.xlsx');
    app(EstadoResultadosExcelExporter::class)->export(app(EstadoResultadosDatasetBuilder::class)->build($p, 'CORDOBA'), $path2);
    expect(IOFactory::load($path2)->getSheetByName(ErTaxSection::TITLE))->toBeNull();
});

it('21 · el PDF trae el resumen fiscal con las cifras del dataset; ISR pendiente se rotula «Pendiente», nunca $0.00', function () {
    $p = erTaxExpPeriod();
    $d = app(EstadoResultadosDatasetBuilder::class)->build($p);
    $html = app(EstadoResultadosPdfExporter::class)->html($d);

    expect($html)->toContain('id="impuestos"')
        ->and($html)->toContain('Total de pagos fiscales')
        ->and($html)->toContain('$6,990.00')
        ->and($html)->toContain('$1,800.00')        // retenciones
        ->and($html)->toContain('Pendiente de aprobar')
        ->and($d['taxes']['isr']['recognized'])->toBeNull()
        ->and($d['results']['isr'])->toBeNull();

    // Snapshot anterior al importador (sin bloque `taxes`): aviso, no cifras inventadas.
    unset($d['taxes']);
    expect(app(ErTaxSection::class)->build($d))->toBe(['legacy' => true, 'note' => ErTaxSection::LEGACY_NOTE]);
});
