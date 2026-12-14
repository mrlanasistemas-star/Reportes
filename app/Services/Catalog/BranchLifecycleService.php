<?php

namespace App\Services\Catalog;

use App\Models\Period;
use App\Models\PeriodSummary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Sucursales OFICIALES y su vigencia (módulo Sucursales, 14-dic-2026).
 *
 * Fuente única de «qué sucursales tienen hoja propia en el reporte financiero»
 * (antes fija en BranchResolverService) y de «desde / hasta cuándo opera cada
 * una». Una sucursal cerrada deja de contar (cartera, colocación, recuperación,
 * mora) en los periodos posteriores a su cierre, aunque le quede cartera
 * residual en Lendus.
 *
 * Sin la migración o sin ninguna marcada, usa la lista histórica de 13.
 */
class BranchLifecycleService
{
    /** Lista histórica (respaldo si la tabla no está configurada). */
    public const FALLBACK = [
        'ATLACOMULCO', 'ATLIXCO', 'CORDOBA', 'CUERNAVACA', 'HUAMANTLA', 'IXTLAHUACA', 'MIACATLAN',
        'ORIZABA', 'SAN JUAN DEL RÍO', 'SAN LUIS POTOSI', 'TENANGO DEL VALLE', 'TLAXCALA', 'TULA',
    ];

    private const MEMO_TTL_SECONDS = 30;

    /** @var array<string, array{name:string, from:?string, until:?string}>|null */
    private static ?array $memo = null;

    private static float $memoAt = 0.0;

    /**
     * Sucursales oficiales: clave normalizada → nombre y vigencia.
     *
     * @return array<string, array{name:string, from:?string, until:?string}>
     */
    public static function official(): array
    {
        if (self::$memo !== null && (microtime(true) - self::$memoAt) < self::MEMO_TTL_SECONDS) {
            return self::$memo;
        }

        $out = [];
        try {
            if (app()->bound('db') && Schema::hasColumn('branches', 'is_official')) {
                foreach (DB::table('branches')->where('is_official', true)->orderBy('id')->get(['name', 'operates_from', 'operates_until']) as $b) {
                    $key = self::key((string) $b->name);
                    // Varias filas para la misma sucursal (con y sin acento): la vigencia más amplia.
                    $prev = $out[$key] ?? null;
                    $out[$key] = [
                        'name' => $prev['name'] ?? self::displayName((string) $b->name),
                        'from' => self::minDate($prev['from'] ?? false, $b->operates_from),
                        'until' => self::maxDate($prev['until'] ?? false, $b->operates_until),
                    ];
                }
            }
        } catch (\Throwable) {
            $out = [];
        }

        if ($out === []) {
            foreach (self::FALLBACK as $name) {
                $out[self::key($name)] = ['name' => $name, 'from' => null, 'until' => null];
            }

            return $out; // sin memo: se reintenta cuando haya BD
        }

        self::$memoAt = microtime(true);

        return self::$memo = $out;
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$memoAt = 0.0;
    }

    /** @return list<string> Nombres de las sucursales oficiales. */
    public static function officialNames(): array
    {
        return array_values(array_map(fn ($b) => $b['name'], self::official()));
    }

    public static function isOfficial(?string $name): bool
    {
        return $name !== null && isset(self::official()[self::key($name)]);
    }

    /**
     * ¿La sucursal oficial opera en el rango [inicio, fin]? Opera si su vigencia
     * toca el rango. Sin fechas → siempre.
     */
    public static function isActiveBetween(?string $name, ?string $start, ?string $end): bool
    {
        $b = $name === null ? null : (self::official()[self::key($name)] ?? null);
        if ($b === null) {
            return false;
        }

        return ($b['from'] === null || $end === null || $b['from'] <= $end)
            && ($b['until'] === null || $start === null || $b['until'] >= $start);
    }

    public static function isActiveInPeriod(?string $name, Period $period): bool
    {
        return self::isActiveBetween(
            $name,
            $period->start_date?->toDateString(),
            $period->end_date?->toDateString(),
        );
    }

    /**
     * Tras cambiar la configuración: olvida el memo y marca las radiografías
     * vigentes para recálculo (sus cachés usan summary.updated_at).
     */
    public static function changed(): void
    {
        self::flush();
        PeriodSummary::query()->where('status', 'generated')->whereNull('invalidated_at')->update(['updated_at' => now()]);
    }

    /** Clave de comparación: mayúsculas, sin acentos, espacios simples. */
    public static function key(string $name): string
    {
        return preg_replace('/\s+/', ' ', strtoupper(trim(Str::ascii($name)))) ?? '';
    }

    /** Misma escritura histórica si ya estaba en la lista (las llaves del reporte dependen de ella). */
    private static function displayName(string $name): string
    {
        foreach (self::FALLBACK as $known) {
            if (self::key($known) === self::key($name)) {
                return $known;
            }
        }

        return mb_strtoupper(trim($name), 'UTF-8');
    }

    /** null = sin límite; false = sin valor previo. */
    private static function minDate(string|false|null $a, ?string $b): ?string
    {
        if ($a === false) {
            return $b ? substr($b, 0, 10) : null;
        }

        return $a === null || $b === null ? null : min($a, substr($b, 0, 10));
    }

    private static function maxDate(string|false|null $a, ?string $b): ?string
    {
        if ($a === false) {
            return $b ? substr($b, 0, 10) : null;
        }

        return $a === null || $b === null ? null : max($a, substr($b, 0, 10));
    }
}
