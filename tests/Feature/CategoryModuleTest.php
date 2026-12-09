<?php

use App\Models\Branch;
use App\Models\CategoryScheme;
use App\Models\Period;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\Api\EmployeePeriodKpiService;
use App\Services\Api\PeriodBranchKpiService;
use App\Services\Categories\BranchCategoryThresholds;
use App\Services\Categories\EmployeeCategoryService;
use App\Services\HardData\HardDataExcelExporter;
use App\Services\HardData\HardDataPdfExporter;
use App\Services\HardData\HardDataService;
use App\Services\Radiography\RadiographyStyleHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    BranchCategoryThresholds::flush();
});

afterEach(fn () => BranchCategoryThresholds::flush());

/**
 * Módulo «Categorías» (/categorias) y datos de People en Rentabilidad individual
 * (09-dic-2026): mínimos de sucursal configurables (predeterminados intactos),
 * esquemas de colaborador por puesto, y fecha de alta / antigüedad / teléfono /
 * correo corporativo / foto leídos de People solo si concedió la habilidad.
 */
function catBranch(string $name): Branch
{
    return Branch::query()->create(['code' => mb_substr($name, 0, 3).random_int(100, 999), 'name' => $name, 'normalized_name' => mb_strtolower($name), 'is_active' => true]);
}

function catPeriod(int $month = 6): Period
{
    $period = Period::query()->create([
        'name' => "Mes {$month} 2026", 'code' => sprintf('CAT-2026-%02d', $month), 'type' => 'monthly', 'year' => 2026, 'month' => $month,
        'sequence' => 1, 'start_date' => sprintf('2026-%02d-01', $month), 'end_date' => sprintf('2026-%02d-28', $month), 'is_closed' => false,
    ]);
    PeriodSummary::query()->create(['period_id' => $period->id, 'status' => 'generated', 'version' => 1, 'generated_at' => now()]);

    return $period;
}

function catRow(int $id, string $name, Branch $branch, float $ebitda, float $moraPct = 10.0, float $income = 900.0): array
{
    return [
        'employee' => ['id' => $id, 'employee_ids' => [$id], 'full_name' => $name, 'report_name' => $name, 'employee_code' => (string) $id, 'promoter_code' => null, 'position' => null],
        'branch_id' => $branch->id,
        'branch' => ['id' => $branch->id, 'code' => $branch->code, 'name' => $branch->name],
        'report_branch_name' => $branch->name,
        'region' => null,
        'routes' => [],
        'employment' => ['operational_status' => 'ACTIVO', 'roster_status_label' => 'Activo confirmado'],
        'kpis' => [
            'placement' => ['amount' => 1000.0, 'operations' => 2, 'by_product' => []],
            'recovery' => ['total' => 2000.0, 'components' => ['capital' => 2000.0]],
            'portfolio' => ['total' => 5000.0, 'overdue' => 500.0, 'current' => 4500.0, 'mora_pct' => $moraPct, 'buckets' => []],
            'payroll' => ['human_capital_total' => 300.0, 'noi_perceptions' => 300.0, 'noi_deductions' => 0.0, 'concepts' => ['sueldo' => 300.0]],
            'commissions' => 0.0,
            'opex' => ['total' => 50.0, 'items' => []],
            'ebitda' => ['income_base' => $income, 'total_expenses' => 350.0, 'ebitda' => $ebitda, 'margin_pct' => 61.1, 'category' => 'MANTENIDO'],
        ],
    ];
}

function catFakeKpis(array $rows): void
{
    $fake = Mockery::mock(EmployeePeriodKpiService::class);
    $fake->shouldReceive('forPeriod')->andReturn([
        'status' => 'ok', 'message' => null, 'calculated_at' => now()->toIso8601String(), 'radiography_version' => 1, 'rows' => $rows, 'unidentified' => [],
    ]);
    app()->instance(EmployeePeriodKpiService::class, $fake);
}

