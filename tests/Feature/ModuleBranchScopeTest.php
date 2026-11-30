<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeBranchAssignment;
use App\Models\OkrObjective;
use App\Models\Period;
use App\Models\PeriodRadiographyRun;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\Access\ActionPermissionService;
use App\Services\Access\ModuleAccessService;
use App\Services\Access\ModuleBranchScope;
use App\Services\DashboardTrendService;
use App\Services\Efectividad\Calculadora\EfectividadCalculadoraService;
use App\Services\Efectividad\V12\EfectividadV12Calculator;
use App\Services\HardData\ProfitabilityScope;
use App\Services\RadiografiaExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Mail::fake();
});

/**
 * Alcance por sucursal POR MÓDULO (30-nov-2026, ModuleBranchScope): «Ver su
 * sucursal» / «Ver todas las sucursales» en Dashboard, Reportes, Efectividad, OKR
 * y Colaboradores. Escenario base: usuario con alcance GENERAL en Usuarios y
 * colaborador vinculado en TULA; con solo «Ver su sucursal» ve TULA y recibe 403
 * para ORIZABA y para lo consolidado; con «Ver todas» ve todo; sin ninguna, 403.
 */
function mbsBranch(string $name): Branch
{
    return Branch::query()->firstOrCreate(['normalized_name' => mb_strtolower($name)], ['code' => mb_substr($name, 0, 3).random_int(100, 999), 'name' => $name, 'is_active' => true]);
}

function mbsPeriod(int $month, bool $withSummary = true): Period
{
    $period = Period::query()->create([
        'name' => "Mes {$month} 2026", 'code' => sprintf('MBS-2026-%02d', $month), 'type' => 'monthly', 'year' => 2026, 'month' => $month,
        'sequence' => 1, 'start_date' => sprintf('2026-%02d-01', $month), 'end_date' => sprintf('2026-%02d-28', $month), 'is_closed' => false,
    ]);
    if ($withSummary) {
        PeriodSummary::query()->create(['period_id' => $period->id, 'status' => 'generated', 'generated_at' => now(), 'global_metrics' => [], 'warnings' => [], 'version' => 1]);
    }

    return $period;
}

/**
 * Rol personalizado (nivel gerencial) con los módulos y acciones dados, y un usuario
 * con alcance GENERAL en Usuarios ligado a un colaborador de $branch en $period.
 *
 * @param  list<string>  $modules
 * @param  array<string, list<string>>  $actions
 */
function mbsUser($test, User $admin, string $roleName, array $modules, array $actions, Branch $branch, Period $period): User
{
    $test->actingAs($admin)->post(route('roles.store'), [
        'name' => $roleName, 'description' => 'Prueba de alcance por módulo', 'base_level' => 'gerencial', 'modules' => $modules, 'actions' => $actions,
    ])->assertSessionHasNoErrors();
    $key = DB::table('roles')->where('name', $roleName)->value('key');
    $email = Str::slug($roleName).random_int(100, 999).'@example.test';
    $test->actingAs($admin)->post(route('usuarios.store'), [
        'name' => $roleName, 'email' => $email, 'role' => $key, 'password_mode' => 'auto', 'send_invitation' => false, 'enable_access' => true, 'branch_scope' => 'all',
    ])->assertSessionHasNoErrors();

    $employee = Employee::query()->create(['employee_code' => 'MBS-'.random_int(1000, 9999), 'full_name' => 'GERENTE '.$roleName, 'normalized_name' => mb_strtolower('gerente '.$roleName), 'is_active' => true]);
    EmployeeBranchAssignment::query()->create(['period_id' => $period->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id]);

    $user = User::query()->where('email', $email)->firstOrFail();
    $user->forceFill(['employee_id' => $employee->id])->save();

    return $user->fresh();
}

