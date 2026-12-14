<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeAlias;
use App\Models\EmployeeBranchAssignment;
use App\Models\EmployeeMatchRejection;
use App\Models\Period;
use App\Models\User;
use App\Services\EmployeeNameCanonicalizer;
use App\Services\Identity\IdentityMergeService;
use App\Services\Identity\IdentityReviewService;

/**
 * Caso tipo (14-dic-2026): ROBERTO MEZAS RIOS (NOI / People, con nómina) y
 * ROBERTO MEZAZ RIOS (Lendus, con cobranza/colocación/cartera). La regla
 * automática pide ≥3 palabras idénticas, así que nunca los juntaba.
 */
beforeEach(fn () => IdentityMergeService::flush());

function identityEmployee(string $name, string $source = 'noi'): Employee
{
    return Employee::query()->create([
        'full_name' => $name,
        'normalized_name' => app(EmployeeNameCanonicalizer::class)->normalize($name),
        'is_active' => true,
        'source_system' => $source,
    ]);
}

it('does not merge a 3-word name with one different letter on its own', function () {
    $map = app(EmployeeNameCanonicalizer::class)->buildCanonicalMap(
        ['ROBERTO MEZAS RIOS', 'ROBERTO MEZAZ RIOS'],
        ['ROBERTO MEZAS RIOS'],
    );

    expect($map['roberto mezaz rios'])->toBe('roberto mezaz rios');
});

it('merges MEZAZ into MEZAS for every consumer once the user says they are the same person', function () {
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS', 'lendus_cobranza');

    app(IdentityMergeService::class)->merge($mezas, $mezaz, null, null, null);

    $map = app(EmployeeNameCanonicalizer::class)->buildCanonicalMap(
        ['ROBERTO MEZAZ RIOS', 'ROBERTO MEZAS RIOS'],
    );

    expect($map['roberto mezaz rios'])->toBe('roberto mezas rios')
        ->and($map['roberto mezas rios'])->toBe('roberto mezas rios')
        ->and($mezaz->fresh()->full_name)->toBe('ROBERTO MEZAS RIOS')
        ->and(EmployeeAlias::query()->where('employee_id', $mezaz->id)->value('source'))->toBe('manual_rename');
});

it('lets the user choose which spelling is the correct name', function () {
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS', 'lendus_cobranza');

    $result = app(IdentityMergeService::class)->merge($mezas, $mezaz, null, null, null, 'Roberto Mezaz Rios');

    expect($result['name'])->toBe('ROBERTO MEZAZ RIOS')
        ->and($mezas->fresh()->full_name)->toBe('ROBERTO MEZAZ RIOS')
        ->and(app(EmployeeNameCanonicalizer::class)->buildCanonicalMap(['ROBERTO MEZAS RIOS'])['roberto mezas rios'])
        ->toBe('roberto mezaz rios');

    // Deshacer devuelve el nombre original.
    app(IdentityMergeService::class)->undo(EmployeeAlias::query()->where('employee_id', $mezas->id)->firstOrFail());
    expect($mezas->fresh()->full_name)->toBe('ROBERTO MEZAS RIOS');
});

it('rejects a correct name that is not one of the two records', function () {
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS');

    app(IdentityMergeService::class)->merge($mezas, $mezaz, null, null, null, 'PEDRO PEREZ');
})->throws(InvalidArgumentException::class);

it('keeps the chosen person as canonical even when the other name is longer', function () {
    $short = identityEmployee('ANA PEREZ LUNA');
    $long = identityEmployee('ANA MARIA PEREZ LUNA', 'lendus_cobranza');

    app(IdentityMergeService::class)->merge($short, $long, null, null, null);

    $map = app(EmployeeNameCanonicalizer::class)->buildCanonicalMap(['ANA MARIA PEREZ LUNA', 'ANA PEREZ LUNA']);

    expect($map['ana maria perez luna'])->toBe('ana perez luna');
});

it('merges a Lendus promoter without employee record by name', function () {
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');

    app(IdentityMergeService::class)->merge($mezas, null, 'Roberto Mezaz Rios', null, null);

    $map = app(EmployeeNameCanonicalizer::class)->buildCanonicalMap(['ROBERTO MEZAZ RIOS']);

    expect($map['roberto mezaz rios'])->toBe('roberto mezas rios');
});

it('never auto-merges a pair marked as different people', function () {
    $a = identityEmployee('MARGARITA JAZMIN NOLASCO DOMINGUEZ');
    $b = identityEmployee('MARGARITA JAZMIN NOLASCO DOMIGUEZ');
    $names = ['MARGARITA JAZMIN NOLASCO DOMINGUEZ', 'MARGARITA JAZMIN NOLASCO DOMIGUEZ'];

    expect(app(EmployeeNameCanonicalizer::class)->buildCanonicalMap($names)['margarita jazmin nolasco domiguez'])
        ->toBe('margarita jazmin nolasco dominguez');

    app(IdentityMergeService::class)->separate($a, $b, 'Son primas', null);

    expect(app(EmployeeNameCanonicalizer::class)->buildCanonicalMap($names)['margarita jazmin nolasco domiguez'])
        ->toBe('margarita jazmin nolasco domiguez')
        ->and(EmployeeMatchRejection::query()->count())->toBe(1);
});

