<?php

use App\Models\Expense;
use App\Models\ReportUpload;
use App\Services\Imports\GastosErpExcelImportService;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;

/**
 * ERP en formato «por tipo de fila» (desde sep-2026): una fila Item por artículo, una
 * «Ajuste aplicado» por ajuste y una «Total efectuado» por requisición, con Importe / Pagado /
 * Comprobado. Antes el importador no hallaba la columna del total, caía en la posición fija
 * de «Autorización» (una fecha) y dejaba la carga «Procesada» con 0 gastos. Datos sintéticos.
 */
const ERP_ROW_TYPE_HEADERS = ['Folio', 'Estatus', 'Tipo de fila', 'Corporativo', 'Sucursal', 'Solicitante', 'Proveedor', 'RFC proveedor',
    'Concepto', 'Fecha de solicitud', 'Fecha de pago', '#', 'Item / descripción', 'Cantidad', 'Precio unitario', 'Genera IVA', 'Subtotal',
    'IVA', 'Importe', 'Detalle del ajuste', 'Pagado', 'Comprobado (aprobado)', 'Observaciones', 'Fecha de registro',
    'Fecha esperada de pago', 'Autorización'];

/** Fila del formato nuevo: [folio, estatus, tipo, sucursal, concepto, fechaPago, descripción, importe, pagado, comprobado, observaciones]. */
function erpRowTypeRow(string $folio, string $status, string $tipo, string $sucursal, string $concepto, string $fechaPago,
    ?string $desc, ?string $importe, ?string $pagado = null, ?string $comprobado = null, ?string $obs = null): array
{
    return [$folio, $status, $tipo, 'PRODUCTOS Y SERVICIOS MR LANA', $sucursal, 'SOLICITANTE', 'PROVEEDOR', 'XAXX010101000',
        $concepto, $fechaPago, $fechaPago, $tipo === 'Item' ? 1 : null, $desc, $tipo === 'Item' ? '1.' : null, $importe, 'No', $importe,
        null, $importe, $tipo === 'Ajuste aplicado' ? 'Aplicado ('.$fechaPago.')' : null, $pagado, $comprobado, $obs,
        $fechaPago.' 10:00', $fechaPago, $fechaPago.' 11:00'];
}

function erpRowTypeXlsx(array $rows, array $headers = ERP_ROW_TYPE_HEADERS): string
{
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet();
    $ws->fromArray($headers, null, 'A1');
    $ws->fromArray($rows, null, 'A2');
    $path = tempnam(sys_get_temp_dir(), 'erp').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

function importErpRowType(string $xlsx): ReportUpload
{
    $period = F::period('2026-10-12', '2026-11-08');
    Storage::disk('local')->put('reports/erp-filas.xlsx', file_get_contents($xlsx));
    F::erp($period, 'CORDOBA', 'REQ-TMP', '1.00', '2026-10-20');     // crea la fuente gastos_erp y la carga
    $upload = ReportUpload::query()->where('period_id', $period->id)->sole();
    $upload->forceFill(['stored_path' => 'reports/erp-filas.xlsx'])->save();
    app(GastosErpExcelImportService::class)->handle($upload);

    return $upload;
}

beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('TULA');
    F::branch('CORPORATIVO');
    Storage::fake('local');
});

