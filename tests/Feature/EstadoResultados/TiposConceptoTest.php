<?php

use App\Models\EstadoResultados\EstadoResultadosClassification;
use App\Models\EstadoResultados\EstadoResultadosConceptRule;
use App\Models\EstadoResultados\EstadoResultadosConceptType;
use App\Models\EstadoResultados\EstadoResultadosConceptTypeLog;
use App\Models\Period;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Classification\ConceptTypeDefaults;
use App\Services\EstadoResultados\Classification\ConceptTypeService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\Treatment as T;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/**
 * Tipos de gasto e ingreso (02-dic-2026): catálogo administrable («Software y suscripciones»,
 * «Intereses bancarios cobrados»…) con su sección del ER. Reglas y clasificaciones manuales
 * pueden apuntar a un tipo: el tratamiento sale del tipo y la línea del ER lleva su nombre.
 * Cambiar el tratamiento del tipo cambia la firma del catálogo; sin tipo, todo como antes.
 */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
});

function tcType(array $over = []): EstadoResultadosConceptType
{
    return app(ConceptTypeService::class)->create(array_replace([
        'name' => 'Software y suscripciones', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO,
    ], $over), null);
}

function tcRule(array $over = []): EstadoResultadosConceptRule
{
    return app(ConceptCatalogService::class)->create(array_replace([
        'name' => 'Licencias Microsoft', 'match_text' => 'microsoft', 'match_mode' => 'contiene',
        'fields' => ['concept', 'observations'], 'account_slot' => null, 'direction' => 'cualquiera',
        'treatment' => T::OPEX_CORPORATIVO, 'priority' => 100,
    ], $over), null);
}

function tcBuild(Period $period, bool $process = true): array
{
    if ($process) {
        app(EstadoResultadosProcessor::class)->process($period);
    }

    return app(EstadoResultadosDatasetBuilder::class)->build($period, 'CONSOLIDADO');
}

/** Líneas de las categorías de OPEX (label => amount). */
function tcOpexLines(array $d): array
{
    $opex = collect($d['statement'])->firstWhere('key', 'opex');

    return collect($opex['categories'])->flatMap(fn ($c) => $c['lines'])->pluck('amount', 'label')->all();
}

/** Líneas de la sección financiera (label => amount con signo). */
function tcFinLines(array $d): array
{
    return collect(collect($d['statement'])->firstWhere('key', 'financiero')['lines'])->pluck('amount', 'label')->all();
}

it('crea, valida y administra tipos con bitácora; HTTP sólo con el permiso «catalogo»', function () {
    $svc = app(ConceptTypeService::class);
    $type = tcType(['description' => 'Licencias y nube']);

    expect($svc->present($type))->toMatchArray([
        'name' => 'Software y suscripciones', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO, 'active' => true,
    ])->and($svc->present($type)['impact']['key'])->toBe('ebitda')
        ->and(ConceptTypeService::impact(T::GASTO_FINANCIERO)['key'])->toBe('ebt')
        ->and(ConceptTypeService::impact(T::PERSONAL_SOCIOS)['key'])->toBe('despues_utilidad')
        ->and(ConceptTypeService::impact(T::CAPEX)['key'])->toBe('fuera');

    expect(fn () => tcType(['name' => 'software Y suscripciones']))->toThrow(InvalidArgumentException::class, 'Ya existe');
    expect(fn () => tcType(['name' => 'Otro', 'treatment' => T::PENDIENTE]))->toThrow(InvalidArgumentException::class);
    expect(fn () => tcType(['name' => 'Otro', 'kind' => 'raro']))->toThrow(InvalidArgumentException::class);

    // Semilla idempotente y sin cifras.
    expect(ConceptTypeDefaults::install())->toBe(count(ConceptTypeDefaults::TYPES) - 1) // «Software y suscripciones» ya existía
        ->and(ConceptTypeDefaults::install())->toBe(0);

    $body = ['name' => 'Publicidad digital', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO];
    $viewer = G::userWith([]);
    $this->actingAs($viewer)->getJson('/estado-resultados/tipos-concepto')->assertOk()->assertJsonPath('types.0.name', fn ($n) => is_string($n));
    $this->actingAs($viewer)->postJson('/estado-resultados/tipos-concepto', $body)->assertForbidden();

    $editor = G::userWith(['catalogo']);
    $id = $this->actingAs($editor)->postJson('/estado-resultados/tipos-concepto', $body)->assertCreated()
        ->assertJsonPath('type.created_by', $editor->name)->json('type.id');
    $this->actingAs($editor)->postJson('/estado-resultados/tipos-concepto', ['treatment' => T::CONCILIADO_ERP] + $body)->assertUnprocessable();
    $this->actingAs($editor)->putJson("/estado-resultados/tipos-concepto/{$id}", ['description' => 'Meta y Google'] + $body)->assertOk();
    $this->actingAs($editor)->patchJson("/estado-resultados/tipos-concepto/{$id}/estado", ['active' => false])->assertOk()->assertJsonPath('type.active', false);
    $this->actingAs($editor)->getJson("/estado-resultados/tipos-concepto/{$id}/historial")->assertOk()->assertJsonCount(3, 'logs');

    // Desactivado: ya no se puede elegir en una regla nueva.
    expect(fn () => tcRule(['concept_type_id' => $id]))->toThrow(InvalidArgumentException::class, 'desactivado');

    // En uso no se borra (se desactiva); sin uso sí.
    $used = tcType(['name' => 'Renta corporativa']);
    tcRule(['concept_type_id' => $used->id]);
    $this->actingAs($editor)->deleteJson("/estado-resultados/tipos-concepto/{$used->id}")->assertUnprocessable();
    $this->actingAs($editor)->deleteJson("/estado-resultados/tipos-concepto/{$id}")->assertOk();
    expect(EstadoResultadosConceptType::query()->find($id))->toBeNull()
        ->and(EstadoResultadosConceptTypeLog::query()->where('type_id', $id)->pluck('action')->all())->toBe(['creado', 'editado', 'desactivado', 'borrado']);
});

