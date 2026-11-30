<?php

namespace App\Support\Pareto;

/**
 * Método ÚNICO de Pareto de Reportes (módulo «Análisis de Pareto»), con la MISMA
 * forma de salida que App\Support\Pareto\ParetoCalculator de Chat Manager
 * (docs/mesa-de-control.md §4 y tipo `Pareto` de §7), para que la gráfica del
 * frontend (components/pareto/ParetoChart.vue) sirva para ambos sistemas.
 *
 * - Valores positivos de mayor a menor; empates por `key` ascendente (orden
 *   natural), así el resultado es estable.
 * - `share` = valor ÷ Σ positivos × 100 y `cumulative` = acumulado ÷ Σ positivos
 *   × 100, ambos con precisión completa (nunca sumando participaciones redondeadas).
 * - Corte: la primera categoría cuyo acumulado llega al 80 %, sin dividir:
 *   `acumulado × 100 >= 80 × total` (igual que Chat Manager). Se compara en
 *   millonésimas enteras (montos y conteos caben de sobra en un entero), así la comparación es exacta y un 80 % decimal exacto
 *   (p. ej. 25,283.61 + 12,804.15 de 47,609.70) corta en esa categoría sin ruido
 *   de punto flotante; con conteos enteros da lo mismo que Chat Manager.
 * - `group` / `rest`: cuántas categorías, su % de las categorías, su valor y su %
 *   del total.
 * - Negativos: Pareto de pérdidas aparte (mayor pérdida absoluta primero, sobre
 *   el total de pérdidas) con el mismo corte; conservan su signo en la salida.
 * - Conciliación: Σ positivos, Σ negativos, neto y número de categorías en cero.
 * - Sin total positivo no hay base: `no_base` = true («Sin base para calcular la
 *   concentración») y ningún porcentaje ficticio.
 *
 * Puro: sin base de datos ni reloj.
 *
 * @phpstan-type ParetoInput array{key: string|int, label: string, value: int|float}
 * @phpstan-type ParetoItem array{key: string, label: string, value: int|float, share: float, cumulative: float, in_group: bool, position: int}
 * @phpstan-type ParetoSlice array{count: int, categories_pct: float, value: int|float, value_pct: float}
 * @phpstan-type ParetoResult array{no_base: bool, total: int|float, items: list<ParetoItem>, cut_position: int|null, group: ParetoSlice, rest: ParetoSlice, reading: string, losses: list<ParetoItem>, reconciliation: array{positive: int|float, negative: int|float, net: int|float, zero_count: int}}
 */
final class ParetoCalculator
{
    /** Participación acumulada (en %) que cierra el grupo. */
    public const THRESHOLD = 80;

    public const NO_BASE_READING = 'Sin base para calcular la concentración';

    /**
     * @param  iterable<ParetoInput>  $items
     * @param  string  $categories  Sustantivo plural de las categorías («sucursales», «gestores»).
     * @param  string  $measure  Qué se concentra, con su artículo («del EBITDA positivo», «de la recuperación»).
     * @param  bool  $feminine  Género de las categorías para «las/los N restantes» (sucursales = true, gestores = false).
     * @return ParetoResult
     */
    public static function calculate(
        iterable $items,
        string $categories = 'sucursales',
        string $measure = 'del total',
        bool $feminine = true,
    ): array {
        $positives = [];
        $negatives = [];
        $zeros = 0;

        foreach ($items as $item) {
            $normalized = ['key' => (string) $item['key'], 'label' => (string) $item['label'], 'value' => $item['value']];

            match (true) {
                $item['value'] > 0 => $positives[] = $normalized,
                $item['value'] < 0 => $negatives[] = $normalized,
                default => $zeros++,
            };
        }

        $positive = array_sum(array_column($positives, 'value'));
        $negative = array_sum(array_column($negatives, 'value'));

        [$ranked, $cut] = self::rank($positives, $positive);
        [$losses] = self::rank(array_map(fn (array $item): array => [...$item, 'value' => -$item['value']], $negatives), -$negative);
        // Las pérdidas conservan su signo en la salida.
        $losses = array_map(fn (array $item): array => [...$item, 'value' => -$item['value']], $losses);

        $count = count($ranked);
        $groupCount = $cut ?? 0;
        $groupValue = array_sum(array_column(array_slice($ranked, 0, $groupCount), 'value'));
        $restValue = $positive - $groupValue;
        $noBase = $positive <= 0;

        $group = [
            'count' => $groupCount,
            'categories_pct' => $count > 0 ? $groupCount / $count * 100 : 0.0,
            'value' => $groupValue,
            'value_pct' => $noBase ? 0.0 : $groupValue / $positive * 100,
        ];
        $rest = [
            'count' => $count - $groupCount,
            'categories_pct' => $count > 0 ? ($count - $groupCount) / $count * 100 : 0.0,
            'value' => $restValue,
            'value_pct' => $noBase ? 0.0 : $restValue / $positive * 100,
        ];

        return [
            'no_base' => $noBase,
            'total' => $positive,
            'items' => $ranked,
            'cut_position' => $cut,
            'group' => $group,
            'rest' => $rest,
            'reading' => $noBase ? self::NO_BASE_READING : self::reading($count, $group, $rest, $categories, $measure, $feminine),
            'losses' => $losses,
            'reconciliation' => [
                'positive' => $positive,
                'negative' => $negative,
                'net' => $positive + $negative,
                'zero_count' => $zeros,
            ],
        ];
    }

