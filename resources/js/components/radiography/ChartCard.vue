<script setup lang="ts">
/**
 * ChartCard — panel con título y una gráfica de ApexCharts adaptada al tema.
 *
 * Se usa en Reportes mensuales (Preview y ComparativePreview) y en las
 * pestañas de la radiografía. Muestra un esqueleto mientras carga y "Sin datos
 * disponibles para este periodo." cuando la serie está vacía.
 *
 * Movimiento (DESIGN.md §10): la gráfica se monta cuando el panel entra en
 * pantalla, así se «dibuja» a la vista del usuario y no fuera de ella; hasta
 * entonces ocupa su alto con un esqueleto (sin saltos de diseño). Con
 * movimiento reducido o sin IntersectionObserver se monta de inmediato.
 *
 * Props:
 * - title / subtitle: encabezado del panel.
 * - type: tipo de gráfica (bar por defecto, donut, line, area, radialBar).
 * - height: alto en px (260 por defecto).
 * - series / options: datos y configuración de ApexCharts.
 * - loading: muestra el esqueleto en lugar de la gráfica.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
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
/**
 * Opciones con el tema aplicado. La entrada se alarga a 600 ms para que la
 * gráfica se vea dibujarse al aparecer; el cambio de datos (filtro) conserva
 * la transición corta de CHART_ANIMATIONS.
 */
const themedOptions = computed(() => {
    const themed = themedChartOptions(props.options, isDark.value, props.type);
    const animations = themed.chart?.animations;

    if (!animations || animations.enabled === false) {
        return themed;
    }

    return {
        ...themed,
        chart: {
            ...themed.chart,
            animations: { ...animations, speed: 600 },
        },
    };
});

const chartHeight = computed(() => props.height ?? 260);

/** Panel raíz (se observa para montar la gráfica al entrar en pantalla). */
const root = ref<HTMLElement | null>(null);
/** true desde que el panel se vio por primera vez. */
const inView = ref(false);
let observer: IntersectionObserver | null = null;

onMounted(() => {
    const reduce = window.matchMedia?.(
        '(prefers-reduced-motion: reduce)',
    ).matches;

    if (reduce || !('IntersectionObserver' in window) || !root.value) {
        inView.value = true;

        return;
    }

    observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((e) => e.isIntersecting)) {
                inView.value = true;
                observer?.disconnect();
                observer = null;
            }
        },
        { rootMargin: '0px 0px -8% 0px', threshold: 0.01 },
    );
    observer.observe(root.value);
});

onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
    <section
        ref="root"
        class="min-w-0 rounded-xl border bg-card p-4 text-card-foreground sm:p-5"
    >
        <header class="mb-2">
            <h3 class="text-sm font-semibold text-foreground">
                {{ title }}
            </h3>
            <p v-if="subtitle" class="mt-0.5 text-xs text-muted-foreground">
                {{ subtitle }}
            </p>
        </header>
        <div
            v-if="loading || (!inView && !isEmpty)"
            class="flex flex-col justify-end gap-2 pb-2"
            :style="{ height: chartHeight + 'px' }"
            :role="loading ? 'status' : undefined"
        >
            <span v-if="loading" class="sr-only">Cargando…</span>
            <Skeleton
                v-if="type === 'donut' || type === 'radialBar'"
                class="mx-auto my-auto size-40 rounded-full"
            />
            <template v-else>
                <Skeleton class="h-[70%] w-full rounded-md" />
                <Skeleton class="h-3 w-1/2 rounded-sm" />
            </template>
        </div>
        <div
            v-else-if="isEmpty"
            class="flex items-center justify-center text-center text-xs text-muted-foreground"
            :style="{ height: chartHeight + 'px' }"
        >
            Sin datos disponibles para este periodo.
        </div>
        <AsyncApexChart
            v-else
            :type="type ?? 'bar'"
            :height="chartHeight"
            :options="themedOptions"
            :series="series"
        />
    </section>
</template>
