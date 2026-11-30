<script setup lang="ts">
/**
 * DashboardChartPanel — sección del Dashboard con una gráfica de ApexCharts.
 *
 * Es la única superficie de su bloque (AppSectionCard): encabezado con título
 * y subtítulo, la gráfica con el tema claro/oscuro aplicado y sus estados de
 * carga (esqueleto con la forma de la gráfica) y vacío.
 *
 * Se usa en pages/Dashboard.
 *
 * Props:
 * - title / subtitle: encabezado de la sección.
 * - type: tipo de gráfica (bar por defecto, donut, line, area).
 * - height: alto de la gráfica en px (260 por defecto).
 * - series / options: datos y configuración de ApexCharts.
 * - loading: muestra el esqueleto en lugar de la gráfica.
 * - emptyMessage: texto cuando la serie no trae valores.
 *
 * Slots: actions (a la derecha del encabezado, p. ej. «Reintentar»),
 * default (contenido propio en lugar de la gráfica).
 */
import { BarChart3 } from 'lucide-vue-next';
import { computed } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AsyncApexChart from '@/components/charts/AsyncApexChart.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { themedChartOptions, useChartDarkMode } from '@/lib/chart-theme';

const props = withDefaults(
    defineProps<{
        title: string;
        subtitle?: string | null;
        type?: 'bar' | 'donut' | 'line' | 'area';
        height?: number;
        series: any[];
        options: Record<string, any>;
        loading?: boolean;
        emptyMessage?: string;
    }>(),
    {
        subtitle: null,
        type: 'bar',
        height: 260,
        loading: false,
        emptyMessage: 'Elige otro periodo o sucursal para ver esta gráfica.',
    },
);

/**
 * true si no hay series o todos sus valores suman 0 (series de dona —números—
 * o de barras/líneas —{ name, data }—; los null de la tendencia cuentan como 0).
 */
const isEmpty = computed(() => {
    const total = (props.series ?? []).reduce((sum: number, s: any) => {
        if (typeof s === 'number') {
            return sum + Math.abs(s);
        }

        const data: unknown[] = Array.isArray(s) ? s : (s?.data ?? []);

        return data.reduce<number>(
            (acc, v) => acc + Math.abs(Number(v) || 0),
            sum,
        );
    }, 0);

    return total === 0;
});

const isDark = useChartDarkMode();
/** Options con el tema activo (única puerta: lib/chart-theme.ts). */
const themedOptions = computed(() =>
    themedChartOptions(props.options, isDark.value, props.type),
);

/** Alturas del esqueleto de barras (forma aproximada de una gráfica). */
const SKELETON_BARS = [42, 64, 50, 78, 58, 88, 70, 54];
</script>

<template>
    <AppSectionCard :title="title" :subtitle="subtitle">
        <template v-if="$slots.actions" #actions>
            <slot name="actions" />
        </template>

        <slot>
            <div
                v-if="loading"
                class="flex items-end gap-3 px-2"
                :style="{ height: `${height}px` }"
                role="status"
                aria-label="Cargando gráfica"
            >
                <Skeleton
                    v-for="(h, i) in SKELETON_BARS"
                    :key="i"
                    class="flex-1 rounded-sm"
                    :style="{ height: `${h}%` }"
                />
            </div>
            <div
                v-else-if="isEmpty"
                class="flex items-center justify-center"
                :style="{ minHeight: `${height}px` }"
            >
                <AppEmptyState
                    bare
                    title="Sin datos para graficar"
                    :message="emptyMessage"
                >
                    <template #icon><BarChart3 /></template>
                </AppEmptyState>
            </div>
            <div v-else class="-mx-2 -mb-2">
                <AsyncApexChart
                    :type="type"
                    :height="height"
                    :options="themedOptions"
                    :series="series"
                />
            </div>
        </slot>
    </AppSectionCard>
</template>
