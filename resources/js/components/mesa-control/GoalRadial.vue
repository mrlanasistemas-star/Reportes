<script setup lang="ts">
/**
 * GoalRadial — avance del periodo contra la meta en un indicador circular:
 * cumplimiento al centro y, debajo, procesadas de la meta y la brecha
 * (positiva = excedente, negativa = faltante). El anillo se dibuja al
 * aparecer (CHART_ANIMATIONS) y respeta el movimiento reducido.
 */
import { computed } from 'vue';
import AsyncApexChart from '@/components/charts/AsyncApexChart.vue';
import {
    CHART_FONT_FAMILY,
    chartColors,
    themedChartOptions,
    useChartDarkMode,
} from '@/lib/chart-theme';
import {
    complianceTone,
    count,
    metricText,
    signed,
    toneText,
} from '@/lib/mesaControl';
import type { McGoal } from '@/types/mesaControl';

const props = defineProps<{
    goal: McGoal;
    /** Texto bajo la cifra central («Avance de la semana», «Avance del equipo»). */
    caption: string;
}>();

const isDark = useChartDarkMode();
const compliance = computed(() => props.goal.compliance.value);
const tone = computed(() => complianceTone(compliance.value));

/** «Brecha −7 solicitudes (faltante)», «Brecha +1 solicitud (excedente)», «En meta exacta». */
const gapText = computed(() => {
    const gap = props.goal.gap;

    if (gap === null) {
        return 'Sin meta en el periodo';
    }

    if (gap === 0) {
        return 'Brecha 0: meta exacta';
    }

    const noun = Math.abs(gap) === 1 ? 'solicitud' : 'solicitudes';

    return `Brecha ${signed(gap)} ${noun} (${gap > 0 ? 'excedente' : 'faltante'})`;
});

const options = computed(() =>
    themedChartOptions(
        {
            chart: { type: 'radialBar', sparkline: { enabled: true } },
            colors: [
                tone.value === 'success'
                    ? chartColors.green
                    : tone.value === 'danger'
                      ? chartColors.red
                      : chartColors.gray,
            ],
            plotOptions: {
                radialBar: {
                    startAngle: -135,
                    endAngle: 135,
                    hollow: { size: '64%' },
                    track: { background: '#eef2f7', strokeWidth: '100%' },
                    dataLabels: {
                        name: {
                            show: true,
                            offsetY: 26,
                            fontSize: '12px',
                            fontFamily: CHART_FONT_FAMILY,
                            color: '#64748b',
                        },
                        value: {
                            show: true,
                            offsetY: -14,
                            fontSize: '26px',
                            fontWeight: 600,
                            fontFamily: CHART_FONT_FAMILY,
                            formatter: () =>
                                metricText(props.goal.compliance, 'percent'),
                        },
                    },
                },
            },
            stroke: { lineCap: 'round' },
            labels: [props.caption],
        },
        isDark.value,
        'radialBar',
    ),
);

const series = computed(() => [
    Math.min(100, Math.max(0, compliance.value ?? 0)),
]);
</script>

<template>
    <figure class="flex flex-col items-center">
        <div class="w-full max-w-[15rem]">
            <AsyncApexChart
                type="radialBar"
                :height="230"
                :options="options"
                :series="series"
            />
        </div>
        <figcaption class="-mt-3 text-center">
            <p class="text-sm text-foreground tabular-nums">
                <span class="font-semibold">{{ count(goal.processed) }}</span>
                de {{ count(goal.goal) }} de meta
            </p>
            <p class="mt-0.5 text-xs tabular-nums" :class="toneText[tone]">
                {{ gapText }}
            </p>
        </figcaption>
    </figure>
</template>
