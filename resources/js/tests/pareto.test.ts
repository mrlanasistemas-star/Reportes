import { describe, expect, it } from 'vitest';
import {
    buildParetoChartOptions,
    buildParetoSeries,
    formatParetoValue,
    formatShare,
    shortLabel,
} from '../lib/pareto';
import type { Pareto } from '../types/pareto';

// Gráfica del Análisis de Pareto: barras del grupo en verde y resto en azul,
// línea acumulada en el eje derecho 0–100 %, referencia del 80 % y marca del corte.

const pareto: Pareto = {
    no_base: false,
    total: 1000,
    items: [
        {
            key: 'A',
            label: 'TULA',
            value: 450,
            share: 45,
            cumulative: 45,
            in_group: true,
            position: 1,
        },
        {
            key: 'B',
            label: 'ORIZABA',
            value: 350,
            share: 35,
            cumulative: 80,
            in_group: true,
            position: 2,
        },
        {
            key: 'C',
            label: 'CORDOBA',
            value: 200,
            share: 20,
            cumulative: 100,
            in_group: false,
            position: 3,
        },
    ],
    cut_position: 2,
    group: { count: 2, categories_pct: 66.6667, value: 800, value_pct: 80 },
    rest: { count: 1, categories_pct: 33.3333, value: 200, value_pct: 20 },
    reading: '2 de 3 sucursales (66.67%) concentran el 80% del EBITDA positivo',
    losses: [],
    reconciliation: { positive: 1000, negative: 0, net: 1000, zero_count: 0 },
};

const colors = {
    group: '#106A59',
    rest: '#5B9BD5',
    line: '#334155',
    reference: '#D97706',
    referenceText: '#334155',
};

describe('buildParetoSeries', () => {
    it('colorea cada barra según pertenezca al grupo del 80 %', () => {
        const [bars, line] = buildParetoSeries(pareto, 'EBITDA', colors);

        expect(bars.type).toBe('column');
        expect(
            bars.data.map((d: { fillColor: string }) => d.fillColor),
        ).toEqual(['#106A59', '#106A59', '#5B9BD5']);
        expect(line.type).toBe('line');
        expect(line.data.map((d: { y: number }) => d.y)).toEqual([45, 80, 100]);
    });
});

describe('buildParetoChartOptions', () => {
    const o = buildParetoChartOptions({
        pareto,
        unit: 'money',
        seriesName: 'EBITDA',
        colors,
    });

    it('eje derecho de 0 a 100 % para el acumulado', () => {
        expect(o.yaxis[1]).toMatchObject({ opposite: true, min: 0, max: 100 });
        expect(o.yaxis[1].labels.formatter(80)).toBe('80 %');
    });

    it('referencia horizontal en el 80 % y vertical en la categoría del corte', () => {
        expect(o.annotations.yaxis[0]).toMatchObject({ y: 80, yAxisIndex: 1 });
        expect(o.annotations.xaxis[0].x).toBe('ORIZABA');
        expect(shortLabel('MARGARITA JAZMIN NOLASCO')).toBe('MARGARITA JAZMI…');
    });

    it('tooltip con valor, participación y acumulado', () => {
        const y = o.tooltip.y.formatter;

        expect(y(450, { seriesIndex: 0, dataPointIndex: 0 })).toBe(
            `${formatParetoValue('money', 450)} · 45 %`,
        );
        expect(y(80, { seriesIndex: 1, dataPointIndex: 1 })).toBe('80 %');
        expect(o.tooltip.x.formatter(null, { dataPointIndex: 2 })).toBe(
            '3. CORDOBA',
        );
    });

    it('sin corte no dibuja la marca vertical', () => {
        const none = buildParetoChartOptions({
            pareto: { ...pareto, cut_position: null },
            unit: 'count',
            seriesName: 'Clientes',
            colors,
        });

        expect(none.annotations.xaxis).toEqual([]);
    });

    it('emite la posición de la barra al hacer clic', () => {
        const picked: number[] = [];
        const clickable = buildParetoChartOptions({
            pareto,
            unit: 'money',
            seriesName: 'EBITDA',
            colors,
            onSelect: (i) => picked.push(i),
        });

        clickable.chart.events.dataPointSelection(null, null, {
            dataPointIndex: 1,
        });
        expect(picked).toEqual([1]);
    });
});

describe('formatShare', () => {
    it('muestra dos decimales como máximo sin redondear el dato de origen', () => {
        expect(formatShare(20)).toBe('20 %');
        expect(formatShare(88.888888)).toBe('88.89 %');
        expect(formatShare(79.99999)).toBe('80 %');
    });
});
