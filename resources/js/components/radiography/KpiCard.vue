<script setup lang="ts">
/**
 * KpiCard — celda de indicador de la radiografía (sistema visual 30-nov-2026).
 *
 * Se usa dentro de un `AppKpiStrip` en ReportesMensuales/Preview y en
 * FondeosTab: la franja pone las líneas de 1 px entre celdas, así que la celda
 * no lleva borde ni sombra propios (nunca tarjeta dentro de tarjeta).
 *
 * Props:
 * - label: nombre del indicador.
 * - value: valor ya formateado.
 * - tone: color de la cifra; solo cuando el color es la noticia
 *   (red = negativo/mora alta, amber = aviso, green = positivo). El resto es neutro.
 * - hint: nota bajo el valor.
 * - active: resalta la celda (p. ej. cuando corresponde al filtro activo).
 * - emphasis: cifra principal de la vista (una como máximo).
 */
import { computed } from 'vue';

const props = defineProps<{
    label: string;
    value: string;
    tone?: 'teal' | 'red' | 'amber' | 'green' | 'blue' | 'neutral';
    hint?: string;
    active?: boolean;
    emphasis?: boolean;
}>();

/** Color de la cifra por tono (tokens semánticos); el resto va neutro. */
const TONE_CLASS: Record<string, string> = {
    red: 'text-danger',
    amber: 'text-warning',
    green: 'text-success',
};
const valueClass = computed(
    () => TONE_CLASS[props.tone ?? ''] ?? 'text-foreground',
);
</script>

<template>
    <div
        class="min-w-0 px-4 py-3.5 sm:px-5"
        :class="active ? 'bg-selected' : 'bg-card'"
    >
        <dt class="app-kpi-label truncate" :title="label">{{ label }}</dt>
        <dd class="m-0">
            <p
                class="app-kpi-value truncate"
                :class="[
                    valueClass,
                    emphasis ? 'text-[1.75rem] leading-tight' : '',
                ]"
                :title="value"
            >
                {{ value }}
            </p>
            <p v-if="hint" class="app-kpi-meta truncate" :title="hint">
                {{ hint }}
            </p>
        </dd>
    </div>
</template>
