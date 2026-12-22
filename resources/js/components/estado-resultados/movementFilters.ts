/**
 * Filtros con nombre para la tabla de movimientos. Los usan los chips rápidos,
 * los segmentos del embudo de conciliación, la cascada (por sección) y el panel
 * "Fuera del ER" (por tratamiento): un clic en cualquiera de ellos abre la tabla
 * ya filtrada con exactamente los movimientos que forman esa cifra.
 *
 * Los criterios replican los del EstadoResultadosDatasetBuilder::conciliationSummary
 * para que el conteo de la tabla coincida con el de cada segmento.
 */
import { isConciliated } from './types';
import type { Movement, TreatmentMeta } from './types';

/** Filtro con nombre: clave, etiqueta, explicación y función que decide si un movimiento entra. */
export interface MovementFilter {
    key: string;
    label: string;
    hint: string;
    test: (m: Movement) => boolean;
}

/** Movimiento de banco dentro del periodo. */
const bankInPeriod = (m: Movement) => m.source === 'banco' && m.in_period;

/** Segmentos del embudo banco → resultado (mismos que el resumen de conciliación). */
export const SEGMENT_FILTERS: Record<string, MovementFilter> = {
    conciliados: {
        key: 'conciliados',
        label: 'Ya registrados en el ERP',
        hint: 'El banco confirma un gasto que ya estaba en el ERP: se cuenta una sola vez, desde el ERP.',
        test: (m) => bankInPeriod(m) && isConciliated(m),
    },
    reconocidos: {
        key: 'reconocidos',
        label: 'Suman al Estado de Resultados',
        hint: 'Movimientos de banco que no estaban en el ERP y se incorporan a una línea del reporte.',
        test: (m) => bankInPeriod(m) && m.impact.included,
    },
    transferencias: {
        key: 'transferencias',
        label: 'Transferencias internas',
        hint: 'Dinero que se mueve entre cuentas o sucursales de MR LANA. No es ingreso ni gasto.',
        test: (m) => bankInPeriod(m) && m.treatment === 'transferencia_interna',
    },
    fuera: {
        key: 'fuera',
        label: 'Fuera del resultado',
        hint: 'Capital, deuda, CAPEX, retenciones, terceros o gastos ya cubiertos por Radiografía.',
        test: (m) =>
            bankInPeriod(m) &&
            m.treatment_group === 'fuera' &&
            !['conciliado_erp', 'transferencia_interna'].includes(m.treatment),
    },
    pendientes: {
        key: 'pendientes',
        label: 'Por revisar',
        hint: 'Aún no se sabe qué son. No suman a ningún resultado hasta que alguien los clasifique.',
        test: (m) => m.in_period && m.treatment === 'pendiente',
    },
};

/** Chips rápidos de la tabla. */
export const QUICK_FILTERS: MovementFilter[] = [
    SEGMENT_FILTERS.pendientes,
    {
        key: 'con_sugerencia',
        label: 'Con sugerencia lista',
        hint: 'Pendientes para los que el sistema ya propone un tratamiento.',
        test: (m) => m.treatment === 'pendiente' && !!m.suggested_treatment,
    },
    SEGMENT_FILTERS.reconocidos,
    SEGMENT_FILTERS.conciliados,
    {
        key: 'nuevos',
        label: 'Sin registro en ERP',
        hint: 'Cargos cuyo folio no aparece en el ERP o que no traen folio.',
        test: (m) =>
            ['folio_sin_erp', 'sin_folio'].includes(m.reconciliation_status),
    },
    SEGMENT_FILTERS.transferencias,
    {
        key: 'corporativo',
        label: 'Corporativo',
        hint: 'Movimientos asignados a Corporativo.',
        test: (m) => m.branch_kind === 'corporativo',
    },
    {
        key: 'dg',
        label: 'DG y socios',
        hint: 'Movimientos clasificados o sugeridos como retiro de Dirección General o de socios (se restan después de la utilidad neta).',
        test: (m) => {
            const rule = m.rule_code ?? '';

            return (
                rule.includes('dg') ||
                rule.startsWith('retiro_') ||
                m.treatment.startsWith('dg_') ||
                m.treatment === 'personal_socios' ||
                m.treatment === 'prestamo_marcas'
            );
        },
    },
    {
        key: 'manual',
        label: 'Clasificados a mano',
        hint: 'Movimientos con una clasificación manual registrada.',
        test: (m) => m.treatment_source === 'manual',
    },
];