it('una regla con tipo toma el tratamiento del tipo y el ER agrupa la línea con el nombre del tipo', function () {
    $period = F::period();
    G::import($period, F::adminXlsx([
        ['2026-09-03', 3500.00, null, 'S/R', 'MICROSOFT 365', 'CORPORATIVO'],
        ['2026-09-04', 1500.00, null, 'S/R', 'ADOBE CREATIVE', 'CORPORATIVO'],
    ]));
    $type = tcType();
    // El tratamiento enviado se ignora: manda el del tipo.
    $rule = tcRule(['concept_type_id' => $type->id, 'treatment' => T::CAPEX]);
    tcRule(['name' => 'Adobe', 'match_text' => 'adobe', 'concept_type_id' => $type->id, 'treatment' => T::CAPEX]);
    expect($rule->treatment)->toBe(T::OPEX_CORPORATIVO)
        ->and(app(ConceptCatalogService::class)->present($rule)['concept_type_name'])->toBe('Software y suscripciones');

    $d = tcBuild($period);
    $m = collect($d['movements'])->firstWhere('concept', 'MICROSOFT 365');
    expect($m['treatment'])->toBe(T::OPEX_CORPORATIVO)
        ->and($m['treatment_source'])->toBe('catalogo')
        ->and($m['concept_type']['name'])->toBe('Software y suscripciones');

    $lines = tcOpexLines($d);
    expect($lines['Software y suscripciones'] ?? null)->toBe('5000.00')
        ->and($lines)->not->toHaveKey('Bancos · Licencias Microsoft');
});

it('la clasificación manual con tipo usa su tratamiento y su línea (también en financiero)', function () {
    $period = F::period();
    G::import($period, F::adminXlsx([
        ['2026-09-05', null, 850.00, 'S/R', 'INTERESES GANADOS', 'CORPORATIVO'],
        ['2026-09-06', 400.00, null, 'S/R', 'FACEBOOK ADS', 'CORPORATIVO'],
    ]));
    $ingreso = tcType(['name' => 'Intereses bancarios cobrados', 'kind' => 'ingreso', 'treatment' => T::INGRESO_NO_OPERATIVO]);
    $publicidad = tcType(['name' => 'Publicidad', 'treatment' => T::OPEX_CORPORATIVO]);
    $d = tcBuild($period);
    $svc = app(ClassificationService::class);
    $item = fn ($concept) => (fn ($m) => ['fingerprint' => $m['fingerprint'], 'source' => 'banco', 'current' => $m['treatment'], 'current_type' => null])(collect($d['movements'])->firstWhere('concept', $concept));

    // El tratamiento enviado se reemplaza por el del tipo.
    expect($svc->classify($period, [$item('INTERESES GANADOS')], T::PENDIENTE, 'Rendimiento de la cuenta', null, null, $ingreso->id))->toBe(1);
    $svc->classify($period, [$item('FACEBOOK ADS')], T::OPEX_CORPORATIVO, 'Campaña de septiembre', null, null, $publicidad->id);

    $d = tcBuild($period, false);
    $m = collect($d['movements'])->firstWhere('concept', 'INTERESES GANADOS');
    expect($m['treatment'])->toBe(T::INGRESO_NO_OPERATIVO)
        ->and($m['override']['concept_type_id'])->toBe($ingreso->id)
        ->and(tcFinLines($d)['Intereses bancarios cobrados'] ?? null)->toBe('850.00')
        ->and(tcFinLines($d)['Ingresos no operativos clasificados desde bancos'] ?? null)->toBe('0.00')
        ->and(tcOpexLines($d)['Publicidad'] ?? null)->toBe('400.00')
        ->and($svc->history($period->id, $m['fingerprint'])[0]['concept_type_name'])->toBe('Intereses bancarios cobrados');

    // Mismo tipo y tratamiento: no ensucia la bitácora.
    expect($svc->classify($period, [['current' => T::INGRESO_NO_OPERATIVO, 'current_type' => $ingreso->id] + $item('INTERESES GANADOS')], T::INGRESO_NO_OPERATIVO, 'Otra vez', null, null, $ingreso->id))->toBe(0);
});

