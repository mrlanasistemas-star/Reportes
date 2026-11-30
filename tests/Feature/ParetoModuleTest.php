<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeBranchAssignment;
use App\Models\Period;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\Access\ModuleAccessService;
use App\Services\Api\EmployeePeriodKpiService;
use App\Services\Api\PeriodBranchKpiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Mail::fake();
});

/**
 * Módulo «Análisis de Pareto» (/analisis-pareto). Las fuentes reales (snapshot
 * de la radiografía y KPIs por colaborador) usan SQL de MySQL, así que aquí se
 * sustituyen por filas sintéticas con la MISMA forma que PeriodBranchKpiService
 * y EmployeePeriodKpiService.
 */
function pmtBranch(string $name): Branch
{
    return Branch::query()->firstOrCreate(['normalized_name' => mb_strtolower($name)], ['code' => mb_substr($name, 0, 3).random_int(100, 999), 'name' => $name, 'is_active' => true]);
}

function pmtPeriod(int $month): Period
{
    $period = Period::query()->create([
        'name' => "Mes {$month} 2026", 'code' => sprintf('PT-2026-%02d', $month), 'type' => 'monthly', 'year' => 2026, 'month' => $month,
        'sequence' => 1, 'start_date' => sprintf('2026-%02d-01', $month), 'end_date' => sprintf('2026-%02d-28', $month), 'is_closed' => false,
    ]);
    PeriodSummary::query()->create(['period_id' => $period->id, 'status' => 'generated', 'generated_at' => now(), 'global_metrics' => [], 'warnings' => [], 'version' => 1]);

    return $period;
}

function pmtKpis(float $ebitda, float $recovery, float $placement, int $contracts, float $opex): array
{
    return [
        'ebitda' => ['ebitda' => $ebitda],
        'recovery' => ['total' => $recovery],
        'placement' => ['amount' => $placement],
        'portfolio' => ['contracts' => $contracts],
        'expenses' => ['opex_total' => $opex],
    ];
}

/** Sucursales sintéticas: TULA 450k, ORIZABA 350k, CORDOBA −50k de EBITDA; corporativo −20k. */
function pmtFakeBranches(Branch $tula, Branch $ori, Branch $cor): void
{
    $fake = Mockery::mock(PeriodBranchKpiService::class);
    $fake->shouldReceive('forPeriod')->andReturn([
        'status' => 'ok', 'message' => null, 'calculated_at' => now()->toIso8601String(),
        'branches' => [
            ['name' => 'TULA', 'branch_id' => $tula->id, 'kpis' => pmtKpis(450_000, 900_000, 1_000_000, 300, 80_000)],
            ['name' => 'ORIZABA', 'branch_id' => $ori->id, 'kpis' => pmtKpis(350_000, 600_000, 700_000, 200, 60_000)],
            ['name' => 'CORDOBA', 'branch_id' => $cor->id, 'kpis' => pmtKpis(-50_000, 100_000, 50_000, 50, 40_000)],
        ],
        'corporate' => ['ebitda_contribution' => -20_000.0, 'payroll' => ['employees' => [['name' => 'X'], ['name' => 'Y']]]],
        'consolidated' => ['kpis' => pmtKpis(730_000, 1_600_000, 1_750_000, 560, 180_000)],
    ]);
    app()->instance(PeriodBranchKpiService::class, $fake);
}

function pmtEmployeeRow(int $id, string $name, Branch $branch, float $ebitda, float $recovery): array
{
    return [
        'employee' => ['id' => $id, 'employee_ids' => [$id], 'full_name' => $name, 'report_name' => $name, 'employee_code' => (string) $id, 'promoter_code' => null, 'position' => 'GESTOR'],
        'branch_id' => $branch->id,
        'branch' => ['id' => $branch->id, 'code' => $branch->code, 'name' => $branch->name],
        'report_branch_name' => $branch->name,
        'region' => null,
        'routes' => [],
        'employment' => ['operational_status' => 'ACTIVO', 'roster_status_label' => 'Activo confirmado'],
        'kpis' => [
            'placement' => ['amount' => 1000.0, 'operations' => 2, 'by_product' => []],
            'recovery' => ['total' => $recovery, 'components' => []],
            'portfolio' => ['total' => 5000.0, 'overdue' => 500.0, 'current' => 4500.0, 'mora_pct' => 10.0, 'buckets' => []],
            'payroll' => ['human_capital_total' => 300.0, 'noi_perceptions' => 300.0, 'noi_deductions' => 0.0, 'concepts' => ['sueldo' => 300.0]],
            'commissions' => 0.0,
            'opex' => ['total' => 50.0, 'items' => []],
            'ebitda' => ['income_base' => 900.0, 'total_expenses' => 350.0, 'ebitda' => $ebitda, 'margin_pct' => 50.0, 'category' => 'MANTENIDO'],
        ],
    ];
}

