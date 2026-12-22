<?php

use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/** er:faltantes (22-dic-2026): lee el mismo dataset que la pantalla; no omite ni escribe nada. */
it('lista lo que falta: sin clasificar (banco y ERP), por confirmar, inversiones sin activo y ajustes', function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    $period = F::period();
    F::noiEmployee($period, 'PEDRO LOPEZ RUIZ', 'CORDOBA', '2500.00');
    F::erp($period, 'CORPORATIVO', 'REQ-1', '709.86', '2026-09-03', 'Nómina y Capital Humano', 'APOYO PEDRO LOPEZ RUIZ');
    F::erp($period, 'CORPORATIVO', 'REQ-2', '12000.00', '2026-09-03', 'Mobiliario y Equipo', 'EQUIPO DE COMPUTO');
    G::import($period, F::adminXlsx([
        ['2026-09-04', 321.00, null, 'S/R', 'COSA RARA SIN REGLA', 'CORPORATIVO'],
        ['2026-09-05', 5000.00, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO'],
    ]));
    app(EstadoResultadosProcessor::class)->process($period);

    expect(Artisan::call('er:faltantes'))->toBe(0);
    $out = Artisan::output();
    // El de nómina del ERP que nombra a un colaborador del NOI es el que er:pendientes no veía.
    expect($out)->toContain('Sin clasificar (2)')->toContain('709.86')->toContain('COSA RARA SIN REGLA')
        ->toContain('Inversiones sin registrar en Activos (hoy no restan nada) (1)')->toContain('Ajustes sin información')
        ->and(DB::table('estado_resultados_classifications')->count())->toBe(0);
});

it('confirmar un traspaso sin contraparte con su MISMA clasificación sí se guarda y lo quita de pendientes', function () {
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    $period = F::period();
    G::import($period, F::adminXlsx([['2026-09-05', 5000.00, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO']]));
    app(EstadoResultadosProcessor::class)->process($period);
    $fp = DB::table('estado_resultados_movements')->value('fingerprint');
    $send = fn () => $this->actingAs(G::admin())->postJson("/estado-resultados/{$period->id}/clasificar",
        ['fingerprints' => [$fp], 'treatment' => 'transferencia_interna', 'notes' => 'es traspaso propio'])->assertOk();

    Artisan::call('er:faltantes');
    expect(Artisan::output())->toContain('Traspasos entre cuentas sin contraparte');
    $status = fn () => app(EstadoResultadosDatasetBuilder::class)->build($period->fresh())['validation']['status'];
    expect($status())->toBe('con_pendientes');
    $send();
    $send(); // ya confirmado: repetirlo no ensucia la bitácora
    expect(DB::table('estado_resultados_classifications')->count())->toBe(1);
    Artisan::call('er:faltantes');
    expect(Artisan::output())->not->toContain('Traspasos entre cuentas sin contraparte');
    expect($status())->toBe('ok'); // confirmado ya no impide cerrar el mes
});