it('separating removes a previous merge and undo removes the alias', function () {
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS');
    $service = app(IdentityMergeService::class);

    $service->merge($mezas, $mezaz, null, null, null);
    $service->separate($mezas, $mezaz, '', null);
    expect(EmployeeAlias::query()->count())->toBe(0)
        ->and($mezaz->fresh()->full_name)->toBe('ROBERTO MEZAZ RIOS');

    $service->merge($mezas, $mezaz, null, null, null);
    expect(EmployeeMatchRejection::query()->count())->toBe(0);

    $service->undo(EmployeeAlias::query()->firstOrFail());
    expect($mezaz->fresh()->full_name)->toBe('ROBERTO MEZAZ RIOS');
    expect(app(EmployeeNameCanonicalizer::class)->buildCanonicalMap(['ROBERTO MEZAZ RIOS', 'ROBERTO MEZAS RIOS'])['roberto mezaz rios'])
        ->toBe('roberto mezaz rios');
});

it('aligns the branch of both records in every period when a branch is chosen', function () {
    $p1 = Period::query()->create(['name' => 'P11', 'code' => 'P11', 'type' => 'monthly', 'year' => 2026, 'month' => 11, 'sequence' => 0, 'start_date' => '2026-10-12', 'end_date' => '2026-11-08', 'is_closed' => false]);
    $p2 = Period::query()->create(['name' => 'P12', 'code' => 'P12', 'type' => 'monthly', 'year' => 2026, 'month' => 12, 'sequence' => 0, 'start_date' => '2026-11-09', 'end_date' => '2026-12-06', 'is_closed' => false]);
    $tenango = Branch::query()->create(['code' => 'TENANGO', 'name' => 'TENANGO DEL VALLE', 'normalized_name' => 'tenango del valle', 'is_active' => true]);
    $atlixco = Branch::query()->create(['code' => 'ATLIXCO', 'name' => 'ATLIXCO', 'normalized_name' => 'atlixco', 'is_active' => true]);
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS');

    foreach ([[$p1, $mezas, $tenango], [$p2, $mezas, $tenango], [$p2, $mezaz, $atlixco]] as [$p, $e, $b]) {
        EmployeeBranchAssignment::query()->create([
            'period_id' => $p->id, 'employee_id' => $e->id, 'branch_id' => $b->id,
            'source_type' => 'lendus', 'match_type' => 'historical', 'confidence' => 0.85, 'was_manual_reviewed' => false,
        ]);
    }

    $result = app(IdentityMergeService::class)->merge($mezas, $mezaz, null, $atlixco->id, null);

    expect($result['assignments'])->toBe(4)
        ->and(EmployeeBranchAssignment::query()->where('branch_id', $tenango->id)->count())->toBe(0)
        ->and(EmployeeBranchAssignment::query()->where('branch_id', $atlixco->id)->count())->toBe(4);
});

it('suggests the payroll person for a one-letter variant and explains why', function () {
    $sim = app(IdentityReviewService::class)->similarity('ROBERTO MEZAZ RIOS', 'ROBERTO MEZAS RIOS');

    expect($sim['score'])->toBe(90)
        ->and($sim['reason'])->toContain('MEZAZ/MEZAS');

    expect(app(IdentityReviewService::class)->similarity('JUAN PEREZ LOPEZ', 'MARIA GOMEZ RUIZ'))->toBeNull();
});

it('merges through the route for a signed-in user and redirects guests', function () {
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS');

    $this->post('/asignaciones-empleado-sucursal/identidades/unir', ['employee_id' => $mezas->id, 'other_employee_id' => $mezaz->id])
        ->assertRedirect();

    $admin = User::factory()->create();
    $response = $this->actingAs($admin)->postJson('/asignaciones-empleado-sucursal/identidades/unir', [
        'employee_id' => $mezas->id,
        'other_employee_id' => $mezaz->id,
    ]);

    $response->assertOk();
    expect(EmployeeAlias::query()->where('source', 'manual_rename')->count())->toBe(1)
        ->and($response->json('message'))->toContain('ROBERTO MEZAS RIOS');
});

