<?php

use App\Models\Expense;
use App\Models\ReportUpload;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Import\EstadoResultadosUploadService;
use App\Services\EstadoResultados\Support\Treatment as T;
use App\Services\Imports\GastosErpExcelImportService;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;

/**
 * Cómo viene el ERP (01-dic-2026): «Total final req.» = «Total items req.» + «Ajuste neto».
 * El importador de Radiografía sigue guardando el TOTAL FINAL como gasto (sin cambio) y, de forma
 * aditiva, el desglose; para cargas anteriores el ER lo lee del archivo original. Datos sintéticos.
 */
function rdErpXlsx(array $rows): string
{
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet();
    $ws->fromArray(['Reporte de requisiciones (sintético)'], null, 'A1');
    $ws->fromArray(['Folio', 'Estatus', 'Tipo', 'Corporativo', 'Sucursal', 'Código sucursal', 'Solicitante', 'Proveedor', 'RFC proveedor', 'Concepto', 'Observaciones',
        'Fecha de registro', 'Fecha de solicitud', 'Fecha de pago', 'Descripción', 'Cantidad', 'Precio unitario', 'Genera IVA', 'Subtotal ítem', 'IVA ítem', 'Total ítem',
        'Subtotal requisición', 'IVA requisición', 'Total items req.', 'Ajuste neto', 'Total final req.'], null, 'A3');
    $r = 4;
    foreach ($rows as [$folio, $items, $ajuste, $fecha]) {
        $ws->fromArray([$folio, 'COMPROBACION_ACEPTADA', null, 'MR LANA', 'CORDOBA', 'X1', 'SOLICITANTE', null, null, 'INSUMOS SUCURSALES', 'INSUMOS', $fecha, $fecha, $fecha,
            'CAFETERIA', 1, $items, 'No', $items, null, $items, $items, null, $items, $ajuste, $items + $ajuste], null, 'A'.$r);
        $r++;
    }
    $path = tempnam(sys_get_temp_dir(), 'erp').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    Storage::fake('local');
});

it('el importador ERP guarda el desglose de forma aditiva sin cambiar el total final que usa Radiografía', function () {
    $period = F::period();
    $src = rdErpXlsx([['REQ-IMP1', 1000.00, -300.00, '2026-09-10'], ['REQ-IMP2', 500.00, null, '2026-09-11']]);
    Storage::disk('local')->put('reports/erp-desglose.xlsx', file_get_contents($src));
    F::erp($period, 'CORDOBA', 'REQ-TMP', '1.00', '2026-09-01');     // crea la fuente gastos_erp
    $upload = ReportUpload::query()->where('period_id', $period->id)->sole();
    $upload->forceFill(['stored_path' => 'reports/erp-desglose.xlsx'])->save();

    app(GastosErpExcelImportService::class)->handle($upload);
    $rows = Expense::query()->where('report_upload_id', $upload->id)->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and((float) $rows[0]->amount)->toBe(700.0)                    // total final, como siempre
        ->and((float) $rows[0]->paid_amount)->toBe(700.0)
        ->and((float) $rows[0]->raw_payload['total_items'])->toBe(1000.0)  // JSON: 1000.0 se guarda como 1000
        ->and((float) $rows[0]->raw_payload['ajuste_neto'])->toBe(-300.0)
        ->and((float) $rows[1]->raw_payload['ajuste_neto'])->toBe(0.0);
});

it('carga ERP anterior sin desglose: el ER lo lee del archivo original y concilia la devolución ya neteada', function () {
    $period = F::period();
    $src = rdErpXlsx([['REQ-OLD1', 1000.00, -300.00, '2026-09-05']]);
    F::erp($period, 'CORDOBA', 'REQ-OLD1', '700.00', '2026-09-05');  // payload SIN total_items/ajuste_neto
    Storage::disk('local')->put('reports/erp.xlsx', file_get_contents($src));

    app(EstadoResultadosUploadService::class)->importPath($period, $path = F::adminXlsx([['2026-09-12', null, 300.00, 'REQ-OLD1', 'DEVOLUCION REQ OLD1', 'CORDOBA']]), basename($path), 'administrativa', null);
    app(EstadoResultadosProcessor::class)->process($period);
    $d = app(EstadoResultadosDatasetBuilder::class)->build($period);
    $m = collect($d['movements'])->firstWhere('concept', 'DEVOLUCION REQ OLD1');

    expect($m['treatment'])->toBe(T::CONCILIADO_ERP)
        ->and($m['refund']['scenario'])->toBe('erp_neteado')
        ->and($m['refund']['evidence']['desglose'])->toBe('archivo')
        ->and($d['controls']['opex_sucursales'])->toBe('20000.00');
});
