<script setup lang="ts">
/**
 * OkrComplianceDonut — sección "Cumplimiento general" del tablero OKR: donut
 * + leyenda propia (color · etiqueta · conteo · porcentaje) + total. Los 4
 * grupos son el semáforo YA existente, nunca una clasificación nueva (ver
 * DashboardController::complianceBreakdown()). Se usa en pages/Okr/Dashboard.
 *
 * Colores: los tokens semánticos del tema (success / info / warning /
 * danger), los mismos que las insignias del semáforo, leídos del documento
 * para que sigan al modo claro/oscuro.
 *
 * Props:
 * - breakdown: total de OKR y conteo/porcentaje por grupo (cumplidos, en
 *   trayectoria, en riesgo, no cumplidos).
 * - avgCompliance: % de cumplimiento promedio que se muestra al centro.
 */
import { PieChart } from 'lucide-vue-next';
import { computed } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AsyncApexChart from '@/components/charts/AsyncApexChart.vue';
import { themedChartOptions, useChartDarkMode } from '@/lib/chart-theme';

const props = defineProps<{
    breakdown: {
        total: number;
        completed: number;
        completed_pct: number;
        on_track: number;
        on_track_pct: number;
        at_risk: number;
        at_risk_pct: number;
        off_track: number;
        off_track_pct: number;
    };
    /** % de cumplimiento promedio real (DashboardController::index() → cards.avg_compliance) — nunca inventado aquí. */
    avgCompliance: number;
}>();

const isDark = useChartDarkMode();

/** Tokens del semáforo y su respaldo (claro / oscuro) si no hay DOM. */
const TOKENS: [string, string, string][] = [
    ['--success', '#047857', '#34d399'],
    ['--info', '#1d4ed8', '#60a5fa'],
    ['--warning', '#b45309', '#fbbf24'],
    ['--danger', '#be123c', '#fb7185'],
];

/** Colores de los grupos (cumplidos, en trayectoria, en riesgo, no cumplidos) desde el tema. */
const colors = computed(() => {
    const dark = isDark.value;
    const css =
        typeof window !== 'undefined'
            ? window.getComputedStyle(document.documentElement)
            : null;

    return TOKENS.map(
        ([name, light, darkFb]) =>
            css?.getPropertyValue(name).trim() || (dark ? darkFb : light),
    );
});

/** Datos del donut: número de OKR por grupo. */
const series = computed(() => [
    props.breakdown.completed,
    props.breakdown.on_track,
    props.breakdown.at_risk,
    props.breakdown.off_track,
]);

/** Opciones de ApexCharts (sin leyenda nativa; total al centro = cumplimiento promedio). */
const options = computed(() => ({
    chart: { toolbar: { show: false } },
    labels: ['Cumplidos', 'En trayectoria', 'En riesgo', 'No cumplidos'],
    colors: colors.value,
    legend: { show: false },
    dataLabels: { enabled: false },
    stroke: { width: 0 },
    plotOptions: {
        pie: {
            donut: {
                size: '74%',
                labels: {
                    show: true,
                    value: { formatter: () => `${props.avgCompliance}%` },
                    total: {
                        show: true,
                        label: 'Cumplimiento',
                        formatter: () => `${props.avgCompliance}%`,
                    },
                },
            },
        },
    },
    tooltip: { y: { formatter: (v: number) => `${v} OKR` } },
}));

/** Leyenda propia: etiqueta, conteo, porcentaje y color de cada grupo. */
const legend = computed(() => [
    {
        label: 'Cumplidos',
        count: props.breakdown.completed,
        pct: props.breakdown.completed_pct,
        color: colors.value[0],
    },
    {
        label: 'En trayectoria',
        count: props.breakdown.on_track,
        pct: props.breakdown.on_track_pct,
        color: colors.value[1],
    },
    {
        label: 'En riesgo',
        count: props.breakdown.at_risk,
        pct: props.breakdown.at_risk_pct,
        color: colors.value[2],
    },
    {
        label: 'No cumplidos',
        count: props.breakdown.off_track,
        pct: props.breakdown.off_track_pct,
        color: colors.value[3],
    },
]);

/** Opciones del gráfico ajustadas al tema actual. */
const themedOptions = computed(() =>
    themedChartOptions(
        options.value as Record<string, any>,
        isDark.value,
        'donut',
    ),
);
</script>

<template>
    <AppSectionCard title="Cumplimiento general">
        <template #actions>
            <span class="text-xs text-muted-foreground tabular-nums"
                >{{ breakdown.total }} OKR activos</span
            >
        </template>

        <div
            v-if="breakdown.total > 0"
            class="flex flex-col items-center gap-5 sm:flex-row xl:flex-col 2xl:flex-row"
        >
            <div class="w-40 shrink-0">
                <AsyncApexChart
                    type="donut"
                    :height="160"
                    :options="themedOptions"
                    :series="series"
                />
            </div>
            <ul class="w-full min-w-0 flex-1 space-y-2">
                <li
                    v-for="item in legend"
                    :key="item.label"
                    class="flex items-center justify-between gap-3 text-sm"
                >
                    <span class="flex min-w-0 items-center gap-2">
                        <span
                            class="size-2 shrink-0 rounded-full"
                            :style="{ backgroundColor: item.color }"
                            aria-hidden="true"
                        />
                        <span class="truncate text-muted-foreground">{{
                            item.label
                        }}</span>
                    </span>
                    <span class="shrink-0 tabular-nums">
                        <span class="text-xs text-muted-foreground">{{
                            item.count
                        }}</span>
                        <span
                            class="ml-2 inline-block w-11 text-right font-medium text-foreground"
                            >{{ item.pct }}%</span
                        >
                    </span>
                </li>
            </ul>
        </div>
        <AppEmptyState
            v-else
            bare
            title="Sin OKR activos en este alcance."
            message="Cuando actives un OKR, aquí verás cómo se reparte su cumplimiento."
        >
            <template #icon><PieChart /></template>
        </AppEmptyState>
    </AppSectionCard>
</template>
