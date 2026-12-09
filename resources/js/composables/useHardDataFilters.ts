import type { Ref } from 'vue';
import { computed, ref } from 'vue';
import {
    FALLBACK_CATEGORIES,
    normalizeText,
    resolveCategory,
    searchTokens,
} from '@/lib/hardData';
import type {
    CategoryInfo,
    HardDataFlag,
    HardDataRow,
    HardDataSortKey,
} from '@/types/hardData';

const categoryKey = (r: HardDataRow) => (r.category ?? '').toUpperCase();

/** Solo los dígitos de un teléfono: «55 1234-5678» se encuentra escribiendo «5512345678». */
const digitsOf = (value: string | null | undefined) =>
    (value ?? '').replace(/\D+/g, '');

/**
 * Texto en el que se busca cada palabra: nombre, sucursal, rutas, categoría,
 * estado, códigos, teléfono (como viene y solo dígitos) y correo.
 */
function haystack(r: HardDataRow): string {
    return normalizeText(
        [
            r.name,
            r.branch,
            r.region,
            ...(r.routes ?? []),
            r.category,
            resolveCategory(r.category, r.category_label).label,
            r.status,
            r.code,
            r.promoter_code,
            r.position,
            r.phone,
            digitsOf(r.phone),
            r.email,
        ].join(' '),
    );
}

/** Categoría lista para pintarse en filtros y leyenda, con su conteo. */
export type CategoryFacet = {
    key: string;
    label: string;
    color: string;
    /** «Esquema: condiciones» para el texto de ayuda (vacío si no hay). */
    hint: string;
    count: number;
};

const hintOf = (c: CategoryInfo) =>
    [c.scheme, c.detail].filter(Boolean).join(': ');

export const SIN_PUESTO = 'Sin puesto';

/** Totales de una sucursal en el periodo (vista global). */
export type BranchSummary = {
    name: string;
    count: number;
    income: number;
    payroll: number;
    opex: number;
    totalExpenses: number;
    ebitda: number;
    placement: number;
    recovery: number;
    portfolio: number;
    overdue: number;
    moraPct: number;
    marginPct: number;
};

/** Puesto con el que se agrupa/filtra (viene de People cuando hay conexión). */
export function positionOf(r: HardDataRow): string {
    return r.position?.trim() || SIN_PUESTO;
}

export type HardDataSuggestion =
    | { kind: 'branch'; value: string; count: number }
    | {
          kind: 'category';
          value: string;
          label: string;
          color: string;
          count: number;
      }
    | { kind: 'position'; value: string; count: number }
    | { kind: 'route'; value: string; count: number }
    | { kind: 'person'; row: HardDataRow };

export const FLAG_LABELS: Record<HardDataFlag, string> = {
    mora_alta: 'Mora ≥ 10 %',
    ebitda_negativo: 'EBITDA negativo',
    sin_colocacion: 'Sin colocación',
    baja: 'Bajas',
};

const FLAG_TEST: Record<HardDataFlag, (r: HardDataRow) => boolean> = {
    mora_alta: (r) => Number(r.mora_pct ?? 0) >= 10,
    // El personal sin cartera (gerencia, coordinación) no cuenta como alerta.
    ebitda_negativo: (r) => !r.support && r.ebitda < 0,
    sin_colocacion: (r) => !r.support && !r.placement,
    baja: (r) => (r.status ?? '').toUpperCase() === 'BAJA',
};

/**
 * Búsqueda libre + filtros por chips + orden + totales del conjunto filtrado.
 * Todo corre en el navegador sobre las filas ya cargadas: cada tecla filtra al instante.
 */
