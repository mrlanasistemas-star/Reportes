<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeBranchAssignment;
use App\Models\Period;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\Api\EmployeePeriodKpiService;
use App\Services\HardData\HardDataPdfExporter;
use App\Services\HardData\HardDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->withoutVite());

/**
 * Módulo «Rentabilidad individual» (/rentabilidad-individual, antes «Datos duros»): proyecta EmployeePeriodKpiService (misma
 * fuente que el Excel de colaboradores) y aplica el alcance por sucursal del
 * usuario. El cálculo real usa SQL de MySQL, así que aquí se sustituye la fuente
 * por filas sintéticas con la MISMA forma.
 */
function hdBranch(string $name): Branch
{
    return Branch::query()->create(['code' => mb_substr($name, 0, 3).random_int(100, 999), 'name' => $name, 'normalized_name' => mb_strtolower($name), 'is_active' => true]);
}

function hdPeriod(int $month, int $year = 2026): Period
{
    $period = Period::query()->create([
        'name' => "Mes {$month} {$year}", 'code' => sprintf('HD-%d-%02d', $year, $month), 'type' => 'monthly', 'year' => $year, 'month' => $month,
        'sequence' => 1, 'start_date' => sprintf('%d-%02d-01', $year, $month), 'end_date' => sprintf('%d-%02d-28', $year, $month), 'is_closed' => false,
    ]);
    PeriodSummary::query()->create(['period_id' => $period->id, 'status' => 'generated', 'version' => 1, 'generated_at' => now()]);

    return $period;
}

function hdRow(int $employeeId, string $name, Branch $branch, float $ebitda): array
{
    return [
        'employee' => ['id' => $employeeId, 'employee_ids' => [$employeeId], 'full_name' => $name, 'report_name' => $name, 'employee_code' => (string) $employeeId, 'promoter_code' => null, 'position' => null],
        'branch_id' => $branch->id,
        'branch' => ['id' => $branch->id, 'code' => $branch->code, 'name' => $branch->name],
        'report_branch_name' => $branch->name,
        'region' => null,
        'routes' => [['route' => "{$branch->name} CENTRO"]],
        'employment' => ['operational_status' => 'ACTIVO', 'roster_status_label' => 'Activo confirmado'],
        'kpis' => [
            'placement' => ['amount' => 1000.0, 'operations' => 2, 'by_product' => []],
            'recovery' => ['total' => 2000.0, 'components' => ['capital' => 2000.0]],
            'portfolio' => ['total' => 5000.0, 'overdue' => 500.0, 'current' => 4500.0, 'mora_pct' => 10.0, 'buckets' => []],
            'payroll' => ['human_capital_total' => 300.0, 'noi_perceptions' => 300.0, 'noi_deductions' => 0.0, 'concepts' => ['sueldo' => 300.0]],
            'commissions' => 0.0,
            'opex' => ['total' => 50.0, 'items' => []],
            'ebitda' => ['income_base' => 900.0, 'total_expenses' => 350.0, 'ebitda' => $ebitda, 'margin_pct' => 61.1, 'category' => 'MANTENIDO'],
        ],
    ];
}

function hdFakeKpis(array $rows): void
{
    $fake = Mockery::mock(EmployeePeriodKpiService::class);
    $fake->shouldReceive('forPeriod')->andReturn([
        'status' => 'ok', 'message' => null, 'calculated_at' => now()->toIso8601String(), 'radiography_version' => 1, 'rows' => $rows, 'unidentified' => [],
    ]);
    app()->instance(EmployeePeriodKpiService::class, $fake);
}

it('shows the module page with the periods that have a current radiography', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $junio = hdPeriod(6);
    hdPeriod(1, 2099); // periodo de prueba con año futuro: nunca aparece

    $this->actingAs($admin)->get('/rentabilidad-individual')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('DatosDuros/Index')
            ->has('periods', 1)
            ->where('periods.0.id', $junio->id)
            ->where('initialPeriodId', $junio->id));
});

it('returns the slim rows of a period for a general-scope user', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $ori = hdBranch('ORIZABA');
    $tula = hdBranch('TULA');
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), hdRow(2, 'ADRIAN DIAZ', $tula, -20.0)]);

    $this->actingAs($admin)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('scope.general', true)
        ->assertJsonCount(2, 'rows')
        ->assertJsonPath('rows.0.name', 'MARGARITA DOMINGUEZ')
        ->assertJsonPath('rows.0.branch', 'ORIZABA')
        ->assertJsonPath('rows.0.routes.0', 'ORIZABA CENTRO')
        ->assertJsonPath('rows.0.ebitda', 1500)
        ->assertJsonPath('rows.1.mora_pct', 10);
});

