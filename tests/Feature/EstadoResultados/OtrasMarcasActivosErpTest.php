<?php

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Services\EstadoResultados\Assets\AssetService;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/** Préstamos a otras marcas, detalle de Gastos DG y activos desde el ERP (22-dic-2026). */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    $this->period = F::period();
});

function omDataset($period): array
{
    app(EstadoResultadosProcessor::class)->process($period);

    return app(EstadoResultadosDatasetBuilder::class)->build($period, 'CONSOLIDADO');
}

it('otra marca del ERP se resta una sola vez, con su detalle, y no es OPEX', function () {
    F::erp($this->period, 'CORPORATIVO', 'REQ-1', '1000.00', '2026-09-03', 'Rentas', 'RENTA KINICH');
    F::erp($this->period, 'CORPORATIVO', 'REQ-2', '11255.00', '2026-09-03', 'Software Póliza Anual', 'LICENCIAS, MEMBRESIAS, SUSCRIPCIONES')
        ->update(['observations' => 'Gastos de registro de marca ante el IMPI de FINISH LEGACY | Folio: REQ-2']);
    G::import($this->period, F::adminXlsx([['2026-09-04', 800.00, null, 'S/R', 'PAPELERIA', 'CORPORATIVO']]));
    $d = omDataset($this->period);

    $groups = collect($d['withdrawals']['by_concept'])->pluck('amount', 'label')->all();
    expect($d['withdrawals']['by_category'])->toBe([['label' => 'Préstamos a otras marcas', 'amount' => '12255.00', 'count' => 2]]);
    expect($groups)->toBe(['Préstamos a otras marcas · Finish Legacy · Registro de marca' => '11255.00', 'Préstamos a otras marcas · Kinich · Rentas' => '1000.00'])
        ->and($d['withdrawals']['total'])->toBe('12255.00')
        ->and(collect($d['movements'])->where('treatment', T::OPEX_CORPORATIVO)->count())->toBe(0);
});

it('Gastos DG muestra el concepto elegido en el catálogo, no el dato de la factura', function () {
    app(ConceptCatalogService::class)->create(['name' => 'Camioneta X', 'match_text' => 'AUTO X', 'direction' => 'cargo', 'treatment' => T::PERSONAL_SOCIOS], null);
    G::import($this->period, F::adminXlsx([
        ['2026-09-04', 33000.00, null, 'S/R', 'PAGO 5 AUTO X', 'CORPORATIVO'],
        ['2026-09-05', 100.00, null, 'S/R', 'GASTOS DG', 'CORPORATIVO'],
    ]));
    EstadoResultadosMovement::query()->update(['observations' => 'FACTURA 02-09-26 PPD']);

    expect(collect(omDataset($this->period)['withdrawals']['by_concept'])->pluck('label')->all())->toBe(['Gastos DG · Camioneta X', 'Gastos DG · GASTOS DG']);
});

it('el equipo de cómputo del ERP se registra como activo y se deprecia por mes; repetir no duplica', function () {
    F::erp($this->period, 'CORPORATIVO', 'REQ-3', '12000.00', '2026-09-03', 'Mobiliario y Equipo', 'EQUIPO DE COMPUTO');
    G::import($this->period, F::adminXlsx([['2026-09-04', 800.00, null, 'S/R', 'PAPELERIA', 'CORPORATIVO']]));
    app(EstadoResultadosProcessor::class)->process($this->period);

    Artisan::call('er:registrar-activos', ['--meses' => 24]);
    expect(EstadoResultadosAsset::query()->count())->toBe(0);
    Artisan::call('er:registrar-activos', ['--meses' => 24, '--aplicar' => true]);
    Artisan::call('er:registrar-activos', ['--meses' => 24, '--aplicar' => true]);

    $panel = app(AssetService::class)->panel($this->period);
    expect($panel['assets'])->toHaveCount(1)
        ->and($panel['assets'][0]['useful_life_months'])->toBe(24)
        ->and($panel['summary']['depreciation'])->toBe('500.00')
        ->and($panel['pending'])->toBe([]);

    // El reporte dice de qué equipo sale la cifra, no sólo el total.
    $da = collect(omDataset($this->period)['statement'])->firstWhere('key', 'da');
    $line = collect($da['lines'])->firstWhere('key', 'adj_depreciacion');
    expect($line['amount'])->toBe('500.00')
        ->and($line['details'])->toHaveCount(1)
        ->and($line['details'][0]['amount'])->toBe('500.00')
        ->and($line['details'][0]['note'])->toBe('$12,000.00 ÷ 24 meses · mes 1 de 24');
});

