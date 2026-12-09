<?php

namespace App\Services\Categories;

use App\Models\CategoryScheme;
use App\Models\Period;
use App\Services\Api\PeriodBranchKpiService;
use App\Services\Catalog\BranchRouteCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Asigna la categoría de un COLABORADOR con los esquemas del módulo
 * «Categorías» (no se evalúa igual que una sucursal):
 *
 *  1. Si su puesto tiene un esquema propio activo (p. ej. «Gerentes de
 *     sucursal»), se usa ese — aunque no tenga cartera propia.
 *  2. Si no, y trabajó el periodo (tiene ingresos y nómina), el esquema
 *     «General».
 *  3. Si no (cobra nómina sin cartera y su puesto no tiene esquema), queda
 *     como «Sin cartera».
 *
 * Dentro del esquema gana el PRIMER nivel cuyas condiciones se cumplen todas;
 * el último nivel no lleva condiciones. Un indicador sin dato (p. ej.
 * antigüedad sin fecha de alta en People) hace que la condición NO se cumpla.
 */
class EmployeeCategoryService
{
    public const CACHE_KEY = 'categories.schemes.v1';

    public const SUPPORT = ['key' => 'SIN CARTERA', 'label' => 'Sin cartera', 'color' => '#64748b'];

    public const SUPPORT_DETAIL = 'Cobra nómina pero no genera ingresos propios y su puesto no tiene un esquema de categorías.';

    /** @var list<array>|null */
    private ?array $schemes = null;

    /** @var array<int, array<string, array<string, float|null>>> */
    private array $branchMemo = [];

    public function __construct(private readonly PeriodBranchKpiService $branchKpis) {}

