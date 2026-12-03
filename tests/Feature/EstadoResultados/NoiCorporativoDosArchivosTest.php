<?php

use App\Models\EstadoResultados\EstadoResultadosPayrollLine;
use App\Models\EstadoResultados\EstadoResultadosPayrollUpload;
use App\Models\Period;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Import\CorporatePayrollUploadService;
use App\Services\EstadoResultados\Import\EstadoResultadosImportException;
use App\Services\EstadoResultados\Reconciliation\CorporatePayrollRepository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/**
 * 02-dic-2026: el NOI de corporativo admite DOS archivos por periodo, «NOI fiscal» y «NOI», que
 * se SUMAN por colaborador. Cada ranura se sustituye/quita sola; el mismo archivo en las dos se
 * rechaza (sería doble conteo). Las cargas anteriores (sin ranura) cuentan como «NOI».
 * Datos 100 % sintéticos.
 */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    Storage::fake('local');
});

/** NOI sintético (mismo layout que el NOI de sucursales). */
function ncdXlsx(array $employees): string
{
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet();
    $ws->fromArray(['MR LANA · NÓMINA CORPORATIVO (sintético)'], null, 'A1');
    $ws->fromArray(['CLAVE', 'NOMBRE DEL TRABAJADOR', 'CONCEPTO', 'IMPORTE'], null, 'A3');
    $r = 4;
    foreach ($employees as $code => [$name, $concepts]) {
        $ws->fromArray([null, 'Clave del trabajador : '.$code], null, 'A'.$r++);
        $first = true;
        foreach ($concepts as [$concept, $amount]) {
            $ws->fromArray([null, $first ? $name : null, $concept, $amount], null, 'A'.$r++);
            $first = false;
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'noicd').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

function ncdImport(Period $period, string $path, string $variant): array
{
    return app(CorporatePayrollUploadService::class)->importPath($period, $path, basename($path), null, null, $variant);
}

function ncdBuild(Period $period): array
{
    return app(EstadoResultadosDatasetBuilder::class)->build($period, 'CONSOLIDADO');
}

function ncdPost($test, $user, Period $period, string $path, ?string $variant)
{
    return $test->actingAs($user)->post("/estado-resultados/{$period->id}/cargas/noi-corporativo",
        array_filter(['variant' => $variant, 'file' => new UploadedFile($path, 'noi.xlsx', null, null, true)]),
        ['Accept' => 'application/json']);
}

it('suma NOI fiscal + NOI por colaborador y el item guarda cuánto viene de cada archivo', function () {
    $period = F::period();
    ncdImport($period, ncdXlsx([
        7 => ['ANA LOPEZ PEREZ', [['P001 SUELDO', 10000]]],
        8 => ['LUIS GARCIA RUIZ', [['P001 SUELDO', 4000]]],
    ]), 'fiscal');
    ncdImport($period, ncdXlsx([
        7 => ['ANA LOPEZ PEREZ', [['P020 ASIMILADOS', 6000], ['D001 ISR', -500]]],
        9 => ['RAUL DIAZ SOTO', [['P001 SUELDO', 3000]]],
    ]), 'noi');

    $corp = app(CorporatePayrollRepository::class)->forPeriod($period->id);
    $ana = collect($corp['employees'])->firstWhere('name', 'ANA LOPEZ PEREZ');
    expect($corp['uploads']['fiscal'])->not->toBeNull()
        ->and($corp['uploads']['noi'])->not->toBeNull()
        ->and($corp['upload']->id)->toBe($corp['uploads']['noi']->id)
        ->and($corp['employees'])->toHaveCount(3)
        ->and($ana)->toMatchArray(['percepciones' => '16000.00', 'percepciones_fiscal' => '10000.00', 'percepciones_noi' => '6000.00', 'deducciones' => '500.00']);

    $d = ncdBuild($period);
    expect($d['controls']['nomina_corporativa'])->toBe('23000.00');
    $items = collect($d['movements'])->where('source', 'noi_corp');
    $anaItem = $items->firstWhere('beneficiary', 'ANA LOPEZ PEREZ');
    expect($items)->toHaveCount(3)
        ->and($anaItem['cargo'])->toBe('16000.00')
        ->and($anaItem['payroll_split'])->toBe(['fiscal' => '10000.00', 'noi' => '6000.00'])
        ->and($anaItem['observations'])->toContain('NOI fiscal $10,000.00')->toContain('NOI $6,000.00');

    $src = $d['sources']['noi_corporativo'];
    $check = collect($d['sources']['checklist']['items'])->firstWhere('key', 'noi_corporativo');
    expect($src['total_percepciones'])->toBe('23000.00')
        ->and($src['uploads']['fiscal']['variant'])->toBe('fiscal')
        ->and($src['uploads']['noi']['total_percepciones'])->toBe('9000.00')
        ->and($check['state'])->toBe('lista')
        ->and($check['message'])->not->toContain('Aviso: falta');
});

it('con un solo archivo la fuente queda lista y avisa (sin bloquear) que falta el otro', function () {
    $period = F::period();
    ncdImport($period, ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P001 SUELDO', 10000]]]]), 'fiscal');

    $d = ncdBuild($period);
    $check = collect($d['sources']['checklist']['items'])->firstWhere('key', 'noi_corporativo');
    expect($d['controls']['nomina_corporativa'])->toBe('10000.00')
        ->and($check['state'])->toBe('lista')
        ->and($check['reason'])->toBeNull()
        ->and($check['message'])->toContain('falta el «NOI»')
        ->and($check['action'])->toMatchArray(['slot' => 'noi_corporativo', 'part' => 2])
        ->and($d['sources']['noi_corporativo']['uploads']['noi'])->toBeNull();
});

it('sustituir un archivo sólo cambia su ranura; quitarlo tampoco toca la otra', function () {
    $period = F::period();
    $admin = G::admin();
    $fiscal = ncdImport($period, ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P001 SUELDO', 10000]]]]), 'fiscal')['upload'];
    $noi1 = ncdImport($period, ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P020 ASIMILADOS', 6000]]]]), 'noi')['upload'];

    // Otro archivo en la ranura «NOI»: sustituye sólo esa ranura.
    $noi2 = ncdImport($period, ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P020 ASIMILADOS', 7000]]]]), 'noi')['upload'];
    expect($noi1->fresh()->status)->toBe(EstadoResultadosPayrollUpload::STATUS_REPLACED)
        ->and($noi1->fresh()->superseded_by_upload_id)->toBe($noi2->id)
        ->and($fiscal->fresh()->status)->toBe(EstadoResultadosPayrollUpload::STATUS_LOADED)
        ->and(EstadoResultadosPayrollLine::query()->where('upload_id', $fiscal->id)->count())->toBe(1)
        ->and(EstadoResultadosPayrollLine::query()->where('upload_id', $noi1->id)->count())->toBe(0)
        ->and(ncdBuild($period)['controls']['nomina_corporativa'])->toBe('17000.00');

    // Quitar la ranura «NOI» (endpoint): el fiscal se sigue sumando.
    $this->actingAs($admin)->deleteJson("/estado-resultados/{$period->id}/cargas/noi-corporativo/noi")
        ->assertOk()->assertJsonPath('upload.id', $noi2->id);
    expect($noi2->fresh()->status)->toBe(EstadoResultadosPayrollUpload::STATUS_REPLACED)
        ->and($fiscal->fresh()->status)->toBe(EstadoResultadosPayrollUpload::STATUS_LOADED)
        ->and(ncdBuild($period)['controls']['nomina_corporativa'])->toBe('10000.00');

    // Ya no hay nada que quitar en «NOI»; ranura inválida no existe como ruta.
    $this->actingAs($admin)->deleteJson("/estado-resultados/{$period->id}/cargas/noi-corporativo/noi")->assertStatus(404);
    $this->actingAs($admin)->deleteJson("/estado-resultados/{$period->id}/cargas/noi-corporativo/otro")->assertNotFound();

    // Sin permiso de cargar no se quita.
    $this->actingAs(G::userWith(['ver']))->deleteJson("/estado-resultados/{$period->id}/cargas/noi-corporativo/fiscal")->assertForbidden();
    expect($fiscal->fresh()->status)->toBe(EstadoResultadosPayrollUpload::STATUS_LOADED);
});

it('el mismo archivo en las dos ranuras se rechaza (sería doble conteo); en su ranura es idempotente', function () {
    $period = F::period();
    $admin = G::admin();
    $path = ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P001 SUELDO', 10000]]]]);

    ncdPost($this, $admin, $period, $path, 'fiscal')->assertOk()->assertJsonPath('upload.variant', 'fiscal');
    ncdPost($this, $admin, $period, $path, 'fiscal')->assertOk()->assertJsonPath('idempotent', true);
    ncdPost($this, $admin, $period, $path, 'noi')->assertStatus(422)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'NOI fiscal') && str_contains($m, 'dos veces'));
    expect(fn () => ncdImport($period, $path, 'noi'))->toThrow(EstadoResultadosImportException::class);

    expect(EstadoResultadosPayrollUpload::query()->where('period_id', $period->id)->count())->toBe(1)
        ->and(ncdBuild($period)['controls']['nomina_corporativa'])->toBe('10000.00');

    ncdPost($this, $admin, $period, $path, 'otra')->assertStatus(422);
});

it('una carga vieja (sin ranura) sigue funcionando como «NOI» y se suma al fiscal nuevo', function () {
    $period = F::period();
    // Carga como antes: sin variant (servicio y endpoint).
    $old = app(CorporatePayrollUploadService::class)->importPath($period, ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P001 SUELDO', 5000]]]]), 'viejo.xlsx', null)['upload'];
    expect($old->fresh()->variant)->toBe(EstadoResultadosPayrollUpload::VARIANT_NOI);

    $d = ncdBuild($period);
    expect($d['controls']['nomina_corporativa'])->toBe('5000.00')
        ->and($d['sources']['noi_corporativo']['upload']['id'])->toBe($old->id)
        ->and($d['sources']['noi_corporativo']['uploads']['noi']['id'])->toBe($old->id);

    ncdPost($this, G::admin(), $period, ncdXlsx([8 => ['LUIS GARCIA RUIZ', [['P001 SUELDO', 2000]]]]), null)->assertOk()->assertJsonPath('upload.variant', 'noi');
    expect($old->fresh()->status)->toBe(EstadoResultadosPayrollUpload::STATUS_REPLACED);

    ncdImport($period, ncdXlsx([7 => ['ANA LOPEZ PEREZ', [['P001 SUELDO', 1000]]]]), 'fiscal');
    expect(ncdBuild($period)['controls']['nomina_corporativa'])->toBe('3000.00');
});
