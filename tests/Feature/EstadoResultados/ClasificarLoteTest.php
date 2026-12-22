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
