<?php

namespace App\Services\Categories;

use App\Models\CategoryScheme;
use Illuminate\Support\Facades\Cache;

/**
 * Mínimos de EBITDA de las categorías de SUCURSAL (DIAMANTE, MASTER, SENIOR,
 * JUNIOR; MANTENIDO es el resto). Fuente única para
 * RadiographyStyleHelper::ebitdaCategory() — y por lo tanto para la
 * radiografía, sus Excel/PDF, el Dashboard y la API v1.
 *
 * Se editan en el módulo «Categorías». Si no hay tabla, no hay renglón o algo
 * falla al leer, se usan los valores de siempre (DEFAULTS): la categoría de
 * una sucursal nunca deja de calcularse.
 *
 * Los nombres de las 5 categorías son fijos (de ellos dependen colores, orden
 * y gráficas de los reportes); lo configurable son los montos.
 */
final class BranchCategoryThresholds
{
    public const DEFAULTS = ['DIAMANTE' => 1_000_000.0, 'MASTER' => 600_000.0, 'SENIOR' => 300_000.0, 'JUNIOR' => 100_000.0];

    public const FALLBACK = 'MANTENIDO';

    public const LABELS = ['DIAMANTE' => 'Diamante', 'MASTER' => 'Master', 'SENIOR' => 'Senior', 'JUNIOR' => 'Junior', 'MANTENIDO' => 'Mantenido'];

    public const COLORS = ['DIAMANTE' => '#0ea5e9', 'MASTER' => '#8b5cf6', 'SENIOR' => '#10b981', 'JUNIOR' => '#f59e0b', 'MANTENIDO' => '#f43f5e'];

    public const CACHE_KEY = 'categories.branch.v1';

    /** Segundos que un proceso largo (cola) conserva los mínimos en memoria antes de releerlos. */
    private const MEMO_SECONDS = 60;

    /** @var array<string,float>|null */
    private static ?array $memo = null;

    private static int $memoAt = 0;

    /** @return array<string,float> DIAMANTE, MASTER, SENIOR y JUNIOR → mínimo de EBITDA. */
    public static function current(): array
    {
        if (self::$memo !== null && time() - self::$memoAt < self::MEMO_SECONDS) {
            return self::$memo;
        }

        try {
            $stored = Cache::rememberForever(self::CACHE_KEY, function () {
                $scheme = CategoryScheme::query()->where('target', CategoryScheme::TARGET_BRANCH)->orderBy('id')->first();

                return $scheme === null ? [] : self::fromLevels((array) $scheme->levels);
            });
            $thresholds = self::valid($stored) ? $stored : self::DEFAULTS;
        } catch (\Throwable) {
            $thresholds = self::DEFAULTS;
        }

        self::$memoAt = time();

        return self::$memo = $thresholds;
    }

    public static function categoryFor(float $ebitda): string
    {
        foreach (self::current() as $key => $min) {
            if ($ebitda >= $min) {
                return $key;
            }
        }

        return self::FALLBACK;
    }

    public static function isCustomized(): bool
    {
        return self::current() !== self::DEFAULTS;
    }

    /** Olvida lo memorizado (al guardar en el módulo o entre pruebas). */
    public static function flush(): void
    {
        self::$memo = null;
        self::$memoAt = 0;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // Sin aplicación arrancada (prueba unitaria pura): no hay caché que limpiar.
        }
    }

    /**
     * Niveles guardados → mapa de mínimos (el primer `gte` sobre `ebitda` de cada nivel).
     *
     * @return array<string,float>
     */
    public static function fromLevels(array $levels): array
    {
        $out = [];

        foreach ($levels as $level) {
            $key = (string) ($level['key'] ?? '');
            $min = $level['conditions'][0]['value'] ?? null;

            if (isset(self::DEFAULTS[$key]) && is_numeric($min)) {
                $out[$key] = (float) $min;
            }
        }

        return $out;
    }

    /**
     * Mapa de mínimos → niveles para guardar.
     *
     * @param  array<string,float>  $thresholds
     */
    public static function toLevels(array $thresholds): array
    {
        $levels = [];

        foreach (array_keys(self::DEFAULTS) as $key) {
            $levels[] = [
                'key' => $key, 'label' => self::LABELS[$key], 'color' => self::COLORS[$key],
                'conditions' => [['metric' => 'ebitda', 'op' => 'gte', 'value' => (float) $thresholds[$key]]],
            ];
        }

        $levels[] = ['key' => self::FALLBACK, 'label' => self::LABELS[self::FALLBACK], 'color' => self::COLORS[self::FALLBACK], 'conditions' => []];

        return $levels;
    }

    /** Los 4 mínimos, numéricos y estrictamente de mayor a menor. */
    public static function valid(mixed $thresholds): bool
    {
        if (! is_array($thresholds) || array_keys($thresholds) !== array_keys(self::DEFAULTS)) {
            return false;
        }

        $previous = INF;

        foreach ($thresholds as $min) {
            if (! is_numeric($min) || (float) $min >= $previous) {
                return false;
            }

            $previous = (float) $min;
        }

        return true;
    }
}
