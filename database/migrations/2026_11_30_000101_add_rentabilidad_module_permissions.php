<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ADITIVA, solo INSERT (30-nov-2026): «Datos duros» se renombra a «Rentabilidad
 * individual» y deja de colgar del módulo Reportes: ahora es el módulo
 * `rentabilidad` con sus propias acciones (ver_sucursal, ver_todas, exportar).
 *
 * Para que nadie pierda lo que hoy ve, cada rol que tiene el módulo `reportes`
 * recibe el módulo `rentabilidad` y:
 * - roles cuyo nombre contiene «gerente» y «sucursal» → solo «Ver su sucursal»
 *   y «Exportar» (ven todos los periodos, pero solo su sucursal);
 * - el resto → «Ver su sucursal», «Ver todas las sucursales» y «Exportar».
 *
 * Idempotente: insertOrIgnore respeta UNIQUE(role,module) y UNIQUE(role,module,action).
 */
return new class extends Migration
{
    private const MODULE = 'rentabilidad';

    public function up(): void
    {
        if (! Schema::hasTable('role_module_access') || ! Schema::hasTable('role_action_permissions')) {
            return;
        }

        $roles = DB::table('role_module_access')->where('module', 'reportes')->where('role', '!=', 'admin')
            ->distinct()->pluck('role')->all();
        $names = Schema::hasTable('roles')
            ? DB::table('roles')->whereIn('key', $roles)->pluck('name', 'key')->all()
            : [];

        $now = now();
        $modules = [];
        $actions = [];
        foreach ($roles as $role) {
            $modules[] = ['role' => $role, 'module' => self::MODULE, 'created_at' => $now, 'updated_at' => $now];

            $name = Str::lower(Str::ascii((string) ($names[$role] ?? $role)));
            $branchManager = str_contains($name, 'gerente') && str_contains($name, 'sucursal');
            $granted = $branchManager ? ['ver_sucursal', 'exportar'] : ['ver_sucursal', 'ver_todas', 'exportar'];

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
