<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ADITIVA, solo INSERT (30-nov-2026): módulo nuevo «Análisis de Pareto»
 * (`pareto`, /analisis-pareto) con las acciones ver_sucursal, ver_todas y exportar.
 *
 * Lo reciben los roles que hoy ven cifras financieras por sucursal:
 * - roles con el módulo `rentabilidad` → las mismas acciones de consulta y
 *   exportación que tienen en Rentabilidad individual (un gerente de sucursal
 *   con solo «Ver su sucursal» allá, queda igual aquí);
 * - roles con el módulo `dashboard` y «Ver todas las sucursales» en Dashboard
 *   (acceso general) que no tengan Rentabilidad → «Ver su sucursal», «Ver todas
 *   las sucursales» y «Exportar»; si el nombre del rol contiene «gerente» y
 *   «sucursal» → solo «Ver su sucursal» y «Exportar» (mismo criterio que la
 *   migración de Rentabilidad).
 *
 * Idempotente: insertOrIgnore respeta UNIQUE(role,module) y UNIQUE(role,module,action).
 */
return new class extends Migration
{
    private const MODULE = 'pareto';

    private const ACTIONS = ['ver_sucursal', 'ver_todas', 'exportar'];

    public function up(): void
    {
        if (! Schema::hasTable('role_module_access') || ! Schema::hasTable('role_action_permissions')) {
            return;
        }

        $withProfitability = DB::table('role_module_access')->where('module', 'rentabilidad')->where('role', '!=', 'admin')
            ->distinct()->pluck('role')->all();
        $withDashboard = DB::table('role_module_access')->where('module', 'dashboard')->where('role', '!=', 'admin')
            ->distinct()->pluck('role')->all();
        $dashboardGeneral = DB::table('role_action_permissions')->where('module', 'dashboard')->where('action', 'ver_todas')
            ->whereIn('role', $withDashboard)->distinct()->pluck('role')->all();
        $profitabilityActions = DB::table('role_action_permissions')->where('module', 'rentabilidad')
            ->whereIn('role', $withProfitability)->whereIn('action', self::ACTIONS)
            ->get(['role', 'action'])->groupBy('role')->map(fn ($rows) => $rows->pluck('action')->all())->all();

        $roles = array_values(array_unique([...$withProfitability, ...$dashboardGeneral]));
        $names = Schema::hasTable('roles')
            ? DB::table('roles')->whereIn('key', $roles)->pluck('name', 'key')->all()
            : [];

        $now = now();
        $modules = [];
        $actions = [];
        foreach ($roles as $role) {
            if (in_array($role, $withProfitability, true)) {
                // Las mismas acciones que ya tiene en Rentabilidad individual; si no
                // tiene ninguna de consulta, al menos «Ver su sucursal» (sin ella el
                // módulo no abre y darlo no tendría sentido).
                $granted = $profitabilityActions[$role] ?? [];
                if (array_intersect($granted, ['ver_sucursal', 'ver_todas']) === []) {
                    $granted[] = 'ver_sucursal';
                }
            } else {
                $name = Str::lower(Str::ascii((string) ($names[$role] ?? $role)));
                $branchManager = str_contains($name, 'gerente') && str_contains($name, 'sucursal');
                $granted = $branchManager ? ['ver_sucursal', 'exportar'] : self::ACTIONS;
            }

            // «Ver todas» y «Exportar» requieren «Ver su sucursal» (ActionPermissionService::REQUIRES).
            $granted = array_values(array_unique(['ver_sucursal', ...$granted]));

            $modules[] = ['role' => $role, 'module' => self::MODULE, 'created_at' => $now, 'updated_at' => $now];
            foreach ($granted as $action) {
                $actions[] = ['role' => $role, 'module' => self::MODULE, 'action' => $action, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        foreach (array_chunk($modules, 200) as $chunk) {
            DB::table('role_module_access')->insertOrIgnore($chunk);
        }
        foreach (array_chunk($actions, 200) as $chunk) {
            DB::table('role_action_permissions')->insertOrIgnore($chunk);
        }

        Cache::forget('role_module_access.v1');
        Cache::forget('role_action_permissions.v1');
    }

    public function down(): void
    {
        if (Schema::hasTable('role_module_access')) {
            DB::table('role_module_access')->where('module', self::MODULE)->delete();
        }
        if (Schema::hasTable('role_action_permissions')) {
            DB::table('role_action_permissions')->where('module', self::MODULE)->delete();
        }

        Cache::forget('role_module_access.v1');
        Cache::forget('role_action_permissions.v1');
    }
};
