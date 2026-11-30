<script setup lang="ts">
/**
 * AppToolbar — barra única de filtros y acciones de un módulo (periodo,
 * búsqueda, filtros, orden, vista, exportar). Patrón de Rentabilidad
 * individual. Ver DESIGN.md → «Barra de filtros».
 *
 * Props:
 * - sticky: se queda fija arriba al hacer scroll (position: sticky; funciona
 *   en todo el sitio desde que AppContent dejó de ser contenedor de scroll).
 *   Por defecto false.
 * - label: nombre accesible de la barra (por defecto "Filtros y acciones").
 *
 * Slots: default (controles a la izquierda: periodo, búsqueda, filtros),
 * actions (a la derecha: vista, exportar).
 */
withDefaults(
    defineProps<{
        sticky?: boolean;
        label?: string;
    }>(),
    {
        sticky: false,
        label: 'Filtros y acciones',
    },
);
</script>

<template>
    <div
        role="group"
        :aria-label="label"
        class="app-toolbar"
        :class="sticky ? 'app-toolbar-sticky' : ''"
    >
        <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
            <slot />
        </div>
        <div
            v-if="$slots.actions"
            class="flex shrink-0 flex-wrap items-center gap-2"
        >
            <slot name="actions" />
        </div>
    </div>
</template>
