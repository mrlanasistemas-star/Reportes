<?php

use App\Models\EstadoResultados\EstadoResultadosRefundApplication as RefundApp;
use App\Models\Period;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Control\ConciliationIndicators;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Export\EstadoResultadosExcelExporter;
use App\Services\EstadoResultados\Export\EstadoResultadosPdfExporter;
use App\Services\EstadoResultados\Import\EstadoResultadosUploadService;
use App\Services\EstadoResultados\Reporting\EstadoResultadosLockedException;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\EstadoResultadosFixtures as F;

/**
 * Devoluciones de requisiciones (Fase 6, 01-dic-2026) — pruebas 12 a 16 del pedido + no doble
 * aplicación. Datos SINTÉTICOS (ningún documento real). «DEVOLUCION REQ» nunca es ingreso:
 *  12 ERP neto (Ajuste neto −300) ⇒ conciliada e informativa, ajuste $0.
 *  13 ERP bruto (Ajuste neto 0)   ⇒ reduce el gasto UNA vez (1000 → 700).
 *  14 dos devoluciones del folio  ⇒ 200 + 150 ⇒ gasto 650; acumulado > gasto ⇒ revisión.
 *  15 devolución total            ⇒ gasto neto $0.
 *  16 gasto de periodo aprobado   ⇒ el snapshot no se toca; revisión con ajuste documentado.
 */
function rfImport(Period $period, string $path): void
{
    app(EstadoResultadosUploadService::class)->importPath($period, $path, basename($path), 'administrativa', null);
}

function rfProcess(Period $period): void
{
    app(EstadoResultadosProcessor::class)->process($period);
}

function rfBuild(Period $period, string $scope = 'CONSOLIDADO'): array
{
    return app(EstadoResultadosDatasetBuilder::class)->build($period, $scope);
}

/** Devoluciones (abonos «DEVOLUCION REQ …») del dataset, por concepto. */
function rfRefunds(array $d): array
{
    return collect($d['movements'])->filter(fn ($m) => str_starts_with((string) $m['concept'], 'DEVOLUCION'))->keyBy('concept')->all();
}

function rfFailedChecks(array $d): array
{
    return collect($d['checks'])->where('ok', false)->map(fn ($c) => $c['key'].': '.$c['difference'])->values()->all();
}

/** Requisición ERP de sucursal (Radiografía) con su desglose Total items + Ajuste neto = Total final. */
function rfErp(Period $period, string $folio, float $items, float $ajuste, string $date = '2026-09-05', string $branch = 'CORDOBA'): void
{
    F::erpWith($period, $branch, $folio, number_format($items + $ajuste, 2, '.', ''), $date,
        ['category' => 'Insumos', 'concept' => 'INSUMOS SUCURSALES', 'total_items' => $items, 'ajuste_neto' => $ajuste]);
}

beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
});

it('12 · ERP ya neto: la devolución queda conciliada e informativa, ajuste $0 y nunca es ingreso', function () {
    $period = F::period();
    rfErp($period, 'REQ-N1', 1000.00, -300.00);                       // ERP: 1000 − 300 = 700
    rfImport($period, F::adminXlsx([['2026-09-12', null, 300.00, 'REQ-N1', 'DEVOLUCION REQ N1', 'CORDOBA']]));
    rfProcess($period);
    $d = rfBuild($period);
    $m = rfRefunds($d)['DEVOLUCION REQ N1'];

    expect($m['treatment'])->toBe(T::CONCILIADO_ERP)
        ->and($m['rule_code'])->toBe('devolucion_req_erp_neteada')
        ->and($m['reconciliation_status'])->toBe('devolucion_conciliada')
        ->and($m['impact']['included'])->toBeFalse()
        ->and($m['refund']['scenario'])->toBe('erp_neteado')
        ->and($m['conciliation_tags'])->toContain('dev_identificada')->toContain('dev_erp')
        ->and($d['controls']['opex_sucursales'])->toBe('20000.00')        // Radiografía intacta, sin ajuste
        ->and($d['controls']['ingresos'])->toBe('100000.00')
        ->and($d['conciliation']['devoluciones']['totals']['en_erp'])->toBe(['count' => 1, 'amount' => '300.00'])
        ->and($d['conciliation']['devoluciones']['reduccion'])->toBe('0.00')
        ->and(RefundApp::query()->sole()->only(['status', 'applied_amount']))->toBe(['status' => 'informativa', 'applied_amount' => '0.00'])
        ->and(rfFailedChecks($d))->toBe([]);
});

