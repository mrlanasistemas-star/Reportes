<?php

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\EstadoResultados\EstadoResultadosAssetLog;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Assets\AssetClassifier;
use App\Services\EstadoResultados\Assets\AssetService;
use App\Services\EstadoResultados\Assets\DepreciationSchedule;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Reporting\ApprovalInputSignature;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment as T;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/**
 * Activos (02-dic-2026): depreciación/amortización en línea recta por mes calendario, overlay en
 * Ajustes (D&A del consolidado), captura manual que gana, registro grupal y un movimiento CAPEX
 * que no se liga dos veces.
 */
beforeEach(function () {
    F::branch('CORPORATIVO');
    F::fakeRadiography();
});

/** Datos base de un activo (sistema de $60,000 a 2 años desde abril 2026). */
function adData(array $over = []): array
{
    return array_replace([
        'name' => 'Sistema de cobranza', 'kind' => 'amortizacion', 'category' => 'sistemas',
        'cost' => '60000', 'residual_value' => '0', 'start_month' => '2026-04', 'useful_life_months' => 24,
    ], $over);
}

/** Periodo «Abril 2026» con fechas de 4 semanas y movimientos CAPEX clasificados. */
function adPeriodWithCapex(array $rows): Period
{
    $period = F::monthPeriod(2026, 4, '2026-03-30', '2026-04-26');
    G::import($period, F::adminXlsx($rows));
    app(EstadoResultadosProcessor::class)->process($period);
    $d = app(EstadoResultadosDatasetBuilder::class)->build($period, 'CONSOLIDADO');
    $items = collect($d['movements'])->where('source', 'banco')
        ->map(fn ($m) => ['fingerprint' => $m['fingerprint'], 'source' => 'banco', 'current' => $m['treatment']])->values()->all();
    app(ClassificationService::class)->classify($period, $items, T::CAPEX, 'Compra de activo', null);

    return $period;
}

it('calcula 60,000 ÷ 24 = 2,500 por mes de abril 2026 a marzo 2028 y cuadra al centavo', function () {
    $s = DepreciationSchedule::build('60000', '0', '2026-04', 24);

    expect($s['quota'])->toBe('2500.00')
        ->and($s['end_month'])->toBe('2028-03')
        ->and($s['rows'])->toHaveCount(24)
        ->and($s['rows'][0]['month'])->toBe('2026-04')
        ->and($s['rows'][23]['month'])->toBe('2028-03')
        ->and($s['rows'][23]['book_value'])->toBe('0.00')
        ->and(Money::str2(Money::sum(array_column($s['rows'], 'amount'))))->toBe('60000.00');

    $odd = DepreciationSchedule::build('10000', '0', '2026-04', 3);
    expect(array_column($odd['rows'], 'amount'))->toBe(['3333.33', '3333.33', '3333.34'])
        ->and(Money::str2(Money::sum(array_column($odd['rows'], 'amount'))))->toBe('10000.00');

    // Con valor residual: sólo se reconoce costo − residual; el valor en libros final = residual.
    $res = DepreciationSchedule::build('1000', '100', '2026-01', 4);
    expect($res['quota'])->toBe('225.00')->and(end($res['rows'])['book_value'])->toBe('100.00');
});

it('un periodo de 4 semanas reconoce su mes de reporte', function () {
    $abril = F::monthPeriod(2026, 4, '2026-03-30', '2026-04-26');

    expect(DepreciationSchedule::periodMonths($abril))->toBe(['2026-04']);
});

