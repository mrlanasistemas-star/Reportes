<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo Sucursales (14-dic-2026): sucursales cuyos datos NO se guardan
 * (Aguascalientes). Lo que llegue de ellas en una carga se borra al terminar la
 * importación; lo ya guardado se borra desde el módulo o con
 * `php artisan reportes:purge-excluded-branches --force`.
 *
 * La migración solo marca Aguascalientes; no borra nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('excludes_data')->default(false)->after('operates_until');
        });

        DB::table('branches')
            ->whereIn(DB::raw('UPPER(TRIM(name))'), ['AGUASCALIENTES', 'AGS'])
            ->update(['excludes_data' => true, 'is_official' => false]);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('excludes_data');
        });
    }
};
