<script setup lang="ts">
/**
 * Contador visual del flujo Histórico general (incidencias, revisión de gastos): ícono con
 * color de estado, cifra grande y etiqueta corta. El color solo aparece cuando hay algo
 * que atender (tono distinto de `muted`). Con `interactive` se comporta como botón de
 * filtro (`aria-pressed` = `active`). Sin rutas.
 */
import type { Component } from 'vue';
import { computed } from 'vue';

type Tone = 'danger' | 'warning' | 'info' | 'success' | 'muted';

/**
 * Props: `label`, `value` (cifra ya formateada), `meta` dato secundario opcional,
 * `icon`, `tone`, `interactive` (botón) y `active` (filtro aplicado).
 */
const props = withDefaults(
    defineProps<{
        label: string;
        value: string | number;
        meta?: string | null;
        icon: Component;
        tone?: Tone;
        interactive?: boolean;
        active?: boolean;
    }>(),
    { meta: null, tone: 'muted', interactive: false, active: false },
);

/** Color del ícono por tono. */
const TILE: Record<Tone, string> = {
    danger: 'bg-danger-soft text-danger',
    warning: 'bg-warning-soft text-warning',
    info: 'bg-info-soft text-info',
    success: 'bg-success-soft text-success',
    muted: 'bg-muted text-muted-foreground',
};
/** Color de la cifra por tono (neutra si no hay nada que atender). */
const VALUE: Record<Tone, string> = {
    danger: 'text-danger',
    warning: 'text-warning',
    info: 'text-foreground',
    success: 'text-foreground',
    muted: 'text-foreground',
};

const rootClass = computed(() => [
    props.active
        ? 'border-primary bg-selected ring-4 ring-primary/10'
        : 'border-border bg-card',
    props.interactive
        ? 'app-card-interactive outline-none hover:border-foreground/20 focus-visible:ring-2 focus-visible:ring-ring'
        : '',
]);
</script>

<template>
    <component
        :is="interactive ? 'button' : 'div'"
        :type="interactive ? 'button' : undefined"
        :aria-pressed="interactive ? active : undefined"
        class="flex min-w-0 items-center gap-3 rounded-xl border p-3 text-left sm:p-3.5"
        :class="rootClass"
    >
        <span
            class="flex size-10 shrink-0 items-center justify-center rounded-lg"
            :class="TILE[tone]"
            aria-hidden="true"
        >
            <component :is="icon" class="size-[18px]" />
        </span>
        <span class="min-w-0 flex-1">
            <span class="block truncate text-xs text-muted-foreground">{{
                label
            }}</span>
            <span
                class="block text-xl leading-tight font-semibold tabular-nums"
                :class="VALUE[tone]"
                >{{ value }}</span
            >
            <span
                v-if="meta"
                class="block truncate text-[11px] text-muted-foreground"
                :title="meta"
                >{{ meta }}</span
            >
        </span>
    </component>
</template>