it('alimenta amortización en Ajustes del consolidado con origen «activos» y deja intacta la sucursal', function () {
    $abril = F::monthPeriod(2026, 4, '2026-03-30', '2026-04-26');
    $marzo = F::monthPeriod(2026, 3, '2026-03-02', '2026-03-29');
    app(AssetService::class)->create(null, adData(), [], null);

    $adj = app(AdjustmentService::class)->forPeriod($abril->id, 'CONSOLIDADO');
    expect($adj['amortizacion']['state'])->toBe(AdjustmentService::CAPTURADO)
        ->and($adj['amortizacion']['amount'])->toBe('2500.00')
        ->and($adj['amortizacion']['origin'])->toBe(AssetService::ORIGIN)
        ->and($adj['amortizacion']['assets']['items'][0]['name'])->toBe('Sistema de cobranza')
        // Sin activos tangibles, la depreciación sigue como estaba (no se asume $0).
        ->and($adj['depreciacion']['state'])->toBe(AdjustmentService::SIN_INFORMACION);

    // Antes del mes de inicio hay activos, pero no cae nada ⇒ confirmado $0.
    $prev = app(AdjustmentService::class)->forPeriod($marzo->id, 'CONSOLIDADO');
    expect($prev['amortizacion']['state'])->toBe(AdjustmentService::CONFIRMADO_CERO)
        ->and($prev['amortizacion']['amount'])->toBe('0.00');

    // Sucursal: no se toca.
    expect(app(AdjustmentService::class)->forPeriod($abril->id, 'CORDOBA')['amortizacion']['state'])->toBe(AdjustmentService::SIN_INFORMACION);

    // El dataset lo usa en D&A y baja el EBIT.
    $d = app(EstadoResultadosDatasetBuilder::class)->build($abril, 'CONSOLIDADO');
    $line = collect($d['adjustments'])->firstWhere('key', 'amortizacion');
    expect($line['origin'])->toBe('activos')->and($line['amount'])->toBe('2500.00');
});

it('la captura manual gana sobre los activos y se informa la diferencia', function () {
    $abril = F::monthPeriod(2026, 4, '2026-03-30', '2026-04-26');
    app(AssetService::class)->create(null, adData(), [], null);
    app(AdjustmentService::class)->save($abril, 'CONSOLIDADO', 'amortizacion', AdjustmentService::CAPTURADO, '3000', 'Dato del contador', null);

    $adj = app(AdjustmentService::class)->forPeriod($abril->id, 'CONSOLIDADO')['amortizacion'];
    expect($adj['amount'])->toBe('3000.00')
        ->and($adj['origin'])->toBe('manual')
        ->and($adj['assets']['applied'])->toBeFalse()
        ->and($adj['assets']['amount'])->toBe('2500.00')
        ->and($adj['assets']['difference'])->toBe('500.00');
});

it('registra un activo agrupando varios movimientos CAPEX (costo = suma) y entra a la firma de aprobación', function () {
    $period = adPeriodWithCapex([
        ['2026-04-03', 15000.00, null, 'S/R', 'COMPRA LAPTOP DELL', 'CORPORATIVO'],
        ['2026-04-10', 3000.00, null, 'S/R', 'COMPRA IMPRESORA HP', 'CORPORATIVO'],
    ]);
    $svc = app(AssetService::class);
    $pending = $svc->capexMovements($period);
    expect($pending)->toHaveCount(2)
        ->and($pending[0]['suggestion']['category'])->toBe('computo')
        ->and($pending[0]['suggestion']['years'])->toBe(3);

    $before = app(ApprovalInputSignature::class)->compute($period);
    $asset = $svc->create($period, adData(['name' => 'Equipo de cómputo oficina', 'kind' => 'depreciacion', 'category' => 'computo', 'cost' => null, 'useful_life_months' => 36]),
        $pending->pluck('fingerprint')->all(), null);

    expect($asset->cost)->toBe('18000.00')
        ->and($asset->sources()->count())->toBe(2)
        ->and($svc->capexMovements($period)->whereNull('asset_id'))->toHaveCount(0)
        ->and(EstadoResultadosAssetLog::query()->where('asset_id', $asset->id)->value('action'))->toBe('alta');

    $after = app(ApprovalInputSignature::class)->compute($period);
    expect(ApprovalInputSignature::diff($before, $after))->toContain('assets');

    $adj = app(AdjustmentService::class)->forPeriod($period->id, 'CONSOLIDADO')['depreciacion'];
    expect($adj['amount'])->toBe('500.00')->and($adj['origin'])->toBe('activos');
});

