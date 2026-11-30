<?php

use App\Services\Access\ModuleBranchScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// tests/Integration (testsuite RadiographyIntegration, ver phpunit.integration.xml)
// NO trae RefreshDatabase por defecto — algunos de sus archivos leen la BD de
// desarrollo real (ver Tests\Integration\UsesRealDevDatabase) y jamás deben
// refrescarla. Los que sí necesitan la BD MySQL de pruebas aislada (mysql_testing)
// lo declaran ellos mismos con uses(RefreshDatabase::class).
pest()->extend(TestCase::class)
    ->in('Integration');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * 30-nov-2026 — alcance por sucursal por módulo (ModuleBranchScope): sin «Ver su
 * sucursal» ni «Ver todas las sucursales» un rol no abre Dashboard, Reportes,
 * Efectividad, OKR ni Colaboradores. Las pruebas que crean roles con el modelo
 * anterior (solo módulo) reciben aquí ambas acciones = lo que veían antes.
 * Un módulo para el que la prueba ya eligió alguna de las dos se respeta tal cual.
 *
 * @param  list<string>  $modules
 * @param  array<string, list<string>>  $actions
 * @return array<string, list<string>>
 */
function withBranchScopeActions(array $modules, array $actions): array
{
    foreach (array_intersect($modules, ModuleBranchScope::ENFORCED_MODULES) as $module) {
        $chosen = (array) ($actions[$module] ?? []);
        if (array_intersect($chosen, ['ver_sucursal', 'ver_todas']) === []) {
            $actions[$module] = array_values(array_merge($chosen, ['ver_sucursal', 'ver_todas']));
        }
    }

    return $actions;
}
