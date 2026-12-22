<script setup lang="ts">
/**
 * LineDetails — de qué se compone una línea del estado de resultados
 * (p. ej. cada activo que se deprecia: nombre, costo ÷ vida útil e importe).
 *
 * Se usa en StepInspector y StatementTable. Sin detalle no pinta nada.
 *
 * Props:
 * - details: componentes de la línea.
 */
import { mxn } from './types';
import type { StatementLine } from './types';

defineProps<{ details?: StatementLine['details'] }>();
</script>

<template>
    <ul
        v-if="details?.length"
        class="space-y-1 border-l-2 border-border pl-2 text-xs"
    >
        <li
            v-for="(d, i) in details"
            :key="i"
            class="flex items-start justify-between gap-2"
        >
            <span class="min-w-0">
                <span class="block">{{ d.label }}</span>
                <span v-if="d.note" class="block text-muted-foreground">{{
                    d.note
                }}</span>
            </span>
            <span class="shrink-0 tabular-nums">{{ mxn(d.amount) }}</span>
        </li>
    </ul>
</template>