function pmtFakeEmployees(array $rows): void
{
    $fake = Mockery::mock(EmployeePeriodKpiService::class);
    $fake->shouldReceive('currentSummary')->andReturn(null);
    $fake->shouldReceive('forPeriod')->andReturn([
        'status' => 'ok', 'message' => null, 'calculated_at' => now()->toIso8601String(), 'radiography_version' => 1, 'rows' => $rows, 'unidentified' => [],
    ]);
    app()->instance(EmployeePeriodKpiService::class, $fake);
}

/**
 * Rol personalizado con los módulos/acciones dados y un usuario con alcance GENERAL
 * en Usuarios ligado a un colaborador de $branch en $period.
 */
function pmtUser($test, User $admin, string $roleName, array $modules, array $actions, Branch $branch, Period $period): User
{
    $test->actingAs($admin)->post(route('roles.store'), [
        'name' => $roleName, 'description' => 'Prueba Pareto', 'base_level' => 'gerencial', 'modules' => $modules, 'actions' => $actions,
    ])->assertSessionHasNoErrors();
    $key = DB::table('roles')->where('name', $roleName)->value('key');
    $email = Str::slug($roleName).random_int(100, 999).'@example.test';
    $test->actingAs($admin)->post(route('usuarios.store'), [
        'name' => $roleName, 'email' => $email, 'role' => $key, 'password_mode' => 'auto', 'send_invitation' => false, 'enable_access' => true, 'branch_scope' => 'all',
    ])->assertSessionHasNoErrors();

    $employee = Employee::query()->create(['employee_code' => 'PT-'.random_int(1000, 9999), 'full_name' => 'GERENTE '.$roleName, 'normalized_name' => mb_strtolower('gerente '.$roleName), 'is_active' => true]);
    EmployeeBranchAssignment::query()->create(['period_id' => $period->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id]);

    $user = User::query()->where('email', $email)->firstOrFail();
    $user->forceFill(['employee_id' => $employee->id])->save();

    return $user->fresh();
}

function pmtScenario(): array
{
    $tula = pmtBranch('TULA');
    $ori = pmtBranch('ORIZABA');
    $cor = pmtBranch('CORDOBA');
    $junio = pmtPeriod(6);
    pmtFakeBranches($tula, $ori, $cor);
    pmtFakeEmployees([
        pmtEmployeeRow(11, 'ANA TULA', $tula, 300.0, 5000.0),
        pmtEmployeeRow(12, 'BETO TULA', $tula, 100.0, 3000.0),
        pmtEmployeeRow(13, 'CARLA TULA', $tula, -40.0, 2000.0),
        pmtEmployeeRow(21, 'DIANA ORIZABA', $ori, 500.0, 9000.0),
    ]);

    return [$tula, $ori, $cor, $junio];
}

it('admin: página, Pareto de sucursales con pérdidas aparte y corporativo separado', function () {
    [$tula, , , $junio] = pmtScenario();
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->get(route('pareto.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Pareto/Index')
            ->where('initialPeriodId', $junio->id)
            ->where('scope.mode', 'all')
            ->where('scope.can_export', true)
            ->has('indicators', 5));

    $res = $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'ebitda']))->assertOk();

    expect($res->json('level'))->toBe('empresa')
        ->and($res->json('available'))->toBeTrue()
        ->and(collect($res->json('pareto.items'))->pluck('key')->all())->toBe(['TULA', 'ORIZABA'])
        ->and($res->json('pareto.total'))->toEqual(800_000)
        ->and($res->json('pareto.cut_position'))->toBe(2)
        ->and($res->json('pareto.items.0.share'))->toEqual(56.25) // 450k / 800k (positivos), no / 750k
        ->and($res->json('pareto.losses.0.key'))->toBe('CORDOBA')
        ->and($res->json('pareto.reconciliation.net'))->toEqual(750_000)
        ->and($res->json('unassigned.label'))->toBe('Corporativo / sin sucursal')
        ->and($res->json('unassigned.value'))->toEqual(-20_000)
        ->and($res->json('unassigned.count'))->toBe(2)
        ->and($res->json('official_total'))->toEqual(730_000)
        ->and($res->json('universe.count'))->toBe(3)
        ->and($res->json('pareto.reading'))->toStartWith('2 de 2 sucursales (100%) concentran el 100% del EBITDA positivo');

    // Recuperación: lo no atribuido es la diferencia contra el total oficial.
    $rec = $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'recuperacion']))->assertOk();
    expect($rec->json('unassigned'))->toBeNull()
        ->and($rec->json('pareto.cut_position'))->toBe(2);

    // Clientes: contratos de cartera (sin ID de cliente).
    $cli = $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'clientes']))->assertOk();
    expect($cli->json('indicator.unit_label'))->toBe('Créditos activos (sin ID de cliente)')
        ->and($cli->json('pareto.total'))->toBe(550)
        ->and($cli->json('unassigned.value'))->toBe(10);
});