/** Movimientos que alimentan una sección del estado de resultados. */
export function lineFilter(sectionKey: string, title: string): MovementFilter {
    return {
        key: `line:${sectionKey}`,
        label: `Suman a ${title}`,
        hint: 'Movimientos de estados de cuenta incorporados a esta sección.',
        test: (m) => m.impact.included && m.impact.line === sectionKey,
    };
}

/**
 * Filtro por tratamiento. "fuera_periodo" toma los movimientos de banco fuera del
 * periodo; los demás, los de ese tratamiento (los de banco solo si están en el periodo).
 * @param t clave y etiqueta del tratamiento.
 */
export function treatmentFilter(
    t: Pick<TreatmentMeta, 'key' | 'label'>,
): MovementFilter {
    return {
        key: `t:${t.key}`,
        label: t.label,
        hint: 'Movimientos con este tratamiento.',
        test: (m) =>
            t.key === 'fuera_periodo'
                ? m.source === 'banco' && !m.in_period
                : m.treatment === t.key &&
                  (m.source !== 'banco' || m.in_period),
    };
}

/** Indicadores de conciliación (mismas claves que ConciliationIndicators::LABELS). */
export const INDICATOR_FILTERS: Record<
    string,
    { label: string; hint: string }
> = {
    dev_identificada: {
        label: 'Devoluciones identificadas',
        hint: 'Devoluciones de requisiciones del periodo. Nunca son ingreso.',
    },
    dev_aplicada: {
        label: 'Devoluciones aplicadas',
        hint: 'El ERP registró el gasto bruto: la devolución lo reduce una sola vez.',
    },
    dev_erp: {
        label: 'Ya consideradas en ERP',
        hint: 'El ERP ya las descontó: conciliadas e informativas, sin ajuste.',
    },
    dev_ambigua: {
        label: 'Devoluciones en revisión',
        hint: 'Falta un dato (folio, desglose del ERP, periodo aprobado…). No suman.',
    },
    aport_lerom: {
        label: 'Aportaciones LEROM',
        hint: 'Depósitos de sucursales para el crédito LEROM. No son ingreso.',
    },
    aport_bbva: {
        label: 'Aportaciones BBVA',
        hint: 'Depósitos de sucursales para el crédito BBVA. No son ingreso.',
    },
    pago_acreedor: {
        label: 'Pagos a acreedores',
        hint: 'Pagos a LEROM/BBVA. El capital no es gasto.',
    },
    pago_sin_conciliar: {
        label: 'Pagos sin conciliar',
        hint: 'Pagos a acreedor aún sin clasificar.',
    },
    impuesto_pendiente: {
        label: 'Impuestos por clasificar',
        hint: 'Pagos fiscales pendientes de clasificar.',
    },
};

/**
 * Filtro de un indicador de conciliación: el movimiento trae la etiqueta en `conciliation_tags`.
 * @param key clave del indicador.
 */
export function indicatorFilter(key: string): MovementFilter {
    const meta = INDICATOR_FILTERS[key] ?? { label: key, hint: '' };

    return {
        key: `ind:${key}`,
        label: meta.label,
        hint: meta.hint,
        test: (m) => (m.conciliation_tags ?? []).includes(key),
    };
}

/** Clave de filtro → filtro (para restaurar el foco desde otras vistas). */
export function resolveFilter(
    key: string,
    ctx: { treatments: TreatmentMeta[]; sectionTitle: (k: string) => string },
): MovementFilter | null {
    if (SEGMENT_FILTERS[key]) {
        return SEGMENT_FILTERS[key];
    }

    const quick = QUICK_FILTERS.find((f) => f.key === key);

    if (quick) {
        return quick;
    }

    if (key.startsWith('ind:')) {
        return indicatorFilter(key.slice(4));
    }

    if (key.startsWith('line:')) {
        const s = key.slice(5);

        return lineFilter(s, ctx.sectionTitle(s));
    }

    if (key.startsWith('t:')) {
        const k = key.slice(2);
        const meta = ctx.treatments.find((t) => t.key === k) ?? {
            key: k,
            label: k,
        };

        return treatmentFilter(meta);
    }

    return null;
}
