<script setup lang="ts">
/**
 * MiniRing — anillo pequeño de un porcentaje (FPY, reprocesos, SLA): el arco
 * cubre el valor hasta el 100 %, la cifra al centro y la etiqueta debajo con
 * su «i». El arco se dibuja al montarse (sin movimiento con
 * prefers-reduced-motion, regla global de app.css). Un valor nulo deja el
 * anillo vacío y dice «No aplica» / «No disponible», nunca 0.
 */
import { computed } from 'vue';
import type { McAccent } from '@/components/mesa-control/accents';
import { accentStroke } from '@/components/mesa-control/accents';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import { isMissing, metricText, reasonHint } from '@/lib/mesaControl';
import type { McMetric } from '@/types/mesaControl';

const props = defineProps<{
    label: string;
    metric: McMetric;
    accent: McAccent;
    /** Dato corto bajo la etiqueta («≤ 60 min»). */
    sub?: string | null;
    hint?: string | null;
}>();

const RADIUS = 26;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;

const missing = computed(() => isMissing(props.metric));
const dash = computed(
    () =>
        (CIRCUMFERENCE * Math.max(0, Math.min(100, props.metric.value ?? 0))) /
        100,
);
</script>

<template>
    <figure class="flex min-w-0 flex-col items-center text-center">
        <div
            class="relative size-[4.5rem]"
            role="img"
            :aria-label="`${label}: ${metricText(metric, 'percent')}`"
        >
            <svg viewBox="0 0 64 64" class="size-full -rotate-90">
                <circle
                    cx="32"
                    cy="32"
                    :r="RADIUS"
                    fill="none"
                    stroke-width="6"
                    class="stroke-muted"
                />
                <circle
                    v-if="!missing && dash > 0"
                    cx="32"
                    cy="32"
                    :r="RADIUS"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="6"
                    stroke-linecap="round"
                    class="mc-ring-arc"
                    :class="accentStroke(accent)"
                    :stroke-dasharray="`${dash} ${CIRCUMFERENCE}`"
                    :style="{ '--mc-ring-c': `${CIRCUMFERENCE}` }"
                />
            </svg>
            <span
                class="absolute inset-0 flex items-center justify-center text-[13px] font-semibold tabular-nums"
                :class="
                    missing
                        ? 'px-1 text-[10px] leading-tight font-normal text-muted-foreground'
                        : 'text-foreground'
                "
                :title="missing ? reasonHint(metric.reason) : undefined"
            >
                {{ metricText(metric, 'percent') }}
            </span>
        </div>
        <figcaption class="mt-1.5 min-w-0">
            <span
                class="inline-flex max-w-full items-center gap-1 text-xs text-foreground"
            >
                <span class="truncate">{{ label }}</span>
                <InfoTip
                    v-if="hint"
                    :text="hint"
                    :label="`Acerca de ${label}`"
                />
            </span>
            <span
                v-if="sub"
                class="block truncate text-[11px] text-muted-foreground tabular-nums"
                >{{ sub }}</span
            >
        </figcaption>
    </figure>
</template>

<style scoped>
.mc-ring-arc {
    animation: mc-ring-draw 800ms var(--ease-out) 120ms backwards;
}

@keyframes mc-ring-draw {
    from {
        stroke-dashoffset: var(--mc-ring-c);
    }
}
</style>