it('admin: el desglose por gestor de una sucursal usa Rentabilidad individual y concilia contra la sucursal', function () {
    [, , , $junio] = pmtScenario();
    $admin = User::factory()->create(['role' => 'admin']);

    $res = $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'recuperacion', 'sucursal' => 'TULA']))->assertOk();

    expect($res->json('level'))->toBe('sucursal')
        ->and($res->json('branch.label'))->toBe('TULA')
        ->and(collect($res->json('pareto.items'))->pluck('label')->all())->toBe(['ANA TULA', 'BETO TULA', 'CARLA TULA'])
        ->and($res->json('pareto.total'))->toEqual(10_000)
        ->and($res->json('official_total'))->toEqual(900_000)
        ->and($res->json('unassigned.label'))->toBe('No imputado a gestores')
        ->and($res->json('unassigned.value'))->toEqual(890_000)
        ->and($res->json('details.11.position'))->toBe('GESTOR');

    $ebitda = $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'ebitda', 'sucursal' => 'TULA']))->assertOk();
    expect($ebitda->json('note'))->toBe('Según la imputación de Rentabilidad individual')
        ->and($ebitda->json('pareto.losses.0.label'))->toBe('CARLA TULA')
        ->and($ebitda->json('pareto.reading'))->toContain('gestores');

    // Clientes por gestor no tiene fuente conciliable: se explica, no se inventa.
    $cli = $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'clientes', 'sucursal' => 'TULA']))->assertOk();
    expect($cli->json('available'))->toBeFalse()->and($cli->json('message'))->toContain('ID de cliente');
});

it('solo «Ver su sucursal»: ve únicamente su sucursal, 403 para otra y sin exportar', function () {
    [$tula, , , $junio] = pmtScenario();
    $admin = User::factory()->create(['role' => 'admin']);
    $own = pmtUser($this, $admin, 'Gerente de sucursal Pareto', ['pareto'], ['pareto' => ['ver_sucursal']], $tula, $junio);

    $this->actingAs($own)->get(route('pareto.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('scope.mode', 'branch')->where('scope.branches', ['TULA'])->where('scope.can_export', false));

    $company = $this->actingAs($own)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'ebitda']))->assertOk();
    expect(collect($company->json('pareto.items'))->pluck('key')->all())->toBe(['TULA'])
        ->and($company->json('unassigned'))->toBeNull()
        ->and($company->json('official_total'))->toBeNull()
        ->and(collect($company->json('branches'))->pluck('key')->all())->toBe(['TULA']);

    $branch = $this->actingAs($own)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'ebitda', 'sucursal' => 'TULA']))->assertOk();
    expect(collect($branch->json('pareto.items'))->pluck('label')->all())->toBe(['ANA TULA', 'BETO TULA']);

    $this->actingAs($own)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'ebitda', 'sucursal' => 'ORIZABA']))->assertForbidden();
    $this->actingAs($own)->get(route('pareto.export', ['periodo' => $junio->id, 'indicador' => 'ebitda', 'sucursal' => 'TULA']))->assertForbidden();
});

it('sin acciones de consulta el rol pierde el módulo; sin el módulo, 403', function () {
    [$tula, , , $junio] = pmtScenario();
    $admin = User::factory()->create(['role' => 'admin']);
    $none = pmtUser($this, $admin, 'Sin consulta Pareto', ['pareto'], [], $tula, $junio);
    $other = pmtUser($this, $admin, 'Solo dashboard', ['dashboard'], ['dashboard' => ['ver_sucursal']], $tula, $junio);

    expect(app(ModuleAccessService::class)->modulesFor($none))->not->toContain('pareto');
    $this->actingAs($none)->get(route('pareto.index'))->assertForbidden();
    $this->actingAs($other)->get(route('pareto.index'))->assertForbidden();
    $this->actingAs($other)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'ebitda']))->assertForbidden();
});