it('13 · ERP bruto: la devolución reduce el gasto de la sucursal una sola vez (1000 → 700), sin tocar Radiografía', function () {
    $period = F::period();
    rfErp($period, 'REQ-B1', 1000.00, 0.0);
    rfImport($period, F::adminXlsx([['2026-09-12', null, 300.00, 'REQ-B1', 'DEVOLUCION REQ B1', 'CORDOBA']]));
    rfProcess($period);
    $d = rfBuild($period);
    $m = rfRefunds($d)['DEVOLUCION REQ B1'];
    $lines = collect($d['statement'])->flatMap(fn ($b) => collect($b['categories'] ?? [])->flatMap(fn ($c) => $c['lines'] ?? [])->merge($b['lines'] ?? []));

    expect($m['treatment'])->toBe(T::OPEX_SUCURSAL)
        ->and($m['rule_code'])->toBe('devolucion_req_aplicada')
        ->and($m['treatment_source'])->toBe('reembolso')
        ->and($m['impact']['amount'])->toBe('-300.00')
        ->and($m['branch_name'])->toBe('CORDOBA')
        ->and($m['refund']['scenario'])->toBe('erp_bruto')
        ->and($d['controls']['opex_sucursales'])->toBe('19700.00')
        ->and($d['controls']['ingresos'])->toBe('100000.00')            // nunca ingreso
        ->and($d['controls']['ingresos_financieros'])->toBe('0.00')
        ->and($lines->firstWhere('key', 'opex_devoluciones_req')['amount'] ?? null)->toBe('-300.00')
        ->and($d['conciliation']['devoluciones']['cuadre'])->toMatchArray(['gasto_bruto' => '1000.00', 'devoluciones_no_consideradas' => '300.00', 'gasto_neto' => '700.00', 'ok' => true])
        ->and(rfFailedChecks($d))->toBe([]);

    // La sucursal de la requisición recibe la reducción (alcance por sucursal).
    expect(rfBuild($period, 'CORDOBA')['controls']['opex_sucursales'])->toBe('19700.00');
});

it('14 · dos devoluciones del mismo folio (200 + 150) dejan el gasto en 650; si el acumulado supera el gasto, la excedente queda en revisión', function () {
    $period = F::period();
    rfErp($period, 'REQ-D1', 1000.00, 0.0);
    rfErp($period, 'REQ-D2', 400.00, 0.0);
    rfImport($period, F::adminXlsx([
        ['2026-09-10', null, 200.00, 'REQ-D1', 'DEVOLUCION REQ D1 A', 'CORDOBA'],
        ['2026-09-11', null, 150.00, 'REQ-D1', 'DEVOLUCION REQ D1 B', 'CORDOBA'],
        ['2026-09-12', null, 300.00, 'REQ-D2', 'DEVOLUCION REQ D2 A', 'CORDOBA'],
        ['2026-09-13', null, 200.00, 'REQ-D2', 'DEVOLUCION REQ D2 B', 'CORDOBA'],
    ]));
    rfProcess($period);
    $d = rfBuild($period);
    $r = rfRefunds($d);
    $cuadre = collect($d['conciliation']['devoluciones']['cuadre']['rows'])->keyBy('folio');

    expect($r['DEVOLUCION REQ D1 A']['refund']['scenario'])->toBe('varias_devoluciones')
        ->and($r['DEVOLUCION REQ D1 B']['impact']['amount'])->toBe('-150.00')
        ->and($cuadre['REQ-D1'])->toMatchArray(['gasto_bruto' => '1000.00', 'aplicadas' => '350.00', 'gasto_neto' => '650.00', 'ok' => true])
        ->and($r['DEVOLUCION REQ D2 A']['treatment'])->toBe(T::OPEX_SUCURSAL)
        ->and($r['DEVOLUCION REQ D2 B']['treatment'])->toBe(T::PENDIENTE)  // 300 + 200 > 400
        ->and($r['DEVOLUCION REQ D2 B']['refund']['scenario'])->toBe('acumulado_excede')
        ->and($r['DEVOLUCION REQ D2 B']['refund']['missing'])->toContain('supera el gasto')
        ->and($d['controls']['opex_sucursales'])->toBe('19350.00')          // 20000 − 350 − 300
        ->and($d['conciliation']['devoluciones']['totals']['ambiguas'])->toBe(['count' => 1, 'amount' => '200.00'])
        ->and($d['conciliation']['indicadores'])->toContain(['key' => 'dev_aplicada', 'label' => 'Devoluciones aplicadas', 'count' => 3, 'amount' => '650.00']);
});

