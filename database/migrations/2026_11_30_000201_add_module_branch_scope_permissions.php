<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ADITIVA, solo INSERT (30-nov-2026): alcance de consulta por sucursal en
 * Dashboard, Reportes, Efectividad, OKR y Colaboradores — acciones
 * `ver_sucursal` («Ver su sucursal») y `ver_todas` («Ver todas las sucursales»),
 * el mismo esquema que ya tiene Rentabilidad individual (ModuleBranchScope).
 *
 * Sin ninguna de las dos acciones un rol pierde el módulo, así que, para que
 * nadie pierda lo que hoy ve, cada rol que hoy TIENE el módulo recibe:
 * - roles cuyo nombre contiene «gerente» y «sucursal» → solo «Ver su sucursal»;
 * - el resto → «Ver su sucursal» y «Ver todas las sucursales» (= lo de hoy:
 *   su alcance de Usuarios).
 *
 * Idempotente: insertOrIgnore respeta UNIQUE(role,module,action). La reversa
 * borra solo estas dos acciones de estos cinco módulos.
 */
return new class extends Migration
{
    private const MODULES = ['dashboard', 'reportes', 'efectividad', 'okr', 'colaboradores'];

    private const ACTIONS = ['ver_sucursal', 'ver_todas'];

    public function up(): void
    {
        if (! Schema::hasTable('role_module_access') || ! Schema::hasTable('role_action_permissions')) {
            return;
        }

        $access = DB::table('role_module_access')->whereIn('module', self::MODULES)->where('role', '!=', 'admin')
            ->get(['role', 'module']);
        $names = Schema::hasTable('roles')
            ? DB::table('roles')->whereIn('key', $access->pluck('role')->unique()->all())->pluck('name', 'key')->all()
            : [];

        $now = now();
        $rows = [];
        foreach ($access as $row) {
            $name = Str::lower(Str::ascii((string) ($names[$row->role] ?? $row->role)));
            $branchManager = str_contains($name, 'gerente') && str_contains($name, 'sucursal');

            foreach ($branchManager ? ['ver_sucursal'] : self::ACTIONS as $action) {
                $rows[] = ['role' => $row->role, 'module' => $row->module, 'action' => $action, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('role_action_permissions')->insertOrIgnore($chunk);
        }

        Cache::forget('role_module_access.v1');
        Cache::forget('role_action_permissions.v1');
    }

    public function down(): void
    {
        if (Schema::hasTable('role_action_permissions')) {
            DB::table('role_action_permissions')->whereIn('module', self::MODULES)->whereIn('action', self::ACTIONS)->delete();
        }

        Cache::forget('role_module_access.v1');
        Cache::forget('role_action_permissions.v1');
    }
};