it('end to end: after merging, the payroll row of MEZAS carries the Lendus placement of MEZAZ', function () {
    $period = Period::query()->create(['name' => 'P12', 'code' => 'P12X', 'type' => 'monthly', 'year' => 2026, 'month' => 12, 'sequence' => 0, 'start_date' => '2026-11-09', 'end_date' => '2026-12-06', 'is_closed' => false]);
    $atlixco = Branch::query()->create(['code' => 'ATLIXCO', 'name' => 'ATLIXCO', 'normalized_name' => 'atlixco', 'is_active' => true]);
    $mezas = identityEmployee('ROBERTO MEZAS RIOS');
    $mezaz = identityEmployee('ROBERTO MEZAZ RIOS', 'lendus_cobranza');

    \Illuminate\Support\Facades\DB::table('fact_noi_movements')->insert([
        'period_id' => $period->id, 'employee_id' => $mezas->id, 'concept' => 'Sueldo', 'concept_type' => 'percepcion',
        'amount' => 14808.20, 'created_at' => now(), 'updated_at' => now(),
    ]);
    \Illuminate\Support\Facades\DB::table('fact_placements')->insert([
        'period_id' => $period->id, 'branch_id' => $atlixco->id, 'product_name' => 'CREDITO', 'client_name' => 'CLIENTE',
        'promoter_name' => 'ROBERTO MEZAZ RIOS', 'amount' => 118663, 'operation_date' => '2026-11-20',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $rowFor = function () use ($period, $mezas) {
        $rows = app(\App\Services\Radiography\RadiographySnapshotBuilder::class)->buildAllEmployeeGestorRows($period);

        return collect($rows)->first(fn ($r) => in_array($mezas->id, $r['_employee_ids'] ?? [], true));
    };

    $before = $rowFor();
    expect((float) ($before['colocacion'] ?? 0))->toBe(0.0);

    app(IdentityMergeService::class)->merge($mezas, $mezaz, null, $atlixco->id, null);

    $after = $rowFor();
    expect((float) $after['colocacion'])->toBe(118663.0)
        ->and($after['_employee_ids'])->toContain($mezaz->id)
        ->and(mb_strtoupper($after['name']))->toBe('ROBERTO MEZAS RIOS');
});

it('marks a name as vacancy and recognises it everywhere', function () {
    $service = app(IdentityMergeService::class);

    expect(IdentityMergeService::isVacancy(['TEMIXCO VACANTE']))->toBeFalse();

    $vacancy = $service->markVacancy('Temixco Vacante', 'CUERNAVACA', 'Ruta sin gestor', null);

    expect(IdentityMergeService::isVacancy(['TEMIXCO VACANTE']))->toBeTrue()
        ->and($service->vacancies())->toHaveCount(1)
        ->and(IdentityReviewService::looksVacancy('VACANTE SAN FELIPE ATLACOMULCO'))->toBeTrue()
        ->and(IdentityReviewService::looksVacancy('ROBERTO MEZAS RIOS'))->toBeFalse();

    $service->unmarkVacancy($vacancy);
    expect(IdentityMergeService::isVacancy(['TEMIXCO VACANTE']))->toBeFalse();
});

it('marks vacancies through the route', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/asignaciones-empleado-sucursal/identidades/vacantes', ['name' => 'VACANTE ATITALAQUIA', 'branch' => 'TULA'])
        ->assertOk();

    expect(\App\Models\IdentityVacancy::query()->value('normalized_name'))->toBe('vacante atitalaquia');
});

it('end to end: a vacancy covered by a manager counts for that manager only in the covered periods', function () {
    $p1 = Period::query()->create(['name' => 'P10', 'code' => 'P10C', 'type' => 'monthly', 'year' => 2026, 'month' => 10, 'sequence' => 0, 'start_date' => '2026-09-14', 'end_date' => '2026-10-11', 'is_closed' => false]);
    $p2 = Period::query()->create(['name' => 'P11', 'code' => 'P11C', 'type' => 'monthly', 'year' => 2026, 'month' => 11, 'sequence' => 0, 'start_date' => '2026-10-12', 'end_date' => '2026-11-08', 'is_closed' => false]);
    $branch = Branch::query()->create(['code' => 'CUERNA', 'name' => 'CUERNAVACA', 'normalized_name' => 'cuernavaca', 'is_active' => true]);
    $manager = identityEmployee('LUIS MORA PAZ');

    foreach ([$p1, $p2] as $p) {
        \Illuminate\Support\Facades\DB::table('fact_noi_movements')->insert([
            'period_id' => $p->id, 'employee_id' => $manager->id, 'concept' => 'Sueldo', 'concept_type' => 'percepcion',
            'amount' => 20000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('fact_placements')->insert([
            'period_id' => $p->id, 'branch_id' => $branch->id, 'product_name' => 'CREDITO', 'client_name' => 'CLIENTE',
            'promoter_name' => 'RUTA CENTRO VACANTE', 'amount' => 50000, 'operation_date' => $p->start_date,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $service = app(IdentityMergeService::class);
    $vacancy = $service->markVacancy('RUTA CENTRO VACANTE', 'CUERNAVACA', null, null);
    $service->addCoverage($vacancy, $manager, '2026-10-20', '2026-11-05', null, null);

    $placementOf = function (Period $p) use ($manager) {
        $rows = app(\App\Services\Radiography\RadiographySnapshotBuilder::class)->buildAllEmployeeGestorRows($p);

        return (float) (collect($rows)->first(fn ($r) => in_array($manager->id, $r['_employee_ids'] ?? [], true))['colocacion'] ?? 0);
    };

    expect($placementOf($p1))->toBe(0.0)
        ->and($placementOf($p2))->toBe(50000.0)
        ->and($service->vacancies()[0]['coverages'][0]['periods'])->toHaveCount(1);
});