/** KPIs oficiales por sucursal (lo que leen los indicadores «de su sucursal»). */
function catFakeBranchKpis(array $byBranch): void
{
    $fake = Mockery::mock(PeriodBranchKpiService::class);
    $fake->shouldReceive('forPeriod')->andReturn(['status' => 'ok', 'branches' => array_map(fn (string $name, array $k) => [
        'name' => $name,
        'kpis' => [
            'ebitda' => ['ebitda' => $k['ebitda'], 'margin_pct' => 30.0],
            'placement' => ['amount' => 0.0], 'recovery' => ['total' => 0.0],
            'portfolio' => ['total' => 0.0, 'mora_pct' => $k['mora']],
        ],
    ], array_keys($byBranch), $byBranch)]);
    app()->instance(PeriodBranchKpiService::class, $fake);
}

function catPeople(array $people): void
{
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake(['people.test/api/integracion/v1/colaboradores?*' => Http::response([
        'contrato' => 'people-integracion/1',
        'data' => array_map(fn (array $p) => $p + [
            'id' => random_int(1, 99999), 'numero_empleado' => null, 'clave_noi' => null, 'nombre_completo' => '',
            'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'activo' => true, 'fecha_ingreso' => null, 'fecha_baja' => null,
            'sucursal' => null, 'puesto' => null,
        ], $people),
        'meta' => ['hay_mas' => false, 'siguiente_cursor' => null, 'server_time' => now()->toIso8601String()],
    ])]);
}

function catLevels(array $levels): array
{
    return array_map(fn (array $l) => ['label' => $l[0], 'color' => $l[1], 'conditions' => array_map(
        fn (array $c) => ['metric' => $c[0], 'op' => $c[1], 'value' => $c[2]], $l[2] ?? [])], $levels);
}

it('keeps the usual branch categories until someone edits them', function () {
    expect(BranchCategoryThresholds::current())->toBe(BranchCategoryThresholds::DEFAULTS)
        ->and(RadiographyStyleHelper::ebitdaCategory(1_000_000))->toBe('DIAMANTE')
        ->and(RadiographyStyleHelper::ebitdaCategory(600_000))->toBe('MASTER')
        ->and(RadiographyStyleHelper::ebitdaCategory(300_000))->toBe('SENIOR')
        ->and(RadiographyStyleHelper::ebitdaCategory(100_000))->toBe('JUNIOR')
        ->and(RadiographyStyleHelper::ebitdaCategory(99_999.99))->toBe('MANTENIDO')
        ->and(BranchCategoryThresholds::isCustomized())->toBeFalse();
});

it('falls back to the usual minimums when there is no configuration row', function () {
    CategoryScheme::query()->delete();
    BranchCategoryThresholds::flush();

    expect(RadiographyStyleHelper::ebitdaCategory(650_000))->toBe('MASTER');
});

it('lets an administrator change the branch minimums and restore the defaults', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->put('/categorias/sucursales', ['thresholds' => ['DIAMANTE' => 2_000_000, 'MASTER' => 900_000, 'SENIOR' => 400_000, 'JUNIOR' => 50_000]])
        ->assertSessionHasNoErrors();

    expect(RadiographyStyleHelper::ebitdaCategory(1_000_000))->toBe('MASTER')
        ->and(RadiographyStyleHelper::ebitdaCategory(60_000))->toBe('JUNIOR')
        ->and(BranchCategoryThresholds::isCustomized())->toBeTrue();

    $this->actingAs($admin)->post('/categorias/sucursales/restablecer')->assertSessionHasNoErrors();

    expect(RadiographyStyleHelper::ebitdaCategory(1_000_000))->toBe('DIAMANTE')
        ->and(BranchCategoryThresholds::isCustomized())->toBeFalse();
});

