<script setup lang="ts">
/**
 * ComparativeKpiCard — celda de un KPI en el comparativo de periodos.
 *
 * Se usa en pages/ReportesMensuales/ComparativePreview dentro de un
 * AppKpiStrip (por eso es un par dt/dd sin borde propio). Muestra el valor del
 * periodo A (actual) como cifra, el del periodo B como metadato y la variación
 * con ComparisonDeltaBadge.
 *
 * Props:
 * - label: nombre de la métrica.
 * - prev / curr: valor del periodo B (comparado) y del periodo A (actual).
 * - diff: diferencia absoluta (A − B).
 * - varPct: variación porcentual.
 * - fmt: formato del valor ('currency', 'percent' o 'integer').
 * - labelA / labelB: nombres de los periodos.
 */
import { computed } from 'vue';
import { money, num, percent } from '@/lib/format';
import ComparisonDeltaBadge from './ComparisonDeltaBadge.vue';

const props = defineProps<{
    label: string;
    prev: number;
    curr: number;
    diff: number;
    varPct: number;
    fmt: 'currency' | 'percent' | 'integer';
    labelA: string;
    labelB: string;
}>();

/**
 * Formatea un valor según `fmt` (moneda, porcentaje o entero).
 * @param v Valor numérico.
 */
function fmtValue(v: number): string {
    return props.fmt === 'percent'
        ? percent(v)
        : props.fmt === 'integer'
          ? num(v)
          : money(v);
}

const currLabel = computed(() => fmtValue(props.curr));
const prevLabel = computed(() => fmtValue(props.prev));
</script>

<template>
    <div class="min-w-0 bg-card px-4 py-3.5 sm:px-5">
        <dt class="app-kpi-label truncate" :title="label">{{ label }}</dt>
        <dd class="m-0">
            <p
                class="app-kpi-value truncate"
                :title="`${labelA}: ${currLabel}`"
            >
                {{ currLabel }}
            </p>
            <p class="app-kpi-meta truncate" :title="`${labelB}: ${prevLabel}`">
                {{ labelB }}:
                <span class="text-foreground/80 tabular-nums">{{
                    prevLabel
                }}</span>
            </p>
            <div class="mt-2">
                <ComparisonDeltaBadge
                    :label="label"
                    :diff="diff"
                    :var-pct="varPct"
                    :fmt="fmt"
                />
            </div>
        </dd>
    </div>
</template>
