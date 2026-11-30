<script setup lang="ts">
/**
 * OkrWizardStepper — indicador de pasos del asistente "Asignar OKR"
 * (OkrAssignDialog): barra de progreso animada, paso actual con halo y pasos
 * completados clicables para volver atrás.
 *
 * Props:
 * - steps: etiquetas de los pasos, en orden.
 * - current: número del paso actual (empieza en 1).
 *
 * Emits:
 * - go(step): el usuario pulsó un paso ya completado para regresar a él.
 */
import { Check } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{ steps: string[]; current: number }>();
const emit = defineEmits<{ go: [step: number] }>();

/** Porcentaje de avance de la barra (0 en el primer paso, 100 en el último). */
const progress = computed(() =>
    props.steps.length <= 1
        ? 100
        : ((props.current - 1) / (props.steps.length - 1)) * 100,
);
</script>

<template>
    <div class="relative px-6 pt-4 pb-3">
        <div
            class="absolute top-[30px] right-[calc(1.5rem+14px)] left-[calc(1.5rem+14px)] h-0.5 overflow-hidden rounded-full bg-border"
        >
            <!-- Se llena con transform (no se anima el ancho). -->
            <div
                class="h-full w-full origin-left rounded-full bg-primary transition-transform duration-300 ease-out"
                :style="{ transform: `scaleX(${progress / 100})` }"
            />
        </div>
        <ol class="relative flex items-start justify-between">
            <li
                v-for="(label, i) in steps"
                :key="label"
                class="flex w-24 flex-col items-center gap-1.5 text-center sm:w-36"
            >
                <button
                    type="button"
                    class="group relative flex size-7 items-center justify-center rounded-full text-[11px] font-semibold tabular-nums transition-[background-color,color,box-shadow] duration-200 ease-out"
                    :class="[
                        i + 1 < current
                            ? 'cursor-pointer bg-selected text-primary ring-1 ring-primary/30 hover:ring-primary/60'
                            : '',
                        i + 1 === current
                            ? 'bg-primary text-primary-foreground ring-4 ring-primary/15'
                            : '',
                        i + 1 > current
                            ? 'cursor-default bg-card text-muted-foreground ring-1 ring-border'
                            : '',
                    ]"
                    :disabled="i + 1 >= current"
                    :aria-label="`Ir al paso ${i + 1}: ${label}`"
                    @click="emit('go', i + 1)"
                >
                    <Check v-if="i + 1 < current" class="size-3.5" />
                    <span v-else class="relative">{{ i + 1 }}</span>
                </button>
                <span
                    class="hidden text-xs leading-tight font-medium sm:block"
                    :class="
                        i + 1 <= current
                            ? 'text-foreground'
                            : 'text-muted-foreground'
                    "
                    >{{ label }}</span
                >
            </li>
        </ol>
    </div>
</template>
