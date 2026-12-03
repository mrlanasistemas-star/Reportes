/** Catálogo de conceptos del Estado de Resultados (contrato del backend ConceptCatalogService). */

/** Cómo se compara el texto de la regla: contiene, empieza con o exacto. */
export type MatchMode = 'contiene' | 'empieza' | 'exacto';
/** A qué movimientos aplica la regla: cualquiera, sólo cargos o sólo abonos. */
export type RuleDirection = 'cualquiera' | 'cargo' | 'abono';
/**
 * Reparto de un pago de crédito (02-dic-2026): '' = sin reparto (todo capital),
 * porcentaje o monto fijo de interés/comisión por pago (el resto es capital).
 */
export type SplitMode = '' | 'porcentaje' | 'monto';

/**
 * Regla guardada del catálogo de conceptos: texto a buscar, campos donde
 * buscarlo, cuenta y dirección a las que aplica, tratamiento que asigna,
 * prioridad, si está activa y su bitácora (quién y cuándo).
 */
export interface ConceptRule {
    id: number;
    name: string;
    match_text: string;
    match_normalized: string;
    match_mode: MatchMode;
    match_mode_label: string;
    fields: string[];
    fields_label: string;
    account_slot: string | null;
    account_label: string;
    direction: RuleDirection;
    direction_label: string;
    treatment: string;
    treatment_label: string;
    line_label: string;
    /** Tipo de gasto/ingreso (02-dic-2026): el tratamiento sale de él. */
    concept_type_id: number | null;
    concept_type_name: string | null;
    split_mode: 'porcentaje' | 'monto' | null;
    split_value: string | null;
    split_label: string | null;
    priority: number;
    active: boolean;
    notes: string | null;
    created_by: string | null;
    updated_by: string | null;
    created_at: string | null;
    updated_at: string | null;
}

/** Opción de un selector (clave y texto visible). */
export interface Option {
    key: string;
    label: string;
}

/** Opciones del formulario de reglas que manda el backend (modos, campos, direcciones, cuentas y largo mínimo del texto). */
export interface CatalogOptions {
    modes: Option[];
    fields: Option[];
    default_fields: string[];
    directions: Option[];
    accounts: Option[];
    min_text: number;
    split_modes?: Option[];
}

/** Lo que se captura en el diálogo (y lo que se manda al guardar o a la vista previa). */
export interface RuleDraft {
    name: string;
    match_text: string;
    match_mode: MatchMode;
    fields: string[];
    account_slot: string;
    direction: RuleDirection;
    treatment: string;
    /** Tipo de gasto/ingreso elegido (null = tratamiento directo). */
    concept_type_id: number | null;
    split_mode: SplitMode;
    /** Porcentaje (0–100) o pesos por pago, como texto del input. */
    split_value: string;
    priority: number;
    active: boolean;
    notes: string;
}

/**
 * Movimiento de la vista previa de una regla: datos del movimiento, su
 * tratamiento actual, si la regla le aplicaría y, si no, por qué está
 * bloqueado; `redacted` indica datos ocultos por permisos.
 */
export interface PreviewItem {
    fingerprint: string;
    date: string | null;
    account_slot: string;
    cargo: string;
    abono: string;
    concept: string | null;
    observations: string | null;
    beneficiary: string | null;
    current: string;
    applies: boolean;
    blocked_reason: string | null;
    redacted: boolean;
    /** Parte de interés/comisión si la regla reparte el pago. */
    financial?: string | null;
}

/** Resultado de la vista previa: coincidencias, cuántas aplican o están bloqueadas, importe y muestra (posiblemente truncada). */
export interface PreviewResult {
    total: number;
    applies: number;
    blocked: number;
    amount: string;
    /** Con reparto: total de interés/comisión y de capital de lo que aplicaría. */
    financial?: string | null;
    capital?: string | null;
    items: PreviewItem[];
    truncated: boolean;
}

/** Campos del movimiento donde se busca el texto por defecto: concepto y observaciones. */
export const DEFAULT_FIELDS = ['concept', 'observations'];

/**
 * Borrador vacío de regla con los valores por defecto.
 * @param over valores que reemplazan a los de por defecto.
 */
export function emptyDraft(over: Partial<RuleDraft> = {}): RuleDraft {
    return {
        name: '',
        match_text: '',
        match_mode: 'contiene',
        fields: [...DEFAULT_FIELDS],
        account_slot: '',
        direction: 'cualquiera',
        treatment: '',
        concept_type_id: null,
        split_mode: '',
        split_value: '',
        priority: 100,
        active: true,
        notes: '',
        ...over,
    };
}

/**
 * Convierte una regla guardada en borrador editable (null pasa a cadena vacía).
 * @param r regla del catálogo.
 */
export function draftFromRule(r: ConceptRule): RuleDraft {
    return {
        name: r.name,
        match_text: r.match_text,
        match_mode: r.match_mode,
        fields: [...r.fields],
        account_slot: r.account_slot ?? '',
        direction: r.direction,
        treatment: r.treatment,
        concept_type_id: r.concept_type_id ?? null,
        split_mode: r.split_mode ?? '',
        split_value: r.split_value ?? '',
        priority: r.priority,
        active: r.active,
        notes: r.notes ?? '',
    };
}

/**
 * Misma normalización que el backend: mayúsculas, sin acentos, espacios simples.
 *
 * @param v texto a normalizar.
 */
export function normalizeText(v: string): string {
    return v
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toUpperCase()
        .trim()
        .replace(/\s+/g, ' ');
}

/**
 * Alta precargada desde el detalle de un movimiento («Crear regla de catálogo con este texto»).
 * Toma el concepto (u observaciones) como texto, la dirección según si es
 * cargo o abono y, como tratamiento, el actual o el sugerido si es asignable
 * y no es «pendiente».
 * @param m movimiento de origen.
 * @param assignable claves de tratamientos asignables.
 */
export function draftFromMovement(
    m: {
        concept: string | null;
        observations: string | null;
        cargo: string;
        treatment: string;
        suggested_treatment: string | null;
        concept_type?: { id: number } | null;
    },
    assignable: string[],
): Partial<RuleDraft> {
    const pick = [m.treatment, m.suggested_treatment].find(
        (t): t is string => !!t && t !== 'pendiente' && assignable.includes(t),
    );

    return {
        match_text: (m.concept || m.observations || '').trim(),
        direction: Number(m.cargo) > 0 ? 'cargo' : 'abono',
        treatment: pick ?? '',
        // Si ya tiene tipo de gasto/ingreso, la regla nace con el mismo tipo.
        ...(m.concept_type && pick === m.treatment
            ? { concept_type_id: m.concept_type.id }
            : {}),
    };
}

/** Tratamiento de un pago de crédito (capital) y del gasto financiero (interés/comisión). */
export const CREDIT_CAPITAL = 'capital_deuda';
export const CREDIT_FINANCIAL = 'gasto_financiero';

/**
 * Interés/comisión de un pago según el reparto (misma regla que el backend:
 * porcentaje redondeado al centavo, nunca más que el pago).
 * @param mode porcentaje | monto.
 * @param value valor capturado.
 * @param amount importe del pago.
 */
export function financialPart(
    mode: SplitMode,
    value: string | number,
    amount: number,
): number {
    const v = Number(value);

    if (!mode || !Number.isFinite(v) || v <= 0 || amount <= 0) {
        return 0;
    }

    const part = mode === 'porcentaje' ? Math.round(amount * v) / 100 : v;

    return Math.min(part, amount);
}
