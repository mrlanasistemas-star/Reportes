<script setup lang="ts">
/**
 * ParetoBlock — Pareto de solicitudes procesadas por analista, tal como lo
 * calcula Chat Manager (mismo método y contrato que el módulo «Análisis de
 * Pareto»): barras de mayor a menor (grupo del corte en verde, resto en azul),
 * curva del acumulado en el eje derecho (0–100 %), referencia del 80 % y la
 * categoría de corte resaltada sobre la curva; debajo, la lectura automática y
 * el resumen grupo / resto.
 *
 * Nota: el contrato es el mismo de `components/pareto/ParetoChart.vue`; cuando
 * esa gráfica compartida dibuje bien series de conteo, basta con usarla aquí.
 */
import { computed } from 'vue';
import AsyncApexChart from '@/components/charts/AsyncApexChart.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import {
    chartColors,
    themedChartOptions,
    useChartDarkMode,
} from '@/lib/chart-theme';
import { count, pct, pctShort } from '@/lib/mesaControl';
import type { McPareto } from '@/types/mesaControl';

const props = defineProps<{ pareto: McPareto }>();

const isDark = useChartDarkMode();

/** «Ana Martínez» → «Ana M.» para que las etiquetas del eje no se encimen. */
function shortName(label: string): string {
    const [first, second] = label.trim().split(/\s+/);

    return second ? `${first} ${second[0]}.` : (first ?? label);
}

const series = computed(() => [
    {
        name: 'Solicitudes procesadas',
        type: 'column',
        data: props.pareto.items.map((i) => i.value),
    },
    {
        name: 'Acumulado',
        type: 'line',
        data: props.pareto.items.map((i) => Number(i.cumulative.toFixed(2))),
    },
]);

const options = computed(() => {
    const list = props.pareto.items;
    const cut = props.pareto.cut_position;
    const line = isDark.value ? '#cbd5e1' : '#334155';
    const esc = (s: string) =>
        s.replace(/[&<>"]/g, (c) => `&#${c.charCodeAt(0)};`);

    return themedChartOptions(
        {
            chart: { type: 'line', toolbar: { show: false } },
            dataLabels: { enabled: false },
            plotOptions: {
                bar: {
                    columnWidth: '58%',
                    borderRadius: 3,
                    borderRadiusApplication: 'end',
                },
            },
            colors: [
                ({
                    dataPointIndex,
                    seriesIndex,
                }: {
                    dataPointIndex: number;
                    seriesIndex: number;
                }) =>
                    seriesIndex === 1
                        ? line
                        : list[dataPointIndex]?.in_group
                          ? chartColors.teal
                          : chartColors.blue,
                line,
            ],
            stroke: { width: [0, 2.5], curve: 'straight' },
            markers: {
                size: [0, 4],
                discrete: cut
                    ? [
                          {
                              seriesIndex: 1,
                              dataPointIndex: cut - 1,
                              fillColor: chartColors.amber,
                              strokeColor: '#ffffff',
                              size: 7,
                          },
                      ]
                    : [],
            },
            legend: { show: false },
            xaxis: {
                categories: list.map((i) => shortName(i.label)),
                axisTicks: { show: false },
                labels: { rotate: -30, style: { fontSize: '11px' } },
            },
            yaxis: [
                {
                    labels: { formatter: (v: number) => count(Math.round(v)) },
                },
                {
                    opposite: true,
                    min: 0,
                    max: 100,
                    tickAmount: 5,
                    labels: { formatter: (v: number) => `${Math.round(v)}%` },
                },
            ],
            annotations: {
                yaxis: [
                    {
                        y: 80,
                        yAxisIndex: 1,
                        borderColor: chartColors.amber,
                        strokeDashArray: 4,
                        label: {
                            text: '80 %',
                            borderWidth: 0,
                            style: {
                                background: 'transparent',
                                color: chartColors.amber,
                                fontSize: '10.5px',
                                fontWeight: 600,
                            },
                        },
                    },
                ],
            },
            tooltip: {
                shared: true,
                intersect: false,
                custom: ({ dataPointIndex }: { dataPointIndex: number }) => {
                    const i = list[dataPointIndex];

                    return i
                        ? `<div class="px-3 py-2 text-xs"><p class="font-semibold">${esc(i.label)}</p><p>${count(i.value)} solicitudes · ${pct(i.share)} del total</p><p>Acumulado: ${pct(i.cumulative)}${i.in_group ? ' · dentro del 80 %' : ''}</p></div>`
                        : '';
                },
            },
        },
        isDark.value,
        'line',
    );
});
</script>

<template>
    <div>
        <p
            v-if="pareto.no_base"
            class="py-10 text-center text-sm text-muted-foreground"
        >
            Sin base para calcular la concentración: no hay solicitudes
            procesadas en el periodo.
        </p>
        <template v-else>
            <div
                class="mb-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
                aria-hidden="true"
            >
                <span class="inline-flex items-center gap-1.5"
                    ><span class="size-2 rounded-sm bg-chart-1" /> Grupo del 80
                    %</span
                >
                <span class="inline-flex items-center gap-1.5"
                    ><span class="size-2 rounded-sm bg-chart-2" /> Resto</span
                >
                <span class="inline-flex items-center gap-1.5"
                    ><span class="h-0.5 w-3 bg-foreground/70" /> %
                    acumulado</span
                >
                <span class="inline-flex items-center gap-1.5"
                    ><span class="size-2 rounded-full bg-warning" /> Corte</span
                >
            </div>
            <AsyncApexChart
                :key="isDark ? 'dark' : 'light'"
                type="line"
                :height="300"
                :options="options"
                :series="series"
                role="img"
                :aria-label="pareto.reading"
            />
            <p class="mt-3 text-sm text-foreground">
                {{ pareto.reading }}
                <InfoTip
                    text="Muestra concentración de carga, no un ranking: revisa también horas, SLA y FPY. El grupo es el menor número de analistas que llega al 80 % del total."
                    label="Cómo leer el Pareto"
                />
            </p>
            <dl
                class="mt-3 grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border bg-border text-xs"
            >
                <div class="bg-card px-3 py-2.5">
                    <dt class="flex items-center gap-1.5 text-muted-foreground">
                        <span
                            class="size-2 rounded-sm bg-chart-1"
                            aria-hidden="true"
                        />
                        Grupo del 80 %
                    </dt>
                    <dd class="mt-0.5 font-medium text-foreground tabular-nums">
                        {{ pareto.group.count }}
                        {{
                            pareto.group.count === 1 ? 'analista' : 'analistas'
                        }}
                        ({{ pctShort(pareto.group.categories_pct) }}) ·
                        {{ count(pareto.group.value) }} solicitudes ({{
                            pctShort(pareto.group.value_pct)
                        }})
                    </dd>
                </div>
                <div class="bg-card px-3 py-2.5">
                    <dt class="flex items-center gap-1.5 text-muted-foreground">
                        <span
                            class="size-2 rounded-sm bg-chart-2"
                            aria-hidden="true"
                        />
                        Resto
                    </dt>
                    <dd class="mt-0.5 font-medium text-foreground tabular-nums">
                        {{ pareto.rest.count }}
                        {{ pareto.rest.count === 1 ? 'analista' : 'analistas' }}
                        ({{ pctShort(pareto.rest.categories_pct) }}) ·
                        {{ count(pareto.rest.value) }} solicitudes ({{
                            pctShort(pareto.rest.value_pct)
                        }})
                    </dd>
                </div>
            </dl>
        </template>
    </div>
</template>
