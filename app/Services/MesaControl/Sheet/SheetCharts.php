<?php

namespace App\Services\MesaControl\Sheet;

/**
 * Geometry of the inline SVG charts of the one-page «Tableros»: the classic
 * Pareto (bars on the left axis, cumulative line on the right axis, dashed
 * 80 % reference and the cut marker), the daily goal bars (processed vs
 * goal with compliance pills) and the progress ring. Values arrive computed
 * by the metrics service and ParetoCalculator; this only places them, and
 * shrinks bars, labels and fonts when there are many categories so the
 * sheet stays on one page.
 */
final class SheetCharts
{
    /**
     * @param  array<string, mixed>  $pareto  Pareto of the team board.
     * @return array<string, mixed>|null Null when there is no base to draw.
     */
    public static function pareto(array $pareto, float $width, float $height, float $threshold = 80): ?array
    {
        /** @var list<array{key: string, label: string, value: int|float, share: float, cumulative: float, in_group: bool}> $items */
        $items = array_values((array) ($pareto['items'] ?? []));

        if (($pareto['no_base'] ?? false) === true || $items === []) {
            return null;
        }

        $count = count($items);
        $pad = ['left' => 46.0, 'right' => 52.0, 'top' => 34.0];
        $plotWidth = $width - $pad['left'] - $pad['right'];
        $band = $plotWidth / $count;
        $font = $count <= 8 ? 13.0 : ($count <= 14 ? 11.0 : 9.0);
        $labels = self::labels(array_map(fn (array $item): string => (string) $item['label'], $items));
        $longest = max(0, ...array_map('mb_strlen', $labels));

        while ($font > 9 && $longest * $font * 0.62 > $band - 4) {
            $font--;
        }

        $rotate = $longest * $font * 0.62 > $band - 4;
        $labelSpace = $rotate ? min(80.0, $longest * $font * 0.62 * 0.62 + 18) : 22.0;
        $baseline = $height - $labelSpace;
        $plotHeight = $baseline - $pad['top'];

        $step = self::niceStep(max(1.0, ...array_map(fn (array $item): float => (float) $item['value'], $items)) / 3);
        $leftMax = $step * 3;
        $yLeft = fn (float $value): float => $baseline - $value / $leftMax * $plotHeight;
        $yRight = fn (float $percent): float => $baseline - min(100, $percent) / 100 * $plotHeight;
        $cx = fn (int $index): float => $pad['left'] + $band * $index + $band / 2;
        $barWidth = min($width > 1000 ? 120.0 : 60.0, $band * 0.62);
        $valueFont = $barWidth >= 34 ? 14.0 : ($barWidth >= 20 ? 11.0 : 8.5);

        $bars = [];
        $points = [];

        foreach ($items as $index => $item) {
            $value = (float) $item['value'];
            $y = $yLeft($value);
            $barHeight = max($value > 0 ? 2 : 0, $baseline - $y);
            $bars[] = [
                'x' => round($cx($index) - $barWidth / 2, 2),
                'y' => round($baseline - $barHeight, 2),
                'width' => round($barWidth, 2),
                'height' => round($barHeight, 2),
                'cx' => round($cx($index), 2),
                'in_group' => (bool) $item['in_group'],
                'label' => $labels[$index],
                'full_label' => (string) $item['label'],
                'value' => SheetFormat::count($value),
                // Inside the bar, at its foot; above it when the bar is too short.
                'value_y' => round($barHeight >= $valueFont + 8 ? $baseline - 5 : $baseline - $barHeight - 4, 2),
            ];
            $points[] = ['x' => round($cx($index), 2), 'y' => round($yRight((float) $item['cumulative']), 2)];
        }

        $groupCount = count(array_filter($items, fn (array $item): bool => (bool) $item['in_group']));
        $cutPosition = is_int($pareto['cut_position'] ?? null) ? $pareto['cut_position'] : null;
        $cut = null;

        if ($cutPosition !== null && isset($items[$cutPosition - 1])) {
            $text = self::pct((float) $items[$cutPosition - 1]['cumulative']);
            $cut = [
                'x' => round($cx($cutPosition - 1), 2),
                'y' => round($yRight((float) $items[$cutPosition - 1]['cumulative']), 2),
                'text' => $text,
                'box_width' => round(mb_strlen($text) * 8.4 + 12, 2),
            ];
        }

        return [
            'width' => $width,
            'height' => $height,
            'pad' => $pad,
            'baseline' => round($baseline, 2),
            'plot_top' => $pad['top'],
            'right_x' => $width - $pad['right'],
            'font' => $font,
            'value_font' => $valueFont,
            'rotate' => $rotate,
            'group_band' => $groupCount === 0 ? null : ['x' => $pad['left'], 'width' => round($band * $groupCount, 2)],
            'rest_band' => $groupCount >= $count ? null : ['x' => round($pad['left'] + $band * $groupCount, 2), 'width' => round($band * ($count - $groupCount), 2)],
            'left_ticks' => array_map(fn (int $i): array => ['y' => round($yLeft($i * $step), 2), 'label' => SheetFormat::trim($i * $step, 1)], [0, 1, 2, 3]),
            'right_ticks' => array_map(fn (int $tick): array => ['y' => round($yRight($tick), 2), 'label' => $tick.'%', 'threshold' => $tick == $threshold], [0, 50, (int) $threshold, 100]),
            'threshold_y' => round($yRight($threshold), 2),
            'bars' => $bars,
            'points' => $points,
            'line' => $count > 1 ? implode(' ', array_map(fn (array $point, int $index): string => ($index === 0 ? 'M' : 'L').$point['x'].','.$point['y'], $points, array_keys($points))) : null,
            'marker' => $count <= 20 ? 4.5 : 3.0,
            'cut' => $cut,
        ];
    }