it('limits the rows to the branches a restricted user can see', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $ori = hdBranch('ORIZABA');
    $tula = hdBranch('TULA');

    $this->actingAs($admin)->post(route('roles.store'), [
        'name' => 'Gerente Orizaba', 'description' => 'Solo su sucursal', 'base_level' => 'gerencial',
        'modules' => ['rentabilidad'], 'actions' => ['rentabilidad' => ['ver_todas']],
    ])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('usuarios.store'), [
        'name' => 'Gerente Orizaba', 'email' => 'ori@example.com', 'role' => 'gerente_orizaba',
        'password_mode' => 'auto', 'send_invitation' => false, 'enable_access' => true,
        'branch_scope' => 'branches', 'branch_ids' => [$ori->id],
    ])->assertSessionHasNoErrors();
    $manager = User::query()->where('email', 'ori@example.com')->firstOrFail();

    $adrian = Employee::query()->create(['employee_code' => 'HD-2', 'full_name' => 'ADRIAN DIAZ', 'normalized_name' => 'adrian diaz', 'is_active' => true]);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), hdRow($adrian->id, 'ADRIAN DIAZ', $tula, -20.0)]);

    $this->actingAs($manager)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonPath('scope.general', false)
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.branch', 'ORIZABA');

    // Su historial tampoco filtra a otra sucursal.
    $this->actingAs($manager)->getJson("/rentabilidad-individual/colaboradores/{$adrian->id}/historial")
        ->assertOk()
        ->assertJsonPath('history.0.present', false);

    // El admin (alcance general) sí lo ve.
    $this->actingAs($admin)->getJson("/rentabilidad-individual/colaboradores/{$adrian->id}/historial")
        ->assertOk()
        ->assertJsonPath('history.0.present', true)
        ->assertJsonPath('history.0.ebitda', -20);
});

it('rejects a period without a current radiography', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = Period::query()->create([
        'name' => 'Sin radiografía', 'code' => 'HD-NONE', 'type' => 'monthly', 'year' => 2026, 'month' => 3,
        'sequence' => 1, 'start_date' => '2026-03-01', 'end_date' => '2026-03-28', 'is_closed' => false,
    ]);

    $this->actingAs($admin)->getJson("/rentabilidad-individual/periodos/{$period->id}")->assertNotFound();
});

it('requires the rentabilidad module', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('roles.store'), [
        'name' => 'Solo OKR', 'description' => 'Sin rentabilidad', 'base_level' => 'gerencial', 'modules' => ['okr'], 'actions' => [],
    ])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('usuarios.store'), [
        'name' => 'Solo OKR', 'email' => 'okr@example.com', 'role' => 'solo_okr',
        'password_mode' => 'auto', 'send_invitation' => false, 'enable_access' => true, 'branch_scope' => 'all',
    ])->assertSessionHasNoErrors();
    $user = User::query()->where('email', 'okr@example.com')->firstOrFail();

    $this->actingAs($user)->get('/rentabilidad-individual')->assertForbidden();
});

it('hides collaborators without income or without payroll in the period', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $ori = hdBranch('ORIZABA');

    $sinIngreso = hdRow(9002, 'BAJA SIN INGRESO', $ori, 0.0);
    $sinIngreso['kpis']['ebitda']['income_base'] = 0.0;
    $sinNomina = hdRow(9003, 'VACANTE SIN NOMINA', $ori, 500.0);
    $sinNomina['kpis']['payroll']['human_capital_total'] = 0.0;
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), $sinIngreso, $sinNomina]);

    $this->actingAs($admin)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.name', 'MARGARITA DOMINGUEZ')
        ->assertJsonPath('hidden', 2);
});

it('shows the official branch when the assignment points to a route', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'BLANCA CRUZ', hdBranch('CRUZ AZUL'), 100.0), hdRow(9002, 'JOSE AMECA', hdBranch('CORDOBA PADELMA'), 50.0)]);

    $this->actingAs($admin)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonPath('rows.0.branch', 'TULA')
        ->assertJsonPath('rows.0.routes.0', 'CRUZ AZUL')
        ->assertJsonPath('rows.1.branch', 'CORDOBA');
});

