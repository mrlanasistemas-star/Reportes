/**
 * Impuestos pagados del Estado de Resultados (01-dic-2026).
 * Contratos de TaxService::summary (bloque `taxes` del dataset), TaxService::panel
 * (GET /estado-resultados/{period}/impuestos) y TaxImportService::preview.
 * La UI sólo da formato: nunca recalcula cifras.
 */

/** Categoría fiscal de un pago. */
export type TaxCategoryKey =
    | 'isr_propio'
    | 'isr_retenido'
    | 'iva_retenido'
    | 'iva_propio'
    | 'actualizaciones'
    | 'recargos'
    | 'otros_impuestos'
    | 'pendiente';

/** Estado del periodo fiscal: viene del archivo (sugerido), lo fijó alguien o no se sabe. */
export type FiscalStatus = 'sugerido' | 'fijado' | 'desconocido';

/** Pago fiscal localizado en bancos o ERP. */
export interface TaxEvidence {
    status: string;
    source?: 'banco' | 'erp';
    date?: string;
    amount?: string;
    concept?: string;
    treatment?: string;
    treatment_label?: string;
    grouped?: boolean;
}

/** Renglón del archivo de impuestos (vigente). */
export interface TaxRow {
    id: number;
    upload_id: number;
    source_row: number | null;
    concept: string;
    category: TaxCategoryKey;
    category_label: string;
    category_source: 'regla' | 'manual' | 'pendiente';
    rule: string | null;
    nature: string;
    can_classify: boolean;
    payment_date: string;
    er_period: { id: number; label: string } | null;
    month_raw: string | null;
    fiscal_period: string | null;
    fiscal_status: FiscalStatus;
    principal: string;
    update: string;
    surcharge: string;
    total: string;
    evidence: TaxEvidence | null;
    evidence_status: string;
    evidence_label: string;
}

/** Totales de un grupo de pagos. */
export interface TaxTotals {
    count: number;
    principal: string;
    update: string;
    surcharge: string;
    total: string;
}

/** Totales por categoría. */
export interface TaxCategoryTotals extends TaxTotals {
    key: TaxCategoryKey;
    label: string;
    nature: string;
}

/** Criterios de reconocimiento (config; pendientes de aprobar mientras approved = false). */
export interface TaxCriterion {
    isr: 'pago' | 'periodo_fiscal';
    isr_label: string;
    approved: boolean;
    accessories: string;
    accessories_label: string;
    tolerance: string;
    note: string | null;
}

/** Archivo de impuestos cargado. */
export interface TaxUpload {
    id: number;
    name: string;
    status: 'vigente' | 'sustituida' | string;
    mode: 'sustituir' | 'agregar' | string;
    rows: number;
    duplicates: number;
    first_date: string | null;
    last_date: string | null;
    total_paid: string;
    hash: string;
    uploaded_by: string | null;
    uploaded_at: string | null;
    superseded_at: string | null;
    warnings: string[];
    vigentes?: number;
}

/** Bloque `taxes` del dataset. */
export interface TaxSummary {
    version: string;
    available: boolean;
    has_file: boolean;
    criterion: TaxCriterion;
    period: { start: string; end: string };
    not_expense_note: string;
    upload: TaxUpload | null;
    totals: TaxTotals;
    by_category: TaxCategoryTotals[];
    kpis: null | {
        total_paid: string;
        isr_propio_reconocido: string | null;
        isr_propio_archivo: string;
        retenciones: string;
        isr_retenido: string;
        iva_retenido: string;
        iva_propio: string;
        otros: string;
        actualizaciones: string;
        recargos: string;
        pendiente: string;
    };
    isr: {
        state:
            | 'sin_archivo'
            | 'reconocido'
            | 'manual'
            | 'pendiente_criterio'
            | 'sin_isr_propio';
        label: string;
        recognized: string | null;
        candidate: string;
        count: number;
        excluded_double?: string;
        excluded_count?: number;
        unknown_fiscal?: number;
        difference?: string | null;
    };
    double_recognition: { count: number; amount: string };
    evidence: {
        localizados: number;
        sin_evidencia: number;
        por_revisar: number;
    };
    /** Pagos del periodo sin clasificar (indicador para Conciliación). */
    pending_classification: number;
    pending_classification_total: number;
    unknown_fiscal_period: number;
    rows: TaxRow[];
    checks: Array<{
        key: string;
        label: string;
        difference: string | null;
        ok: boolean;
    }>;
    differences: Array<{ key: string; label: string; amount: string }>;
}

