/**
 * Tipos y formatos compartidos de la pantalla «Periodos» (pages/Periodos/Index y
 * components/periodos/*). Solo presentación: fechas, títulos, avance de archivos
 * y estado; la lógica de formularios y acciones vive en `usePeriodosIndex`.
 */

/** Periodo tal como lo envía el backend a la pantalla. */
export type PeriodRow = {
    id: number;
    name?: string | null;
    custom_name?: string | null;
    system_label?: string | null;
    code: string;
    type?: string | null;
    sequence?: number | null;
    label: string;
    year: number;
    month: number | null;
    start_date?: string | null;
    end_date?: string | null;
    is_closed?: boolean;
    is_compound?: boolean;
    can_receive_uploads?: boolean;
    component_labels?: string[];
    component_weeks?: Array<{
        id: number;
        sequence: number | null;
        start_date: string | null;
        end_date: string | null;
    }>;
    uploaded_sources_count?: number;
    required_sources_count?: number;
    can_close?: boolean;
    close_issues_count?: number;
    close_issues_preview?: string[];
};

/** Semana base disponible (aún sin asignar a un mes operativo). */
export type AvailableWeek = {
    id: number;
    label: string;
    year: number;
    month: number;
    sequence: number;
    start_date?: string;
    end_date?: string;
};

/** Grupo de periodos del listado (bimestres, trimestres… o semanas de un mes). */
export type PeriodGroup = {
    key: string;
    title: string;
    periods: PeriodRow[];
};

/** Nombres de mes indexados 1–12 (posición 0 vacía). */
export const monthNames = [
    '',
    'Enero',
    'Febrero',
    'Marzo',
    'Abril',
    'Mayo',
    'Junio',
    'Julio',
    'Agosto',
    'Septiembre',
    'Octubre',
    'Noviembre',
    'Diciembre',
];

/**
 * Formatea una fecha ISO con el estilo de mes indicado (es-MX).
 *
 * @param date  Fecha `AAAA-MM-DD`.
 * @param month Estilo del mes (`short` → «1 abr 2026», `long` → «1 de abril de 2026»).
 * @returns Fecha formateada, «Sin fecha» si no hay, o el texto original si no se puede leer.
 */
function formatDate(date: string | null | undefined, month: 'short' | 'long') {
    if (!date) {
        return 'Sin fecha';
    }

    const parsed = new Date(`${date}T00:00:00`);

    if (Number.isNaN(parsed.getTime())) {
        return date;
    }

    return new Intl.DateTimeFormat('es-MX', {
        day: 'numeric',
        month,
        year: 'numeric',
    }).format(parsed);
}

/** Fecha corta «d mmm aaaa» (es-MX). */
export function formatShortDate(date?: string | null) {
    return formatDate(date, 'short');
}

/** Fecha larga «d de mes de aaaa» (es-MX). */
export function formatLongDate(date?: string | null) {
    return formatDate(date, 'long');
}

/**
 * Describe un rango de fechas en texto largo («X al Y», «Desde X», «Hasta Y»).
 *
 * @param start Fecha inicial.
 * @param end   Fecha final.
 * @returns Texto del rango.
 */
export function formatRange(start?: string | null, end?: string | null) {
    if (!start && !end) {
        return 'Sin rango definido';
    }

    if (start && !end) {
        return `Desde ${formatLongDate(start)}`;
    }

    if (!start && end) {
        return `Hasta ${formatLongDate(end)}`;
    }

    return `${formatLongDate(start)} al ${formatLongDate(end)}`;
}

/**
 * Porcentaje (0–100) de archivos cargados respecto a los requeridos.
 *
 * @param period Periodo con conteos de fuentes.
 * @returns Porcentaje; 0 si no requiere archivos.
 */
export function getProgress(period: {
    uploaded_sources_count?: number;
    required_sources_count?: number;
}) {
    const uploaded = Number(period.uploaded_sources_count ?? 0);
    const required = Number(period.required_sources_count ?? 0);

    if (!required) {
        return 0;
    }

    return Math.min((uploaded / required) * 100, 100);
}

/**
 * Texto del avance de archivos («X de Y archivo(s) completados»).
 *
 * @param period Periodo con conteos de fuentes.
 * @returns Texto del avance.
 */
export function getProgressText(period: {
    uploaded_sources_count?: number;
    required_sources_count?: number;
}) {
    const uploaded = Number(period.uploaded_sources_count ?? 0);
    const required = Number(period.required_sources_count ?? 0);

    if (!required) {
        return 'No requiere carga de archivos';
    }

    return `${uploaded} de ${required} archivo(s) completados`;
}

/**
 * Título corto del periodo según tipo y secuencia («Semana 3», «Trimestre 2», …).
 *
 * @param period Periodo.
 * @returns Título corto o la etiqueta del periodo.
 */