it('rejects branch minimums that are not from highest to lowest', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->put('/categorias/sucursales', ['thresholds' => ['DIAMANTE' => 500_000, 'MASTER' => 600_000, 'SENIOR' => 300_000, 'JUNIOR' => 100_000]])
        ->assertSessionHasErrors('levels');

    expect(BranchCategoryThresholds::isCustomized())->toBeFalse();
});

it('shows the page to an administrator and hides the module from everyone else by default', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = User::factory()->create(['role' => 'gerencial']);

    $this->actingAs($admin)->get('/categorias')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Categorias/Index')
        ->where('canEdit', true)
        ->has('branch.levels', 5)
        ->where('branch.customized', false)
        ->has('employee', 1)
        ->where('employee.0.is_default', true)
        ->has('metrics')
        ->has('positions'));

    $this->actingAs($manager)->get('/categorias')->assertForbidden();
    $this->actingAs($manager)->put('/categorias/sucursales', ['thresholds' => BranchCategoryThresholds::DEFAULTS])->assertForbidden();
});

it('lets a role with the module look but not edit without the editar action', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('roles.store'), [
        'name' => 'Consulta categorias', 'description' => 'Solo consulta', 'base_level' => 'gerencial', 'modules' => ['categorias'], 'actions' => [],
    ])->assertSessionHasNoErrors();
    $viewer = User::factory()->create(['role' => DB::table('roles')->where('name', 'Consulta categorias')->value('key')]);

    $this->actingAs($viewer)->get('/categorias')->assertOk()->assertInertia(fn ($page) => $page->where('canEdit', false));
    $this->actingAs($viewer)->put('/categorias/sucursales', ['thresholds' => ['DIAMANTE' => 5, 'MASTER' => 4, 'SENIOR' => 3, 'JUNIOR' => 2]])->assertForbidden();
    $this->actingAs($viewer)->post('/categorias/colaboradores', ['name' => 'X'])->assertForbidden();

    expect(BranchCategoryThresholds::isCustomized())->toBeFalse();
});