it('registra un activo por movimiento con la misma vida útil', function () {
    $period = adPeriodWithCapex([
        ['2026-04-03', 12000.00, null, 'S/R', 'MOTO ITALIKA', 'CORPORATIVO'],
        ['2026-04-04', 24000.00, null, 'S/R', 'MOTO HONDA', 'CORPORATIVO'],
    ]);
    $svc = app(AssetService::class);
    $created = $svc->createEach($period, adData(['name' => '', 'kind' => 'depreciacion', 'category' => 'vehiculos', 'useful_life_months' => 48]),
        $svc->capexMovements($period)->pluck('fingerprint')->all(), null);

    expect($created)->toHaveCount(2)
        ->and(collect($created)->pluck('cost')->sort()->values()->all())->toBe(['12000.00', '24000.00'])
        ->and(app(AdjustmentService::class)->forPeriod($period->id, 'CONSOLIDADO')['depreciacion']['amount'])->toBe('750.00');
});

it('un movimiento CAPEX no se liga a dos activos', function () {
    $period = adPeriodWithCapex([['2026-04-03', 9000.00, null, 'S/R', 'LICENCIA SOFTWARE CONTABLE', 'CORPORATIVO']]);
    $svc = app(AssetService::class);
    $fp = $svc->capexMovements($period)->first()['fingerprint'];
    $svc->create($period, adData(['name' => 'Licencia contable', 'cost' => null, 'useful_life_months' => 12]), [$fp], null);

    expect(fn () => $svc->create($period, adData(['name' => 'Otra vez', 'cost' => null]), [$fp], null))
        ->toThrow(InvalidArgumentException::class, 'ya está ligado');

    // Al eliminar el activo, el movimiento vuelve a «por registrar».
    $svc->delete(EstadoResultadosAsset::query()->firstOrFail(), 'Error de captura', null);
    expect($svc->capexMovements($period)->whereNull('asset_id'))->toHaveCount(1);
});

it('la baja detiene el reconocimiento después de su mes', function () {
    $svc = app(AssetService::class);
    $asset = $svc->create(null, adData(), [], null);
    $svc->dispose($asset, '2026-06', 'Se sustituyó el sistema', null);

    $s = DepreciationSchedule::forAsset($asset->fresh());
    expect($s['rows'])->toHaveCount(3)->and($s['pending_at_disposal'])->toBe('52500.00');
});

it('sugiere tipo y categoría por palabras clave', function () {
    $c = new AssetClassifier;
    expect($c->suggest(['PAGO CAMIONETA NISSAN'])['category'])->toBe('vehiculos')
        ->and($c->suggest(['DESARROLLO DE PLATAFORMA'])['kind'])->toBe('amortizacion')
        ->and($c->suggest(['ESCRITORIOS SUCURSAL'])['years'])->toBe(10)
        ->and($c->suggest(['PAGO PROVEEDOR VARIOS']))->toBeNull();
});

it('el panel se lee con el módulo y registrar exige el permiso de ajustes', function () {
    $period = adPeriodWithCapex([['2026-04-03', 15000.00, null, 'S/R', 'COMPRA LAPTOP DELL', 'CORPORATIVO']]);
    $reader = G::userWith([]);

    $panel = $this->actingAs($reader)->getJson('/estado-resultados/'.$period->id.'/activos')->assertOk()->json();
    expect($panel['pending'])->toHaveCount(1)
        ->and($panel['catalog']['categories'])->not->toBeEmpty()
        ->and($panel['period']['default_start'])->toBe('2026-04');

    $payload = adData(['name' => 'Laptop Dell', 'kind' => 'depreciacion', 'category' => 'computo', 'cost' => null, 'useful_life_months' => 36,
        'mode' => 'uno', 'fingerprints' => [$panel['pending'][0]['fingerprint']]]);
    $this->actingAs($reader)->postJson('/estado-resultados/'.$period->id.'/activos', $payload)->assertForbidden();

    $res = $this->actingAs(G::admin())->postJson('/estado-resultados/'.$period->id.'/activos', $payload)->assertOk()->json();
    expect($res['message'])->toContain('$15,000.00 ÷ 36 meses = $416.66 por mes, de abr 2026 a mar 2029');
});
