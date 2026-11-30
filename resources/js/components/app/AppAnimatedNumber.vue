<script setup lang="ts">
/**
 * AppAnimatedNumber — cifra que «cuenta» hasta su valor (DESIGN.md §10).
 *
 * Al montarse cuenta desde 0 y, cuando el valor cambia (filtro, periodo),
 * cuenta desde el anterior. Solo es visual: el último cuadro es SIEMPRE el
 * valor real y con movimiento reducido salta directo. Para leer la cifra, los
 * lectores de pantalla reciben el valor final (aria-label), no los cuadros.
 *
 * Props:
 * - value: cifra destino.
 * - format: cómo mostrarla (usa lib/format.ts: money, percent…). Por defecto,
 *   número con separador de miles es-MX sin decimales.
 * - duration: duración en ms (700 por defecto; 0 = sin animación).
 */
import { computed } from 'vue';
import { useCountUp } from '@/composables/estado-resultados/useCountUp';

const defaultFormat = (n: number) =>
    Math.round(n).toLocaleString('es-MX', { maximumFractionDigits: 0 });

const props = withDefaults(
    defineProps<{
        value: number;
        format?: (n: number) => string;
        duration?: number;
    }>(),
    {
        format: undefined,
        duration: 700,
    },
);

const shown = useCountUp(() => props.value, props.duration);
const formatter = computed(() => props.format ?? defaultFormat);
const text = computed(() => formatter.value(shown.value));
const finalText = computed(() => formatter.value(props.value));
</script>

<template>
    <span class="tabular-nums" :aria-label="finalText">{{ text }}</span>
</template>
