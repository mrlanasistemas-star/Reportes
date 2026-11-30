<script setup lang="ts">
/**
 * OkrProgressBar — barra de progreso reutilizable para el cumplimiento de
 * KR/Objetivo y la ponderación del asistente. Se usa en OkrWeightSummary y en
 * pages/Okr/Dashboard.
 *
 * Con tono 'auto': verde (success) al llegar al máximo, primario desde el 60 %
 * y ámbar (warning) por debajo. Con un tono fijo usa success, warning o danger.
 *
 * Props:
 * - value: valor actual.
 * - max: valor que equivale al 100 % (por defecto 100).
 * - tone: 'auto' (según el valor) o un color fijo ('success', 'warning', 'danger').
 * - showLabel: muestra el porcentaje a la derecha de la barra.
 */
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        value: number;
        max?: number;
        tone?: 'auto' | 'success' | 'warning' | 'danger';
        showLabel?: boolean;
    }>(),
    {
        max: 100,
        tone: 'auto',
        showLabel: false,
    },
);

/** Porcentaje de llenado, acotado entre 0 y 100. */
const pct = computed(() =>
    Math.max(0, Math.min(100, (props.value / props.max) * 100)),
);

/** Clase de color de la barra según el tono fijo o, en 'auto', según el avance. */
const barClass = computed(() => {
    if (props.tone !== 'auto') {
        return {
            success: 'bg-success',
            warning: 'bg-warning',
            danger: 'bg-danger',
        }[props.tone];
    }

    if (props.value >= props.max) {
        return 'bg-success';
    }

    if (props.value >= props.max * 0.6) {
        return 'bg-primary';
    }

    return 'bg-warning';
});
</script>

<template>
    <div class="flex w-full items-center gap-2">
        <div
            class="h-1.5 w-full min-w-16 overflow-hidden rounded-full bg-muted"
            role="progressbar"
            :aria-valuenow="Math.round(pct)"
            aria-valuemin="0"
            aria-valuemax="100"
        >
            <!-- Se desplaza con transform (no se anima el ancho). -->
            <div
                class="h-full w-full rounded-full transition-transform duration-500 ease-out"
                :class="barClass"
                :style="{ transform: `translateX(${pct - 100}%)` }"
            />
        </div>
        <span
            v-if="showLabel"
            class="shrink-0 text-xs font-medium text-muted-foreground tabular-nums"
        >
            {{ Math.round(pct) }}%
        </span>
    </div>
</template>
