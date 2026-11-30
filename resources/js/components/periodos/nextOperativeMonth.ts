/**
 * Plan del «siguiente mes operativo» de la pantalla Periodos (solo cálculo, sin red).
 *
 * El calendario MR LANA tiene 13 periodos de 4 semanas por año (P01–P13). Después de
 * P13 sigue P01 del año siguiente (no existe un «P14»). Este módulo calcula, a partir
 * de los periodos que ya envía el backend:
 *
 * - cuál es el siguiente periodo lógico (año y número siguientes al último mes
 *   operativo que tiene semanas);
 * - qué 4 semanas lo forman (empiezan el día siguiente al fin del último mes);
 * - cuáles ya existen y están libres, cuáles faltan por generar (y de qué mes
 *   calendario, para usar la acción existente «Generar semanas») y cuáles lo
 *   impiden (ya pertenecen a otro mes o no coinciden con el calendario).
 *
 * Lo usa `NextOperativeMonthPanel.vue`; el alta real sigue usando los mismos
 * endpoints (POST `/periodos` semanal y mensual).
 */
import type {
    AvailableWeek,
    PeriodRow,
} from '@/components/periodos/periodFormat';
import {
    formatCompactRange,
    formatDayMonth,
    getOperativeCode,
    monthNames,
} from '@/components/periodos/periodFormat';

/** Semanas que forman un mes operativo estándar del calendario MR LANA. */
export const WEEKS_PER_OPERATIVE_MONTH = 4;

/** Último periodo operativo del año. */
export const LAST_OPERATIVE_PERIOD = 13;

/** Mes calendario (año + mes 1–12) cuyas semanas hay que generar. */
export type CalendarMonth = { year: number; month: number };

/** Una de las semanas esperadas del siguiente mes operativo. */
export type PlannedWeek = {
    /** Fecha de inicio esperada (AAAA-MM-DD, lunes). */
    start: string;
    /** Fecha de fin esperada (AAAA-MM-DD, domingo). */
    end: string;
    /** `free` = existe y está libre; `missing` = falta generarla; `taken` = ya es de otro mes. */
    status: 'free' | 'missing' | 'taken';
    /** Id de la semana si ya existe. */
    id: number | null;
    /** Número de semana del año (S1…S53) si ya existe. */
    sequence: number | null;
    /** Código del mes que ya la usa (p. ej. «P13 2026»), solo si `taken`. */
    takenBy: string | null;
};

/** Mes operativo de referencia (el último que existe con semanas). */
export type PreviousOperativeMonth = {
    id: number;
    year: number;
    month: number;
    code: string;
    label: string;
    endDate: string;
};

/** Resultado del cálculo del siguiente mes operativo. */
export type NextOperativeMonthPlan = {
    /**
     * - `ready`: las 4 semanas existen, están libres y son seguidas.
     * - `needs-weeks`: faltan semanas; se pueden generar con «Generar semanas».
     * - `blocked`: algo impide armarlo solo (ver `problems`); queda el modo manual.
     * - `no-base`: aún no hay meses operativos con semanas para continuar.
     */
    status: 'ready' | 'needs-weeks' | 'blocked' | 'no-base';
    /** Año del siguiente periodo. */
    year: number;
    /** Número del siguiente periodo (1–13). */
    month: number;
    /** «P01». */
    code: string;
    /** «P01 2027». */
    title: string;
    /** Mes calendario al que corresponde («Enero») o «dic–ene» para P13. */
    hint: string;
    /** Mes operativo del que se continúa. */
    previous: PreviousOperativeMonth | null;
    /** Rango esperado del nuevo mes (AAAA-MM-DD). */
    startDate: string;
    endDate: string;
    /** Las 4 semanas esperadas, en orden. */
    weeks: PlannedWeek[];
    /** Ids de las semanas a enviar a «Crear mes operativo» (solo si `ready`). */
    weekIds: number[];
    /** Meses calendario a generar con «Generar semanas» (en orden). */
    monthsToGenerate: CalendarMonth[];
    /** Motivos claros por los que no se puede crear solo. */
    problems: string[];
};

/**
 * Suma días a una fecha ISO en UTC (sin corrimiento por zona horaria).
 *
 * @param date Fecha `AAAA-MM-DD`.
 * @param days Días a sumar (puede ser negativo).
 * @returns Nueva fecha `AAAA-MM-DD`.
 */
