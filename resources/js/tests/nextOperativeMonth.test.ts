import { describe, expect, it } from 'vitest';
import {
    addDaysIso,
    nextPeriodNumber,
    overlappingFreeWeeks,
    planNextOperativeMonth,
} from '@/components/periodos/nextOperativeMonth';
import type {
    AvailableWeek,
    PeriodRow,
} from '@/components/periodos/periodFormat';

// Calendario real: P13 2026 = 7 dic 2026 – 3 ene 2027 (S50–S53). Lo siguiente es P01 2027.

/** Semana base con el formato del backend. */
function week(id: number, start: string, sequence: number): PeriodRow {
    return {
        id,
        code: `W-${start.slice(0, 4)}-${sequence}`,
        type: 'weekly',
        sequence,
        label: `Semana ${sequence}`,
        year: Number(start.slice(0, 4)),
        month: Number(start.slice(5, 7)),
        start_date: start,
        end_date: addDaysIso(start, 6),
    };
}

/** Mes operativo que agrupa semanas. */
function monthly(
    id: number,
    year: number,
    month: number,
    weeks: PeriodRow[],
): PeriodRow {
    return {
        id,
        code: `M-${year}-${month}`,
        type: 'monthly',
        label: month === 13 ? `P13 ${year}` : `Mes ${month} ${year}`,
        year,
        month,
        start_date: weeks[0].start_date,
        end_date: weeks[weeks.length - 1].end_date,
        component_weeks: weeks.map((w) => ({
            id: w.id,
            sequence: w.sequence ?? null,
            start_date: w.start_date ?? null,
            end_date: w.end_date ?? null,
        })),
    };
}

/** Semana libre a partir de una fila semanal. */
function free(w: PeriodRow): AvailableWeek {
    return {
        id: w.id,
        label: w.label,
        year: w.year,
        month: Number(w.month),
        sequence: Number(w.sequence),
        start_date: w.start_date ?? undefined,
        end_date: w.end_date ?? undefined,
    };
}

const decWeeks = [
    week(50, '2026-12-07', 50),
    week(51, '2026-12-14', 51),
    week(52, '2026-12-21', 52),
    week(53, '2026-12-28', 53),
];
const p13 = monthly(900, 2026, 13, decWeeks);

describe('nextPeriodNumber', () => {
    it('después de P13 sigue P01 del año siguiente (no hay P14)', () => {
        expect(nextPeriodNumber(2026, 13)).toEqual({ year: 2027, month: 1 });
        expect(nextPeriodNumber(2026, 12)).toEqual({ year: 2026, month: 13 });
    });
});

describe('planNextOperativeMonth', () => {
    it('tras P13 2026 sin semanas de 2027: pide generar enero 2027 y espera 4 ene – 31 ene', () => {
        const plan = planNextOperativeMonth([p13, ...decWeeks], []);

        expect(plan.status).toBe('needs-weeks');
        expect(plan.title).toBe('P01 2027');
        expect(plan.startDate).toBe('2027-01-04');
        expect(plan.endDate).toBe('2027-01-31');
        expect(plan.monthsToGenerate).toEqual([{ year: 2027, month: 1 }]);
        expect(plan.weeks.map((w) => w.start)).toEqual([
            '2027-01-04',
            '2027-01-11',
            '2027-01-18',
            '2027-01-25',
        ]);
    });

    it('con enero 2027 generado: preselecciona S2–S5 y deja fuera la semana parcial 1–3 ene', () => {
        const partial: PeriodRow = {
            ...week(60, '2027-01-01', 1),
            end_date: '2027-01-03',
        };
        const jan = [
            week(61, '2027-01-04', 2),
            week(62, '2027-01-11', 3),
            week(63, '2027-01-18', 4),
            week(64, '2027-01-25', 5),
        ];
        const periods = [p13, ...decWeeks, partial, ...jan];
        const available = [partial, ...jan].map(free);
        const plan = planNextOperativeMonth(periods, available);

        expect(plan.status).toBe('ready');
        expect(plan.weekIds).toEqual([61, 62, 63, 64]);
        expect(plan.problems).toEqual([]);

        // La semana parcial se marca como cruzada con P13 en el modo manual.
        expect(overlappingFreeWeeks(periods, available).get(60)).toBe(
            'P13 2026',
        );
    });

    it('el último mes es el de mayor año y número', () => {
        const jan = [
            week(61, '2027-01-04', 2),
            week(62, '2027-01-11', 3),
            week(63, '2027-01-18', 4),
            week(64, '2027-01-25', 5),
        ];
        const odd = monthly(901, 2099, 1, [jan[1]]);
        const plan = planNextOperativeMonth(
            [p13, ...decWeeks, ...jan, odd],
            [jan[0], jan[2], jan[3]].map(free),
        );

        // 2099 tiene semanas, así que es el «último»: el siguiente es P02 2099.
        expect(plan.title).toBe('P02 2099');

        const plan2 = planNextOperativeMonth(
            [p13, ...decWeeks, ...jan, { ...odd, year: 2027, month: 5 }],
            [jan[0], jan[2], jan[3]].map(free),
        );

        expect(plan2.title).toBe('P06 2027');
    });

    it('ignora meses de prueba sin semanas y avisa si el siguiente ya existe', () => {
        const test = {
            ...monthly(902, 2099, 1, decWeeks),
            component_weeks: [],
        };
        const p01 = { ...monthly(903, 2027, 1, decWeeks), component_weeks: [] };
        const plan = planNextOperativeMonth([p13, test, p01, ...decWeeks], []);

        expect(plan.title).toBe('P01 2027');
        expect(plan.status).toBe('blocked');
        expect(plan.problems.join(' ')).toContain('ya existe');
    });

    it('semana tomada: bloquea y dice qué mes la tiene', () => {
        const jan = [
            week(61, '2027-01-04', 2),
            week(62, '2027-01-11', 3),
            week(63, '2027-01-18', 4),
            week(64, '2027-01-25', 5),
        ];
        // Un mes raro (P05 2026) que se quedó con la semana del 11 ene.
        const raro = {
            ...monthly(904, 2026, 5, [jan[1]]),
            end_date: '2026-05-24',
        };
        const plan = planNextOperativeMonth(
            [p13, raro, ...decWeeks, ...jan],
            [jan[0], jan[2], jan[3]].map(free),
        );

        expect(plan.status).toBe('blocked');
        expect(plan.weeks[1].status).toBe('taken');
        expect(plan.weeks[1].takenBy).toBe('P05 2026');
    });

    it('sin meses operativos con semanas: no-base', () => {
        expect(planNextOperativeMonth([], []).status).toBe('no-base');
    });

    it('a mitad de año: P04 → P05 cruzando de mes pide generar los dos meses', () => {
        const mar = [
            week(5, '2026-03-30', 14),
            week(6, '2026-04-06', 15),
            week(7, '2026-04-13', 16),
            week(8, '2026-04-20', 17),
        ];
        const p04 = monthly(19, 2026, 4, mar);
        const plan = planNextOperativeMonth([p04, ...mar], []);

        expect(plan.title).toBe('P05 2026');
        expect(plan.startDate).toBe('2026-04-27');
        // 27 abr empieza en abril (ya generado) → bloquea en lugar de rehacer abril.
        expect(plan.status).toBe('blocked');
        expect(plan.monthsToGenerate).toEqual([
            { year: 2026, month: 4 },
            { year: 2026, month: 5 },
        ]);
    });
});
