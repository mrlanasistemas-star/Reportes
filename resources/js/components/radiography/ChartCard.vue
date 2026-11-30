<script setup lang="ts">
/**
 * ChartCard — tarjeta con título y una gráfica de ApexCharts adaptada al tema.
 *
 * Se usa en el Dashboard, Reportes mensuales (Preview y ComparativePreview) y
 * en las pestañas de la radiografía. Muestra "Cargando…" o "Sin datos
 * disponibles para este periodo." cuando corresponde.
 *
 * Props:
 * - title / subtitle: encabezado de la tarjeta.
 * - type: tipo de gráfica (bar por defecto, donut, line, area, radialBar).
 * - height: alto en px (260 por defecto).
 * - series / options: datos y configuración de ApexCharts.
 * - loading: muestra el indicador de carga en lugar de la gráfica.
 */
import { computed } from 'vue';
import AsyncApexChart from '@/components/charts/AsyncApexChart.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { themedChartOptions, useChartDarkMode } from '@/lib/chart-theme';

const props = defineProps<{
    title: string;
    subtitle?: string;
    type?: 'bar' | 'donut' | 'line' | 'area' | 'radialBar';
    height?: number;
    series: any[];
    options: Record<string, any>;
    loading?: boolean;
}>();

/**
 * true si no hay series o si la suma de valores absolutos es 0 (soporta series
 * de donut —números— y de barras/líneas —{ name, data }—).
 */
const isEmpty = computed(() => {
    if (!props.series || props.series.length === 0) {
        return true;
    }

    const total = props.series.reduce((sum: number, s: any) => {
        // Donut/pie: la serie es number[]; cada elemento ES el valor
        if (typeof s === 'number') {
            return sum + Math.abs(s);
        }

        // Barras/líneas: la serie es [{ name, data: number[] }]
        const data = Array.isArray(s) ? s : (s?.data ?? []);

        return (
            sum +
            (data as number[]).reduce(
                (a: number, b: number) => a + Math.abs(Number(b) || 0),
                0,
            )
        );
    }, 0);

    return total === 0;
});

// ApexCharts no sigue el .dark de Tailwind solo: themedChartOptions() (única
// puerta, lib/chart-theme.ts) traduce los tokens del tema a colores explícitos
// por encima de lo que mande la página, sin tocar los colores de marca de cada
// serie. Reacciona al cambio de tema sin recargar.
/** true cuando la interfaz está en modo oscuro. */
const isDark = useChartDarkMode();
/** Opciones de la gráfica con los colores del tema aplicados. */
const themedOptions = computed(() =>
    themedChartOptions(props.options, isDark.value, props.type),
);
</script>

<template>
    <section class="app-section flex flex-col text-card-foreground">
        <header class="px-5 pt-4 pb-1">
            <h3 class="app-section-title">{{ title }}</h3>
            <p v-if="subtitle" class="mt-0.5 text-xs text-muted-foreground">
                {{ subtitle }}
            </p>
        </header>
        <div class="px-3 pb-3">
            <div
                v-if="loading"
                class="flex items-end gap-3 px-2 pt-4 pb-2"
                :style="{ height: (height ?? 260) + 'px' }"
                role="status"
                aria-label="Cargando gráfica"
            >
                <Skeleton
                    v-for="h in [55, 80, 40, 70, 30, 60]"
                    :key="h"
                    class="flex-1 rounded-sm"
                    :style="{ height: h + '%' }"
                />
            </div>
            <div
                v-else-if="isEmpty"
                class="flex items-center justify-center px-4 text-center text-[13px] text-muted-foreground"
                :style="{ height: (height ?? 260) + 'px' }"
            >
                Sin datos disponibles para este periodo.
            </div>
            <AsyncApexChart
                v-else
                :type="type ?? 'bar'"
                :height="height ?? 260"
                :options="themedOptions"
                :series="series"
            />
        </div>
    </section>
</template>