it('exports the visible rows to Excel in the screen order', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $ori = hdBranch('ORIZABA');
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), hdRow(9002, 'ADRIAN DIAZ', $ori, 20.0), hdRow(9003, 'MARIO PEREZ', $ori, 90.0)]);

    $response = $this->actingAs($admin)->get("/rentabilidad-individual/periodos/{$period->id}/exportar/excel?ids=9003,9001")->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());
    $sheet = $book->getSheetByName('Rentabilidad individual');

    expect($sheet->getCell('D2')->getValue())->toBe('MARIO PEREZ')
        ->and($sheet->getCell('D3')->getValue())->toBe('MARGARITA DOMINGUEZ')
        ->and($sheet->getCell('A4')->getValue())->toBe('TOTAL')
        ->and($book->getSheetNames())->toContain('Por sucursal', 'Detalle de Gastos');
});

it('renders the executive PDF html for the list and for one collaborator', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);
    $dataset = app(HardDataService::class)->dataset($period, $admin);
    $exporter = app(HardDataPdfExporter::class);

    expect($exporter->html($dataset))->toContain('Detalle por colaborador', 'MARGARITA DOMINGUEZ', '$1,500')
        ->and($exporter->html($dataset, $dataset['rows'][0]))->toContain('Ficha del colaborador', 'Cartera por antigüedad');
});

it('does not export a collaborator outside the user scope', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);

    $this->actingAs($admin)->get("/rentabilidad-individual/periodos/{$period->id}/exportar/pdf?colaborador=777")->assertNotFound();
});

/** Respuesta de People (contrato people-integracion/1) para Http::fake. */
function hdPeoplePayload(array $people, ?string $next = null): array
{
    return [
        'contrato' => 'people-integracion/1',
        'data' => array_map(fn (array $p) => $p + [
            'id' => random_int(1, 99999), 'numero_empleado' => null, 'clave_noi' => null, 'nombre_completo' => '',
            'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'activo' => true, 'fecha_baja' => null,
            'sucursal' => null, 'puesto' => null,
        ], $people),
        'meta' => ['hay_mas' => $next !== null, 'siguiente_cursor' => $next, 'server_time' => now()->toIso8601String()],
    ];
}

it('takes position, branch and baja from People (by NOI key, then by name)', function () {
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake([
        'people.test/api/integracion/v1/colaboradores?*cursor=c2*' => Http::response(hdPeoplePayload([
            // Por nombre (con las palabras en otro orden) y dado de baja.
            ['nombre_completo' => 'Diaz Adrian', 'activo' => false, 'estatus' => ['valor' => 'inactivo', 'etiqueta' => 'Baja'], 'fecha_baja' => '2026-06-20',
                'sucursal' => ['id' => 4, 'clave' => 'ORI01', 'nombre' => 'Orizaba'], 'puesto' => ['id' => 2, 'nombre' => 'Gestor de cobranza']],
        ])),
        'people.test/api/integracion/v1/colaboradores*' => Http::response(hdPeoplePayload([
            // Por clave NOI: People dice Tula y Gerente aunque Reportería lo tenga en una ruta.
            ['clave_noi' => '09001', 'nombre_completo' => 'Margarita Domínguez', 'sucursal' => ['id' => 1, 'clave' => 'TUL01', 'nombre' => 'Tula'], 'puesto' => ['id' => 1, 'nombre' => 'gerente de sucursal']],
        ], 'c2')),
    ]);

    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $cruz = hdBranch('CRUZ AZUL');
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $cruz, 1500.0), hdRow(9002, 'ADRIAN DIAZ', $cruz, 20.0), hdRow(9003, 'NADIE EN PEOPLE', $cruz, 10.0)]);

    $rows = collect(app(HardDataService::class)->dataset($period, $admin)['rows'])->keyBy('id');
    $dataset = app(HardDataService::class)->dataset($period, $admin);

    expect($rows[9001]['position'])->toBe('GERENTE DE SUCURSAL')
        ->and($rows[9001]['branch'])->toBe('TULA')
        ->and($rows[9001]['people']['via'])->toBe('clave')
        ->and($rows[9002]['position'])->toBe('GESTOR DE COBRANZA')
        ->and($rows[9002]['branch'])->toBe('ORIZABA')
        ->and($rows[9002]['status'])->toBe('BAJA')
        ->and($rows[9002]['people'])->toMatchArray(['via' => 'nombre', 'is_baja' => true, 'baja_date' => '2026-06-20'])
        ->and($rows[9003]['people'])->toBeNull()
        ->and($rows[9003]['branch'])->toBe('TULA') // sin People: sucursal oficial de Reportería
        ->and($dataset['people'])->toMatchArray(['configured' => true, 'connected' => true, 'matched' => 2, 'unmatched' => 1]);

    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer ppl_int_test') && str_contains($req->url(), 'estatus=todos'));
});