/** RadiografiaExportService y tendencia falsos que registran cada alcance pedido. */
function mbsCaptureSnapshots(): ArrayObject
{
    $configs = new ArrayObject;
    $export = Mockery::mock(RadiografiaExportService::class);
    $export->shouldReceive('buildSnapshot')->andReturnUsing(function ($period, array $config) use ($configs) {
        $configs[] = $config;

        return [
            'scope' => ['type' => $config['scope'], 'branch_id' => $config['branch_id'] ?? null, 'branch_name' => null, 'available' => true],
            'summary' => ['ebitda_final' => 1.0, 'margen_ebitda' => 1.0, 'opex_total' => 1.0, 'placement_total' => 1.0, 'recovery_total' => 1.0, 'portfolio_total' => 1.0, 'mora_index' => 1.0],
        ];
    });
    $export->shouldReceive('buildExecutiveChartsData')->andReturn(['moraBuckets' => [], 'categorias' => [], 'categoriaLabels' => [], 'categoriaCounts' => [], 'categoriaColors' => [], 'sucursalRows' => []]);
    app()->instance(RadiografiaExportService::class, $export);
    $trend = Mockery::mock(DashboardTrendService::class);
    $trend->shouldReceive('build')->andReturnUsing(function ($branchId) use ($configs) {
        $configs[] = ['scope' => $branchId ? 'branch' : 'general', 'branch_id' => $branchId, 'source' => 'trend'];

        return [];
    });
    $trend->shouldReceive('scopeLabel')->andReturn('x');
    app()->instance(DashboardTrendService::class, $trend);

    return $configs;
}

function mbsObjective(User $owner, Branch $branch): OkrObjective
{
    return OkrObjective::query()->create([
        'scope_type' => OkrObjective::SCOPE_BRANCH, 'branch_id' => $branch->id, 'title' => 'OKR '.$branch->name,
        'responsible_user_id' => $owner->id, 'created_by' => $owner->id,
        'start_date' => now()->subWeeks(3)->toDateString(), 'end_date' => now()->addWeeks(5)->toDateString(), 'duration_weeks' => 8,
        'lifecycle_status' => OkrObjective::STATUS_ACTIVE, 'activated_at' => now()->subWeeks(3),
    ]);
}

// ─────────────────────────── Catálogo ───────────────────────────

it('declares «Ver su sucursal» and «Ver todas las sucursales» only for the scoped modules', function () {
    $catalog = collect(app(ActionPermissionService::class)->catalog())->keyBy(fn ($a) => "{$a['module']}.{$a['action']}");

    foreach (['dashboard', 'reportes', 'efectividad', 'okr', 'colaboradores', 'rentabilidad'] as $module) {
        expect($catalog["{$module}.ver_sucursal"]['label'])->toBe('Ver su sucursal')
            ->and($catalog["{$module}.ver_sucursal"]['column'])->toBe('consultar')
            ->and($catalog["{$module}.ver_todas"]['label'])->toBe('Ver todas las sucursales')
            ->and($catalog["{$module}.ver_todas"]['requires'])->toBe(['ver_sucursal']);
    }
    foreach (['carga', 'periodos', 'estado_resultados', 'usuarios', 'roles'] as $module) {
        expect($catalog->has("{$module}.ver_sucursal"))->toBeFalse()->and($catalog->has("{$module}.ver_todas"))->toBeFalse();
    }
    // Reportes conserva el alcance por AUTOR (otra dimensión).
    expect($catalog->has('reportes.ver_propios'))->toBeTrue()->and($catalog->has('reportes.ver_todos'))->toBeTrue();
});

// ─────────────────────────── Dashboard ───────────────────────────

