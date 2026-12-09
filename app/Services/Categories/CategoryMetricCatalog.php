<?php

namespace App\Services\Categories;

/**
 * Indicadores con los que se puede definir la categoría de un colaborador
 * (módulo «Categorías»). Los «propios» salen de su fila de Rentabilidad
 * individual; los «de su sucursal» son los KPIs oficiales de la sucursal en el
 * periodo (para evaluar a quien no tiene cartera propia: gerentes,
 * subgerentes, coordinación).
 *
 * `unit`: money ($), percent (%), number (unidades) o months (meses).
 * `higher_is_better` solo orienta a la pantalla (operador sugerido).
 */
final class CategoryMetricCatalog
{
    public const GROUP_OWN = 'Del colaborador';

    public const GROUP_BRANCH = 'De su sucursal';

    public const METRICS = [
        'ebitda' => ['label' => 'EBITDA', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'margin_pct' => ['label' => 'Margen EBITDA', 'unit' => 'percent', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'income_base' => ['label' => 'Ingreso base', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'placement' => ['label' => 'Colocación', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'operations' => ['label' => 'Créditos colocados', 'unit' => 'number', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'recovery' => ['label' => 'Recuperación', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'portfolio' => ['label' => 'Cartera', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'overdue' => ['label' => 'Cartera vencida', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => false],
        'mora_pct' => ['label' => 'Mora', 'unit' => 'percent', 'group' => self::GROUP_OWN, 'higher_is_better' => false],
        'payroll' => ['label' => 'Nómina', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => false],
        'opex' => ['label' => 'OPEX', 'unit' => 'money', 'group' => self::GROUP_OWN, 'higher_is_better' => false],
        'seniority_months' => ['label' => 'Antigüedad', 'unit' => 'months', 'group' => self::GROUP_OWN, 'higher_is_better' => true],
        'branch_ebitda' => ['label' => 'EBITDA de su sucursal', 'unit' => 'money', 'group' => self::GROUP_BRANCH, 'higher_is_better' => true],
        'branch_margin_pct' => ['label' => 'Margen EBITDA de su sucursal', 'unit' => 'percent', 'group' => self::GROUP_BRANCH, 'higher_is_better' => true],
        'branch_placement' => ['label' => 'Colocación de su sucursal', 'unit' => 'money', 'group' => self::GROUP_BRANCH, 'higher_is_better' => true],
        'branch_recovery' => ['label' => 'Recuperación de su sucursal', 'unit' => 'money', 'group' => self::GROUP_BRANCH, 'higher_is_better' => true],
        'branch_portfolio' => ['label' => 'Cartera de su sucursal', 'unit' => 'money', 'group' => self::GROUP_BRANCH, 'higher_is_better' => true],
        'branch_mora_pct' => ['label' => 'Mora de su sucursal', 'unit' => 'percent', 'group' => self::GROUP_BRANCH, 'higher_is_better' => false],
    ];

    public const OPERATORS = ['gte' => '≥', 'gt' => '>', 'lte' => '≤', 'lt' => '<'];

    public static function exists(string $metric): bool
    {
        return isset(self::METRICS[$metric]);
    }

    public static function isBranchMetric(string $metric): bool
    {
        return str_starts_with($metric, 'branch_');
    }

    /** @return list<array{key:string,label:string,unit:string,group:string,higher_is_better:bool}> */
    public static function forUi(): array
    {
        $out = [];
        foreach (self::METRICS as $key => $meta) {
            $out[] = ['key' => $key] + $meta;
        }

        return $out;
    }

    /** «EBITDA ≥ $100,000», «Mora ≤ 5%», «Antigüedad ≥ 12 meses». */
    public static function describe(array $condition): string
    {
        $meta = self::METRICS[$condition['metric']] ?? null;

        if ($meta === null) {
            return '';
        }

        $value = (float) $condition['value'];
        $text = match ($meta['unit']) {
            'money' => ($value < 0 ? '-' : '').'$'.number_format(abs($value), fmod($value, 1.0) === 0.0 ? 0 : 2),
            'percent' => rtrim(rtrim(number_format($value, 2), '0'), '.').'%',
            'months' => rtrim(rtrim(number_format($value, 1), '0'), '.').((float) $value === 1.0 ? ' mes' : ' meses'),
            default => rtrim(rtrim(number_format($value, 2), '0'), '.'),
        };

        return $meta['label'].' '.(self::OPERATORS[$condition['op']] ?? '≥').' '.$text;
    }
}