    /**
     * Grouped bars processed vs goal with the compliance pill under each
     * group.
     *
     * @param  list<array{short: string, processed: int, goal: int, compliance: array<string, mixed>}>  $rows
     * @return array<string, mixed>
     */
    public static function goalBars(array $rows, float $width, float $height): array
    {
        $count = max(1, count($rows));
        $pad = ['left' => 34.0, 'right' => 8.0, 'top' => 26.0, 'bottom' => 64.0];
        $baseline = $height - $pad['bottom'];
        $plotHeight = $baseline - $pad['top'];
        $band = ($width - $pad['left'] - $pad['right']) / $count;
        $top = max(1, ...array_map(fn (array $row): int => max($row['processed'], $row['goal']), $rows === [] ? [['processed' => 1, 'goal' => 1]] : $rows));
        $step = self::niceStep($top / 2.5);
        $max = $top * 1.1;
        $y = fn (float $value): float => $baseline - $value / $max * $plotHeight;
        $barWidth = min(36.0, $band * 0.3);
        $gap = min(6.0, $band * 0.04);
        $font = $count <= 7 ? 14.0 : ($count <= 10 ? 12.0 : 10.0);
        $pillWidth = min(90.0, $band * 0.86);

        $groups = [];

        foreach ($rows as $index => $row) {
            $center = $pad['left'] + $band * $index + $band / 2;
            $compliance = SheetFormat::value($row['compliance']);
            $processedY = $y($row['processed']);
            $goalY = $y($row['goal']);
            $groups[] = [
                'label' => $row['short'],
                'center' => round($center, 2),
                'processed' => ['x' => round($center - $gap / 2 - $barWidth, 2), 'y' => round($processedY, 2), 'height' => round($baseline - $processedY, 2), 'text' => SheetFormat::count($row['processed'])],
                'goal' => ['x' => round($center + $gap / 2, 2), 'y' => round($goalY, 2), 'height' => round($baseline - $goalY, 2), 'text' => SheetFormat::count($row['goal'])],
                'pill' => [
                    'x' => round($center - $pillWidth / 2, 2),
                    'width' => round($pillWidth, 2),
                    'text' => $compliance === null ? '—' : SheetFormat::wholePct($compliance),
                    'tone' => $compliance === null ? 'muted' : ($compliance >= 100 ? 'good' : 'bad'),
                ],
            ];
        }

        $ticks = [];

        for ($value = 0; $value <= $max; $value += $step) {
            $ticks[] = ['y' => round($y($value), 2), 'label' => SheetFormat::trim($value, 1)];
        }

        return [
            'width' => $width,
            'height' => $height,
            'pad' => $pad,
            'baseline' => round($baseline, 2),
            'bar_width' => round($barWidth, 2),
            'font' => $font,
            'groups' => $groups,
            'ticks' => $ticks,
            'label_y' => round($baseline + 22, 2),
            'pill_y' => round($baseline + 36, 2),
        ];
    }

    /**
     * Progress ring: the arc covers the compliance up to 100 %.
     *
     * @param  array<string, mixed>|null  $compliance
     * @return array{radius: float, circumference: float, dash: float}
     */
    public static function ring(?array $compliance, float $radius = 86): array
    {
        $value = SheetFormat::value($compliance) ?? 0.0;
        $circumference = 2 * M_PI * $radius;

        return [
            'radius' => $radius,
            'circumference' => round($circumference, 2),
            'dash' => round($circumference * max(0, min(100, $value)) / 100, 2),
        ];
    }

    /**
     * «Ana López Ruiz» → «Ana L.»; single words stay whole.
     */
    public static function shortName(string $name): string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];

        if (count($words) < 2) {
            return mb_strlen($name) > 14 ? mb_substr($name, 0, 13).'…' : $name;
        }

        // «Analista A» keeps its letter.
        if (mb_strlen($words[1]) === 1) {
            return $words[0].' '.$words[1];
        }

        return mb_substr($words[0], 0, 12).' '.mb_substr($words[1], 0, 1).'.';
    }

    /**
     * Axis labels of the analysts: a word shared by every name («Analista
     * A», «Analista B») is dropped, the rest shortened.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function labels(array $names): array
    {
        $first = array_map(fn (string $name): string => (string) (preg_split('/\s+/', trim($name))[0] ?? ''), $names);
        $shared = count($names) > 1 && count(array_unique($first)) === 1 && $first[0] !== '';

        return array_map(function (string $name) use ($shared): string {
            $rest = $shared ? trim((string) preg_replace('/^\S+\s*/', '', trim($name))) : '';

            return $shared && $rest !== '' ? self::shortName($rest) : self::shortName($name);
        }, $names);
    }

    public static function pct(float $value): string
    {
        return SheetFormat::trim($value, 1).'%';
    }

    private static function niceStep(float $raw): float
    {
        if ($raw <= 0) {
            return 1.0;
        }

        $magnitude = 10 ** floor(log10($raw));

        foreach ([1, 2, 2.5, 4, 5, 10] as $factor) {
            if ($factor * $magnitude >= $raw) {
                return max(1.0, $factor * $magnitude);
            }
        }

        return max(1.0, 10 * $magnitude);
    }
}
