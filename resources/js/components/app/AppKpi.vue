<script setup lang="ts">
/**
 * AppKpi — una celda de AppKpiStrip: etiqueta, cifra y nota opcional.
 *
 * Props:
 * - label: nombre del indicador (tipo de oración, sin MAYÚSCULAS).
 * - value: cifra YA formateada (los formatos de negocio no cambian aquí).
 *   Si es una cifra simple, cuenta hasta su valor al aparecer y al cambiar
 *   (AppAnimatedText); el último cuadro es siempre el texto recibido.
 * - meta: nota bajo la cifra (opcional): comparación, fuente, periodo.
 * - tone: color de la cifra: default | success | warning | danger.
 * - emphasis: cifra principal de la franja (más grande). Úsalo en una sola.
 * - loading: muestra un esqueleto en lugar de la cifra.
 *
 * Slots: label (sustituye la etiqueta, p. ej. con un punto de color),
 * value (sustituye la cifra, p. ej. con AnimatedValue), meta.
 */
import { computed } from 'vue';
import AppAnimatedText from '@/components/app/AppAnimatedText.vue';
import { Skeleton } from '@/components/ui/skeleton';

const props = withDefaults(
    defineProps<{
        label: string;
        value?: string | number | null;
        meta?: string | null;
        tone?: 'default' | 'success' | 'warning' | 'danger';
        emphasis?: boolean;
        loading?: boolean;
    }>(),
    {
        value: null,
        meta: null,
        tone: 'default',
        emphasis: false,
        loading: false,
    },
);

/** Color de la cifra según el tono. */
const toneClass = computed(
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
    <div class="min-w-0 bg-card px-4 py-3.5 sm:px-5">
        <dt class="app-kpi-label flex items-center gap-1.5 truncate">
            <slot name="label">{{ label }}</slot>
        </dt>
        <dd class="m-0">
            <Skeleton
                v-if="loading"
                class="mt-2"
                :class="emphasis ? 'h-8 w-36' : 'h-6 w-24'"
            />
            <p
                v-else
                class="app-kpi-value app-enter truncate"
                :class="[
                    toneClass,
                    emphasis ? 'text-[1.75rem] leading-tight' : '',
                ]"
            >
                <slot name="value">
                    <AppAnimatedText :text="value ?? '—'" />
                </slot>
            </p>
            <p v-if="meta || $slots.meta" class="app-kpi-meta truncate">
                <slot name="meta">{{ meta }}</slot>
            </p>
        </dd>
    </div>
</template>