export function addDaysIso(date: string, days: number): string {
    const d = new Date(`${date.slice(0, 10)}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);

    return d.toISOString().slice(0, 10);
}

/**
 * Número de periodo y año que siguen a otro (P13 → P01 del año siguiente).
 *
 * @param year  Año del periodo actual.
 * @param month Número del periodo actual (1–13).
 * @returns Año y número del siguiente.
 */
export function nextPeriodNumber(
    year: number,
    month: number,
): { year: number; month: number } {
    return month >= LAST_OPERATIVE_PERIOD
        ? { year: year + 1, month: 1 }
        : { year, month: month + 1 };
}

/**
 * Nombre del mes calendario que corresponde a un periodo («Enero»…, «dic–ene» en P13).
 *
 * @param month Número del periodo (1–13).
 */
export function operativeHint(month: number): string {
    return month <= 12 ? (monthNames[month] ?? '') : 'dic–ene';
}

/** Texto «Enero 2027» de un mes calendario. */
export function calendarMonthLabel(m: CalendarMonth): string {
    return `${monthNames[m.month] ?? m.month} ${m.year}`;
}

/** `true` si el periodo mensual tiene semanas y fechas (los de prueba sin semanas no cuentan). */
function isRealOperativeMonth(p: PeriodRow): boolean {
    return (
        p.type === 'monthly' &&
        Number(p.month) >= 1 &&
        Number(p.month) <= LAST_OPERATIVE_PERIOD &&
        Boolean(p.end_date) &&
        (p.component_weeks?.length ?? 0) > 0
    );
}

/**
 * Calcula el siguiente mes operativo y qué falta para crearlo.
 *
 * @param periods        Todos los periodos (prop `periods` de la página).
 * @param availableWeeks Semanas libres (prop `availableWeeks`).
 * @returns Plan con estado, semanas esperadas y meses a generar.
 */
export function planNextOperativeMonth(
    periods: PeriodRow[],
    availableWeeks: AvailableWeek[],
): NextOperativeMonthPlan {
    const operative = periods
        .filter(isRealOperativeMonth)
        .sort(
            (a, b) =>
                a.year - b.year ||
                Number(a.month) - Number(b.month) ||
                String(a.end_date).localeCompare(String(b.end_date)),
        );
    const last = operative[operative.length - 1];

    if (!last) {
        const year = new Date().getFullYear();

        return {
            status: 'no-base',
            year,
            month: 1,
            code: 'P01',
            title: `P01 ${year}`,
            hint: operativeHint(1),
            previous: null,
            startDate: '',
            endDate: '',
            weeks: [],
            weekIds: [],
            monthsToGenerate: [],
            problems: [
                'Aún no hay meses operativos con semanas para continuar. Crea el primero con «Crear mes operativo».',
            ],
        };
    }

    const lastMonth = Number(last.month);
    const next = nextPeriodNumber(last.year, lastMonth);
    const code = getOperativeCode(next.month);
    const title = `${code} ${next.year}`;
    const previous: PreviousOperativeMonth = {
        id: last.id,
        year: last.year,
        month: lastMonth,
        code: getOperativeCode(lastMonth),
        label: last.label,
        endDate: String(last.end_date).slice(0, 10),
    };

    const weekly = periods.filter((p) => p.type === 'weekly' && p.start_date);
    const freeIds = new Set(availableWeeks.map((w) => w.id));

    // Semana → mes operativo que ya la usa («P13 2026»).
    const owner = new Map<number, string>();

    for (const p of periods) {
        if (p.type !== 'monthly') {
            continue;
        }

        for (const w of p.component_weeks ?? []) {
            owner.set(
                w.id,
                `${getOperativeCode(p.month) || p.label} ${p.year}`,
            );
        }
    }

    const weeks: PlannedWeek[] = [];
    const problems: string[] = [];
    const monthsToGenerate: CalendarMonth[] = [];
    let cursor = addDaysIso(previous.endDate, 1);

    for (let i = 0; i < WEEKS_PER_OPERATIVE_MONTH; i++) {
        const start = cursor;
        const found = weekly.find(
            (w) => String(w.start_date).slice(0, 10) === start,
        );

        if (found) {
            const end = String(found.end_date ?? addDaysIso(start, 6)).slice(
                0,
                10,
            );
            const isFree = freeIds.has(found.id);
            const takenBy = isFree ? null : (owner.get(found.id) ?? 'otro mes');

            weeks.push({
                start,
                end,
                status: isFree ? 'free' : 'taken',
                id: found.id,
                sequence: found.sequence ?? null,
                takenBy,
            });

            if (!isFree) {
                problems.push(
                    `La semana ${found.sequence ? `S${found.sequence} ` : ''}(${formatCompactRange(start, end)}) ya pertenece a ${takenBy}.`,
                );
            }

            cursor = addDaysIso(end, 1);
            continue;
        }

        // Una semana que empieza antes y cubre este día: el calendario no cuadra.
        const overlapping = weekly.find((w) => {
            const s = String(w.start_date).slice(0, 10);
            const e = String(w.end_date ?? '').slice(0, 10);

            return s < start && e >= start;
        });

        if (overlapping) {
            problems.push(
                `La semana ${formatCompactRange(overlapping.start_date, overlapping.end_date)} se cruza con el inicio esperado (${formatDayMonth(start)}): las semanas no cuadran con el calendario.`,
            );
        }

        const end = addDaysIso(start, 6);
        weeks.push({
            start,
            end,
            status: 'missing',
            id: null,
            sequence: null,
            takenBy: null,
        });

        const y = Number(start.slice(0, 4));
        const m = Number(start.slice(5, 7));

        if (!monthsToGenerate.some((c) => c.year === y && c.month === m)) {
            monthsToGenerate.push({ year: y, month: m });
        }

        cursor = addDaysIso(end, 1);
    }

    // Generar un mes que ya tiene semanas las rehace (y las deja abiertas): si a un mes
    // ya generado le falta justo la semana que se necesita, algo no cuadra y no se toca.
    for (const m of monthsToGenerate) {
        const prefix = `${m.year}-${String(m.month).padStart(2, '0')}`;
        const alreadyHasWeeks = weekly.some((w) =>
            String(w.start_date).startsWith(prefix),
        );

        if (alreadyHasWeeks) {
            problems.push(
                `${calendarMonthLabel(m)} ya tiene semanas generadas pero falta la que empieza donde termina ${previous.code} ${previous.year}. Revísalo con «Crear mes operativo».`,
            );
        }
    }

    // El periodo ya existe (p. ej. creado a mano sin semanas o con otras fechas).
    const existing = periods.find(
        (p) =>
            p.type === 'monthly' &&
            p.year === next.year &&
            Number(p.month) === next.month,
    );

    if (existing) {
        problems.push(`${title} ya existe («${existing.label}»).`);
    }

    const missing = weeks.some((w) => w.status === 'missing');
    const status = problems.length
        ? 'blocked'
        : missing
          ? 'needs-weeks'
          : 'ready';

    return {
        status,
        year: next.year,
        month: next.month,
        code,
        title,
        hint: operativeHint(next.month),
        previous,
        startDate: weeks[0]?.start ?? '',
        endDate: weeks[weeks.length - 1]?.end ?? '',
        weeks,
        weekIds:
            status === 'ready'
                ? weeks
                      .map((w) => w.id)
                      .filter((id): id is number => id !== null)
                : [],
        monthsToGenerate,
        problems,
    };
}

/**
 * Semanas libres que se cruzan (por fechas) con una semana que ya pertenece a un mes
 * operativo. Pasa con la semana parcial del 1 de enero: el backend la genera aunque
 * esos días ya estén en la última semana de diciembre (P13).
 *
 * @param periods        Todos los periodos.
 * @param availableWeeks Semanas libres.
 * @returns Id de semana libre → código del mes con el que se cruza («P13 2026»).
 */
export function overlappingFreeWeeks(
    periods: PeriodRow[],
    availableWeeks: AvailableWeek[],
): Map<number, string> {
    const assigned: Array<{ start: string; end: string; code: string }> = [];

    for (const p of periods) {
        if (p.type !== 'monthly') {
            continue;
        }

        for (const w of p.component_weeks ?? []) {
            if (w.start_date && w.end_date) {
                assigned.push({
                    start: w.start_date.slice(0, 10),
                    end: w.end_date.slice(0, 10),
                    code: `${getOperativeCode(p.month) || p.label} ${p.year}`,
                });
            }
        }
    }

    const result = new Map<number, string>();

    for (const w of availableWeeks) {
        if (!w.start_date || !w.end_date) {
            continue;
        }

        const s = w.start_date.slice(0, 10);
        const e = w.end_date.slice(0, 10);
        const hit = assigned.find((a) => s <= a.end && e >= a.start);

        if (hit) {
            result.set(w.id, hit.code);
        }
    }

    return result;
}