it('keeps working with Reportería data when People is not configured or does not answer', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);

    config(['services.people.token' => null]);
    $off = app(HardDataService::class)->dataset($period, $admin);
    expect($off['people'])->toMatchArray(['configured' => false, 'connected' => false])
        ->and($off['rows'][0]['branch'])->toBe('ORIZABA');

    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake(['people.test/*' => Http::response(['message' => 'Error', 'codigo' => 'error'], 500)]);
    $down = app(HardDataService::class)->dataset($period, $admin);
    expect($down['people'])->toMatchArray(['configured' => true, 'connected' => false, 'error' => 'unreachable'])
        ->and($down['rows'][0]['branch'])->toBe('ORIZABA');
});

it('puts the People position in the Excel and adds a sheet per position', function () {
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake(['people.test/*' => Http::response(hdPeoplePayload([
        ['clave_noi' => '9001', 'nombre_completo' => 'MARGARITA DOMINGUEZ', 'sucursal' => ['id' => 1, 'clave' => 'ORI01', 'nombre' => 'Orizaba'], 'puesto' => ['id' => 1, 'nombre' => 'Subgerente']],
    ]))]);
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);

    $response = $this->actingAs($admin)->get("/rentabilidad-individual/periodos/{$period->id}/exportar/excel")->assertOk();
    $book = IOFactory::load($response->getFile()->getPathname());
    $sheet = $book->getSheetByName('Rentabilidad individual');

    expect($sheet->getCell('E1')->getValue())->toBe('PUESTO')
        ->and($sheet->getCell('E2')->getValue())->toBe('SUBGERENTE')
        ->and($sheet->getCell('T2')->getValue())->toBe('PEOPLE')
        ->and($book->getSheetByName('Por puesto')->getCell('A2')->getValue())->toBe('SUBGERENTE');
});

it('shows People-active staff with payroll but no own income as "sin cartera"', function () {
    config(['services.people.token' => 'ppl_int_test', 'services.people.url' => 'https://people.test/api/integracion/v1']);
    Http::fake(['people.test/*' => Http::response(hdPeoplePayload([
        ['clave_noi' => '9101', 'nombre_completo' => 'Ivan Quevedo', 'puesto' => ['id' => 1, 'nombre' => 'Gerente de sucursal'], 'sucursal' => ['id' => 1, 'clave' => 'ORI', 'nombre' => 'Orizaba']],
        ['clave_noi' => '9102', 'nombre_completo' => 'Baja Finiquito', 'activo' => false, 'fecha_baja' => '2026-06-03', 'puesto' => ['id' => 2, 'nombre' => 'Gestor']],
    ]))]);

    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $ori = hdBranch('ORIZABA');
    $rows = [];
    foreach ([[9101, 'IVAN QUEVEDO'], [9102, 'BAJA FINIQUITO'], [9103, 'NO ESTA EN PEOPLE']] as [$id, $name]) {
        $r = hdRow($id, $name, $ori, -300.0);
        $r['kpis']['ebitda']['income_base'] = 0.0;
        $rows[] = $r;
    }
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), ...$rows]);

    $dataset = app(HardDataService::class)->dataset($period, $admin);
    $byId = collect($dataset['rows'])->keyBy('id');

    expect($byId->keys()->all())->toEqualCanonicalizing([9001, 9101])
        ->and($byId[9101]['support'])->toBeTrue()
        ->and($byId[9101]['category'])->toBe('SIN CARTERA')
        ->and($byId[9101]['position'])->toBe('GERENTE DE SUCURSAL')
        ->and($byId[9001]['support'])->toBeFalse()
        ->and($dataset['hidden'])->toBe(2);
});

