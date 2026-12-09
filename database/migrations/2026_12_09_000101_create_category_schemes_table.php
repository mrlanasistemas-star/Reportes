<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo «Categorías» (09-dic-2026): reglas con las que se asigna la categoría
 * de una sucursal y de un colaborador.
 *
 * - `target = branch`: UN renglón con los mínimos de EBITDA de las 5 categorías
 *   de sucursal. Se siembra con los valores de siempre (DIAMANTE ≥ 1M, MASTER
 *   ≥ 600K, SENIOR ≥ 300K, JUNIOR ≥ 100K, MANTENIDO el resto): nada cambia
 *   hasta que alguien lo edite.
 * - `target = employee`: un esquema «General» (el predeterminado, mismas
 *   reglas de hoy) y los que se definan por puesto (gerentes, coordinación…),
 *   cada uno con sus niveles y condiciones.
 *
 * Solo el Administrador ve el módulo `categorias` hasta que se asigne en Roles
 * y permisos (no se siembra para ningún otro rol).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('category_schemes', function (Blueprint $table) {
            $table->id();
            $table->string('target', 20)->index();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            // Puestos (normalizados) a los que aplica. Null = no depende del puesto.
            $table->json('positions')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            // Niveles en orden (el primero que se cumple gana; el último es «el resto»).
            $table->json('levels');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $levels = fn (string $metric) => json_encode([
            ['key' => 'DIAMANTE', 'label' => 'Diamante', 'color' => '#0ea5e9', 'conditions' => [['metric' => $metric, 'op' => 'gte', 'value' => 1000000]]],
            ['key' => 'MASTER', 'label' => 'Master', 'color' => '#8b5cf6', 'conditions' => [['metric' => $metric, 'op' => 'gte', 'value' => 600000]]],
            ['key' => 'SENIOR', 'label' => 'Senior', 'color' => '#10b981', 'conditions' => [['metric' => $metric, 'op' => 'gte', 'value' => 300000]]],
            ['key' => 'JUNIOR', 'label' => 'Junior', 'color' => '#f59e0b', 'conditions' => [['metric' => $metric, 'op' => 'gte', 'value' => 100000]]],
            ['key' => 'MANTENIDO', 'label' => 'Mantenido', 'color' => '#f43f5e', 'conditions' => []],
        ], JSON_UNESCAPED_UNICODE);
        $now = now();

        DB::table('category_schemes')->insert([
            [
                'target' => 'branch', 'name' => 'Sucursales', 'description' => 'Categoría de la sucursal según su EBITDA del periodo.',
                'positions' => null, 'is_default' => true, 'is_active' => true, 'sort_order' => 0, 'levels' => $levels('ebitda'),
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'target' => 'employee', 'name' => 'General', 'description' => 'Aplica a todo colaborador cuyo puesto no tenga un esquema propio.',
                'positions' => null, 'is_default' => true, 'is_active' => true, 'sort_order' => 0, 'levels' => $levels('ebitda'),
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        Cache::forget('categories.schemes.v1');
    }

    public function down(): void
    {
        Schema::dropIfExists('category_schemes');

        if (Schema::hasTable('role_module_access')) {
            DB::table('role_module_access')->where('module', 'categorias')->delete();
        }
        if (Schema::hasTable('role_action_permissions')) {
            DB::table('role_action_permissions')->where('module', 'categorias')->delete();
        }

        Cache::forget('categories.schemes.v1');
        Cache::forget('role_module_access.v1');
        Cache::forget('role_action_permissions.v1');
    }
};