/** Panel de la pestaña Impuestos. */
export interface TaxPanel {
    available: boolean;
    period: { id: number; label: string; start: string; end: string };
    summary: TaxSummary;
    all_rows: TaxRow[];
    all_totals: {
        count: number;
        total: string;
        pending: number;
        unknown_fiscal: number;
        without_period: number;
    };
    uploads: TaxUpload[];
    locked: { version: number } | null;
    approved: null | {
        version: number;
        has_taxes: boolean;
        total_paid: string | null;
        isr_recognized: string | null;
        differences: Array<{
            key: string;
            label: string;
            approved: string | null;
            current: string | null;
        }>;
        note: string;
    };
    categories: Array<{
        key: TaxCategoryKey;
        label: string;
        nature: string;
        explain: string;
    }>;
    assignable: TaxCategoryKey[];
    upload_rules: { extensions: string[]; accept: string };
}

/** Renglón de la vista previa. */
export interface TaxPreviewRow {
    source_row: number;
    concept: string;
    payment_date: string | null;
    month_raw: string | null;
    fiscal_period: string | null;
    fiscal_status: FiscalStatus;
    principal: string | null;
    update: string | null;
    surcharge: string | null;
    total: string | null;
    difference: string | null;
    valid: boolean;
    category: TaxCategoryKey;
    category_label: string;
    rule: string | null;
    er_period: { id: number; label: string } | null;
    in_this_period: boolean;
    status:
        | 'nuevo'
        | 'error'
        | 'repetido_en_archivo'
        | 'ya_cargado'
        | 'conflicto';
}

/** Vista previa del archivo (nada importado aún). */
export interface TaxPreview {
    token: string;
    file: {
        name: string;
        hash: string;
        sheet: string;
        header_row: number;
        columns: Record<string, string>;
    };
    valid: boolean;
    errors: Array<{
        row: number | null;
        column: string | null;
        message: string;
        difference?: string;
    }>;
    warnings: string[];
    counts: Record<
        | 'total'
        | 'validos'
        | 'con_error'
        | 'repetidos_en_archivo'
        | 'ya_cargados'
        | 'nuevos'
        | 'conflictos'
        | 'sin_periodo'
        | 'pendientes'
        | 'fiscal_desconocido',
        number
    >;
    totals: {
        principal: string;
        update: string;
        surcharge: string;
        total: string;
    };
    by_category: TaxCategoryTotals[];
    periods: Array<{ id: number; label: string; count: number; total: string }>;
    rows: TaxPreviewRow[];
    current: { rows: number; missing_in_file: number; uploads: number };
    idempotent: boolean;
    previously_uploaded: null | {
        id: number;
        status: string;
        at: string | null;
    };
    suggested_mode: 'sustituir' | 'agregar';
    tolerance: string;
    criterion: TaxCriterion;
}

/** Tono (clases) de cada categoría. */
export const CATEGORY_TONE: Record<TaxCategoryKey, string> = {
    isr_propio: 'bg-primary/10 text-primary',
    isr_retenido: 'bg-info-soft text-info',
    iva_retenido: 'bg-info-soft text-info',
    iva_propio: 'bg-muted text-muted-foreground',
    actualizaciones: 'bg-warning-soft text-warning',
    recargos: 'bg-warning-soft text-warning',
    otros_impuestos: 'bg-muted text-muted-foreground',
    pendiente: 'bg-danger-soft text-danger',
};

/** Etiqueta corta del estado fiscal. */
export const FISCAL_LABEL: Record<FiscalStatus, string> = {
    sugerido: 'Sugerido',
    fijado: 'Fijado',
    desconocido: 'Desconocido',
};

/**
 * Mes fiscal AAAA-MM a texto («mar 2026»).
 * @param ym periodo fiscal o null.
 */
export function monthLabel(ym: string | null): string {
    if (!ym) {
        return '—';
    }

    const [y, m] = ym.split('-').map(Number);
    const names = [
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

    return `${names[(m || 1) - 1]} ${y}`;
}