it('Dashboard: solo «Ver su sucursal» calcula su sucursal y da 403 para otra o el consolidado; «Ver todas» ve el general', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    $ori = mbsBranch('ORIZABA');
    $junio = mbsPeriod(6);
    $configs = mbsCaptureSnapshots();

    $own = mbsUser($this, $admin, 'Gerente de sucursal Tula', ['dashboard'], ['dashboard' => ['ver_sucursal']], $tula, $junio);
    $all = mbsUser($this, $admin, 'Regional', ['dashboard'], ['dashboard' => ['ver_sucursal', 'ver_todas']], $tula, $junio);

    expect(app(ModuleBranchScope::class)->allowedBranchIds($own, 'dashboard'))->toBe([$tula->id])
        ->and(app(ModuleBranchScope::class)->allowedBranchIds($all, 'dashboard'))->toBeNull();

    $this->actingAs($own)->get(route('dashboard'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('branches', fn ($rows) => collect($rows)->pluck('id')->all() === [$tula->id])->etc());
    $this->actingAs($own)->getJson(route('dashboard.data', ['period_id' => $junio->id]))->assertOk();
    $this->actingAs($own)->getJson(route('dashboard.trend'))->assertOk();
    foreach ($configs as $config) {
        expect($config['scope'])->toBe('branch')->and($config['branch_id'])->toBe($tula->id);
    }

    $denied = $this->actingAs($own)->getJson(route('dashboard.data', ['period_id' => $junio->id, 'branch_id' => $ori->id]));
    $denied->assertForbidden();
    expect($denied->json('message'))->toContain('ORIZABA')->toContain('Ver todas las sucursales');
    $this->actingAs($own)->getJson(route('dashboard.trend', ['branch_id' => $ori->id]))->assertForbidden();

    $configs->exchangeArray([]);
    $this->actingAs($all)->getJson(route('dashboard.data', ['period_id' => $junio->id]))->assertOk();
    $this->actingAs($all)->getJson(route('dashboard.data', ['period_id' => $junio->id, 'branch_id' => $ori->id]))->assertOk();
    expect(collect($configs)->pluck('scope')->unique()->sort()->values()->all())->toBe(['branch', 'general']);
});

it('sin «Ver su sucursal» ni «Ver todas» el rol pierde el módulo: fuera del menú y 403 claro por URL', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    $junio = mbsPeriod(6);
    mbsCaptureSnapshots();

    $user = mbsUser($this, $admin, 'Sin consulta', ['dashboard', 'reportes', 'colaboradores', 'okr', 'efectividad'], [], $tula, $junio);

    expect(app(ModuleAccessService::class)->modulesFor($user))->toBe([])
        ->and(app(ModuleAccessService::class)->roleModulesFor($user))->toContain('dashboard');

    $res = $this->actingAs($user)->getJson(route('dashboard.data'));
    $res->assertForbidden();
    expect($res->json('message'))->toContain('Ver su sucursal')->toContain('Roles y permisos');
    $this->actingAs($user)->get(route('reportes-mensuales.index'))->assertForbidden();
    $this->actingAs($user)->get(route('asignaciones-empleado-sucursal.index'))->assertForbidden();
    $this->actingAs($user)->get(route('efectividad-cobranza.index'))->assertForbidden();
    $this->actingAs($user)->get(route('okr.dashboard'))->assertForbidden();
});

// ─────────────────────────── Reportes ───────────────────────────