it('classifies collaborators with the general scheme and managers with the scheme of their position', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = catPeriod();
    $ori = catBranch('ORIZABA');
    $tula = catBranch('TULA');
    catPeople([
        ['clave_noi' => '9001', 'nombre_completo' => 'Gestor Bueno', 'puesto' => ['id' => 2, 'nombre' => 'Gestor'], 'sucursal' => ['id' => 1, 'clave' => 'ORI', 'nombre' => 'Orizaba']],
        ['clave_noi' => '9002', 'nombre_completo' => 'Gestor Con Mora', 'puesto' => ['id' => 2, 'nombre' => 'Gestor'], 'sucursal' => ['id' => 1, 'clave' => 'ORI', 'nombre' => 'Orizaba']],
        ['clave_noi' => '9101', 'nombre_completo' => 'Gerente Orizaba', 'puesto' => ['id' => 1, 'nombre' => 'Gerente de Sucursal'], 'sucursal' => ['id' => 1, 'clave' => 'ORI', 'nombre' => 'Orizaba']],
        ['clave_noi' => '9102', 'nombre_completo' => 'Gerente Tula', 'puesto' => ['id' => 1, 'nombre' => 'Gerente de Sucursal'], 'sucursal' => ['id' => 2, 'clave' => 'TUL', 'nombre' => 'Tula']],
        ['clave_noi' => '9103', 'nombre_completo' => 'Coordinadora Sin Esquema', 'puesto' => ['id' => 3, 'nombre' => 'Coordinadora'], 'sucursal' => ['id' => 1, 'clave' => 'ORI', 'nombre' => 'Orizaba']],
    ]);
    $support = function (int $id, string $name, Branch $branch) {
        $row = catRow($id, $name, $branch, -300.0);
        $row['kpis']['ebitda']['income_base'] = 0.0;

        return $row;
    };
    catFakeKpis([
        catRow(9001, 'GESTOR BUENO', $ori, 60_000.0, 3.0),
        catRow(9002, 'GESTOR CON MORA', $ori, 60_000.0, 12.0),
        $support(9101, 'GERENTE ORIZABA', $ori),
        $support(9102, 'GERENTE TULA', $tula),
        $support(9103, 'COORDINADORA SIN ESQUEMA', $ori),
    ]);
    catFakeBranchKpis(['ORIZABA' => ['ebitda' => 450_000.0, 'mora' => 6.0], 'TULA' => ['ebitda' => 450_000.0, 'mora' => 20.0]]);

    // General: «Estrella» exige EBITDA ≥ 50,000 Y mora ≤ 5 %; el resto es «En desarrollo».
    $general = CategoryScheme::query()->where('target', 'employee')->where('is_default', true)->firstOrFail();
    $this->actingAs($admin)->put("/categorias/colaboradores/{$general->id}", [
        'name' => 'General', 'levels' => catLevels([
            ['Estrella', '#0ea5e9', [['ebitda', 'gte', 50_000], ['mora_pct', 'lte', 5]]],
            ['En desarrollo', '#f59e0b'],
        ]),
    ])->assertSessionHasNoErrors();

    // Gerentes: por el resultado de SU sucursal.
    $this->actingAs($admin)->post('/categorias/colaboradores', [
        'name' => 'Gerentes de sucursal', 'positions' => ['gerente de sucursal'], 'levels' => catLevels([
            ['Oro', '#eab308', [['branch_ebitda', 'gte', 300_000], ['branch_mora_pct', 'lte', 8]]],
            ['Plata', '#94a3b8'],
        ]),
    ])->assertSessionHasNoErrors();

    $dataset = app(HardDataService::class)->dataset($period, $admin);
    $rows = collect($dataset['rows'])->keyBy('id');

    expect($rows[9001])->toMatchArray(['category' => 'ESTRELLA', 'category_label' => 'Estrella', 'category_color' => '#0ea5e9', 'category_scheme' => 'General'])
        ->and($rows[9001]['category_detail'])->toBe('EBITDA ≥ $50,000 · Mora ≤ 5%')
        ->and($rows[9002])->toMatchArray(['category' => 'EN DESARROLLO', 'category_scheme' => 'General'])
        ->and($rows[9101])->toMatchArray(['category' => 'ORO', 'category_scheme' => 'Gerentes de sucursal', 'support' => true])
        ->and($rows[9102])->toMatchArray(['category' => 'PLATA', 'category_scheme' => 'Gerentes de sucursal'])
        // Sin cartera y sin esquema para su puesto: como siempre.
        ->and($rows[9103])->toMatchArray(['category' => 'SIN CARTERA', 'category_label' => 'Sin cartera', 'category_scheme' => null])
        ->and(collect($dataset['categories'])->pluck('key')->all())->toBe(['ESTRELLA', 'EN DESARROLLO', 'ORO', 'PLATA', 'SIN CARTERA']);
});

it('does not meet a condition when the indicator has no data', function () {
    $service = app(EmployeeCategoryService::class);
    $levels = [
        ['key' => 'VETERANO', 'label' => 'Veterano', 'color' => '#10b981', 'conditions' => [['metric' => 'seniority_months', 'op' => 'gte', 'value' => 12]]],
        ['key' => 'NUEVO', 'label' => 'Nuevo', 'color' => '#64748b', 'conditions' => []],
    ];

    expect($service->evaluate($levels, ['seniority_months' => null])['key'])->toBe('NUEVO')
        ->and($service->evaluate($levels, ['seniority_months' => 11.0])['key'])->toBe('NUEVO')
        ->and($service->evaluate($levels, ['seniority_months' => 12.0])['key'])->toBe('VETERANO');
});

