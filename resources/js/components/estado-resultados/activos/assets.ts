/**
 * Módulo: tipos y utilidades de la pestaña «Activos (D&A)» del Estado de Resultados.
 *
 * Refleja el JSON de EstadoResultadosAssetsController / AssetService (02-dic-2026). El
 * catálogo de tipos, categorías y vidas útiles llega del backend (AssetCatalog): aquí no
 * se repiten valores. quotaPreview() replica la línea recta del servidor (DepreciationSchedule)
 * sólo para mostrar la cuota antes de guardar; el servidor recalcula y manda.
 */

/** depreciacion = bien físico · amortizacion = intangible. */
export type AssetKind = 'depreciacion' | 'amortizacion';

/** Tipo de activo del catálogo. */
export interface AssetKindMeta {
    key: AssetKind;
    label: string;
    hint: string;
}

/** Categoría del catálogo con su vida útil por defecto. */
export interface AssetCategoryMeta {
    key: string;
    label: string;
    kind: AssetKind;
    years: number;
    examples: string;
}

/** Sugerencia del clasificador por palabras clave. */
export interface AssetSuggestion {
    kind: AssetKind;
    category: string;
    category_label: string;
    years: number;
    keyword: string;
}

/** Movimiento bancario CAPEX del periodo. */
export interface CapexMovement {
    fingerprint: string;
    date: string;
    account_slot: string | null;
    account_label: string | null;
    reference: string | null;
    concept: string | null;
    beneficiary: string | null;
    observations: string | null;
    branch_name: string | null;
    amount: string;
    suggestion: AssetSuggestion | null;
    asset_id: number | null;
    asset_name: string | null;
}

/** Activo con su avance al corte del periodo. */
export interface AssetRow {
    id: number;
    name: string;
    kind: AssetKind;
    kind_label: string;
    category: string;
    category_label: string;
    cost: string;
    residual_value: string;
    base: string;
    quota: string;
    useful_life_months: number;
    start_month: string;
    start_label: string;
    end_month: string;
    end_label: string;
    status: 'activo' | 'baja';
    disposed_month: string | null;
    disposed_label: string | null;
    notes: string | null;
    period_amount: string;
    period_index: number | null;
    started: boolean;
    months_elapsed: number;
    accumulated: string;
    book_value: string;
    progress: number;
    finished: boolean;
    origin: 'manual' | 'movimientos';
    sources: Array<{
        fingerprint: string;
        period_id: number;
        amount: string;
        date: string | null;
        description: string | null;
    }>;
    updated_by: string | null;
    updated_at: string | null;
}

/** Lo que el ER usa en Ajustes para cada concepto de D&A. */
export interface AssetAdjustmentState {
    concept: 'depreciacion' | 'amortizacion';
    state: string | null;
    amount: string | null;
    origin: string | null;
    difference: string | null;
}

/** Panel completo de la pestaña. */
export interface AssetsPanelData {
    catalog: {
        kinds: AssetKindMeta[];
        categories: AssetCategoryMeta[];
        max_life_months: number;
    };
    period: {
        id: number;
        label: string;
        months: Array<{ month: string; label: string }>;
        default_start: string;
        locked: boolean;
    };
    summary: {
        depreciation: string;
        amortization: string;
        total: string;
        book_value: string;
        cost: string;
        active: number;
        contributing: number;
        pending: number;
        pending_amount: string;
        adjustments: AssetAdjustmentState[];
    };
    assets: AssetRow[];
    pending: CapexMovement[];
}

/** Fila del calendario mes a mes. */
export interface ScheduleRow {
    month: string;
    label: string;
    amount: string;
    accumulated: string;
    book_value: string;
    last: boolean;
    disposed: boolean;
}

/** Calendario completo de un activo con su bitácora. */
export interface AssetSchedule {
    asset: AssetRow;
    schedule: {
        base: string;
        quota: string;
        start_month: string;
        end_month: string;
        last_month: string;
        rows: ScheduleRow[];
        pending_at_disposal: string | null;
    };
    logs: Array<{
        action: string;
        before: Record<string, unknown> | null;
        after: Record<string, unknown> | null;
        notes: string | null;
        user: string | null;
        at: string | null;
    }>;
}

/** Datos que captura el diálogo de alta/edición. */
export interface AssetForm {
    name: string;
    kind: AssetKind | '';
    category: string;
    cost: string;
    residual_value: string;
    start_month: string;
    years: string;
    months: string;
    notes: string;
}

/** Cómo se registra lo seleccionado en «Por registrar». */
export type RegisterMode = 'uno' | 'cada';

/** Abreviaturas de mes en español (igual que el servidor). */
const MONTHS = [
    'ene',
    'feb',
    'mar',
    'abr',
    'may',
    'jun',
    'jul',
    'ago',
    'sep',
    'oct',
    'nov',
    'dic',
];

/** «2026-04» ⇒ «abr 2026». */
export function monthLabel(ym: string): string {
    const [y, m] = ym.split('-').map(Number);

    return MONTHS[(m ?? 0) - 1] ? `${MONTHS[m - 1]} ${y}` : ym;
}

/** Suma `n` meses a «Y-m». */
export function addMonths(ym: string, n: number): string {
    const [y, m] = ym.split('-').map(Number);
    const total = y * 12 + (m - 1) + n;

    return `${Math.floor(total / 12)}-${String((total % 12) + 1).padStart(2, '0')}`;
}

/** Vida útil total en meses a partir de años + meses capturados. */
export function lifeMonths(form: Pick<AssetForm, 'years' | 'months'>): number {
    const y = Math.max(0, Math.trunc(Number(form.years) || 0));
    const m = Math.max(0, Math.trunc(Number(form.months) || 0));

    return y * 12 + m;
}

/**
 * Cuota mensual en línea recta (truncada a centavos, como el servidor) y rango de meses.
 * null si faltan datos o no son válidos.
 */
export function quotaPreview(form: AssetForm): {
    base: number;
    quota: number;
    last: number;
    months: number;
    from: string;
    to: string;
} | null {
    const months = lifeMonths(form);
    const cost = Number(form.cost);
    const residual = Number(form.residual_value || 0);

    if (
        !months ||
        !Number.isFinite(cost) ||
        cost <= 0 ||
        !Number.isFinite(residual) ||
        residual < 0 ||
        residual >= cost ||
        !/^\d{4}-\d{2}$/.test(form.start_month)
    ) {
        return null;
    }

    const baseCents = Math.round((cost - residual) * 100);
    const quotaCents = Math.floor(baseCents / months);

    return {
        base: baseCents / 100,
        quota: quotaCents / 100,
        last: (baseCents - quotaCents * (months - 1)) / 100,
        months,
        from: form.start_month,
        to: addMonths(form.start_month, months - 1),
    };
}

/** Texto de un movimiento para listas (concepto · beneficiario · observaciones). */
export function movementText(m: CapexMovement): string {
    return (
        [m.concept, m.beneficiary, m.observations]
            .filter(Boolean)
            .join(' · ') || 'Movimiento sin descripción'
    );
}
