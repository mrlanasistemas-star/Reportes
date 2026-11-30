<script setup lang="ts">
/**
 * DailyGoalChart — cumplimiento de la meta diaria: por cada día laborado, las
 * solicitudes procesadas (verde si llegó a la meta, rojo si no) junto a la
 * meta, con el porcentaje de cumplimiento debajo de cada día. Al hacer clic en
 * un día se abre el detalle de sus solicitudes. Las columnas crecen una tras
 * otra al aparecer (CHART_ANIMATIONS; sin movimiento con reduced-motion).
 */
import { computed } from 'vue';
import AsyncApexChart from '@/components/charts/AsyncApexChart.vue';
import { useDrill } from '@/composables/useMesaControl';
import {
    chartColors,
    themedChartOptions,
    useChartDarkMode,
} from '@/lib/chart-theme';
import { count, metricText, shortDate } from '@/lib/mesaControl';
import type { McDayRow } from '@/types/mesaControl';

const props = defineProps<{ days: McDayRow[] }>();

const isDark = useChartDarkMode();
const drill = useDrill();

/** Solo días laborados (o con producción aunque no tuvieran meta). */
const shown = computed(() =>
    props.days.filter((d) => d.worked || d.processed > 0),
);

const series = computed(() => [
    { name: 'Procesadas', data: shown.value.map((d) => d.processed) },
    { name: 'Meta', data: shown.value.map((d) => d.goal) },
]);

const options = computed(() => {
    const days = shown.value;

    return themedChartOptions(
        {
            chart: {
                type: 'bar',
                toolbar: { show: false },
                events: {
                    dataPointSelection: (
                        _e: unknown,
                        _ctx: unknown,
                        cfg: { dataPointIndex: number },
                    ) => {
                        const d = days[cfg.dataPointIndex];

                        if (d && d.processed > 0) {
                            drill?.({
                                metric: `day:${d.date}`,
                                title: `Procesadas el ${d.label}`,
                            });
                        }
                    },
                },
            },
            plotOptions: {
                bar: {
                    columnWidth: days.length > 10 ? '72%' : '58%',
                    borderRadius: 3,
                    borderRadiusApplication: 'end',
                },
            },
            colors: [
                ({ dataPointIndex }: { dataPointIndex: number }) => {
                    const v = days[dataPointIndex]?.compliance.value;

                    return v === null || v === undefined
                        ? chartColors.gray
                        : v >= 100
                          ? chartColors.green
                          : chartColors.red;
                },
                '#cbd5e1',
            ],
            dataLabels: { enabled: false },
            states: { active: { filter: { type: 'none' } } },
            legend: { show: false },
            grid: { strokeDashArray: 0, xaxis: { lines: { show: false } } },
            xaxis: {
                categories: days.map((d) => [
                    d.label,
                    metricText(d.compliance, 'percent'),
                ]),
                axisTicks: { show: false },
                labels: {
                    rotate: 0,
                    hideOverlappingLabels: true,
                    style: { fontSize: '11px' },
                },
            },
            yaxis: {
                labels: { formatter: (v: number) => count(Math.round(v)) },
            },
            tooltip: {
                shared: true,
                intersect: false,
                x: {
                    formatter: (_v: unknown, o: { dataPointIndex: number }) => {
                        const d = days[o.dataPointIndex];

                        return d
                            ? `${shortDate(d.date)} · ${metricText(d.compliance, 'percent')} de la meta`
                            : '';
                    },
                },
                y: { formatter: (v: number) => count(v) },
            },
        },
        isDark.value,
        'bar',
    );
});
</script>

<template>
    <div>
        <div
            class="mb-1 flex items-center gap-4 text-xs text-muted-foreground"
            aria-hidden="true"
        >
            <span class="inline-flex items-center gap-1.5"
                ><span class="size-2 rounded-sm bg-success" /> En meta</span
            >
            <span class="inline-flex items-center gap-1.5"
                ><span class="size-2 rounded-sm bg-danger" /> Debajo de la
                meta</span
            >
            <span class="inline-flex items-center gap-1.5"
                ><span class="size-2 rounded-sm bg-muted-foreground/30" />
                Meta</span
            >
        </div>
        <AsyncApexChart
            v-if="shown.length"
            type="bar"
            :height="260"
            :options="options"
            :series="series"
        />
        <p v-else class="py-10 text-center text-sm text-muted-foreground">
            No hubo días laborados en este periodo.
        </p>
    </div>
</template>
