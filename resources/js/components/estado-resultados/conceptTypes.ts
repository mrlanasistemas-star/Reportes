/**
 * Tipos de gasto e ingreso del Estado de Resultados (contrato del backend
 * ConceptTypeService, 02-dic-2026): «Software y suscripciones», «Publicidad»,
 * «Intereses bancarios cobrados»… Cada tipo dice a qué tratamiento/sección del
 * ER va; reglas del catálogo y clasificaciones manuales pueden apuntar a uno.
 */
import type { TreatmentMeta } from './types';

/** Naturaleza del tipo (sólo agrupa en pantalla). */
export type ConceptKind = 'gasto' | 'ingreso' | 'otro';

/** Qué toca un tratamiento en la cascada del ER. */
export type ImpactKey =
    | 'ebitda'
    | 'ebt'
    | 'despues_utilidad'
    | 'fuera'
    | 'pendiente';

/** Efecto de un tipo/tratamiento en el ER (una línea para la pantalla). */
export interface Impact {
    key: ImpactKey;
    label: string;
    section: string;
}

/** Tipo guardado. */
export interface ConceptType {
    id: number;
    name: string;
    kind: ConceptKind;
    kind_label: string;
    treatment: string;
    treatment_label: string;
    impact: Impact;
    description: string | null;
    color: string | null;
    icon: string | null;
    sort: number;
    active: boolean;
    /** Reglas del catálogo que lo usan. */
    rules_count: number;
    created_by: string | null;
    updated_by: string | null;
    updated_at: string | null;
}

/** Opciones del formulario de tipos. */
export interface ConceptTypeOptions {
    kinds: Array<{ key: ConceptKind; label: string }>;
    treatments: Array<{ key: string; label: string; impact: Impact }>;
    colors: string[];
}

/** Lo que se captura en el diálogo de tipo. */
export interface ConceptTypeDraft {
    name: string;
    kind: ConceptKind;
    treatment: string;
    description: string;
    sort: number;
    active: boolean;
}

/** Títulos de los grupos (mismo orden en todas las pantallas). */
export const KIND_GROUPS: Array<{ key: ConceptKind; label: string }> = [
    { key: 'gasto', label: 'Gastos' },
    { key: 'ingreso', label: 'Ingresos' },
    { key: 'otro', label: 'Otros (fuera del Estado de Resultados)' },
];

/**
 * Borrador vacío de tipo.
 * @param over valores que reemplazan a los de por defecto.
 */
export function emptyTypeDraft(
    over: Partial<ConceptTypeDraft> = {},
): ConceptTypeDraft {
    return {
        name: '',
        kind: 'gasto',
        treatment: '',
        description: '',
        sort: 100,
        active: true,
        ...over,
    };
}

/**
 * Tipo guardado → borrador editable.
 * @param t tipo.
 */
export function draftFromType(t: ConceptType): ConceptTypeDraft {
    return {
        name: t.name,
        kind: t.kind,
        treatment: t.treatment,
        description: t.description ?? '',
        sort: t.sort,
        active: t.active,
    };
}

/**
 * Agrupa los tipos por naturaleza (Gastos / Ingresos / Otros), sin grupos vacíos.
 * @param types tipos a agrupar.
 */
export function groupTypes(
    types: ConceptType[],
): Array<{ key: ConceptKind; label: string; items: ConceptType[] }> {
    return KIND_GROUPS.map((g) => ({
        ...g,
        items: types.filter((t) => t.kind === g.key),
    })).filter((g) => g.items.length > 0);
}

/** Líneas del ER que bajan el EBITDA (OPEX y nómina). */
const EBITDA_LINES = [
    'opex_sucursales',
    'nomina_sucursales',
    'opex_corporativo',
    'nomina_corporativa',
];

/**
 * Qué afecta un tratamiento (misma regla que ConceptTypeService::impact), a
 * partir del catálogo de tratamientos (Treatment::catalog()).
 * @param meta tratamiento del catálogo, o null.
 */
export function treatmentImpact(
    meta: TreatmentMeta | null | undefined,
): Impact | null {
    if (!meta) {
        return null;
    }

    if (meta.key === 'pendiente') {
        return {
            key: 'pendiente',
            label: 'Queda pendiente de revisión: no suma a ninguna línea',
            section: 'Pendiente',
        };
    }

    if (meta.line && EBITDA_LINES.includes(meta.line)) {
        return {
            key: 'ebitda',
            label: 'Reduce el EBITDA (y con él EBIT, EBT y utilidad)',
            section: meta.label,
        };
    }

    if (meta.line === 'financiero') {
        return meta.key === 'ingreso_no_operativo'
            ? {
                  key: 'ebt',
                  label: 'Aumenta el EBT (no toca EBITDA ni EBIT)',
                  section: 'Financiero / no operativo',
              }
            : {
                  key: 'ebt',
                  label: 'Reduce el EBT (no toca EBITDA ni EBIT)',
                  section: 'Financiero / no operativo',
              };
    }

    if (meta.line === 'retiros') {
        return {
            key: 'despues_utilidad',
            label: 'Se resta después de la utilidad neta (no toca EBITDA, EBIT ni EBT)',
            section: 'Retiros de Dirección General y socios',
        };
    }

    return {
        key: 'fuera',
        label: 'Fuera del Estado de Resultados: no es ingreso ni gasto',
        section: 'Fuera del Estado de Resultados',
    };
}

/** Clases de la etiqueta de efecto (tono por nivel de la cascada). */
export const IMPACT_TONE: Record<ImpactKey, string> = {
    ebitda: 'border-warning-border bg-warning-soft text-warning',
    ebt: 'border-info-border bg-info-soft text-info',
    despues_utilidad: 'border-danger-border bg-danger-soft text-danger',
    fuera: 'border-border bg-muted text-muted-foreground',
    pendiente: 'border-border bg-muted text-muted-foreground',
};

/** Grupos del selector de sección (por lo que tocan en la cascada del ER). */
export const IMPACT_GROUPS: Array<{ key: ImpactKey; label: string }> = [
    { key: 'ebitda', label: 'Reducen el EBITDA (OPEX y nómina)' },
    { key: 'ebt', label: 'Resultado financiero (EBT)' },
    {
        key: 'despues_utilidad',
        label: 'Después de la utilidad (retiros DG y socios)',
    },
    { key: 'fuera', label: 'Fuera del Estado de Resultados' },
];

/** Nombre corto del efecto para la etiqueta («Afecta EBITDA», «Afecta EBT»…). */
export const IMPACT_SHORT: Record<ImpactKey, string> = {
    ebitda: 'Afecta EBITDA',
    ebt: 'Afecta EBT',
    despues_utilidad: 'Después de la utilidad',
    fuera: 'Fuera del ER',
    pendiente: 'Pendiente',
};