it('Reportes: solo «Ver su sucursal» lista y abre solo su sucursal; el general y otra sucursal dan 403', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    $ori = mbsBranch('ORIZABA');
    $junio = mbsPeriod(6);
    $mayo = mbsPeriod(5);

    $own = mbsUser($this, $admin, 'Gerente reportes', ['reportes'], ['reportes' => ['ver_todos', 'ver_sucursal', 'exportar']], $tula, $junio);
    $all = mbsUser($this, $admin, 'Regional reportes', ['reportes'], ['reportes' => ['ver_todos', 'ver_todas', 'exportar']], $tula, $junio);

    $runs = collect([$tula, $ori])->mapWithKeys(fn ($b) => [$b->name => PeriodRadiographyRun::query()->create(['period_id' => $junio->id, 'report_type' => 'simple', 'scope' => 'branch', 'branch_id' => $b->id, 'status' => 'success', 'finished_at' => now()])]);
    $general = PeriodRadiographyRun::query()->create(['period_id' => $junio->id, 'report_type' => 'simple', 'scope' => 'general', 'status' => 'success', 'finished_at' => now()]);

    $this->actingAs($own)->get(route('reportes-mensuales.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('generatedReports', fn ($rows) => collect($rows)->pluck('id')->all() === [$runs['TULA']->id])->etc());
    $this->actingAs($own)->get(route('reportes-mensuales.run-pdf', $runs['ORIZABA']))->assertForbidden();
    $this->actingAs($own)->get(route('reportes-mensuales.run-ver', $general))->assertForbidden();
    expect($this->actingAs($own)->getJson(route('reportes-mensuales.scoped-data', ['period' => $junio->id, 'scope' => 'branch', 'branch_id' => $tula->id]))->status())->not->toBe(403);
    $this->actingAs($own)->getJson(route('reportes-mensuales.scoped-data', ['period' => $junio->id, 'scope' => 'branch', 'branch_id' => $ori->id]))->assertForbidden();
    $general403 = $this->actingAs($own)->getJson(route('reportes-mensuales.scoped-data', ['period' => $junio->id, 'scope' => 'general']));
    $general403->assertForbidden();
    expect($general403->json('message'))->toContain('Ver todas las sucursales');
    $this->actingAs($own)->getJson(route('reportes-mensuales.comparativo-data', ['period_a' => $junio->id, 'period_b' => $mayo->id, 'scope' => 'branch', 'branch_id' => $ori->id]))->assertForbidden();
    $this->actingAs($own)->get(route('reportes-mensuales.export-filtered-radiography', ['period' => $junio->id, 'scope' => 'branch', 'branch_id' => $ori->id]))->assertForbidden();

    // «Ver todas las sucursales» con alcance general: ve todos, incluido el general.
    $this->actingAs($all)->get(route('reportes-mensuales.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('generatedReports', fn ($rows) => collect([$runs['TULA']->id, $runs['ORIZABA']->id, $general->id])->diff(collect($rows)->pluck('id'))->isEmpty())->etc());
    expect($this->actingAs($all)->getJson(route('reportes-mensuales.scoped-data', ['period' => $junio->id, 'scope' => 'branch', 'branch_id' => $ori->id]))->status())->not->toBe(403);
});

// ─────────────────────────── OKR ───────────────────────────

it('OKR: solo «Ver su sucursal» ve, crea y carga colocación solo en su sucursal', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    $ori = mbsBranch('ORIZABA');
    $junio = mbsPeriod(6);

    $own = mbsUser($this, $admin, 'Gerente okr', ['okr'], ['okr' => ['ver_sucursal', 'crear', 'cargar_colocacion', 'administrar_otros']], $tula, $junio);
    $all = mbsUser($this, $admin, 'Regional okr', ['okr'], ['okr' => ['ver_todas', 'crear', 'cargar_colocacion', 'administrar_otros']], $tula, $junio);
    $okrs = collect([$tula, $ori])->mapWithKeys(fn ($b) => [$b->name => mbsObjective($admin, $b)]);

    $this->actingAs($own)->get(route('okr.show', $okrs['TULA']))->assertOk();
    $this->actingAs($own)->get(route('okr.show', $okrs['ORIZABA']))->assertForbidden();
    $this->actingAs($own)->get(route('okr.dashboard', ['branch_id' => $ori->id]))->assertForbidden();
    $this->actingAs($own)->get(route('okr.dashboard'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.branches', fn ($rows) => collect($rows)->pluck('id')->all() === [$tula->id])->etc());

    // Carga de colocación: pasa la autorización en su sucursal (falla la validación), 403 en otra.
    expect($this->actingAs($own)->postJson(route('okr.placement-uploads.store', $okrs['TULA']), [])->status())->toBe(422);
    $this->actingAs($own)->postJson(route('okr.placement-uploads.store', $okrs['ORIZABA']), [])->assertForbidden();

    // Crear: un OKR de otra sucursal o general se rechaza antes de validar.
    $this->actingAs($own)->postJson(route('okr.store'), ['scope_type' => 'branch', 'branch_id' => $ori->id])->assertForbidden();
    expect($this->actingAs($own)->postJson(route('okr.store'), ['scope_type' => 'branch', 'branch_id' => $tula->id])->status())->toBe(422);

    // «Ver todas»: ve y opera en cualquier sucursal.
    $this->actingAs($all)->get(route('okr.show', $okrs['ORIZABA']))->assertOk();
    expect($this->actingAs($all)->postJson(route('okr.placement-uploads.store', $okrs['ORIZABA']), [])->status())->toBe(422);
});

// ─────────────────────────── Colaboradores ───────────────────────────

it('Colaboradores: solo «Ver su sucursal» ve y asigna solo su sucursal; el cruce automático requiere ver todas', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    $ori = mbsBranch('ORIZABA');
    $junio = mbsPeriod(6);

    $own = mbsUser($this, $admin, 'Gerente colaboradores', ['colaboradores'], ['colaboradores' => ['ver_sucursal', 'editar']], $tula, $junio);
    $all = mbsUser($this, $admin, 'Regional colaboradores', ['colaboradores'], ['colaboradores' => ['ver_todas', 'editar']], $tula, $junio);

    $oriEmployee = Employee::query()->create(['employee_code' => 'MBS-ORI', 'full_name' => 'GESTOR ORIZABA', 'normalized_name' => 'gestor orizaba', 'is_active' => true]);
    $oriAssignment = EmployeeBranchAssignment::query()->create(['period_id' => $junio->id, 'employee_id' => $oriEmployee->id, 'branch_id' => $ori->id]);

    $this->actingAs($own)->get(route('asignaciones-empleado-sucursal.index', ['period_id' => $junio->id]))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('branches', fn ($rows) => collect($rows)->pluck('id')->all() === [$tula->id])
            ->where('assignments', fn ($rows) => ! collect($rows)->pluck('employee_name')->contains('GESTOR ORIZABA'))
            ->etc());
    $this->actingAs($own)->get(route('asignaciones-empleado-sucursal.index', ['period_id' => $junio->id, 'branch_id' => $ori->id]))->assertForbidden();
    $this->actingAs($own)->put(route('asignaciones-empleado-sucursal.update', $oriAssignment), ['branch_id' => $tula->id])->assertForbidden();
    $this->actingAs($own)->post(route('asignaciones-empleado-sucursal.auto-match'))->assertForbidden();

    $this->actingAs($all)->get(route('asignaciones-empleado-sucursal.index', ['period_id' => $junio->id, 'branch_id' => $ori->id]))->assertOk();
});

// ─────────────────────────── Efectividad ───────────────────────────

it('Efectividad: solo «Ver su sucursal» recibe únicamente las rutas de su sucursal; «Ver todas» el resultado completo', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    mbsBranch('ORIZABA');
    $junio = mbsPeriod(6);

    $promotor = fn (string $ruta, string $nombre, string $sucursal, float $cob) => [
        'tipo' => 'promotor', 'oficina' => $ruta, 'promotor' => $nombre, 'sucursal' => $sucursal,
        'sano_pc' => 100.0, 'sano_cob' => $cob, 'atraso_pc' => 0.0, 'atraso_cob' => 0.0, 'vencido_pc' => 0.0, 'vencido_cob' => 0.0,
    ];
    $resultado = [
        'modo' => 'SEMANAL', 'parametros' => ['fecha_corte' => '2026-06-07'], 'avisos' => [],
        'filas' => app(EfectividadV12Calculator::class)->construirFilas([
            $promotor('TULA CENTRO', 'ANA', 'TULA', 80.0),
            $promotor('CENTRO A', 'LUIS', 'ORIZABA', 50.0),
        ], 'SIN SUCURSAL ASIGNADA'),
    ];
    // Mock «proxy» sobre el servicio real: solo se sustituye el resultado guardado en el espacio efímero.
    $service = Mockery::mock(app(EfectividadCalculadoraService::class));
    $service->shouldReceive('resultado')->andReturn($resultado);
    app()->instance(EfectividadCalculadoraService::class, $service);

    $own = mbsUser($this, $admin, 'Gerente efectividad', ['efectividad'], ['efectividad' => ['ver_sucursal']], $tula, $junio);
    $all = mbsUser($this, $admin, 'Regional efectividad', ['efectividad'], ['efectividad' => ['ver_todas']], $tula, $junio);
    $token = str_repeat('a', 40);

    $filas = $this->actingAs($own)->getJson(route('efectividad-cobranza.view', ['token' => $token]))->assertOk()->json('filas');
    $promotores = collect($filas)->where('tipo', 'promotor');
    expect($promotores->pluck('promotor')->all())->toBe(['ANA'])
        ->and((float) collect($filas)->firstWhere('tipo', 'gran_total')['sano_cob'])->toBe(80.0);

    $filasAll = $this->actingAs($all)->getJson(route('efectividad-cobranza.view', ['token' => $token]))->assertOk()->json('filas');
    expect(collect($filasAll)->where('tipo', 'promotor')->pluck('promotor')->sort()->values()->all())->toBe(['ANA', 'LUIS']);
});

// ─────────────────────────── Rentabilidad (comportamiento intacto) ───────────────────────────

it('ProfitabilityScope delega en la regla genérica sin cambiar su resultado', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $tula = mbsBranch('TULA');
    $junio = mbsPeriod(6);
    $own = mbsUser($this, $admin, 'Gerente rentabilidad', ['rentabilidad'], ['rentabilidad' => ['ver_sucursal']], $tula, $junio);

    $scope = app(ProfitabilityScope::class);
    expect($scope->mode($own))->toBe('branch')
        ->and($scope->allowedBranchIds($own))->toBe([$tula->id])
        ->and($scope->describe($own)['label'])->toBe('Sucursal TULA')
        ->and($scope->allowedBranchIds($admin))->toBeNull();
});