    /** Puesto comparable: mayúsculas, sin acentos, espacios colapsados. */
    public static function normalizePosition(?string $position): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::upper(Str::ascii((string) $position))));
    }

    /** Clave de un nivel a partir de su nombre («Alto desempeño» → «ALTO DESEMPENO»). */
    public static function levelKey(string $label): string
    {
        return self::normalizePosition($label);
    }

    /**
     * Esquemas de colaborador activos (el predeterminado al final).
     *
     * @return list<array{id:int,name:string,positions:list<string>,is_default:bool,levels:list<array>}>
     */
    public function schemes(): array
    {
        if ($this->schemes !== null) {
            return $this->schemes;
        }

        try {
            $stored = Cache::rememberForever(self::CACHE_KEY, fn () => CategoryScheme::query()
                ->where('target', CategoryScheme::TARGET_EMPLOYEE)->where('is_active', true)
                ->orderBy('is_default')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (CategoryScheme $s) => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'positions' => array_values(array_map(self::normalizePosition(...), (array) $s->positions)),
                    'is_default' => $s->is_default,
                    'levels' => array_values((array) $s->levels),
                ])->all());
        } catch (\Throwable) {
            $stored = [];
        }

        return $this->schemes = is_array($stored) ? $stored : [];
    }

    public function flush(): void
    {
        $this->schemes = null;
        Cache::forget(self::CACHE_KEY);
    }

    /** Esquema que le toca a un puesto: el propio o, si no hay, null. */
    public function schemeForPosition(?string $position): ?array
    {
        $normalized = self::normalizePosition($position);

        if ($normalized === '') {
            return null;
        }

        foreach ($this->schemes() as $scheme) {
            if (! $scheme['is_default'] && in_array($normalized, $scheme['positions'], true)) {
                return $scheme;
            }
        }

        return null;
    }

    public function defaultScheme(): ?array
    {
        foreach ($this->schemes() as $scheme) {
            if ($scheme['is_default']) {
                return $scheme;
            }
        }

        return null;
    }

    /**
     * Categoría de una fila de Rentabilidad individual.
     *
     * @param  array  $row  Fila ligera (HardDataService::slim + People): position, branch, ebitda, mora_pct…
     * @param  bool  $worked  Trabajó el periodo (ingresos y nómina).
     * @param  string  $legacy  Categoría que traía la fila (se conserva si no hay ningún esquema).
     * @return array{category:string, category_label:string, category_color:string, category_scheme:?string, category_detail:?string}
     */
    public function classify(array $row, Period $period, bool $worked, string $legacy): array
    {
        $scheme = $this->schemeForPosition($row['position'] ?? null) ?? ($worked ? $this->defaultScheme() : null);

        if ($scheme === null) {
            if (! $worked) {
                return $this->result(self::SUPPORT, null, self::SUPPORT_DETAIL);
            }

            // Sin tabla / sin esquema general: la categoría de siempre.
            $key = mb_strtoupper($legacy);

            return $this->result([
                'key' => $key,
                'label' => BranchCategoryThresholds::LABELS[$key] ?? Str::title(mb_strtolower($key)),
                'color' => BranchCategoryThresholds::COLORS[$key] ?? BranchCategoryThresholds::COLORS['MANTENIDO'],
            ], null, null);
        }

        $level = $this->evaluate($scheme['levels'], $this->metricsFor($row, $period, $scheme['levels']));

        return $this->result($level, $scheme['name'], $this->detail($level));
    }

    /**
     * Primer nivel cuyas condiciones se cumplen todas (el último siempre aplica).
     *
     * @param  list<array>  $levels
     * @param  array<string, float|null>  $metrics
     */
    public function evaluate(array $levels, array $metrics): array
    {
        $last = count($levels) - 1;

        foreach ($levels as $i => $level) {
            $conditions = (array) ($level['conditions'] ?? []);

            if ($i === $last || $conditions === []) {
                return $level;
            }

            foreach ($conditions as $condition) {
                if (! $this->passes($condition, $metrics[$condition['metric'] ?? ''] ?? null)) {
                    continue 2;
                }
            }

            return $level;
        }

        return $levels[$last] ?? self::SUPPORT;
    }

    /**
     * Valores de los indicadores de una fila. Los de su sucursal solo se leen
     * (snapshot de la radiografía) si algún nivel los usa.
     *
     * @param  list<array>  $levels
     * @return array<string, float|null>
     */
    public function metricsFor(array $row, Period $period, array $levels): array
    {
        $num = fn (string $key) => isset($row[$key]) && is_numeric($row[$key]) ? (float) $row[$key] : null;
        $metrics = [
            'ebitda' => $num('ebitda'), 'margin_pct' => $num('margin_pct'), 'income_base' => $num('income_base'),
            'placement' => $num('placement'), 'operations' => $num('operations'), 'recovery' => $num('recovery'),
            'portfolio' => $num('portfolio'), 'overdue' => $num('overdue'), 'mora_pct' => $num('mora_pct'),
            'payroll' => $num('payroll'), 'opex' => $num('opex'),
            'seniority_months' => isset($row['seniority']['months']) ? (float) $row['seniority']['months'] : null,
        ];

        foreach ($levels as $level) {
            foreach ((array) ($level['conditions'] ?? []) as $condition) {
                if (CategoryMetricCatalog::isBranchMetric((string) ($condition['metric'] ?? ''))) {
                    return $metrics + $this->branchMetrics($period, $row['branch'] ?? null);
                }
            }
        }

        return $metrics;
    }

    /** «EBITDA ≥ $100,000 · Mora ≤ 5%», o la explicación del último nivel. */
    public function detail(array $level): string
    {
        $parts = array_filter(array_map(CategoryMetricCatalog::describe(...), (array) ($level['conditions'] ?? [])));

        return $parts === [] ? 'No alcanza los niveles anteriores.' : implode(' · ', $parts);
    }

    /**
     * Categorías que pueden aparecer (para filtros y leyenda), sin repetir.
     *
     * @return list<array{key:string,label:string,color:string,scheme:?string,detail:string}>
     */
    public function legend(): array
    {
        $out = [];

        // El «General» primero: es el que ve la mayoría.
        $schemes = $this->schemes();
        usort($schemes, fn ($a, $b) => (int) $b['is_default'] <=> (int) $a['is_default']);

        foreach ($schemes as $scheme) {
            foreach ($scheme['levels'] as $level) {
                $out[$level['key']] ??= [
                    'key' => $level['key'], 'label' => $level['label'], 'color' => $level['color'],
                    'scheme' => $scheme['name'], 'detail' => $this->detail($level),
                ];
            }
        }

        if ($out === []) {
            foreach (BranchCategoryThresholds::LABELS as $key => $label) {
                $out[$key] = ['key' => $key, 'label' => $label, 'color' => BranchCategoryThresholds::COLORS[$key], 'scheme' => null, 'detail' => ''];
            }
        }

        $out[self::SUPPORT['key']] ??= self::SUPPORT + ['scheme' => null, 'detail' => self::SUPPORT_DETAIL];

        return array_values($out);
    }

    private function passes(array $condition, ?float $value): bool
    {
        if ($value === null || ! is_numeric($condition['value'] ?? null)) {
            return false;
        }

        $target = (float) $condition['value'];

        return match ($condition['op'] ?? 'gte') {
            'gt' => $value > $target,
            'lte' => $value <= $target,
            'lt' => $value < $target,
            default => $value >= $target,
        };
    }

    /** @return array<string, float|null> */
    private function branchMetrics(Period $period, ?string $branch): array
    {
        $empty = ['branch_ebitda' => null, 'branch_margin_pct' => null, 'branch_placement' => null, 'branch_recovery' => null, 'branch_portfolio' => null, 'branch_mora_pct' => null];

        if (! isset($this->branchMemo[$period->id])) {
            $this->branchMemo[$period->id] = [];

            try {
                foreach ($this->branchKpis->forPeriod($period)['branches'] as $b) {
                    $k = $b['kpis'];
                    $this->branchMemo[$period->id][$this->branchKey($b['name'])] = [
                        'branch_ebitda' => (float) $k['ebitda']['ebitda'],
                        'branch_margin_pct' => isset($k['ebitda']['margin_pct']) ? (float) $k['ebitda']['margin_pct'] : null,
                        'branch_placement' => (float) $k['placement']['amount'],
                        'branch_recovery' => (float) $k['recovery']['total'],
                        'branch_portfolio' => (float) $k['portfolio']['total'],
                        'branch_mora_pct' => (float) $k['portfolio']['mora_pct'],
                    ];
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->branchMemo[$period->id][$this->branchKey($branch)] ?? $empty;
    }

    private function branchKey(?string $name): string
    {
        return BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($name) ?? (string) $name);
    }

    private function result(array $level, ?string $scheme, ?string $detail): array
    {
        return [
            'category' => (string) $level['key'],
            'category_label' => (string) $level['label'],
            'category_color' => (string) $level['color'],
            'category_scheme' => $scheme,
            'category_detail' => $detail,
        ];
    }
}
