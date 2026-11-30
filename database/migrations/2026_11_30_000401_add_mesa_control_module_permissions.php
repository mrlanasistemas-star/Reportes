<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ADITIVA, solo INSERT (30-nov-2026): nuevo módulo `mesa_control` (Mesa de
 * Control leída de Chat Manager) con la acción `exportar`.
 *
 * Es información central de un área (no por sucursal), así que por defecto solo
 * la ven el Administrador (siempre ve todo, no se configura) y los roles de
 * DIRECCIÓN COMERCIAL: los roles cuyo nombre o clave contiene «direccion» y
 * «comercial» (sin acentos ni mayúsculas) reciben el módulo y «Exportar». Al
 * resto se le asigna después en Roles y permisos.
 *
 * Idempotente: insertOrIgnore respeta UNIQUE(role,module) y UNIQUE(role,module,action).
 */
return new class extends Migration
{
    private const MODULE = 'mesa_control';

    public function up(): void
    {
        if (! Schema::hasTable('role_module_access') || ! Schema::hasTable('role_action_permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $roles = DB::table('roles')->where('key', '!=', 'admin')->get(['key', 'name'])
            ->filter(function ($role) {
                $text = Str::lower(Str::ascii($role->name.' '.str_replace(['_', '-'], ' ', $role->key)));

                return str_contains($text, 'direccion') && str_contains($text, 'comercial');
            })
            ->pluck('key')
            ->all();

        $now = now();
        $modules = [];
        $actions = [];
        foreach ($roles as $role) {
            $modules[] = ['role' => $role, 'module' => self::MODULE, 'created_at' => $now, 'updated_at' => $now];
            $actions[] = ['role' => $role, 'module' => self::MODULE, 'action' => 'exportar', 'created_at' => $now, 'updated_at' => $now];
        }

        if ($modules !== []) {
            DB::table('role_module_access')->insertOrIgnore($modules);
            DB::table('role_action_permissions')->insertOrIgnore($actions);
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