it('editar el tratamiento del tipo cambia la firma, la clasificación y las manuales de periodos abiertos (nunca aprobados)', function () {
    $period = F::period();
    G::import($period, F::adminXlsx([
        ['2026-09-03', 3500.00, null, 'S/R', 'MICROSOFT 365', 'CORPORATIVO'],
        ['2026-09-07', 900.00, null, 'S/R', 'CARGO VARIO', 'CORPORATIVO'],
    ]));
    $type = tcType(['name' => 'Cargos del banco', 'treatment' => T::OPEX_CORPORATIVO]);
    $rule = tcRule(['concept_type_id' => $type->id]);
    $d = tcBuild($period);
    $vario = collect($d['movements'])->firstWhere('concept', 'CARGO VARIO');
    app(ClassificationService::class)->classify($period, [['fingerprint' => $vario['fingerprint'], 'source' => 'banco', 'current' => $vario['treatment']]], T::OPEX_CORPORATIVO, 'Cargo del banco', null, null, $type->id);

    $catalog = app(ConceptCatalogService::class);
    $before = $catalog->signature();
    expect(tcBuild($period, false)['sources']['procesamiento']['stale_catalog'])->toBeFalse();

    // Renombrar no cambia la firma (la línea toma el nombre al construir el ER).
    app(ConceptTypeService::class)->update($type, ['name' => 'Comisiones y cargos del banco', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO], null);
    expect($catalog->signature())->toBe($before)
        ->and(tcOpexLines(tcBuild($period, false))['Comisiones y cargos del banco'] ?? null)->toBe('4400.00');

    $res = app(ConceptTypeService::class)->update($type->fresh(), ['name' => 'Comisiones y cargos del banco', 'kind' => 'gasto', 'treatment' => T::GASTO_FINANCIERO], null);
    expect($res['rules'])->toBe(1)->and($res['classifications'])->toBe(1)
        ->and($catalog->signature())->not->toBe($before)
        ->and($rule->fresh()->treatment)->toBe(T::GASTO_FINANCIERO);

    $stale = tcBuild($period, false);
    expect($stale['sources']['procesamiento']['stale_catalog'])->toBeTrue()
        ->and(collect($stale['movements'])->firstWhere('concept', 'CARGO VARIO')['treatment'])->toBe(T::GASTO_FINANCIERO);

    $fresh = tcBuild($period);
    expect($fresh['sources']['procesamiento']['stale_catalog'])->toBeFalse()
        ->and(collect($fresh['movements'])->firstWhere('concept', 'MICROSOFT 365')['treatment'])->toBe(T::GASTO_FINANCIERO)
        ->and(tcFinLines($fresh)['Comisiones y cargos del banco'] ?? null)->toBe('-4400.00')
        ->and(tcOpexLines($fresh))->not->toHaveKey('Comisiones y cargos del banco');

    // Periodo aprobado: su clasificación manual nunca se pisa.
    $this->partialMock(PeriodLockGuard::class, fn ($mock) => $mock->shouldReceive('isLocked')->andReturn(true));
    $rows = EstadoResultadosClassification::query()->count();
    $res = app(ConceptTypeService::class)->update($type->fresh(), ['name' => 'Comisiones y cargos del banco', 'kind' => 'gasto', 'treatment' => T::OPEX_CORPORATIVO], null);
    expect($res['classifications'])->toBe(0)->and($res['locked_periods'])->toBe(1)
        ->and(EstadoResultadosClassification::query()->count())->toBe($rows);
});

it('sin tipo todo funciona como hoy: misma firma, mismas líneas «Bancos · …»', function () {
    $period = F::period();
    G::import($period, F::adminXlsx([['2026-09-03', 15000.00, null, 'S/R', 'RENTA OFICINA', 'CORPORATIVO']]));
    tcRule(['name' => 'Renta de oficinas', 'match_text' => 'renta oficina']);
    $catalog = app(ConceptCatalogService::class);
    $before = $catalog->signature();
    $parts = array_map(fn ($r) => [$r['id'], $r['name'], $r['norm'], $r['mode'], $r['fields'], $r['account_slot'], $r['direction'], $r['treatment'], $r['priority']], $catalog->activeRules());
    expect($before)->toBe(hash('sha256', json_encode($parts, JSON_UNESCAPED_UNICODE)));

    ConceptTypeDefaults::install(); // crear tipos no altera reglas sin tipo
    expect($catalog->signature())->toBe($before);

    $d = tcBuild($period);
    $m = collect($d['movements'])->firstWhere('concept', 'RENTA OFICINA');
    expect($m['concept_type'])->toBeNull()
        ->and(tcOpexLines($d)['Bancos · Renta de oficinas'] ?? null)->toBe('15000.00');
});
