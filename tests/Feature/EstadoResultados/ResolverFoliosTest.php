<?php

use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/** er:resolver-folios (22-dic-2026): lo que el ERP ya cuenta no se suma otra vez. */
it('resuelve pagos en partes, pago de más, devoluciones y repetidos sin folio', function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    $period = F::period();
    F::erp($period, 'CORDOBA', 'REQ-AAAA1', '900.00', '2026-09-04', 'Mantenimiento', 'FORMATERIA');
    F::erp($period, 'CORPORATIVO', 'REQ-BBBB2', '700.00', '2026-09-04', 'Papelería', 'ROLLOS ANTICIPO');
    F::erp($period, 'CORPORATIVO', 'REQ-CCCC3', '3448.25', '2026-09-05', 'Rentas', 'RENTA KINICH');
    F::erp($period, 'CORPORATIVO', 'REQ-DDDD4', '650.00', '2026-09-05', 'Luz', 'LUZ OFICINA');
    G::import($period, F::adminXlsx([
        ['2026-09-04', 400.00, null, 'REQ-AAAA1', 'REQ ANTICIPO', 'CORDOBA'],
        ['2026-09-09', 450.00, null, 'REQ-AAAA1', 'REQ LIQUIDACION', 'CORDOBA'],
        ['2026-09-04', 700.00, null, 'REQ-BBBB2', 'REQ ANTICIPO ROLLOS', 'CORPORATIVO'],
        ['2026-09-20', 700.00, null, 'REQ-BBBB2', 'REQ FINIQUITO ROLLOS', 'CORPORATIVO'],
        ['2026-09-05', 3448.25, null, 'S/R', 'PRESTAMO KINICH', 'CORPORATIVO'],
        ['2026-09-05', 650.00, null, 'S/R', 'LAVANDERIA DG', 'CORPORATIVO'],
        ['2026-09-10', null, 55.00, 'REQ-ZZZZ9', 'DEVOLUCION REQ', 'CORDOBA'],
    ]));
    app(EstadoResultadosProcessor::class)->process($period);

    Artisan::call('er:resolver-folios');
    expect(DB::table('estado_resultados_classifications')->count())->toBe(0);
    Artisan::call('er:resolver-folios', ['--aplicar' => true]);

    $got = collect(app(BulkClassificationService::class)->load()['rows'])->where('source', 'banco')->pluck('treatment', 'concept')->all();
    expect($got['REQ ANTICIPO'])->toBe(T::YA_CONSIDERADO)
        ->and($got['REQ LIQUIDACION'])->toBe(T::YA_CONSIDERADO)
        ->and($got['REQ ANTICIPO ROLLOS'])->toBe(T::CONCILIADO_ERP)
        ->and($got['REQ FINIQUITO ROLLOS'])->toBe(T::OPEX_CORPORATIVO)
        ->and($got['PRESTAMO KINICH'])->toBe(T::YA_CONSIDERADO)
        ->and($got['LAVANDERIA DG'])->toBe(T::PERSONAL_SOCIOS)
        ->and($got['DEVOLUCION REQ'])->toBe(T::RECUPERABLE);
});
