<script setup lang="ts">
/**
 * PeriodProgress — barra fina con el avance de archivos cargados de un periodo
 * y su texto («X de Y archivo(s) completados»).
 *
 * Se usa en OperativeMonthsList y AutoPeriodsList (pantalla Periodos).
 *
 * Props:
 * - period: periodo con conteos de fuentes, etiqueta y estado.
 */
import { computed } from 'vue';
import {
    getProgress,
    getProgressText,
} from '@/components/periodos/periodFormat';
import type { PeriodRow } from '@/components/periodos/periodFormat';

const props = defineProps<{
    period: PeriodRow;
}>();

/** Porcentaje de avance (0–100). */
const progress = computed(() => getProgress(props.period));
</script>

<template>
    <div class="min-w-0">
        <div
            class="h-1.5 overflow-hidden rounded-sm bg-muted"
            role="progressbar"
            :aria-valuenow="Math.round(progress)"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="`Archivos cargados de ${period.label}`"
        >
            <div
                class="h-full rounded-sm transition-[width] duration-300 ease-out"
                :class="
                    period.is_closed ? 'bg-muted-foreground/50' : 'bg-primary'
                "
                :style="{ width: `${progress}%` }"
            />
        </div>
        <p class="mt-1 text-xs text-muted-foreground tabular-nums">
            {{ getProgressText(period) }}
        </p>
    </div>
</template>