export function getPeriodTitle(period: {
    type?: string | null;
    sequence?: number | null;
    year: number;
    label: string;
}) {
    if (period.type === 'weekly' && period.sequence) {
        return `Semana ${period.sequence}`;
    }

    if (period.type === 'bimonthly' && period.sequence) {
        return `Bimestre ${period.sequence}`;
    }

    if (period.type === 'quarterly' && period.sequence) {
        return `Trimestre ${period.sequence}`;
    }

    if (period.type === 'semiannual' && period.sequence) {
        return `Semestre ${period.sequence}`;
    }

    if (period.type === 'annual') {
        return `Anual ${period.year}`;
    }

    return period.label;
}

/**
 * Etiqueta de estado del periodo: «Cerrado», «Requiere revisión» (no se puede cerrar) o «Disponible».
 *
 * @param period Periodo.
 * @returns Etiqueta de estado.
 */
export function getStatusLabel(period: {
    is_closed?: boolean;
    can_close?: boolean;
}) {
    if (period.is_closed) {
        return 'Cerrado';
    }

    if (period.can_close === false) {
        return 'Requiere revisión';
    }

    return 'Disponible';
}

/**
 * Variante del Badge de estado (neutro cerrado, aviso requiere revisión, éxito disponible).
 *
 * @param period Periodo.
 * @returns Variante semántica del Badge.
 */
export function getStatusVariant(period: {
    is_closed?: boolean;
    can_close?: boolean;
}): 'muted' | 'warning' | 'success' {
    if (period.is_closed) {
        return 'muted';
    }

    if (period.can_close === false) {
        return 'warning';
    }

    return 'success';
}

/**
 * Código del mes operativo en el calendario MR LANA de 13 periodos («P01» … «P13»).
 *
 * @param month Número del periodo (1–13).
 * @returns Código o cadena vacía si no hay número.
 */
export function getOperativeCode(month?: number | null) {
    return month ? `P${String(month).padStart(2, '0')}` : '';
}

/**
 * Nombre corto de un periodo: quita el rango entre paréntesis que el sistema agrega al
 * final («Junio 2026 (25 may – 21 jun 2026)» → «Junio 2026»), porque el rango ya se
 * muestra aparte. Los nombres sin ese sufijo se devuelven igual.
 *
 * @param label Nombre visible del periodo.
 * @returns Nombre sin el rango final.
 */
export function getShortName(label: string) {
    const short = label.replace(/\s*\([^()]*\d[^()]*\)\s*$/, '').trim();

    return short || label;
}

/** Lee una fecha ISO como fecha local (sin corrimiento por zona horaria). */
function parseIsoDate(date?: string | null) {
    if (!date) {
        return null;
    }

    const parsed = new Date(`${String(date).slice(0, 10)}T00:00:00`);

    return Number.isNaN(parsed.getTime()) ? null : parsed;
}

/**
 * Día y mes cortos («25 may»).
 *
 * @param date Fecha `AAAA-MM-DD`.
 * @returns Texto corto o «—» si no hay fecha.
 */
export function formatDayMonth(date?: string | null) {
    const parsed = parseIsoDate(date);

    if (!parsed) {
        return '—';
    }

    return new Intl.DateTimeFormat('es-MX', { day: 'numeric', month: 'short' })
        .format(parsed)
        .replace('.', '');
}

/**
 * Rango compacto: «25 may – 21 jun 2026» (el año solo una vez si coincide;
 * «28 dic 2026 – 3 ene 2027» si cambia).
 *
 * @param start Fecha inicial.
 * @param end   Fecha final.
 * @returns Rango compacto.
 */
export function formatCompactRange(start?: string | null, end?: string | null) {
    const a = parseIsoDate(start);
    const b = parseIsoDate(end);

    if (!a || !b) {
        return formatRange(start, end);
    }

    if (a.getFullYear() === b.getFullYear()) {
        return `${formatDayMonth(start)} – ${formatDayMonth(end)} ${b.getFullYear()}`;
    }

    return `${formatDayMonth(start)} ${a.getFullYear()} – ${formatDayMonth(end)} ${b.getFullYear()}`;
}

/** Pendiente de cierre resumido para mostrarlo como chip. */
export type IssueChip = {
    /** Cantidad («586») o `null` si el texto no trae número. */
    count: string | null;
    /** Texto corto («sin empleado»). */
    text: string;
    /** Texto original completo (para el `title`). */
    full: string;
};

/**
 * Convierte un pendiente del backend en chip corto:
 * «Hay 586 gasto(s) sin empleado relacionado.» → { count: '586', text: 'sin empleado' }.
 * Si el texto no tiene la forma esperada, se muestra completo.
 *
 * @param issue Texto del pendiente.
 * @returns Chip con cantidad y texto corto.
 */
export function toIssueChip(issue: string): IssueChip {
    const full = issue.trim();
    const match = full.match(/^Hay\s+([\d.,]+)\s+(.+?)\.?$/i);

    if (!match) {
        return { count: null, text: full.replace(/\.$/, ''), full };
    }

    const plural = match[1] === '1' ? '' : 's';
    const text = match[2]
        .replace(/^gasto\(s\)\s+/i, '')
        .replace(/\s+relacionad[oa]s?$/i, '')
        .replace(/\(s\)/g, plural);

    return { count: match[1], text, full };
}