    /** Valor en millonésimas enteras (los montos traen dos decimales; sobra precisión). */
    private static function units(int|float $value): int
    {
        return (int) round($value * 1_000_000);
    }

    /**
     * Ordena valores positivos y marca el grupo hasta el corte.
     *
     * @param  list<array{key: string, label: string, value: int|float}>  $items
     * @return array{0: list<ParetoItem>, 1: int|null}
     */
    private static function rank(array $items, int|float $total): array
    {
        usort($items, fn (array $a, array $b): int => $b['value'] <=> $a['value'] ?: strnatcmp($a['key'], $b['key']));

        $ranked = [];
        $accumulated = 0;
        $cut = null;
        // Decisión del corte en millonésimas enteras: exacta, sin tolerancias.
        $totalUnits = array_sum(array_map(fn (array $item): int => self::units($item['value']), $items));
        $accumulatedUnits = 0;

        foreach ($items as $index => $item) {
            $accumulated += $item['value'];
            $position = $index + 1;
            $accumulatedUnits += self::units($item['value']);
            $reached = $accumulatedUnits * 100 >= self::THRESHOLD * $totalUnits;

            $ranked[] = [
                'key' => $item['key'],
                'label' => $item['label'],
                'value' => $item['value'],
                'share' => $total > 0 ? $item['value'] / $total * 100 : 0.0,
                'cumulative' => $total > 0 ? $accumulated / $total * 100 : 0.0,
                'in_group' => $cut === null,
                'position' => $position,
            ];

            if ($cut === null && $reached) {
                $cut = $position;
            }
        }

        return [$ranked, $cut];
    }

    /**
     * «2 de 10 sucursales (20%) concentran el 80% del EBITDA positivo; las 8
     * restantes concentran el 20%».
     *
     * @param  ParetoSlice  $group
     * @param  ParetoSlice  $rest
     */
    private static function reading(int $count, array $group, array $rest, string $categories, string $measure, bool $feminine): string
    {
        $text = sprintf(
            '%d de %d %s (%s) %s el %s %s',
            $group['count'],
            $count,
            $categories,
            self::percent($group['categories_pct']),
            $group['count'] === 1 ? 'concentra' : 'concentran',
            self::percent($group['value_pct']),
            $measure,
        );

        if ($rest['count'] === 0) {
            return $text;
        }

        $article = $feminine ? 'las' : 'los';
        $single = $feminine ? 'la restante' : 'el restante';

        return $text.sprintf(
            '; %s concentra%s el %s',
            $rest['count'] === 1 ? $single : "{$article} {$rest['count']} restantes",
            $rest['count'] === 1 ? '' : 'n',
            self::percent($rest['value_pct']),
        );
    }

    /** «20%», «88.89%»: dos decimales como máximo, solo cuando los hay. */
    public static function percent(float $value): string
    {
        $rounded = round($value, 2);

        return rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.').'%';
    }
}