/**
 * Crea un rol personalizado (nivel gerencial) con el módulo Rentabilidad y las
 * acciones dadas, y un usuario con ese rol y el alcance indicado.
 *
 * @param  list<string>  $actions
 * @param  list<int>  $branchIds  vacío = alcance general
 */
function hdRoleUser($test, User $admin, string $roleName, array $actions, array $branchIds = [], ?Employee $employee = null): User
{
    $test->actingAs($admin)->post(route('roles.store'), [
        'name' => $roleName, 'description' => 'Prueba de alcance', 'base_level' => 'gerencial',
        'modules' => ['rentabilidad'], 'actions' => $actions === [] ? [] : ['rentabilidad' => $actions],
    ])->assertSessionHasNoErrors();
    $key = DB::table('roles')->where('name', $roleName)->value('key');
    $email = Str::slug($roleName).random_int(100, 999).'@example.com';
    $test->actingAs($admin)->post(route('usuarios.store'), [
        'name' => $roleName, 'email' => $email, 'role' => $key,
        'password_mode' => 'auto', 'send_invitation' => false, 'enable_access' => true,
        'branch_scope' => $branchIds === [] ? 'all' : 'branches', 'branch_ids' => $branchIds,
    ])->assertSessionHasNoErrors();
    $user = User::query()->where('email', $email)->firstOrFail();
    if ($employee) {
        $user->forceFill(['employee_id' => $employee->id])->save();
    }

    return $user->fresh();
}

it('a branch manager with general scope only sees the branch of his linked collaborator, in every period', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $mayo = hdPeriod(5);
    $junio = hdPeriod(6);
    $ori = hdBranch('ORIZABA');
    $tula = hdBranch('TULA');
    $gerente = Employee::query()->create(['employee_code' => 'HD-G1', 'full_name' => 'GERENTE TULA', 'normalized_name' => 'gerente tula', 'is_active' => true]);
    EmployeeBranchAssignment::query()->create(['period_id' => $junio->id, 'employee_id' => $gerente->id, 'branch_id' => $tula->id]);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), hdRow(9002, 'ADRIAN DIAZ', $tula, -20.0)]);

    $user = hdRoleUser($this, $admin, 'Gerente de sucursal', ['ver_sucursal'], [], $gerente);

    foreach ([$mayo, $junio] as $period) {
        $this->actingAs($user)->getJson("/rentabilidad-individual/periodos/{$period->id}")
            ->assertOk()
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.name', 'ADRIAN DIAZ')
            ->assertJsonPath('scope', [
                'general' => false, 'mode' => 'branch', 'label' => 'Sucursal TULA', 'branches' => ['TULA'], 'can_export' => false, 'message' => null,
            ]);
    }

    $this->actingAs($user)->get('/rentabilidad-individual')->assertOk();
});

it('a branch manager without linked collaborator nor branch sees nothing and gets a message', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);
    $user = hdRoleUser($this, $admin, 'Gerente de sucursal', ['ver_sucursal']);

    $this->actingAs($user)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonCount(0, 'rows')
        ->assertJsonPath('scope.mode', 'branch')
        ->assertJsonPath('scope.label', 'Sin sucursal asignada')
        ->assertJsonPath('scope.message', 'Tu usuario no tiene una sucursal asignada. Pide a un administrador que la asigne en Usuarios.');
});

it('a branch manager restricted in Usuarios to another branch only sees that branch', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    $ori = hdBranch('ORIZABA');
    $tula = hdBranch('TULA');
    $gerente = Employee::query()->create(['employee_code' => 'HD-G2', 'full_name' => 'GERENTE TULA', 'normalized_name' => 'gerente tula', 'is_active' => true]);
    EmployeeBranchAssignment::query()->create(['period_id' => $period->id, 'employee_id' => $gerente->id, 'branch_id' => $tula->id]);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', $ori, 1500.0), hdRow(9002, 'ADRIAN DIAZ', $tula, -20.0)]);

    $user = hdRoleUser($this, $admin, 'Gerente de sucursal', ['ver_sucursal', 'exportar'], [$ori->id], $gerente);

    $this->actingAs($user)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.name', 'MARGARITA DOMINGUEZ')
        ->assertJsonPath('scope.label', 'Sucursal ORIZABA')
        ->assertJsonPath('scope.can_export', true);
});

