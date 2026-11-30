<script setup lang="ts">
/**
 * Insignia de estatus reutilizada en todo el flujo Histórico general. Traduce un código
 * de estado (pending, ready, blocked, running, success, failed, queued, consolidated…)
 * a una etiqueta en español y una variante semántica de `Badge`. Sin emits ni rutas.
 */
import {
    CircleAlert,
    CircleCheck,
    CircleDashed,
    CircleDot,
    Clock,
    Layers,
    Loader2,
    Lock,
    TriangleAlert,
} from 'lucide-vue-next';
import type { Component } from 'vue';
import { computed } from 'vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { Badge } from '@/components/ui/badge';

/** Props: `status` código de estado (default 'pending'); `label` texto que sobrescribe la etiqueta por defecto. */
const props = withDefaults(
    defineProps<{ status?: string | null; label?: string | null }>(),
    {
        status: 'pending',
        label: null,
    },
);

/** Estado efectivo: el recibido o 'pending' si viene null. */
const normalized = computed(() => props.status ?? 'pending');

/** Etiqueta en español por estado. */
const LABELS: Record<string, string> = {
    pending: 'Pendiente',
    ready: 'Listo para generar',
    blocked: 'Bloqueado',
    running: 'En proceso',
    completed: 'Completo',
    generated: 'Generado',
    success: 'Terminado',
    error: 'Con error',
    processed: 'Procesado',
    failed: 'Con error',
    queued: 'En cola',
    warning: 'Advertencia',
    automatic: 'Automático',
    waiting: 'Esperando meses',
    ready_to_consolidate: 'Listo para consolidar',
    consolidated: 'Consolidado',
    resolved: 'Resuelto',
};

/** Variante semántica por estado (neutra si es desconocido). */
const VARIANTS: Record<string, NonNullable<BadgeVariants['variant']>> = {
    pending: 'muted',
    ready: 'info',
    blocked: 'warning',
    running: 'info',
    completed: 'success',
    generated: 'success',
    success: 'success',
    processed: 'success',
    error: 'danger',
    failed: 'danger',
    queued: 'info',
    warning: 'warning',
    automatic: 'info',
    waiting: 'warning',
    ready_to_consolidate: 'info',
    consolidated: 'success',
    resolved: 'success',
};

/** Ícono por estado: el color nunca es la única señal (DESIGN.md §11). */
const ICONS: Record<string, Component> = {
    pending: CircleDashed,
    ready: CircleDot,
    blocked: Lock,
    running: Loader2,
    completed: CircleCheck,
    generated: CircleCheck,
    success: CircleCheck,
    processed: CircleCheck,
    error: CircleAlert,
    failed: CircleAlert,
    queued: Clock,
    warning: TriangleAlert,
    automatic: Layers,
    waiting: Clock,
    ready_to_consolidate: Layers,
    consolidated: CircleCheck,
    resolved: CircleCheck,
};

/** Etiqueta visible: la prop `label` o la traducción del estado (si no hay traducción, el código crudo). */
const label = computed(
    () => props.label ?? LABELS[normalized.value] ?? normalized.value,
);

const variant = computed(() => VARIANTS[normalized.value] ?? 'muted');
const icon = computed(() => ICONS[normalized.value] ?? CircleDashed);
</script>

<template>
    <Badge :variant="variant">
        <component
            :is="icon"
            class="size-3 shrink-0"
            :class="normalized === 'running' ? 'animate-spin' : ''"
            aria-hidden="true"
        />
        {{ label }}
    </Badge>
</template>
