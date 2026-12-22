<?php

use App\Models\EstadoResultados\EstadoResultadosClassification;
use App\Models\EstadoResultados\EstadoResultadosConceptRule;
use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/** er:pendientes / er:clasificar-lote (22-dic-2026): clasificar muchos conceptos de un golpe. */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    $this->period = F::period();
    F::erp($this->period, 'CORPORATIVO', 'REQ-90', '900.00', '2026-09-03', 'Pólizas', 'POLIZA OFICINA');
    F::erp($this->period, 'CORPORATIVO', 'REQ-91', '500.00', '2026-09-03', 'Rentas', 'POLIZA DIFERENTE');
    G::import($this->period, F::adminXlsx([
        ['2026-09-02', 300.00, null, 'S/R', 'POLIZA SEGURO 01', 'CORPORATIVO'],
        ['2026-09-09', 300.00, null, 'S/R', 'PÓLIZA SEGURO 02', 'CORDOBA'],
        ['2026-09-10', 450.00, null, 'REQ-91', 'POLIZA DIFERENTE', 'CORPORATIVO'],
        ['2026-09-04', 800.00, null, 'S/R', 'PAPELERIA', 'CORPORATIVO'],
        ['2026-09-05', 200.00, null, 'S/R', 'PAPELERIA', 'CORDOBA'],
    ]));
    app(EstadoResultadosProcessor::class)->process($this->period);
    $this->file = tempnam(sys_get_temp_dir(), 'lote');
    file_put_contents($this->file, "# lote\nPOLIZA ; cargo ; contiene ; puente_terceros ; Pólizas\nPAPELERIA;cargo;exacto;opex_corporativo;Papelería;corporativo\n");
});

afterEach(fn () => @unlink($this->file));

it('lista los pendientes agrupados y la vista previa no guarda nada', function () {
    Artisan::call('er:pendientes');
    expect(Artisan::output())->toContain('POLIZA SEGURO')->toContain('PAPELERIA')->toContain('erp | cargo');

    expect(Artisan::call('er:clasificar-lote', ['archivo' => $this->file]))->toBe(0)
        ->and(Artisan::output())->toContain('Vista previa')
        ->and(EstadoResultadosConceptRule::query()->where('match_text', 'POLIZA')->exists())->toBeFalse()
        ->and(EstadoResultadosClassification::query()->count())->toBe(0);
});

it('aplica regla al banco, a mano al ERP y al ámbito; respeta folios con diferencias y es repetible', function () {
    $bulk = app(BulkClassificationService::class);
    $count = fn () => count(array_filter($bulk->load()['rows'], fn ($r) => $r['treatment'] === T::PENDIENTE));
    $before = $count();
    $plan = $bulk->plan($bulk->parse(file_get_contents($this->file))['lines'], $bulk->load()['rows']);
    $solved = array_sum(array_column($plan, 'pending'));

    Artisan::call('er:clasificar-lote', ['archivo' => $this->file, '--aplicar' => true]);
    app(EstadoResultadosProcessor::class)->process($this->period);

    // Lo que prometió la vista previa es exactamente lo que se resolvió.
    expect($solved)->toBe(4)->and($before - $count())->toBe($solved);
    $auto = EstadoResultadosMovement::query()->pluck('auto_treatment', 'concept');
    expect($auto['POLIZA SEGURO 01'])->toBe(T::PUENTE_TERCEROS)
        ->and($auto['PÓLIZA SEGURO 02'])->toBe(T::PUENTE_TERCEROS)
        ->and($auto['POLIZA DIFERENTE'])->toBe(T::PENDIENTE);
    expect(EstadoResultadosClassification::query()->pluck('item_source')->sort()->values()->all())->toBe(['banco', 'erp']);

    Artisan::call('er:clasificar-lote', ['archivo' => $this->file, '--aplicar' => true]);
    expect(EstadoResultadosConceptRule::query()->where('match_text', 'POLIZA')->count())->toBe(1)
        ->and(EstadoResultadosClassification::query()->count())->toBe(2);
});

it('un lote con una línea inválida no guarda nada', function () {
    file_put_contents($this->file, "POLIZA;cargo;contiene;puente_terceros;Pólizas\nLUZ AGUA;cargo;contiene;no_existe;Luz\n");
    expect(Artisan::call('er:clasificar-lote', ['archivo' => $this->file, '--aplicar' => true]))->toBe(1)
        ->and(EstadoResultadosConceptRule::query()->where('match_text', 'POLIZA')->exists())->toBeFalse();
});

it('licencias, dominios y servidores del ERP son OPEX con su propio nombre y «DEPOSITO PRESTAMO BBVA» es aportación al crédito', function () {
    foreach (['Compra de licencia chatgpt' => 'REQ-92', 'Compra de software manejador de dominios' => 'REQ-93', 'SERVIDOR VIRTUAL RRHH OCTUBRE' => 'REQ-94', 'registro de marca ante el IMPI' => 'REQ-95'] as $obs => $folio) {
        F::erp($this->period, 'CORPORATIVO', $folio, '400.00', '2026-09-03', 'Software Póliza Anual', 'LICENCIAS, MEMBRESIAS, SUSCRIPCIONES')->update(['observations' => $obs]);
    }
    G::import($this->period, F::adminXlsx([['2026-09-02', null, 6345.18, 'S/R', 'DEPOSITO PRESTAMO BBVA', 'CORDOBA']]));
    app(EstadoResultadosProcessor::class)->process($this->period);

    $rows = collect(app(BulkClassificationService::class)->load()['rows']);
    $software = $rows->where('concept', 'LICENCIAS, MEMBRESIAS, SUSCRIPCIONES');
    expect($software->pluck('treatment')->unique()->values()->all())->toBe([T::OPEX_CORPORATIVO])
        ->and($software->pluck('concept_gasto')->values()->all())->toBe(['Licencias y suscripciones', 'Dominios y hosting', 'Servidores', 'Registro de marca'])
        ->and($rows->firstWhere('concept', 'DEPOSITO PRESTAMO BBVA')['rule_code'])->toBe('aportacion_credito');
});

it('filtra por concepto exacto y clasifica un «PAGO» genérico por su observación', function () {
    G::import($this->period, F::adminXlsx([
        ['2026-09-02', 100.00, null, 'S/R', 'PAGO', 'CORPORATIVO'],
        ['2026-09-03', 100.00, null, 'S/R', 'PAGO LIMPIEZA', 'CORPORATIVO'],
    ]));
    EstadoResultadosMovement::query()->where('concept', 'PAGO')->update(['observations' => 'PAGO SERVIDOR LENDUS']);
    app(EstadoResultadosProcessor::class)->process($this->period);

    Artisan::call('er:pendientes', ['--concepto' => ['PAGO'], '--detalle' => true]);
    expect(Artisan::output())->toContain('PENDIENTES: 1 de')->toContain('SERVIDOR LENDUS')->not->toContain('LIMPIEZA');

    file_put_contents($this->file, "observaciones=SERVIDOR LENDUS;cargo;contiene;opex_corporativo;Servidores\n");
    Artisan::call('er:clasificar-lote', ['archivo' => $this->file, '--aplicar' => true]);
    app(EstadoResultadosProcessor::class)->process($this->period);
    expect(EstadoResultadosMovement::query()->where('concept', 'PAGO')->value('auto_treatment'))->toBe(T::OPEX_CORPORATIVO);

    Artisan::call('er:pendientes', ['--concepto' => ['PAGO'], '--detalle' => true, '--todos' => true]);
    expect(Artisan::output())->toContain('OPEX Corporativo');
});