it('formato por tipo de fila: un gasto por requisición desde «Total efectuado», sin sumar los artículos', function () {
    $upload = importErpRowType(erpRowTypeXlsx([
        // Dos artículos + total: un solo gasto de 370, no 740.
        erpRowTypeRow('REQ-A1', 'Comprobación aceptada', 'Item', 'Córdoba', 'INSUMOS SUCURSALES', '2026-11-03', 'GARRAFONES', '260.00'),
        erpRowTypeRow('REQ-A1', 'Comprobación aceptada', 'Item', 'Córdoba', 'INSUMOS SUCURSALES', '2026-11-03', 'LIMPIADOR', '110.00'),
        erpRowTypeRow('REQ-A1', 'Comprobación aceptada', 'Total efectuado', 'Córdoba', 'INSUMOS SUCURSALES', '2026-11-03',
            'Total de items 370.00 · ajustes aplicados 0.00', '$370.00', '$370.00', '$370.00', 'INSUMOS NOVIEMBRE'),
        // Artículo + devolución: el total ya viene neto del ajuste.
        erpRowTypeRow('REQ-B2', 'Comprobación aceptada', 'Item', 'Corporativo', 'SERVICIO SERVIDORES', '2026-11-05', 'SERVIDOR', '$13,000.00'),
        erpRowTypeRow('REQ-B2', 'Comprobación aceptada', 'Ajuste aplicado', 'Corporativo', 'SERVICIO SERVIDORES', '2026-11-05', 'Devolución: TIPO DE CAMBIO', '-$336.25'),
        erpRowTypeRow('REQ-B2', 'Comprobación aceptada', 'Total efectuado', 'Corporativo', 'SERVICIO SERVIDORES', '2026-11-05',
            'Total de items 13,000.00 · ajustes aplicados -336.25', '$12,663.75', '$12,663.75', '$12,663.75', 'SERVIDOR NOV'),
        // Por comprobar: cuenta lo pagado (11,150), no lo comprobado (8,018).
        erpRowTypeRow('REQ-C3', 'Por comprobar', 'Item', 'Tula', 'VIATICOS', '2026-10-20', 'SUPERVISION', '11150'),
        erpRowTypeRow('REQ-C3', 'Por comprobar', 'Total efectuado', 'Tula', 'VIATICOS', '2026-10-20', 'Total de items 11,150.00', '11150', '11150', '8018'),
        // Estatus no facturable y fecha de pago fuera del periodo: no entran.
        erpRowTypeRow('REQ-D4', 'Cancelada', 'Item', 'Tula', 'RENTAS OFICINAS', '2026-10-20', 'RENTA', '9000'),
        erpRowTypeRow('REQ-D4', 'Cancelada', 'Total efectuado', 'Tula', 'RENTAS OFICINAS', '2026-10-20', null, '9000', '9000'),
        erpRowTypeRow('REQ-E5', 'Pagada', 'Item', 'Tula', 'RENTAS OFICINAS', '2026-11-20', 'RENTA', '12000'),
        erpRowTypeRow('REQ-E5', 'Pagada', 'Total efectuado', 'Tula', 'RENTAS OFICINAS', '2026-11-20', null, '12000', '12000'),
    ]));

    $rows = Expense::query()->where('report_upload_id', $upload->id)->get()->keyBy(fn ($e) => $e->raw_payload['folio']);

    expect($rows->keys()->sort()->values()->all())->toBe(['REQ-A1', 'REQ-B2', 'REQ-C3'])
        ->and((float) $rows['REQ-A1']->amount)->toBe(370.0)
        ->and((float) $rows['REQ-A1']->paid_amount)->toBe(370.0)
        ->and($rows['REQ-A1']->concept)->toBe('INSUMOS SUCURSALES')
        ->and($rows['REQ-A1']->observations)->toBe('INSUMOS NOVIEMBRE | Folio: REQ-A1')
        ->and($rows['REQ-A1']->expense_date->format('Y-m-d'))->toBe('2026-11-03')
        ->and($rows['REQ-A1']->branch?->name)->toBe('CORDOBA')
        ->and($rows['REQ-A1']->raw_payload['razon_social'])->toBe('PRODUCTOS Y SERVICIOS MR LANA')
        ->and($rows['REQ-A1']->raw_payload['items'])->toHaveCount(2)
        ->and((float) $rows['REQ-B2']->amount)->toBe(12663.75)
        ->and((float) $rows['REQ-B2']->raw_payload['total_items'])->toBe(13000.0)     // desglose para el ER
        ->and((float) $rows['REQ-B2']->raw_payload['ajuste_neto'])->toBe(-336.25)
        ->and($rows['REQ-B2']->branch?->name)->toBe('CORPORATIVO')
        ->and((float) $rows['REQ-C3']->amount)->toBe(11150.0)
        ->and((float) $rows['REQ-C3']->raw_payload['comprobado'])->toBe(8018.0)
        ->and($rows['REQ-C3']->raw_payload['monto_fuente'])->toBe('pagado');
});

it('sin columna «Pagado» usa «Importe»; sin fila «Total efectuado» suma artículos y ajustes', function () {
    $headers = array_values(array_diff(ERP_ROW_TYPE_HEADERS, ['Pagado']));
    $strip = fn (array $row) => array_values(array_filter($row, fn ($k) => $k !== 20, ARRAY_FILTER_USE_KEY));
    $upload = importErpRowType(erpRowTypeXlsx([
        $strip(erpRowTypeRow('REQ-F6', 'Pagada', 'Item', 'Tula', 'SERVICIO LUZ', '2026-10-25', 'CFE', '1464')),
        $strip(erpRowTypeRow('REQ-F6', 'Pagada', 'Total efectuado', 'Tula', 'SERVICIO LUZ', '2026-10-25', null, '1464')),
        $strip(erpRowTypeRow('REQ-G7', 'Pagada', 'Item', 'Tula', 'SERVICIO AGUA', '2026-10-25', 'AGUA', '700')),
        $strip(erpRowTypeRow('REQ-G7', 'Pagada', 'Ajuste aplicado', 'Tula', 'SERVICIO AGUA', '2026-10-25', 'Incremento', '50')),
    ], $headers));

    $rows = Expense::query()->where('report_upload_id', $upload->id)->get()->keyBy(fn ($e) => $e->raw_payload['folio']);

    expect((float) $rows['REQ-F6']->amount)->toBe(1464.0)
        ->and($rows['REQ-F6']->raw_payload['monto_fuente'])->toBe('importe')
        ->and((float) $rows['REQ-G7']->amount)->toBe(750.0)
        ->and($rows['REQ-G7']->raw_payload['monto_fuente'])->toBe('suma_filas');
});

it('si no puede leer el monto de ninguna requisición, la carga falla en vez de quedar «Procesada» con 0 gastos', function () {
    // Formato desconocido: sin «Total final», sin «Tipo de fila» y la posición de respaldo trae una fecha.
    $headers = ['Folio', 'Estatus', 'Algo', 'Corporativo', 'Sucursal', 'X', 'Solicitante', 'Y', 'Z', 'Concepto', 'Observaciones', 'Fecha registro'];
    $headers = array_merge($headers, array_map(fn ($i) => 'Col '.$i, range(12, 24)), ['Autorización']);
    $row = ['REQ-H8', 'Pagada', null, 'MR LANA', 'Tula', null, 'SOLICITANTE', null, null, 'RENTAS OFICINAS', 'RENTA', '2026-10-20'];
    $row = array_merge($row, array_fill(0, 13, null), ['2026-10-21 11:00']);

    expect(fn () => importErpRowType(erpRowTypeXlsx([$row], $headers)))
        ->toThrow(RuntimeException::class, 'No se pudo leer el monto');
});
