<?php

use App\Models\Branch;
use App\Models\Period;
use App\Models\User;
use App\Services\BranchResolverService;
use App\Services\Catalog\BranchLifecycleService;
use App\Services\Catalog\ExcludedBranchDataService;
use App\Services\Radiography\BranchRadiographyCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Módulo Sucursales (14-dic-2026): sucursales oficiales y su vigencia. Caso
 * tipo: San Juan del Río cerró; su cartera residual no debe sumar después.
 */
beforeEach(function () {
    BranchLifecycleService::flush();
    $this->withoutVite();
});

function lcBranch(string $name, bool $official = true, ?string $from = null, ?string $until = null): Branch
{
    return Branch::query()->create([
        'code' => strtoupper(substr(md5($name), 0, 8)), 'name' => $name, 'normalized_name' => mb_strtolower($name),
        'is_active' => true, 'is_official' => $official, 'operates_from' => $from, 'operates_until' => $until,
    ]);
}

function lcPeriod(string $code, string $start, string $end): Period
{
    return Period::query()->create([
        'name' => $code, 'code' => $code, 'type' => 'monthly', 'year' => (int) substr($start, 0, 4), 'month' => (int) substr($start, 5, 2),
        'sequence' => 0, 'start_date' => $start, 'end_date' => $end, 'is_closed' => false,
    ]);
}

it('falls back to the historical 13 branches when none is marked', function () {
    expect(BranchLifecycleService::officialNames())->toHaveCount(13)
        ->and(app(BranchResolverService::class)->isSheetBranch('San Juan del Rio'))->toBeTrue();
});

it('uses the official branches from the database with the historical spelling', function () {
    lcBranch('ATLIXCO');
    lcBranch('SAN JUAN DEL RIO');

    expect(BranchLifecycleService::officialNames())->toBe(['ATLIXCO', 'SAN JUAN DEL RÍO'])
        ->and(app(BranchResolverService::class)->isSheetBranch('CORDOBA'))->toBeFalse();
});

it('a closed branch has no sheet in later periods but keeps it before the closing', function () {
    lcBranch('SAN JUAN DEL RÍO', true, null, '2026-04-26');
    lcBranch('SJR II', false); // ruta que resuelve a San Juan del Río
    $april = lcPeriod('P04', '2026-03-30', '2026-04-26');
    $may = lcPeriod('P05', '2026-04-27', '2026-05-24');
    $calc = app(BranchRadiographyCalculator::class);

    $activeMap = fn (Period $p) => array_values(array_unique(array_filter(
        $calc->buildBranchMap()['operative'],
        fn ($n) => BranchLifecycleService::isActiveInPeriod($n, $p),
    )));

    // En mayo no queda ninguna sucursal activa: no hay hoja ni consulta a sus datos.
    expect(BranchLifecycleService::isActiveInPeriod('SAN JUAN DEL RIO', $april))->toBeTrue()
        ->and(BranchLifecycleService::isActiveInPeriod('SAN JUAN DEL RIO', $may))->toBeFalse()
        ->and($activeMap($april))->toBe(['SAN JUAN DEL RÍO'])
        ->and($activeMap($may))->toBe([])
        ->and($calc->buildBranches($may, [$may->id])['branches'])->toBe([]);
});

it('saves the closing from the module and recalculates', function () {
    $sjr = lcBranch('SAN JUAN DEL RÍO');
    lcBranch('SAN JUAN DEL RIO');
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->get('/sucursales')->assertOk();
    $this->actingAs($admin)->putJson("/sucursales/{$sjr->id}", [
        'is_official' => true, 'operates_from' => null, 'operates_until' => '2026-04-26',
    ])->assertOk();

    expect(Branch::query()->whereNotNull('operates_until')->count())->toBe(2)
        ->and(BranchLifecycleService::isActiveBetween('SAN JUAN DEL RÍO', '2026-05-01', '2026-05-24'))->toBeFalse();
});