it('validates schemes: one scheme per position, conditions required and the general one cannot be deleted', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $levels = catLevels([['Oro', '#eab308', [['ebitda', 'gte', 1]]], ['Plata', '#94a3b8']]);

    $this->actingAs($admin)->post('/categorias/colaboradores', ['name' => 'Gerentes', 'positions' => ['Gerente de Sucursal'], 'levels' => $levels])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/categorias/colaboradores', ['name' => 'Otro', 'positions' => ['GERENTE  DE SUCURSAL'], 'levels' => $levels])->assertSessionHasErrors('positions');
    $this->actingAs($admin)->post('/categorias/colaboradores', ['name' => 'Sin puestos', 'positions' => [], 'levels' => $levels])->assertSessionHasErrors('positions');
    $this->actingAs($admin)->post('/categorias/colaboradores', ['name' => 'Sin condiciones', 'positions' => ['Subgerente'], 'levels' => catLevels([['Oro', '#eab308'], ['Plata', '#94a3b8']])])
        ->assertSessionHasErrors('levels.0.conditions');
    $this->actingAs($admin)->post('/categorias/colaboradores', ['name' => 'Indicador raro', 'positions' => ['Subgerente'], 'levels' => catLevels([['Oro', '#eab308', [['salario', 'gte', 1]]], ['Plata', '#94a3b8']])])
        ->assertSessionHasErrors('levels.0.conditions');
    $this->actingAs($admin)->post('/categorias/colaboradores', ['name' => 'Un nivel', 'positions' => ['Subgerente'], 'levels' => catLevels([['Unico', '#eab308']])])->assertSessionHasErrors('levels');

    $general = CategoryScheme::query()->where('target', 'employee')->where('is_default', true)->firstOrFail();
    $this->actingAs($admin)->delete("/categorias/colaboradores/{$general->id}")->assertSessionHasErrors('scheme');

    $gerentes = CategoryScheme::query()->where('name', 'Gerentes')->firstOrFail();
    $this->actingAs($admin)->delete("/categorias/colaboradores/{$gerentes->id}")->assertSessionHasNoErrors();

    expect(CategoryScheme::query()->where('target', 'employee')->count())->toBe(1);
});

it('previews how the staff would be distributed without saving anything', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = catPeriod();
    $ori = catBranch('ORIZABA');
    config(['services.people.token' => null]);
    catFakeKpis([catRow(9001, 'UNO', $ori, 80_000.0), catRow(9002, 'DOS', $ori, 20_000.0), catRow(9003, 'TRES', $ori, 5_000.0)]);
    $general = CategoryScheme::query()->where('target', 'employee')->where('is_default', true)->firstOrFail();

    $this->actingAs($admin)->postJson('/categorias/vista-previa', [
        'scheme_id' => $general->id, 'period_id' => $period->id, 'name' => 'General',
        'levels' => catLevels([['Alto', '#10b981', [['ebitda', 'gte', 50_000]]], ['Medio', '#f59e0b', [['ebitda', 'gte', 10_000]]], ['Bajo', '#f43f5e']]),
    ])->assertOk()->assertJson(['total' => 3, 'levels' => [
        ['key' => 'ALTO', 'count' => 1], ['key' => 'MEDIO', 'count' => 1], ['key' => 'BAJO', 'count' => 1],
    ]]);

    expect($general->fresh()->levels[0]['key'])->toBe('DIAMANTE');
});

