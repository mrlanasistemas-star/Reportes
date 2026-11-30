<script setup lang="ts">
/**
 * OkrWeightSummary — resumen visual de la ponderación de los KR (sección V
 * del pedido): barra + estado (lista, excede o falta por asignar).
 * Se usa dentro de OkrWeightsDialog.
 *
 * Props:
 * - total: suma de los pesos asignados (en %); debe llegar a 100.
 */
import { AlertTriangle, CheckCircle2 } from 'lucide-vue-next';
import { computed } from 'vue';
import OkrProgressBar from '@/components/okr/OkrProgressBar.vue';

const props = defineProps<{ total: number }>();

/** Total redondeado a 2 decimales. */
const rounded = computed(() => Math.round(props.total * 100) / 100);
/** true cuando la ponderación suma 100 % (tolerancia de 0.01). */
const isValid = computed(() => Math.abs(rounded.value - 100) < 0.01);
/** true cuando la ponderación excede el 100 %. */
const isOver = computed(() => rounded.value > 100);
</script>

<template>
    <div
        class="rounded-xl border p-4 transition-colors"
        :class="
            isValid
                ? 'border-success-border bg-success-soft'
                : 'border-warning-border bg-warning-soft'
        "
    >
        <div class="flex items-center justify-between gap-3">
            <p
                class="flex items-center gap-2 text-sm font-semibold"
                :class="isValid ? 'text-success' : 'text-warning'"
            >
                <CheckCircle2 v-if="isValid" class="size-4" />
                <AlertTriangle v-else class="size-4" />
                Ponderación total
            </p>
            <p
                class="text-sm font-semibold tabular-nums"
                :class="isValid ? 'text-success' : 'text-warning'"
            >
                {{ rounded.toFixed(2) }} / 100 %
            </p>
        </div>

        <div class="mt-2">
            <OkrProgressBar
                :value="Math.min(rounded, 100)"
                :tone="isValid ? 'success' : 'warning'"
            />
        </div>

        <p
            class="mt-2 text-xs"
            :class="isValid ? 'text-success' : 'text-warning'"
        >
            <template v-if="isValid">Ponderación lista para activar.</template>
            <template v-else-if="isOver"
                >Excede por {{ (rounded - 100).toFixed(2) }}%.</template
            >
            <template v-else
                >Faltan {{ (100 - rounded).toFixed(2) }}% por asignar.</template
            >
        </p>
    </div>
</template>