it('valida filtros: indicador desconocido 422 y periodo sin radiografía 404', function () {
    [, , , $junio] = pmtScenario();
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => $junio->id, 'indicador' => 'mora']))->assertUnprocessable();
    $this->actingAs($admin)->getJson(route('pareto.data', ['periodo' => 999_999, 'indicador' => 'ebitda']))->assertNotFound();
});

it('exporta a Excel la tabla con filtros, periodo, universo y conciliación', function () {
    [, , , $junio] = pmtScenario();
    $admin = User::factory()->create(['role' => 'admin']);

    $res = $this->actingAs($admin)->get(route('pareto.export', ['periodo' => $junio->id, 'indicador' => 'ebitda']));
    $res->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('pareto-ebitda-sucursales');

    $book = IOFactory::load($res->baseResponse->getFile()->getPathname());
    $text = collect($book->getActiveSheet()->toArray(null, false, false))->flatten()->filter()->implode(' | ');

    expect($text)->toContain('Análisis de Pareto · EBITDA')
        ->toContain('Mes 6 2026')
        ->toContain('3 sucursales operativas')
        ->toContain('2 de 2 sucursales (100%)')
        ->toContain('Corte del 80 %')
        ->toContain('Pareto de pérdidas')
        ->toContain('CORDOBA')
        ->toContain('Corporativo / sin sucursal')
        ->toContain('Total oficial del reporte');
});

it('la migración da Pareto a quien tiene Rentabilidad (mismas acciones) y a quien ve todo el Dashboard; idempotente y reversible', function () {
    $now = now();
    DB::table('roles')->insert([
        ['key' => 'gerente_sucursal_pt', 'name' => 'Gerente de Sucursal PT', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'regional_pt', 'name' => 'Gerencia Regional PT', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'direccion_pt', 'name' => 'Dirección PT', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'solo_okr_pt', 'name' => 'Solo OKR PT', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
    ]);
    foreach ([['gerente_sucursal_pt', 'rentabilidad'], ['regional_pt', 'rentabilidad'], ['direccion_pt', 'dashboard'], ['solo_okr_pt', 'okr']] as [$role, $module]) {
        DB::table('role_module_access')->insert(['role' => $role, 'module' => $module, 'created_at' => $now, 'updated_at' => $now]);
    }
    foreach ([['gerente_sucursal_pt', 'rentabilidad', 'ver_sucursal'], ['regional_pt', 'rentabilidad', 'ver_sucursal'], ['regional_pt', 'rentabilidad', 'ver_todas'], ['regional_pt', 'rentabilidad', 'exportar'], ['direccion_pt', 'dashboard', 'ver_sucursal'], ['direccion_pt', 'dashboard', 'ver_todas']] as [$role, $module, $action]) {
        DB::table('role_action_permissions')->insert(['role' => $role, 'module' => $module, 'action' => $action, 'created_at' => $now, 'updated_at' => $now]);
    }
    $migration = require database_path('migrations/2026_11_30_000301_add_pareto_module_permissions.php');

    $migration->up();
    $migration->up(); // idempotente

    $granted = fn (string $role) => DB::table('role_action_permissions')->where('role', $role)->where('module', 'pareto')
        ->orderBy('action')->pluck('action')->all();
    $hasModule = fn (string $role) => DB::table('role_module_access')->where('role', $role)->where('module', 'pareto')->exists();

    expect($granted('gerente_sucursal_pt'))->toBe(['ver_sucursal'])
        ->and($granted('regional_pt'))->toBe(['exportar', 'ver_sucursal', 'ver_todas'])
        ->and($granted('direccion_pt'))->toBe(['exportar', 'ver_sucursal', 'ver_todas'])
        ->and($granted('solo_okr_pt'))->toBe([])
        ->and($hasModule('regional_pt'))->toBeTrue()
        ->and($hasModule('solo_okr_pt'))->toBeFalse();

    Cache::flush();
    $migration->down();
    expect($granted('regional_pt'))->toBe([])->and($hasModule('direccion_pt'))->toBeFalse();
});