it('brings hire date, seniority, phone, corporate email and photo from People when it grants them', function () {
    $this->travelTo('2026-12-09');
    $admin = User::factory()->create(['role' => 'admin']);
    $period = catPeriod();
    $ori = catBranch('ORIZABA');
    catPeople([
        ['id' => 501, 'clave_noi' => '9001', 'nombre_completo' => 'Gestor Uno', 'fecha_ingreso' => '2024-09-01', 'puesto' => ['id' => 2, 'nombre' => 'Gestor'],
            'contacto' => ['telefono' => '2721234567', 'telefono_corporativo' => null, 'correo_corporativo' => 'gestor.uno@mr-lana.com'],
            'foto' => ['disponible' => true, 'version' => 'abc123']],
        ['id' => 502, 'clave_noi' => '9002', 'nombre_completo' => 'Subgerente Dos', 'fecha_ingreso' => '2026-11-20', 'puesto' => ['id' => 4, 'nombre' => 'Subgerente'],
            'contacto' => ['telefono' => '2720000000', 'telefono_corporativo' => '2729999999', 'correo_corporativo' => 'Sub.Dos@MR-LANA.com'],
            'foto' => ['disponible' => false, 'version' => null]],
        ['id' => 503, 'clave_noi' => '9003', 'nombre_completo' => 'Coordinadora Tres', 'puesto' => ['id' => 3, 'nombre' => 'Coordinadora'],
            'contacto' => ['telefono' => null, 'telefono_corporativo' => null, 'correo_corporativo' => 'coordi@gmail.com']],
    ]);
    catFakeKpis([catRow(9001, 'GESTOR UNO', $ori, 100.0), catRow(9002, 'SUBGERENTE DOS', $ori, 100.0), catRow(9003, 'COORDINADORA TRES', $ori, 100.0)]);

    $dataset = app(HardDataService::class)->dataset($period, $admin);
    $rows = collect($dataset['rows'])->keyBy('id');

    expect($dataset['people']['extras'])->toBe(['contacto' => true, 'foto' => true])
        ->and($rows[9001]['hire_date'])->toBe('2024-09-01')
        ->and($rows[9001]['seniority'])->toBe(['months' => 27, 'label' => '2 años 3 meses'])
        ->and($rows[9001]['phone'])->toBe('2721234567')
        // El correo de la empresa solo se muestra a gerentes, subgerentes y coordinación.
        ->and($rows[9001]['email'])->toBeNull()
        ->and($rows[9001]['photo_url'])->toBe('/rentabilidad-individual/fotos/501/abc123/'.HardDataService::photoSignature('501', 'abc123'))
        ->and($rows[9002]['seniority'])->toBe(['months' => 0, 'label' => 'Menos de 1 mes'])
        ->and($rows[9002]['phone'])->toBe('2729999999')
        ->and($rows[9002]['email'])->toBe('sub.dos@mr-lana.com')
        ->and($rows[9002]['photo_url'])->toBeNull()
        // Coordinación con un correo que no es de la empresa: no se muestra.
        ->and($rows[9003]['email'])->toBeNull()
        ->and($rows[9003]['hire_date'])->toBeNull()
        ->and($rows[9003]['seniority'])->toBeNull();

    Http::assertSent(fn ($req) => str_contains(urldecode($req->url()), 'incluir=contacto,foto') && str_contains($req->url(), 'estatus=todos'));
});