it('er:revisar encuentra el finiquito en el NOI y no escribe nada', function () {
    F::noiEmployee($this->period, 'PEDRO LOPEZ RUIZ', 'CORDOBA', '2500.00');
    G::import($this->period, F::adminXlsx([['2026-09-04', 1800.00, null, 'S/R', 'FINIQUITO GESTOR', 'CORDOBA']]));
    EstadoResultadosMovement::query()->update(['beneficiary' => 'PEDRO JOSE LOPEZ RUIZ']);
    app(EstadoResultadosProcessor::class)->process($this->period);

    Artisan::call('er:revisar', ['caso' => 'finiquitos']);
    expect(Artisan::output())->toContain('NOI cargado:')->toContain('1 personas')->toContain('2,500.00');
    expect(Artisan::call('er:revisar', ['caso' => 'marcas']))->toBe(0);
});

it('un vehículo a mensualidades es UN activo por su precio total, con los pagos ligados', function () {
    app(ConceptCatalogService::class)->create(['name' => 'Camioneta X', 'match_text' => 'AUTO X', 'direction' => 'cargo', 'treatment' => T::CAPEX], null);
    G::import($this->period, F::adminXlsx([
        ['2026-09-04', 1000.00, null, 'S/R', 'PAGO 1 AUTO X', 'CORPORATIVO'],
        ['2026-09-05', 1100.00, null, 'S/R', 'PAGO 2 AUTO X', 'CORPORATIVO'],
    ]));
    app(EstadoResultadosProcessor::class)->process($this->period);
    $args = ['--nombre' => 'Camioneta X', '--buscar' => 'auto x', '--meses' => 48, '--aplicar' => true];

    expect(Artisan::call('er:registrar-activos', $args))->toBe(1) // sin costo no adivina
        ->and(EstadoResultadosAsset::query()->count())->toBe(0);
    expect(Artisan::call('er:registrar-activos', $args + ['--costo' => 48000]))->toBe(0);
    Artisan::call('er:registrar-activos', $args + ['--costo' => 48000]);

    $panel = app(AssetService::class)->panel($this->period);
    expect($panel['assets'])->toHaveCount(1)
        ->and($panel['assets'][0]['cost'])->toBe('48000.00')
        ->and($panel['assets'][0]['sources'])->toHaveCount(2)
        ->and($panel['summary']['depreciation'])->toBe('1000.00')
        ->and($panel['pending'])->toBe([]);
});

it('er:revisar folios junta los pagos en partes de una requisición y dice si cuadra', function () {
    F::erp($this->period, 'CORDOBA', 'REQ-AB12C', '900.00', '2026-09-20', 'Mantenimiento', 'FORMATERIA');
    G::import($this->period, F::adminXlsx([
        ['2026-09-04', 400.00, null, 'REQ-AB12C', 'ANTICIPO FORMATERIA', 'CORDOBA'],
        ['2026-09-09', 450.00, null, 'REQ-AB12C', 'LIQUIDACION FORMATERIA', 'CORDOBA'],
    ]));
    app(EstadoResultadosProcessor::class)->process($this->period);
    EstadoResultadosMovement::query()->update(['auto_treatment' => T::PENDIENTE]);

    expect(Artisan::call('er:revisar', ['caso' => 'folios']))->toBe(0)
        ->and(Artisan::output())->toContain('banco $850.00 · ERP $900.00 · diferencia $-50.00');
});
