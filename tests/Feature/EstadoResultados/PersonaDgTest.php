<?php

use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/** er:persona-dg y er:revisar traspasos (22-dic-2026). Datos sintéticos. */
it('pasa los pagos de una persona de nómina a Gastos DG con su nombre, aunque ya estuvieran confirmados', function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    $period = F::period();
    G::import($period, F::adminXlsx([
        ['2026-09-07', 2333.00, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-14', 4200.00, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-15', 5000.00, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-21', 4200.00, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-16', 64750.00, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO'],
    ]));
    $process = fn () => app(EstadoResultadosProcessor::class)->process($period);
    DB::table('estado_resultados_movements')->where('cargo', 4200)->update(['beneficiary' => 'LUIS PEREZ']);
    DB::table('estado_resultados_movements')->where('cargo', 64750)->update(['bank_reference' => 'TRASPASO CUENTAS PROPIAS/ 0003936052 CUENTA: 0100009999 BNET']);
    $process();
    $first = DB::table('estado_resultados_movements')->where('cargo', 4200)->orderBy('movement_date')->value('fingerprint');
    app(ClassificationService::class)->classify($period, [['fingerprint' => $first, 'source' => 'banco', 'current' => 'nomina_corporativa', 'confirm' => true]], 'nomina_corporativa', 'confirmado', null);

    $args = ['nombre' => 'Luis Pérez', '--beneficiario' => 'LUIS PEREZ', '--importe' => ['2333']];
    Artisan::call('er:persona-dg', $args);
    expect(Artisan::output())->toContain('3 pago(s) por $10,733.00')->and(DB::table('estado_resultados_classifications')->count())->toBe(1);
    Artisan::call('er:persona-dg', $args + ['--aplicar' => true]);
    $process();

    // Uno nuevo, sin clasificar a mano, cae en el mismo renglón por la regla.
    DB::table('estado_resultados_movements')->where('cargo', 5000)->update(['beneficiary' => 'LUIS PEREZ']);
    $process();
    $d = app(EstadoResultadosDatasetBuilder::class)->build($period->fresh());
    $w = $d['withdrawals'];
    expect(collect($w['by_concept'])->pluck('amount', 'label')->all())->toBe(['Gastos DG · Luis Pérez' => '15733.00'])
        ->and(collect($d['movements'])->where('treatment', 'nomina_corporativa')->count())->toBe(0)
        ->and(collect($w['items'])->firstWhere('cargo', '2333.00')['concept'])->toBe('Luis Pérez');

    Artisan::call('er:revisar', ['caso' => 'traspasos']);
    expect(Artisan::output())->toContain('••9999 (SIN estado de cuenta)')->toContain('envió a ••9999')->toContain('64,750.00');
});