it('a role with "ver todas" sees every branch', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0), hdRow(9002, 'ADRIAN DIAZ', hdBranch('TULA'), -20.0)]);
    $user = hdRoleUser($this, $admin, 'Direccion comercial', ['ver_sucursal', 'ver_todas']);

    $this->actingAs($user)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonCount(2, 'rows')
        ->assertJsonPath('scope.general', true)
        ->assertJsonPath('scope.mode', 'all')
        ->assertJsonPath('scope.label', 'Todas las sucursales')
        ->assertJsonPath('scope.branches', []);
});

it('rejects a role with the module but without any view action', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);
    $user = hdRoleUser($this, $admin, 'Sin acciones', []);

    $this->actingAs($user)->get('/rentabilidad-individual')->assertForbidden();
    $this->actingAs($user)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertForbidden()
        ->assertJsonPath('message', 'Tu rol no tiene permiso para consultar Rentabilidad individual.');
});

it('rejects the export without the exportar permission', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(6);
    hdFakeKpis([hdRow(9001, 'MARGARITA DOMINGUEZ', hdBranch('ORIZABA'), 1500.0)]);
    $user = hdRoleUser($this, $admin, 'Solo consulta', ['ver_sucursal', 'ver_todas']);

    $this->actingAs($user)->getJson("/rentabilidad-individual/periodos/{$period->id}")->assertOk()->assertJsonPath('scope.can_export', false);
    $this->actingAs($user)->get("/rentabilidad-individual/periodos/{$period->id}/exportar/excel")->assertForbidden();
});

it('redirects the old /datos-duros urls', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->get('/datos-duros')->assertStatus(301)->assertRedirect('/rentabilidad-individual');
    $this->actingAs($admin)->get('/datos-duros/periodos/5?x=1')->assertStatus(301)->assertRedirect('/rentabilidad-individual/periodos/5?x=1');
});

it('migrates roles with reportes to the new rentabilidad module (branch managers only see their branch)', function () {
    $now = now();
    DB::table('roles')->insert([
        ['key' => 'gte_suc', 'name' => 'Gerente de Sucursal', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'dir_com', 'name' => 'Dirección comercial', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'solo_okr2', 'name' => 'Solo OKR', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('role_module_access')->insert([
        ['role' => 'gte_suc', 'module' => 'reportes', 'created_at' => $now, 'updated_at' => $now],
        ['role' => 'dir_com', 'module' => 'reportes', 'created_at' => $now, 'updated_at' => $now],
        ['role' => 'solo_okr2', 'module' => 'okr', 'created_at' => $now, 'updated_at' => $now],
    ]);

    $migration = require database_path('migrations/2026_11_30_000101_add_rentabilidad_module_permissions.php');
    $migration->up();
    $migration->up(); // idempotente

    $actions = fn (string $role) => DB::table('role_action_permissions')->where('role', $role)->where('module', 'rentabilidad')->orderBy('action')->pluck('action')->all();
    $hasModule = fn (string $role) => DB::table('role_module_access')->where('role', $role)->where('module', 'rentabilidad')->count();

    expect($actions('gte_suc'))->toBe(['exportar', 'ver_sucursal'])
        ->and($actions('dir_com'))->toBe(['exportar', 'ver_sucursal', 'ver_todas'])
        ->and($actions('solo_okr2'))->toBe([])
        ->and($hasModule('gte_suc'))->toBe(1)
        ->and($hasModule('dir_com'))->toBe(1)
        ->and($hasModule('solo_okr2'))->toBe(0);
});

it('shows a vacancy user as «Vacante» even without payroll, outside the alerts', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $period = hdPeriod(7);
    $ori = hdBranch('ORIZABA');

    $vacante = hdRow(9004, 'TEMIXCO VACANTE', $ori, 500.0);
    $vacante['kpis']['payroll']['human_capital_total'] = 0.0;
    $vacante['employee']['is_vacancy'] = true;
    hdFakeKpis([$vacante]);

    $this->actingAs($admin)->getJson("/rentabilidad-individual/periodos/{$period->id}")
        ->assertOk()
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.category', 'VACANTE')
        ->assertJsonPath('rows.0.category_label', 'Vacante')
        ->assertJsonPath('rows.0.vacancy', true)
        ->assertJsonPath('rows.0.support', true);
});
