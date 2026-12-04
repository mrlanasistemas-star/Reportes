<script setup lang="ts">
/**
 * ParetoChart — diagrama de Pareto clásico y reutilizable: barras de mayor a
 * menor (grupo que alcanza el 80 % en verde corporativo, resto en azul), línea
 * de participación acumulada en el eje derecho (0–100 %), referencia
 * horizontal en el 80 % y marca vertical en la categoría del corte. Tooltip con
 * valor, participación y acumulado.
 *
 * Recibe el contrato `Pareto` (App\Support\Pareto\ParetoCalculator de Reportes
 * y de Chat Manager), así sirve para sucursales, gestores o analistas.
 *
 * Props:
 * - pareto: resultado del cálculo (solo se grafican los positivos).
 * - unit: 'money' | 'count' (formato de valores y del eje).
 * - seriesName: nombre de la serie de barras (p. ej. «EBITDA»).
 * - clickable: emite `select` con la clave al hacer clic en una barra.
 * - height: alto en px (por defecto 340).
 * - hint: ayuda corta a la derecha de la leyenda (p. ej. «Clic en una barra…»).
 *
 * Expone `toPng(header)` → data URL del PNG con encabezado de contexto.
 */
import { computed, defineAsyncComponent, ref } from 'vue';
import {
    readChartTokens,
    themedChartOptions,
    useChartDarkMode,
} from '@/lib/chart-theme';
import {
    buildParetoChartOptions,
    buildParetoSeries,
    composeChartPdf,
    composeChartPng,
} from '@/lib/pareto';
import type { ChartComposeTheme, ParetoChartColors } from '@/lib/pareto';
import type { Pareto, ParetoUnit } from '@/types/pareto';

const props = withDefaults(
    defineProps<{
        pareto: Pareto;
        unit: ParetoUnit;
        seriesName: string;
        clickable?: boolean;
        height?: number;
        threshold?: number;
        hint?: string | null;
    }>(),
    { clickable: false, height: 340, threshold: 80, hint: null },
);

const emit = defineEmits<{ select: [key: string] }>();

/** vue3-apexcharts bajo demanda (la librería solo se descarga al montarse). */
const VueApexCharts = defineAsyncComponent(() => import('vue3-apexcharts'));

const isDark = useChartDarkMode();
const chartRef = ref<{
    dataURI: (o?: { scale?: number }) => Promise<{ imgURI: string }>;
} | null>(null);

const colors = computed<ParetoChartColors>(() => {
    // Paleta Mr. Lana, la misma del Pareto de Mesa de Control: grupo en lima,
    // resto en cian, acumulado en teal y referencias en rojo.
    const dark = isDark.value;

    return {
        group: '#8fd147',
        rest: '#6fd0e2',
        line: dark ? '#7fd3e3' : '#1f6170',
        reference: dark ? '#e06a6a' : '#b03a3a',
        referenceText: dark ? '#e06a6a' : '#b03a3a',
        band: 'rgba(143, 209, 71, 0.12)',
        markerFill: readChartTokens(dark).surface,
    };
});

const options = computed(() =>
    themedChartOptions(
        buildParetoChartOptions({
            pareto: props.pareto,
            unit: props.unit,
            seriesName: props.seriesName,
            colors: colors.value,
            threshold: props.threshold,
            onSelect: props.clickable
                ? (i) => {
                      const item = props.pareto.items[i];

                      if (item) {
                          emit('select', item.key);
                      }
                  }
                : undefined,
        }),
        isDark.value,
        'line',
    ),
);

const series = computed(() =>
    buildParetoSeries(props.pareto, props.seriesName, colors.value),
);

/** Leyenda propia (la de ApexCharts no distingue grupo y resto). */
const legend = computed(() => [
    { label: `Grupo del ${props.threshold} %`, color: colors.value.group },
    { label: 'Resto', color: colors.value.rest },
]);

type Header = { title: string; lines: string[] };

/** Captura la gráfica y arma el tema para componer PNG/PDF (misma fuente). */
async function capture(): Promise<{
    uri: string;
    theme: ChartComposeTheme;
} | null> {
    if (!chartRef.value) {
        return null;
    }

    const { imgURI } = await chartRef.value.dataURI({ scale: 2 });
    const css = window.getComputedStyle(document.documentElement);
    const read = (name: string, fb: string) =>
        css.getPropertyValue(name).trim() || fb;

    return {
        uri: imgURI,
        theme: {
            background: read('--card', '#ffffff'),
            foreground: read('--foreground', '#0f172a'),
            muted: read('--muted-foreground', '#5b6577'),
            accent: read('--primary', colors.value.group),
            border: read('--border', '#e2e8f0'),
        },
    };
}

async function toPng(header: Header): Promise<string | null> {
    const cap = await capture();

    return cap ? composeChartPng(cap.uri, header, cap.theme) : null;
}

async function toPdf(header: Header): Promise<Blob | null> {
    const cap = await capture();

    return cap ? composeChartPdf(cap.uri, header, cap.theme) : null;
}

defineExpose({ toPng, toPdf });
</script>

<template>
    <figure class="m-0">
        <figcaption
            class="mb-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
        >
            <span
                v-for="l in legend"
                :key="l.label"
                class="inline-flex items-center gap-1.5"
            >
                <span
                    class="size-2.5 rounded-[3px]"
                    :style="{ background: l.color }"
                    aria-hidden="true"
                />{{ l.label }}
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span
                    class="h-0.5 w-3.5 rounded-full"
                    :style="{ background: colors.line }"
                    aria-hidden="true"
                />% acumulado
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span
                    class="w-3.5 border-t-2 border-dashed"
                    :style="{ borderColor: colors.reference }"
                    aria-hidden="true"
                />Referencia {{ threshold }} % y corte
            </span>
            <span v-if="hint" class="ml-auto hidden sm:inline">{{ hint }}</span>
        </figcaption>
        <div
            :class="['pareto-chart -mx-2', clickable ? 'is-clickable' : '']"
            :style="{ minHeight: `${height}px` }"
        >
            <VueApexCharts
                :key="isDark ? 'oscuro' : 'claro'"
                ref="chartRef"
                type="line"
                :height="height"
                :options="options"
                :series="series"
            />
        </div>
    </figure>
</template>

<style scoped>
.pareto-chart.is-clickable :deep(.apexcharts-bar-area) {
    cursor: pointer;
}
</style>
