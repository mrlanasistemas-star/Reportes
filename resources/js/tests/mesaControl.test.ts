import { describe, expect, it } from 'vitest';
import {
    activeFilterCount,
    complianceTone,
    metricText,
    rangeDays,
    sheetUrl,
    shiftAnchor,
    signed,
    toSearch,
} from '@/lib/mesaControl';

describe('Mesa de Control — formato', () => {
    it('never turns a missing metric into 0', () => {
        expect(
            metricText({ value: null, reason: 'not_applicable' }, 'percent'),
        ).toBe('No aplica');
        expect(
            metricText({ value: null, reason: 'not_available' }, 'minutes'),
        ).toBe('No disponible');
        expect(metricText(null, 'decimal')).toBe('No disponible');
        expect(metricText({ value: 0, reason: null }, 'count')).toBe('0');
    });

    it('rounds only to present (acceptance figures)', () => {
        expect(
            metricText({ value: (666 / 673) * 100, reason: null }, 'percent'),
        ).toBe('98.96%');
        expect(
            metricText({ value: (98 / 99) * 100, reason: null }, 'percent'),
        ).toBe('98.99%');
        expect(
            metricText({ value: (40 * 60) / 98, reason: null }, 'minutes'),
        ).toBe('24.49 min');
        expect(metricText({ value: 666 / 272, reason: null }, 'decimal')).toBe(
            '2.45',
        );
        expect(
            metricText({ value: 719200 / 61, reason: null }, 'moneyCents'),
        ).toBe('$11,790.16');
    });

    it('signs the gap and colors compliance', () => {
        expect(signed(-7)).toBe('−7');
        expect(signed(13)).toBe('+13');
        expect(signed(0)).toBe('0');
        expect(signed(null)).toBe('No aplica');
        expect(complianceTone(100)).toBe('success');
        expect(complianceTone(98.99)).toBe('danger');
        expect(complianceTone(null)).toBe('muted');
    });
});

describe('Mesa de Control — periodo y filtros', () => {
    it('moves the anchor by day, week and month', () => {
        expect(shiftAnchor('2026-11-30', 'day', 1)).toBe('2026-12-01');
        expect(shiftAnchor('2026-11-24', 'week', -1)).toBe('2026-11-17');
        expect(shiftAnchor('2026-03-31', 'month', -1)).toBe('2026-02-28');
        expect(rangeDays('2026-01-01', '2026-12-31')).toBe(365);
    });

    it('builds the query without empties and only the dates of its period', () => {
        expect(
            toSearch({
                period: 'week',
                date: '2026-11-24',
                from: '2026-01-01',
                branch: '',
            }),
        ).toBe('period=week&date=2026-11-24');
        expect(
            toSearch(
                {
                    period: 'range',
                    date: '2026-11-24',
                    from: '2026-11-01',
                    to: '2026-11-15',
                    analyst: 12,
                },
                { metric: 'day:2026-11-03', cursor: null },
            ),
        ).toBe(
            'period=range&from=2026-11-01&to=2026-11-15&analyst=12&metric=day%3A2026-11-03',
        );
        expect(
            activeFilterCount({
                period: 'day',
                branch: 'TULANCINGO',
                outcome: 'approved',
            }),
        ).toBe(2);
    });

    it('points the one-page sheet downloads to the export routes with the same filters', () => {
        const q = {
            period: 'week' as const,
            date: '2026-11-24',
            analyst: 12,
            branch: 'TULANCINGO',
        };

        expect(sheetUrl({ kind: 'team' }, 'pdf', q)).toBe(
            '/mesa-de-control/exportar/tablero/equipo/pdf?period=week&date=2026-11-24&analyst=12&branch=TULANCINGO',
        );
        expect(sheetUrl({ kind: 'pareto' }, 'png', q)).toBe(
            '/mesa-de-control/exportar/tablero/pareto/png?period=week&date=2026-11-24&analyst=12&branch=TULANCINGO',
        );
        // El tablero individual ya es de una analista: no repite el filtro.
        expect(sheetUrl({ kind: 'analyst', id: 15 }, 'html', q)).toBe(
            '/mesa-de-control/exportar/tablero/analistas/15/html?period=week&date=2026-11-24&branch=TULANCINGO',
        );
    });
});