// ─────────────────────────── Migración ───────────────────────────

it('la migración siembra ambas acciones a cada rol con el módulo y solo «Ver su sucursal» a gerentes de sucursal; es idempotente y reversible', function () {
    $now = now();
    DB::table('roles')->insert([
        ['key' => 'gerente_de_sucursal_mbs', 'name' => 'Gerente de Sucursal', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'regional_mbs', 'name' => 'Gerencia Regional', 'base_level' => 'gerencial', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
    ]);
    foreach ([['gerente_de_sucursal_mbs', 'dashboard'], ['gerente_de_sucursal_mbs', 'okr'], ['gerente_de_sucursal_mbs', 'carga'], ['regional_mbs', 'reportes'], ['regional_mbs', 'efectividad']] as [$role, $module]) {
        DB::table('role_module_access')->insert(['role' => $role, 'module' => $module, 'created_at' => $now, 'updated_at' => $now]);
    }
    $migration = require database_path('migrations/2026_11_30_000201_add_module_branch_scope_permissions.php');

    $migration->up();
    $migration->up(); // idempotente

    $granted = fn (string $role) => DB::table('role_action_permissions')->where('role', $role)->whereIn('action', ['ver_sucursal', 'ver_todas'])
        ->orderBy('module')->orderBy('action')->get()->map(fn ($r) => "{$r->module}.{$r->action}")->all();
    expect($granted('gerente_de_sucursal_mbs'))->toBe(['dashboard.ver_sucursal', 'okr.ver_sucursal'])
        ->and($granted('regional_mbs'))->toBe(['efectividad.ver_sucursal', 'efectividad.ver_todas', 'reportes.ver_sucursal', 'reportes.ver_todas']);

    // Los roles del sistema con módulos (gerencial) conservan lo que veían.
    expect($granted('gerencial'))->toContain('dashboard.ver_todas', 'okr.ver_todas', 'reportes.ver_todas', 'colaboradores.ver_todas', 'efectividad.ver_todas');

    Cache::flush();
    $migration->down();
    expect($granted('regional_mbs'))->toBe([])->and($granted('gerente_de_sucursal_mbs'))->toBe([]);
});