export function useHardDataFilters(
    rows: Ref<HardDataRow[]>,
    /** Categorías del periodo (dataset.categories), en el orden en que se listan. */
    legend?: Ref<CategoryInfo[] | null | undefined>,
) {
    const query = ref('');
    const branches = ref<Set<string>>(new Set());
    const categories = ref<Set<string>>(new Set());
    const positions = ref<Set<string>>(new Set());
    const flags = ref<Set<HardDataFlag>>(new Set());
    const sortKey = ref<HardDataSortKey>('ebitda');
    const sortDir = ref<'asc' | 'desc'>('desc');

    const indexed = computed(() =>
        rows.value.map((r) => ({ row: r, text: haystack(r) })),
    );
    const tokens = computed(() => searchTokens(query.value));

    /** Filtro por texto y alertas (sin chips de sucursal/categoría: sirve para los conteos de esos chips). */
    const textMatched = computed(() =>
        indexed.value
            .filter(
                ({ text, row }) =>
                    tokens.value.every((t) => text.includes(t)) &&
                    [...flags.value].every((f) => FLAG_TEST[f](row)),
            )
            .map(({ row }) => row),
    );

    const inBranch = (r: HardDataRow) =>
        branches.value.size === 0 ||
        branches.value.has(r.branch ?? 'Sin sucursal');
    const inCategory = (r: HardDataRow) =>
        categories.value.size === 0 || categories.value.has(categoryKey(r));
    const inPosition = (r: HardDataRow) =>
        positions.value.size === 0 || positions.value.has(positionOf(r));

    const filtered = computed(() => {
        const list = textMatched.value.filter(
            (r) => inBranch(r) && inCategory(r) && inPosition(r),
        );
        const dir = sortDir.value === 'asc' ? 1 : -1;
        const key = sortKey.value;

        return [...list].sort((a, b) => {
            if (key === 'name') {
                return dir * a.name.localeCompare(b.name, 'es');
            }

            if (key === 'seniority') {
                const am = a.seniority?.months ?? null;
                const bm = b.seniority?.months ?? null;

                // Sin fecha de alta: siempre al final, en cualquier dirección.
                if (am === null || bm === null) {
                    return am === bm ? 0 : am === null ? 1 : -1;
                }

                return dir * (am - bm);
            }

            return dir * (Number(a[key] ?? 0) - Number(b[key] ?? 0));
        });
    });

    /** Sucursales con conteo, respetando texto + categorías activas. */
    const branchFacets = computed(() => {
        const counts = new Map<string, number>();

        for (const r of textMatched.value) {
            if (!inCategory(r) || !inPosition(r)) {
                continue;
            }

            const b = r.branch ?? 'Sin sucursal';
            counts.set(b, (counts.get(b) ?? 0) + 1);
        }

        const all = new Set([
            ...rows.value.map((r) => r.branch ?? 'Sin sucursal'),
        ]);

        return [...all]
            .map((name) => ({ name, count: counts.get(name) ?? 0 }))
            .sort(
                (a, b) =>
                    b.count - a.count || a.name.localeCompare(b.name, 'es'),
            );
    });

    /**
     * Categorías conocidas en este periodo: primero las que define el módulo
     * «Categorías» (en su orden) y, al final, cualquiera que traiga una fila y
     * no esté en esa lista. Sin lista (datos de antes), las seis de siempre.
     */
    const knownCategories = computed(() => {
        const out = new Map<string, Omit<CategoryFacet, 'count'>>();
        const base = legend?.value?.length ? legend.value : FALLBACK_CATEGORIES;

        for (const c of base) {
            const info = resolveCategory(c.key, c.label, c.color);
            out.set(info.key, {
                key: info.key,
                label: info.label,
                color: info.color,
                hint: hintOf(c),
            });
        }

        for (const r of rows.value) {
            const key = categoryKey(r);

            if (key && !out.has(key)) {
                const info = resolveCategory(
                    key,
                    r.category_label,
                    r.category_color,
                );
                out.set(key, {
                    key,
                    label: info.label,
                    color: info.color,
                    hint: [r.category_scheme, r.category_detail]
                        .filter(Boolean)
                        .join(': '),
                });
            }
        }

        return out;
    });

    /** Nombre con que se muestra una categoría (chips de filtros activos, sugerencias). */
    const categoryLabel = (key: string) =>
        knownCategories.value.get(key.toUpperCase())?.label ??
        resolveCategory(key).label;

    /**
     * Categorías con conteo (respeta texto + sucursal + puesto). Solo aparecen
     * las que tiene alguien del periodo —o las que ya están elegidas—: con
     * varios esquemas no se listan niveles que aquí no aplican a nadie.
     */
    const categoryFacets = computed<CategoryFacet[]>(() => {
        const counts = new Map<string, number>();

        for (const r of textMatched.value) {
            if (!inBranch(r) || !inPosition(r)) {
                continue;
            }

            const c = categoryKey(r);
            counts.set(c, (counts.get(c) ?? 0) + 1);
        }

        const present = new Set(rows.value.map(categoryKey));
        const out: CategoryFacet[] = [];

        for (const c of knownCategories.value.values()) {
            if (present.has(c.key) || categories.value.has(c.key)) {
                out.push({ ...c, count: counts.get(c.key) ?? 0 });
            }
        }

        // Un filtro que llegó por la URL y ya no existe: se muestra para poder quitarlo.
        for (const key of categories.value) {
            if (!knownCategories.value.has(key)) {
                const info = resolveCategory(key);
                out.push({
                    key,
                    label: info.label,
                    color: info.color,
                    hint: '',
                    count: counts.get(key) ?? 0,
                });
            }
        }

        return out;
    });

    /** Puestos (de People) con conteo, respetando texto + sucursal + categoría. */
    const positionFacets = computed(() => {
        const counts = new Map<string, number>();

        for (const r of textMatched.value) {
            if (!inBranch(r) || !inCategory(r)) {
                continue;
            }

            const p = positionOf(r);
            counts.set(p, (counts.get(p) ?? 0) + 1);
        }

        const all = new Set(rows.value.map(positionOf));

        return [...all]
            .map((name) => ({ name, count: counts.get(name) ?? 0 }))
            .sort(
                (a, b) =>
                    b.count - a.count || a.name.localeCompare(b.name, 'es'),
            );
    });

    const flagFacets = computed(() =>
        (Object.keys(FLAG_LABELS) as HardDataFlag[]).map((key) => ({
            key,
            label: FLAG_LABELS[key],
            count: rows.value.filter(FLAG_TEST[key]).length,
        })),
    );

    /** Sugerencias del buscador: sucursales, rutas, categorías y personas que coinciden con lo escrito. */
    const suggestions = computed<HardDataSuggestion[]>(() => {
        const t = tokens.value;

        if (t.length === 0) {
            return [];
        }

        const matches = (value: string) => {
            const n = normalizeText(value);

            return t.every((x) => n.includes(x));
        };
        const out: HardDataSuggestion[] = [];

        for (const f of branchFacets.value) {
            if (matches(f.name) && !branches.value.has(f.name)) {
                out.push({
                    kind: 'branch',
                    value: f.name,
                    count: rows.value.filter(
                        (r) => (r.branch ?? 'Sin sucursal') === f.name,
                    ).length,
                });
            }
        }

        for (const f of positionFacets.value) {
            if (
                f.name !== SIN_PUESTO &&
                matches(f.name) &&
                !positions.value.has(f.name)
            ) {
                out.push({
                    kind: 'position',
                    value: f.name,
                    count: rows.value.filter((r) => positionOf(r) === f.name)
                        .length,
                });
            }
        }

        const routes = new Map<string, number>();

        for (const r of rows.value) {
            for (const route of r.routes ?? []) {
                if (matches(route) && !matches(r.branch ?? '')) {
                    routes.set(route, (routes.get(route) ?? 0) + 1);
                }
            }
        }

        for (const [value, count] of [...routes].slice(0, 3)) {
            out.push({ kind: 'route', value, count });
        }

        for (const c of categoryFacets.value) {
            if (
                (matches(c.key) || matches(c.label)) &&
                !categories.value.has(c.key)
            ) {
                out.push({
                    kind: 'category',
                    value: c.key,
                    label: c.label,
                    color: c.color,
                    count: rows.value.filter((r) => categoryKey(r) === c.key)
                        .length,
                });
            }
        }

        for (const row of filtered.value
            .filter((r) => matches(r.name))
            .slice(0, 6)) {
            out.push({ kind: 'person', row });
        }

        return out.slice(0, 10);
    });

    const totals = computed(() => {
        const list = filtered.value;
        const sum = (k: keyof HardDataRow) =>
            list.reduce((acc, r) => acc + Number(r[k] ?? 0), 0);
        const portfolio = sum('portfolio');
        const overdue = sum('overdue');
        const income = sum('income_base');
        const ebitda = sum('ebitda');

        return {
            count: list.length,
            active: list.filter(
                (r) => (r.status ?? '').toUpperCase() !== 'BAJA',
            ).length,
            placement: sum('placement'),
            operations: sum('operations'),
            recovery: sum('recovery'),
            portfolio,
            overdue,
            moraPct: portfolio > 0 ? (overdue / portfolio) * 100 : 0,
            payroll: sum('payroll'),
            opex: sum('opex'),
            income,
            totalExpenses: sum('total_expenses'),
            ebitda,
            marginPct: income > 0 ? (ebitda / income) * 100 : 0,
        };
    });

    const activeCount = computed(
        () =>
            branches.value.size +
            categories.value.size +
            positions.value.size +
            flags.value.size +
            (query.value.trim() ? 1 : 0),
    );

    function toggle<T>(set: Ref<Set<T>>, value: T): void {
        const next = new Set(set.value);

        if (next.has(value)) {
            next.delete(value);
        } else {
            next.add(value);
        }

        set.value = next;
    }

    /**
     * Resumen por sucursal (vista global): respeta texto, categoría, puesto y
     * alertas, pero NO el filtro de sucursal, para poder comparar todas.
     */
    const branchSummary = computed(() => {
        const map = new Map<string, BranchSummary>();

        for (const r of textMatched.value) {
            if (!inCategory(r) || !inPosition(r)) {
                continue;
            }

            const name = r.branch ?? 'Sin sucursal';
            const b =
                map.get(name) ??
                ({
                    name,
                    count: 0,
                    income: 0,
                    payroll: 0,
                    opex: 0,
                    totalExpenses: 0,
                    ebitda: 0,
                    placement: 0,
                    recovery: 0,
                    portfolio: 0,
                    overdue: 0,
                    moraPct: 0,
                    marginPct: 0,
                } as BranchSummary);
            b.count++;
            b.income += Number(r.income_base ?? 0);
            b.payroll += Number(r.payroll ?? 0);
            b.opex += Number(r.opex ?? 0);
            b.totalExpenses += Number(r.total_expenses ?? 0);
            b.ebitda += Number(r.ebitda ?? 0);
            b.placement += Number(r.placement ?? 0);
            b.recovery += Number(r.recovery ?? 0);
            b.portfolio += Number(r.portfolio ?? 0);
            b.overdue += Number(r.overdue ?? 0);
            map.set(name, b);
        }

        return [...map.values()]
            .map((b) => ({
                ...b,
                moraPct: b.portfolio > 0 ? (b.overdue / b.portfolio) * 100 : 0,
                marginPct: b.income > 0 ? (b.ebitda / b.income) * 100 : 0,
            }))
            .sort((a, b) => b.ebitda - a.ebitda);
    });

    function setSort(key: HardDataSortKey): void {
        if (sortKey.value === key) {
            sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
        } else {
            sortKey.value = key;
            sortDir.value = key === 'name' ? 'asc' : 'desc';
        }
    }

    function clearAll(): void {
        query.value = '';
        branches.value = new Set();
        categories.value = new Set();
        positions.value = new Set();
        flags.value = new Set();
    }

    return {
        query,
        tokens,
        branches,
        categories,
        positions,
        flags,
        sortKey,
        sortDir,
        filtered,
        branchFacets,
        categoryFacets,
        categoryLabel,
        positionFacets,
        flagFacets,
        suggestions,
        totals,
        branchSummary,
        activeCount,
        toggleBranch: (v: string) => toggle(branches, v),
        toggleCategory: (v: string) => toggle(categories, v),
        togglePosition: (v: string) => toggle(positions, v),
        toggleFlag: (v: HardDataFlag) => toggle(flags, v),
        setSort,
        clearAll,
    };
}
