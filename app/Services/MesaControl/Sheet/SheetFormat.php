<?php

namespace App\Services\MesaControl\Sheet;

/**
 * Number presentation of the one-page «Tableros» (individual, gerencial and
 * Pareto): the server keeps full precision and only rounds here, with the
 * decimals of the official layout (62.2 % in the KPIs, 98.99 % on the ring,
 * 113.13 % in the comparison table…). A missing figure reads «No aplica» or
 * «No disponible», never 0.
 */
final class SheetFormat
{
    /**
     * @param  array<string, mixed>|null  $metric
     */
    public static function has(?array $metric): bool
    {
        return is_int($metric['value'] ?? null) || is_float($metric['value'] ?? null);
    }

    /**
     * @param  array<string, mixed>|null  $metric
     */
    public static function value(?array $metric): ?float
    {
        return self::has($metric) ? (float) $metric['value'] : null;
    }

    /**
     * @param  array<string, mixed>|null  $metric
     */
    public static function reason(?array $metric): string
    {
        return ($metric['reason'] ?? null) === 'not_applicable' ? 'No aplica' : 'No disponible';
    }

    public static function count(int|float|null $value): string
    {
        return number_format((float) ($value ?? 0), 0, '.', ',');
    }

    /**
     * Fixed decimals («2.45»).
     */
    public static function fixed(float|int $value, int $decimals): string
    {
        return number_format((float) $value, $decimals, '.', ',');
    }

    /**
     * Up to `$decimals` decimals without trailing zeros («110», «98.99»).
     */
    public static function trim(float|int $value, int $decimals = 2): string
    {
        $text = number_format((float) $value, $decimals, '.', ',');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * A percentage metric with fixed decimals, or its reason.
     *
     * @param  array<string, mixed>|null  $metric
     */
    public static function pct(?array $metric, int $decimals = 1, bool $trim = false): string
    {
        $value = self::value($metric);

        if ($value === null) {
            return self::reason($metric);
        }

        return ($trim ? self::trim($value, $decimals) : self::fixed($value, $decimals)).'%';
    }

    /**
     * A decimal metric with fixed decimals and an optional unit, or its reason.
     *
     * @param  array<string, mixed>|null  $metric
     */
    public static function decimal(?array $metric, int $decimals = 2, string $unit = ''): string
    {
        $value = self::value($metric);

        return $value === null ? self::reason($metric) : self::fixed($value, $decimals).$unit;
    }

    /**
     * «$719,200» (whole pesos, as the layout shows them).
     */
    public static function currency(float|int $value): string
    {
        return ($value < 0 ? '−' : '').'$'.number_format(abs(round((float) $value)), 0, '.', ',');
    }

    /**
     * @param  array<string, mixed>|null  $metric
     */
    public static function hours(?array $metric): string
    {
        $value = self::value($metric);

        return $value === null ? self::reason($metric) : self::trim($value, 1).' h';
    }

    /**
     * A duration in minutes: «32 min», «11.2 min»; long ones in hours
     * («20.5 h», from 120 min) or days («3.2 d», from 48 h).
     *
     * @param  array<string, mixed>|null  $metric
     */
    public static function duration(?array $metric): string
    {
        $value = self::value($metric);

        return match (true) {
            $value === null => self::reason($metric),
            $value >= 2880 => self::trim($value / 1440, 1).' d',
            $value >= 120 => self::trim($value / 60, 1).' h',
            default => self::trim($value, 1).' min',
        };
    }

    /**
     * Signed with the typographic minus: «−1», «+3».
     */
    public static function signed(int $value): string
    {
        return match (true) {
            $value > 0 => '+'.self::count($value),
            $value < 0 => '−'.self::count(abs($value)),
            default => '0',
        };
    }

    /**
     * A compliance of a day or week as the layout writes it: whole percent
     * («105%»), never rounded up to 100 when it is below it.
     */
    public static function wholePct(float $value): string
    {
        return self::count($value < 100 ? min(99, round($value)) : round($value)).'%';
    }

    /**
     * Font size of a KPI value so long amounts still fit their card.
     */
    public static function kpiSize(string $text): int
    {
        $length = mb_strlen($text);

        return match (true) {
            $length <= 6 => 38,
            $length <= 8 => 33,
            $length <= 9 => 30,
            $length <= 10 => 27,
            $length <= 12 => 23,
            default => 19,
        };
    }
}
