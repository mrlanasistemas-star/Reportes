<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo Sucursales (14-dic-2026): qué sucursales son OFICIALES (hoja propia en
 * el reporte financiero) y desde / hasta cuándo operan. Antes la lista estaba
 * fija en el código (BranchResolverService::OPERATIVE_SHEET_BRANCHES) y San
 * Juan del Río se incluía «si tenía movimiento», así que su cartera residual
 * seguía contando después del cierre.
 *
 * Se marcan como oficiales las 13 de siempre, sin fechas (nada cambia hasta que
 * el usuario defina un cierre).
 */
return new class extends Migration
{
    private const INITIAL = [
        'atlacomulco', 'atlixco', 'cordoba', 'cuernavaca', 'huamantla', 'ixtlahuaca', 'miacatlan',
        'orizaba', 'san juan del rio', 'san luis potosi', 'tenango del valle', 'tlaxcala', 'tula',
    ];

    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_official')->default(false)->after('is_active');
            $table->date('operates_from')->nullable()->after('is_official');
            $table->date('operates_until')->nullable()->after('operates_from');
        });

        foreach (DB::table('branches')->get(['id', 'name']) as $b) {
            $key = strtr(mb_strtolower(trim((string) $b->name)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
            if (in_array(preg_replace('/\s+/', ' ', $key), self::INITIAL, true)) {
                DB::table('branches')->where('id', $b->id)->update(['is_official' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['is_official', 'operates_from', 'operates_until']);
        });
    }
};
