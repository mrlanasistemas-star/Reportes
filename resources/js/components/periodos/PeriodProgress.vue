<script setup lang="ts">
/**
 * PeriodProgress — avance de archivos cargados de un periodo en una sola línea:
 * barra fina + «3/7 archivos». Si el periodo no requiere archivos no se muestra.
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

/** Archivos requeridos (0 = no requiere carga). */
const required = computed(() =>
    Number(props.period.required_sources_count ?? 0),
);
</script>

<template>
    <div
        v-if="required"
        class="flex min-w-0 items-center gap-2"
        :title="getProgressText(period)"
    >
        <div
            class="h-1.5 w-16 shrink-0 overflow-hidden rounded-sm bg-muted"
            role="progressbar"
            :aria-valuenow="Math.round(progress)"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="`Archivos cargados de ${period.label}`"
        >
            <div
                class="h-full origin-left rounded-sm transition-transform duration-300 ease-out"
                :class="
                    period.is_closed ? 'bg-muted-foreground/50' : 'bg-primary'
                "
                :style="{ transform: `scaleX(${progress / 100})` }"
            />
        </div>
        <span
            class="text-xs whitespace-nowrap text-muted-foreground tabular-nums"
        >
            {{ Number(period.uploaded_sources_count ?? 0) }}/{{ required }}
            archivos
        </span>
    </div>
</template>
