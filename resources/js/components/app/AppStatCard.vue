<script setup lang="ts">
/**
 * AppStatCard — indicador suelto con título, cifra y nota opcional.
 *
 * Tarjeta de un solo indicador. Para VARIOS indicadores
 * juntos usa AppKpiStrip + AppKpi (una sola superficie con divisiones), no
 * una fila de tarjetas.
 *
 * Props:
 * - title: nombre del indicador.
 * - value: valor a mostrar (texto o número ya formateado). Si es una cifra
 *   simple, cuenta hasta su valor (AppAnimatedText).
 * - helper: texto aclaratorio bajo el valor (opcional).
 * - tone: color de la cifra (opcional): default | success | warning | danger.
 * - interactive: true si la tarjeta entera es clicable (añade hover y press).
 *
 * Slots: icon (icono pequeño junto al título), default (contenido extra al pie).
 */
import { computed } from 'vue';
import AppAnimatedText from '@/components/app/AppAnimatedText.vue';

const props = withDefaults(
    defineProps<{
        title: string;
        value: string | number;
        helper?: string | null;
        tone?: 'default' | 'success' | 'warning' | 'danger';
        interactive?: boolean;
    }>(),
    {
        helper: null,
        tone: 'default',
        interactive: false,
    },
);

/** Color de la cifra según el tono. */
const valueClass = computed(
    () =>
        ({
            default: 'text-foreground',
            success: 'text-success',
            warning: 'text-warning',
            danger: 'text-danger',
        })[props.tone],
);
</script>

<template>
    <div
        class="rounded-xl border border-border bg-card px-4 py-3.5"
        :class="
            interactive
                ? 'app-pressable cursor-pointer transition-colors duration-150 hover:border-foreground/15 hover:bg-hover'
                : ''
        "
    >
        <p
            class="flex items-center gap-1.5 text-[13px] font-medium text-muted-foreground [&_svg]:size-3.5"
        >
            <slot name="icon" />
            {{ title }}
        </p>

        <p
            class="mt-1.5 text-xl font-semibold tracking-[-0.015em] tabular-nums"
            :class="valueClass"
        >
            <AppAnimatedText :text="value" />
        </p>

        <p
            v-if="helper"
            class="mt-1 text-xs leading-relaxed text-muted-foreground"
        >
            {{ helper }}
        </p>

        <slot />
    </div>
</template>