it('keeps working without contact nor photo when People has not granted them', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = catPeriod();
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake(function ($request) {
        if (str_contains($request->url(), 'incluir=')) {
            return Http::response(['message' => 'Sin permiso', 'codigo' => 'sin_permiso', 'habilidad_requerida' => 'colaboradores:contacto'], 403);
        }

        return Http::response([
            'contrato' => 'people-integracion/1',
            'data' => [['id' => 501, 'clave_noi' => '9001', 'nombre_completo' => 'Gestor Uno', 'activo' => true, 'fecha_ingreso' => '2025-12-09',
                'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'fecha_baja' => null, 'sucursal' => null, 'puesto' => ['id' => 2, 'nombre' => 'Gestor']]],
            'meta' => ['hay_mas' => false, 'siguiente_cursor' => null],
        ]);
    });
    catFakeKpis([catRow(9001, 'GESTOR UNO', catBranch('ORIZABA'), 100.0)]);

    $dataset = app(HardDataService::class)->dataset($period, $admin);

    expect($dataset['people'])->toMatchArray(['connected' => true, 'matched' => 1, 'extras' => ['contacto' => false, 'foto' => false]])
        ->and($dataset['rows'][0]['position'])->toBe('GESTOR')
        ->and($dataset['rows'][0]['hire_date'])->toBe('2025-12-09')
        ->and($dataset['rows'][0]['phone'])->toBeNull()
        ->and($dataset['rows'][0]['photo_url'])->toBeNull();
});

it('serves the photo only with the signature issued by the server', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $outsider = User::factory()->create(['role' => 'colaborador']);
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    File::deleteDirectory(storage_path('app/private/people-fotos'));
    Http::fake(['people.test/api/integracion/v1/colaboradores/501/foto' => Http::response('BYTES-DE-LA-FOTO', 200, ['Content-Type' => 'image/jpeg'])]);

    $url = HardDataService::photoUrl('501', 'abc123');

    $response = $this->actingAs($admin)->get($url)->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and(file_get_contents($response->getFile()->getPathname()))->toBe('BYTES-DE-LA-FOTO');

    // La segunda vez sale de la copia del servidor: People no se vuelve a consultar.
    $this->actingAs($admin)->get($url)->assertOk();
    Http::assertSentCount(1);

    $this->actingAs($admin)->get('/rentabilidad-individual/fotos/501/abc123/'.str_repeat('0', 32))->assertNotFound();
    $this->actingAs($admin)->get('/rentabilidad-individual/fotos/502/abc123/'.HardDataService::photoSignature('501', 'abc123'))->assertNotFound();
    $this->actingAs($outsider)->get($url)->assertForbidden();

    File::deleteDirectory(storage_path('app/private/people-fotos'));
});

it('puts the photo in the individual PDF and in the Excel when People has one', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = catPeriod();
    File::deleteDirectory(storage_path('app/private/people-fotos'));
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake([
        'people.test/api/integracion/v1/colaboradores/501/foto' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        'people.test/api/integracion/v1/colaboradores?*' => Http::response([
            'contrato' => 'people-integracion/1',
            'data' => [
                ['id' => 501, 'clave_noi' => '9001', 'nombre_completo' => 'Gestor Uno', 'activo' => true, 'fecha_ingreso' => '2025-01-22', 'fecha_baja' => null,
                    'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'sucursal' => null, 'puesto' => ['id' => 2, 'nombre' => 'Gestor'],
                    'foto' => ['disponible' => true, 'version' => 'abc123']],
                ['id' => 502, 'clave_noi' => '9002', 'nombre_completo' => 'Gestor Dos', 'activo' => true, 'fecha_ingreso' => null, 'fecha_baja' => null,
                    'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'sucursal' => null, 'puesto' => ['id' => 2, 'nombre' => 'Gestor'],
                    'foto' => ['disponible' => false, 'version' => null]],
            ],
            'meta' => ['hay_mas' => false, 'siguiente_cursor' => null],
        ]),
    ]);
    $ori = catBranch('ORIZABA');
    catFakeKpis([catRow(9001, 'GESTOR UNO', $ori, 100.0), catRow(9002, 'GESTOR DOS', $ori, 90.0)]);

    $dataset = app(HardDataService::class)->dataset($period, $admin);
    $rows = collect($dataset['rows'])->keyBy('id');
    $pdf = app(HardDataPdfExporter::class);

    expect($pdf->html($dataset, $rows[9001]))->toContain('class="photo" src="data:image/jpeg;base64,')
        ->and($pdf->html($dataset, $rows[9002]))->not->toContain('class="photo"')
        ->and($pdf->html($dataset))->not->toContain('class="photo"');

    $book = app(HardDataExcelExporter::class)->build($dataset);
    $sheet = $book->getSheetByName('Rentabilidad individual');
    $drawings = $sheet->getDrawingCollection();

    expect($sheet->getCell('Y1')->getValue())->toBe('FOTO')
        ->and(count($drawings))->toBe(1)
        ->and($drawings[0]->getCoordinates())->toBe('Y'.(array_search(9001, array_column($dataset['rows'], 'id'), true) + 2));

    File::deleteDirectory(storage_path('app/private/people-fotos'));
});
