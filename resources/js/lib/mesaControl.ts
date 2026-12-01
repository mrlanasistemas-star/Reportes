/**
 * Mesa de Control — formato de presentación (es-MX) y utilidades de periodo y
 * filtros. Chat Manager envía precisión completa; aquí solo se redondea para
 * mostrar. Un indicador nulo se lee «No aplica» (denominador cero) o «No
 * disponible» (faltan datos), nunca 0.
 */
import type {
    McMetric,
    McPeriodType,
    McQuery,
    McReason,
} from '@/types/mesaControl';

const integer = new Intl.NumberFormat('es-MX', { maximumFractionDigits: 0 });
const twoDecimals = new Intl.NumberFormat('es-MX', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const upToTwo = new Intl.NumberFormat('es-MX', { maximumFractionDigits: 2 });
const upToOne = new Intl.NumberFormat('es-MX', { maximumFractionDigits: 1 });
const moneyCents = new Intl.NumberFormat('es-MX', {
    style: 'currency',
    currency: 'MXN',
    currencyDisplay: 'narrowSymbol',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const moneyWhole = new Intl.NumberFormat('es-MX', {
    style: 'currency',
    currency: 'MXN',
    currencyDisplay: 'narrowSymbol',
    maximumFractionDigits: 0,
});

export type McFormat =
    | 'count'
    | 'percent'
    | 'decimal'
    | 'minutes'
    | 'hours'
    | 'money'
    | 'moneyCents';

export function reasonLabel(reason: McReason | undefined): string {
    return reason === 'not_applicable' ? 'No aplica' : 'No disponible';
}

export function reasonHint(reason: McReason | undefined): string {
    return reason === 'not_applicable'
        ? 'No aplica: no hay base para calcularlo en este periodo.'
        : 'No disponible: faltan datos o marcas de tiempo para calcularlo.';
}

export function count(v: number): string {
    return integer.format(v);
}

/** «98.99%» (hasta 2 decimales). */
export function pct(v: number): string {
    return `${upToTwo.format(v)}%`;
}

/** «62.2%» (1 decimal, para participaciones en barras y etiquetas cortas). */
export function pctShort(v: number): string {
    return `${upToOne.format(v)}%`;
}

export function formatValue(v: number, format: McFormat): string {
    switch (format) {
        case 'percent':
            return pct(v);
        case 'decimal':
            return twoDecimals.format(v);
        case 'minutes':
            return `${twoDecimals.format(v)} min`;
        case 'hours':
            return `${upToTwo.format(v)} h`;
        case 'money':
            return Number.isInteger(v)
                ? moneyWhole.format(v)
                : moneyCents.format(v);
        case 'moneyCents':
            return moneyCents.format(v);
        default:
            return count(v);
    }
}

/** Un Metric como texto: su valor con formato o el motivo por el que falta. */
export function metricText(
    metric: McMetric | null | undefined,
    format: McFormat,
): string {
    if (!metric || metric.value === null || metric.value === undefined) {
        return reasonLabel(metric?.reason ?? 'not_available');
    }

    return formatValue(metric.value, format);
}

export function isMissing(metric: McMetric | null | undefined): boolean {
    return !metric || metric.value === null || metric.value === undefined;
}

/** Brecha con signo: «+3», «−1», «0». */
export function signed(v: number | null | undefined): string {
    if (v === null || v === undefined) {
        return 'No aplica';
    }

    if (v > 0) {
        return `+${integer.format(v)}`;
    }

    return v < 0 ? `−${integer.format(Math.abs(v))}` : '0';
}

export type McTone = 'success' | 'danger' | 'muted';

/** Colores del requerimiento: ≥ 100 % verde; debajo, rojo; sin meta, neutro. */
export function complianceTone(v: number | null | undefined): McTone {
    if (v === null || v === undefined) {
        return 'muted';
    }

    return v >= 100 ? 'success' : 'danger';
}

export const toneText: Record<McTone, string> = {
    success: 'text-success',
    danger: 'text-danger',
    muted: 'text-muted-foreground',
};

export const toneBar: Record<McTone, string> = {
    success: 'bg-success',
    danger: 'bg-danger',
    muted: 'bg-muted-foreground/40',
};

/** «24 nov 2026» desde YYYY-MM-DD (sin desfase de zona). */
export function shortDate(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    const [y, m, d] = iso.slice(0, 10).split('-').map(Number);

    if (!y || !m || !d) {
        return iso;
    }

    return new Intl.DateTimeFormat('es-MX', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    })
        .format(new Date(Date.UTC(y, m - 1, d)))
        .replace(/\./g, '');
}

/** Fecha y hora en la zona de la plataforma: «24 nov, 09:30». */
export function dateTime(
    iso: string | null | undefined,
    timeZone?: string,
): string {
    if (!iso) {
        return '—';
    }

    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    try {
        return new Intl.DateTimeFormat('es-MX', {
            day: 'numeric',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
            timeZone: timeZone || undefined,
        })
            .format(date)
            .replace(/\./g, '');
    } catch {
        return date.toLocaleString('es-MX');
    }
}

// ── Periodo ─────────────────────────────────────────────────────────────────

export const PERIOD_LABELS: Record<McPeriodType, string> = {
    day: 'Día',
    week: 'Semana',
    month: 'Mes',
    range: 'Rango',
};

/** Hoy en YYYY-MM-DD (hora local del navegador). */
export function todayIso(now: Date = new Date()): string {
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');

    return `${y}-${m}-${d}`;
}

/** Mueve la fecha ancla un día, una semana o un mes (sin pasar del fin de mes). */
export function shiftAnchor(
    iso: string,
    period: McPeriodType,
    dir: -1 | 1,
): string {
    const [y, m, d] = iso.split('-').map(Number);
    const date = new Date(Date.UTC(y, m - 1, d));

    if (period === 'month') {
        const target = new Date(Date.UTC(y, m - 1 + dir, 1));
        const last = new Date(
            Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0),
        ).getUTCDate();
        target.setUTCDate(Math.min(d, last));

        return target.toISOString().slice(0, 10);
    }

    date.setUTCDate(date.getUTCDate() + dir * (period === 'week' ? 7 : 1));

    return date.toISOString().slice(0, 10);
}

/** Días entre dos fechas (inclusivo). */
export function rangeDays(from: string, to: string): number {
    const a = Date.parse(`${from}T00:00:00Z`);
    const b = Date.parse(`${to}T00:00:00Z`);

    return Number.isNaN(a) || Number.isNaN(b)
        ? 0
        : Math.round((b - a) / 86_400_000) + 1;
}

/** Filtros → query string (sin vacíos; date solo fuera de range; from/to solo en range). */
export function toSearch(
    q: McQuery,
    extra: Record<string, string | number | null | undefined> = {},
): string {
    const out = new URLSearchParams();
    const entries: [string, unknown][] = [
        ['period', q.period],
        ...(q.period === 'range'
            ? [
                  ['from', q.from],
                  ['to', q.to],
              ]
            : [['date', q.date]]),
        ['analyst', q.analyst],
        ['department', q.department],
        ['branch', q.branch],
        ['product', q.product],
        ['type', q.type],
        ['outcome', q.outcome],
        ...Object.entries(extra),
    ] as [string, unknown][];

    for (const [k, v] of entries) {
        if (v !== undefined && v !== null && v !== '') {
            out.set(k, String(v));
        }
    }

    return out.toString();
}

export type McSheetBoard =
    | { kind: 'team' }
    | { kind: 'pareto' }
    | { kind: 'analyst'; id: number };

/**
 * URL del tablero de una página (MesaControlController@*Sheet): PDF carta
 * horizontal, PNG o vista previa HTML, con el periodo y los filtros dados.
 */
export function sheetUrl(
    board: McSheetBoard,
    format: 'pdf' | 'png' | 'html',
    q: McQuery,
): string {
    const path =
        board.kind === 'analyst'
            ? `analistas/${board.id}`
            : board.kind === 'pareto'
              ? 'pareto'
              : 'equipo';
    const qs = toSearch(
        board.kind === 'analyst' ? { ...q, analyst: undefined } : q,
    );

    return `/mesa-de-control/exportar/tablero/${path}/${format}${qs ? `?${qs}` : ''}`;
}

/** Cuántos filtros secundarios (no de periodo) están activos. */
export function activeFilterCount(
    q: McQuery,
    keys: (keyof McQuery)[] = [
        'analyst',
        'department',
        'branch',
        'product',
        'type',
        'outcome',
    ],
): number {
    return keys.filter((k) => q[k] !== undefined && q[k] !== '').length;
}
