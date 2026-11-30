<script setup lang="ts">
/**
 * KpiCard — indicador suelto de la radiografía (Preview, FondeosTab y pestañas).
 *
 * DESIGN.md: etiqueta en tipo de oración, cifra tabular que cuenta hasta su
 * valor (AnimatedFigure) y color solo cuando es la noticia (rojo = negativo o
 * alerta, verde = positivo). El icono ya no se pinta como placa de color
 * (prohibido por el sistema); se conserva la prop por compatibilidad.
 *
 * Props:
 * - label: nombre del indicador.
 * - value: valor ya formateado (no se reformatea).
 * - icon: se acepta pero no se muestra.
 * - tone: red → peligro, green → éxito; el resto se pinta neutro.
 * - hint: nota bajo el valor.
 * - active: resalta la tarjeta (p. ej. cuando corresponde al filtro activo).
 */
import type { Component } from 'vue';
import AnimatedFigure from './AnimatedFigure.vue';

defineProps<{
    label: string;
    value: string;
    icon?: Component;
    tone?: 'teal' | 'red' | 'amber' | 'green' | 'blue' | 'neutral';
    hint?: string;
    active?: boolean;
}>();

/** Color de la cifra por tono: solo rojo y verde llevan color. */
const toneValueClasses: Record<string, string> = {
    red: 'text-danger',
    green: 'text-success',
};
</script>

<template>
    <div
        class="min-w-0 rounded-xl border bg-card px-4 py-3.5"
        :class="active ? 'border-primary/40 bg-selected' : 'border-border'"
    >
        <p class="truncate text-xs font-medium text-muted-foreground">
            {{ label }}
        </p>
        <p
            class="mt-1 text-lg leading-tight font-semibold tracking-[-0.015em] break-words tabular-nums"
            :class="toneValueClasses[tone ?? ''] ?? 'text-foreground'"
            :title="value"
        >
            <AnimatedFigure :value="value" />
        </p>
        <p v-if="hint" class="mt-0.5 truncate text-xs text-muted-foreground">
            {{ hint }}
        </p>
    </div>
</template>
