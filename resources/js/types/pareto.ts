/**
 * Tipos del módulo «Análisis de Pareto» (/analisis-pareto) — espejo de
 * App\Support\Pareto\ParetoCalculator y App\Services\Pareto\ParetoService.
 *
 * `Pareto` es el MISMO contrato que el tipo `Pareto` de Chat Manager
 * (docs/mesa-de-control.md §7), así ParetoChart.vue sirve para ambos.
 */
import type { HardDataPeriod } from '@/types/hardData';

export type ParetoItem = {
    key: string;
    label: string;
    value: number;
    share: number;
    cumulative: number;
    in_group: boolean;
    position: number;
};

export type ParetoSlice = {
    count: number;
    categories_pct: number;
    value: number;
    value_pct: number;
};

export type Pareto = {
    no_base: boolean;
    total: number;
    items: ParetoItem[];
    cut_position: number | null;
    group: ParetoSlice;
    rest: ParetoSlice;
    reading: string;
    losses: ParetoItem[];
    reconciliation: {
        positive: number;
        negative: number;
        net: number;
        zero_count: number;
    };
};

export type ParetoUnit = 'money' | 'count';

export type ParetoIndicatorKey =
    | 'ebitda'
    | 'recuperacion'
    | 'colocacion'
    | 'clientes'
    | 'opex';

export type ParetoLevel = 'empresa' | 'sucursal';

export type ParetoIndicator = {
    key: ParetoIndicatorKey;
    label: string;
    unit: ParetoUnit;
    unit_label: string;
    levels: ParetoLevel[];
};

export type ParetoScope = {
    mode: 'all' | 'branch' | 'none';
    general: boolean;
    label: string;
    branches: string[];
    can_export: boolean;
    message: string | null;
};

export type ParetoOption = { key: string; label: string };

export type ParetoUnassigned = {
    label: string;
    value: number;
    count: number | null;
    note: string;
};

export type ParetoDetail = {
    position: string | null;
    category: string | null;
    /** Nombre y color de la categoría (módulo «Categorías»), si el servidor los envía. */
    category_label?: string | null;
    category_color?: string | null;
    support: boolean;
};

export type ParetoPayload = {
    level: ParetoLevel;
    indicator: {
        key: ParetoIndicatorKey;
        label: string;
        unit: ParetoUnit;
        unit_label: string;
        negative_label: string;
    };
    period: HardDataPeriod;
    generated_at: string;
    calculated_at: string | null;
    scope: ParetoScope;
    threshold: number;
    available: boolean;
    message: string | null;
    pareto: Pareto | null;
    details: Record<string, ParetoDetail>;
    universe: { count: number; label: string } | null;
    unassigned: ParetoUnassigned | null;
    official_total: number | null;
    drillable: boolean;
    note: string | null;
    source: string | null;
    branches: ParetoOption[];
    branch?: ParetoOption;
};