it('15 · devolución total: el gasto neto de la requisición queda en $0', function () {
    $period = F::period();
    rfErp($period, 'REQ-T1', 850.00, 0.0);
    rfImport($period, F::adminXlsx([['2026-09-12', null, 850.00, 'REQ-T1', 'DEVOLUCION REQ T1', 'CORDOBA']]));
    rfProcess($period);
    $d = rfBuild($period);
    $m = rfRefunds($d)['DEVOLUCION REQ T1'];

    expect($m['refund']['scenario'])->toBe('devolucion_total')
        ->and($m['impact']['amount'])->toBe('-850.00')
        ->and($d['conciliation']['devoluciones']['cuadre']['gasto_neto'])->toBe('0.00')
        ->and($d['controls']['opex_sucursales'])->toBe('19150.00');
});

it('16 · gasto de un periodo aprobado: el snapshot no se toca y la devolución queda en revisión con ajuste documentado sugerido', function () {
    $p1 = F::period('2026-08-01', '2026-08-31');
    $p2 = F::period('2026-09-01', '2026-09-30');
    rfErp($p1, 'REQ-A1', 1000.00, 0.0, '2026-08-20');
    DB::table('estado_resultados_versions')->insert([
        'period_id' => $p1->id, 'version' => 1, 'status' => 'aprobado', 'rules_version' => 'x', 'dataset_hash' => str_repeat('a', 64),
        'snapshot_hash' => str_repeat('b', 64), 'scopes' => '[]', 'sources' => '{}', 'classifications' => '[]', 'adjustments' => '[]',
        'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $versions = DB::table('estado_resultados_versions')->get()->toArray();

    rfImport($p2, F::adminXlsx([['2026-09-12', null, 300.00, 'REQ-A1', 'DEVOLUCION REQ A1', 'CORDOBA']]));
    rfProcess($p2);
    $d = rfBuild($p2);
    $m = rfRefunds($d)['DEVOLUCION REQ A1'];

    expect($m['treatment'])->toBe(T::PENDIENTE)
        ->and($m['refund']['scenario'])->toBe('periodo_aprobado')
        ->and($m['suggested_treatment'])->toBe(T::OPEX_SUCURSAL)
        ->and($m['refund']['missing'])->toContain('versión aprobada no se modifica')
        ->and($d['controls']['opex_sucursales'])->toBe('20000.00')
        ->and($d['conciliation']['devoluciones']['suggested_fingerprints'])->toBe([$m['fingerprint']])
        ->and(DB::table('estado_resultados_versions')->get()->toArray())->toEqual($versions)
        ->and(fn () => rfProcess($p1))->toThrow(EstadoResultadosLockedException::class);

    // «Aplicar sugeridas»: el ajuste documentado se aplica UNA vez en el periodo de la devolución.
    app(ClassificationService::class)->classify($p2, [['fingerprint' => $m['fingerprint'], 'source' => 'banco', 'current' => T::PENDIENTE]], T::OPEX_SUCURSAL, 'Aceptó la sugerencia automática.', null);
    rfProcess($p2);
    $d = rfBuild($p2);

    expect($d['controls']['opex_sucursales'])->toBe('19700.00')
        ->and(RefundApp::query()->sole()->only(['status', 'origin', 'applied_amount']))->toBe(['status' => 'aplicada', 'origin' => 'manual', 'applied_amount' => '300.00']);
});

it('reprocesar dos veces no aplica dos veces: un registro por devolución, mismo gasto neto y mismo hash', function () {
    $period = F::period();
    rfErp($period, 'REQ-I1', 1000.00, 0.0);
    rfImport($period, F::adminXlsx([['2026-09-12', null, 300.00, 'REQ-I1', 'DEVOLUCION REQ I1', 'CORDOBA']]));
    rfProcess($period);
    $first = rfBuild($period);
    $appliedAt = RefundApp::query()->sole()->applied_at;
    rfProcess($period);
    $second = rfBuild($period);

    expect(RefundApp::query()->count())->toBe(1)
        ->and(RefundApp::query()->sole()->applied_amount)->toBe('300.00')
        ->and(RefundApp::query()->sole()->applied_at->equalTo($appliedAt))->toBeTrue()
        ->and($second['controls']['opex_sucursales'])->toBe('19700.00')
        ->and($second['meta']['dataset_hash'])->toBe($first['meta']['dataset_hash']);
});

it('devolución de un periodo distinto al gasto: reduce una vez en el periodo de la devolución y otra devolución posterior respeta lo ya aplicado', function () {
    $p1 = F::period('2026-08-01', '2026-08-31');
    $p2 = F::period('2026-09-01', '2026-09-30');
    $p3 = F::period('2026-10-01', '2026-10-31');
    rfErp($p1, 'REQ-X1', 500.00, 0.0, '2026-08-20');
    rfImport($p2, F::adminXlsx([['2026-09-12', null, 400.00, 'REQ-X1', 'DEVOLUCION REQ X1', 'CORDOBA']]));
    rfImport($p3, F::adminXlsx([['2026-10-12', null, 200.00, 'REQ-X1', 'DEVOLUCION REQ X1 BIS', 'CORDOBA']]));
    rfProcess($p2);
    rfProcess($p3);

    $m2 = rfRefunds(rfBuild($p2))['DEVOLUCION REQ X1'];
    $m3 = rfRefunds(rfBuild($p3))['DEVOLUCION REQ X1 BIS'];

    expect($m2['treatment'])->toBe(T::OPEX_SUCURSAL)
        ->and($m2['rule_reason'])->toContain('ajuste de periodo anterior')
        ->and($m3['treatment'])->toBe(T::PENDIENTE)                       // 400 + 200 > 500
        ->and($m3['refund']['scenario'])->toBe('acumulado_excede')
        ->and(RefundApp::query()->where('status', 'aplicada')->get()->sum(fn ($a) => (float) $a->applied_amount))->toBe(400.0);
});

it('lo ambiguo queda en revisión explicando el dato que falta: sin desglose del ERP, folio inexistente y sin folio', function () {
    $period = F::period();
    F::erp($period, 'CORDOBA', 'REQ-S1', '1000.00', '2026-09-05');          // carga sin desglose y sin archivo
    rfImport($period, F::adminXlsx([
        ['2026-09-12', null, 100.00, 'REQ-S1', 'DEVOLUCION REQ S1', 'CORDOBA'],
        ['2026-09-13', null, 50.00, 'REQ-ZZZ99', 'DEVOLUCION REQ ZZ', 'CORDOBA'],
        ['2026-09-14', null, 25.00, 'S/R', 'DEVOLUCION REQ SF', 'CORDOBA'],
    ]));
    rfProcess($period);
    $d = rfBuild($period);
    $r = rfRefunds($d);

    expect($r['DEVOLUCION REQ S1']['refund']['scenario'])->toBe('sin_desglose')
        ->and($r['DEVOLUCION REQ S1']['refund']['missing'])->toContain('Ajuste neto')
        ->and($r['DEVOLUCION REQ ZZ']['refund']['scenario'])->toBe('sin_gasto')
        ->and($r['DEVOLUCION REQ SF']['refund']['scenario'])->toBe('sin_folio')
        ->and(collect($r)->pluck('treatment')->unique()->values()->all())->toBe([T::PENDIENTE])
        ->and($d['controls']['opex_sucursales'])->toBe('20000.00')
        ->and($d['controls']['ingresos'])->toBe('100000.00')
        ->and($d['conciliation']['devoluciones']['totals']['ambiguas']['count'])->toBe(3);
});

it('Excel y PDF muestran la «Conciliación de devoluciones» con las mismas cifras del dataset', function () {
    $period = F::period();
    rfErp($period, 'REQ-E1', 1000.00, 0.0);
    rfErp($period, 'REQ-E2', 800.00, -100.00);
    rfImport($period, F::adminXlsx([
        ['2026-09-12', null, 300.00, 'REQ-E1', 'DEVOLUCION REQ E1', 'CORDOBA'],
        ['2026-09-13', null, 100.00, 'REQ-E2', 'DEVOLUCION REQ E2', 'CORDOBA'],
        ['2026-09-14', null, 40.00, 'REQ-NOEXISTE', 'DEVOLUCION REQ E3', 'CORDOBA'],
    ]));
    rfProcess($period);
    $d = rfBuild($period);
    $dev = $d['conciliation']['devoluciones'];

    $path = storage_path('framework/testing/er/refunds_'.uniqid().'.xlsx');
    app(EstadoResultadosExcelExporter::class)->export($d, $path);
    $book = IOFactory::load($path);
    $ws = $book->getSheetByName('Devoluciones');
    $cells = collect($ws->toArray(null, true, false, false))->flatten()->filter(fn ($v) => $v !== null && $v !== '')->values();
    $indexLinks = collect($book->getSheetByName('Índice')->getHyperlinkCollection())->map(fn ($l) => $l->getUrl())->values();
    @unlink($path);

    expect(collect($ws->getHyperlinkCollection())->map(fn ($l) => $l->getUrl())->values()->all())->toBe(["sheet://'Índice'!A1"])
        ->and($indexLinks->all())->toContain("sheet://'Devoluciones'!A1");

    expect($ws)->not->toBeNull()
        ->and($dev['totals']['aplicadas'])->toBe(['count' => 1, 'amount' => '300.00'])
        ->and($dev['totals']['en_erp'])->toBe(['count' => 1, 'amount' => '100.00'])
        ->and($dev['totals']['ambiguas'])->toBe(['count' => 1, 'amount' => '40.00'])
        ->and($cells->all())->toContain('Conciliación de devoluciones')->toContain('REQ-E1')->toContain(700.0)->toContain(300.0);

    $html = app(EstadoResultadosPdfExporter::class)->html($d);
    expect($html)->toContain('id="devoluciones"')->toContain('Conciliación de devoluciones')
        ->toContain('$700.00')->toContain('REQ-NOEXISTE');
});

it('criterio pendiente de aprobar: con otro_periodo = revision, la devolución de un gasto de otro periodo no se aplica sola', function () {
    config(['estado_resultados.devoluciones.otro_periodo' => 'revision']);
    $p1 = F::period('2026-08-01', '2026-08-31');
    $p2 = F::period('2026-09-01', '2026-09-30');
    rfErp($p1, 'REQ-OP1', 500.00, 0.0, '2026-08-20');
    rfImport($p2, F::adminXlsx([['2026-09-12', null, 100.00, 'REQ-OP1', 'DEVOLUCION REQ OP1', 'CORDOBA']]));
    rfProcess($p2);
    $m = rfRefunds(rfBuild($p2))['DEVOLUCION REQ OP1'];

    expect($m['treatment'])->toBe(T::PENDIENTE)
        ->and($m['refund']['scenario'])->toBe('gasto_otro_periodo')
        ->and($m['suggested_treatment'])->toBe(T::OPEX_SUCURSAL);
});

it('el indicador «impuestos por clasificar» suma los renglones pendientes del archivo de impuestos (tolera null)', function () {
    $base = [['key' => 'impuesto_pendiente', 'label' => 'Impuestos por clasificar', 'count' => 2, 'amount' => '10.00'], ['key' => 'dev_aplicada', 'label' => 'x', 'count' => 1, 'amount' => '1.00']];

    expect(ConciliationIndicators::withTaxes($base, ['pending_classification' => 3])[0])->toMatchArray(['count' => 5, 'tax_rows' => 3, 'amount' => '10.00'])
        ->and(ConciliationIndicators::withTaxes($base, null)[0]['count'])->toBe(2)
        ->and(ConciliationIndicators::withTaxes($base, ['pending_classification' => 3])[1]['count'])->toBe(1);
});