it('rejects a closing before the opening', function () {
    $b = lcBranch('TULA');
    $this->actingAs(User::factory()->create(['role' => 'admin']))
        ->putJson("/sucursales/{$b->id}", ['is_official' => true, 'operates_from' => '2026-05-01', 'operates_until' => '2026-04-01'])
        ->assertStatus(422);
});

// ── «No guardar datos» (Aguascalientes) ─────────────────────────────────────

function lcSeedData(Period $p, Branch $b): void
{
    DB::table('fact_portfolios')->insert(['period_id' => $p->id, 'branch_id' => $b->id]);
    DB::table('fact_recoveries')->insert(['period_id' => $p->id, 'branch_id' => $b->id]);
    DB::table('lendus_employee_directory')->insert(['nombre' => 'PERSONA '.$b->id, 'inferred_branch_id' => $b->id]);
}

it('purges only the data of branches marked as excluded, including their routes', function () {
    $p = lcPeriod('P04', '2026-03-30', '2026-04-26');
    $ags = lcBranch('AGUASCALIENTES', false);
    $ags->update(['excludes_data' => true]);
    $tula = lcBranch('TULA');
    lcSeedData($p, $ags);
    lcSeedData($p, $tula);

    $service = app(ExcludedBranchDataService::class);
    expect($service->preview()['total'])->toBe(3);

    $result = $service->purge();

    expect($result['total'])->toBe(3)
        ->and(DB::table('fact_portfolios')->where('branch_id', $ags->id)->count())->toBe(0)
        ->and(DB::table('fact_recoveries')->where('branch_id', $ags->id)->count())->toBe(0)
        ->and(DB::table('lendus_employee_directory')->where('inferred_branch_id', $ags->id)->count())->toBe(0)
        ->and(DB::table('fact_portfolios')->where('branch_id', $tula->id)->count())->toBe(1)
        ->and(DB::table('lendus_employee_directory')->where('inferred_branch_id', $tula->id)->count())->toBe(1)
        ->and(Branch::query()->whereKey($ags->id)->exists())->toBeTrue();
});

it('the command only shows counts without --force', function () {
    $p = lcPeriod('P04', '2026-03-30', '2026-04-26');
    $ags = lcBranch('AGUASCALIENTES', false);
    $ags->update(['excludes_data' => true]);
    lcSeedData($p, $ags);

    $this->artisan('reportes:purge-excluded-branches')->assertSuccessful();
    expect(DB::table('fact_portfolios')->count())->toBe(1);

    $this->artisan('reportes:purge-excluded-branches', ['--force' => true])->assertSuccessful();
    expect(DB::table('fact_portfolios')->count())->toBe(0);
});

it('marking a branch as excluded from the module previews and purges its data', function () {
    $p = lcPeriod('P04', '2026-03-30', '2026-04-26');
    $ags = lcBranch('AGUASCALIENTES', false);
    lcSeedData($p, $ags);
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)->getJson("/sucursales/{$ags->id}/datos")
        ->assertOk()->assertJsonPath('total', 3);

    $this->actingAs($admin)->putJson("/sucursales/{$ags->id}", [
        'is_official' => true, 'operates_from' => null, 'operates_until' => null, 'excludes_data' => true,
    ])->assertOk()->assertJsonPath('result.total', 3);

    $ags->refresh();
    expect($ags->excludes_data)->toBeTrue()
        ->and($ags->is_official)->toBeFalse()
        ->and(DB::table('fact_recoveries')->count())->toBe(0);

    // Lo que llegue después se borra con el botón (o al terminar una importación).
    lcSeedData($p, $ags);
    $this->actingAs($admin)->postJson("/sucursales/{$ags->id}/borrar-datos")->assertOk()->assertJsonPath('result.total', 3);
});

it('does not purge a branch that is not excluded', function () {
    $tula = lcBranch('TULA');
    $this->actingAs(User::factory()->create(['role' => 'admin']))
        ->postJson("/sucursales/{$tula->id}/borrar-datos")->assertStatus(422);
});
