<script setup lang="ts">
/**
 * Stepper horizontal del flujo Histórico general. Muestra cada etapa con su número o
 * ícono de estado y permite saltar a ella (las bloqueadas se deshabilitan).
 * Props: `steps` (de useHistoricWorkflow) y `current` (clave de la etapa activa).
 * Emits: `select` con la clave de la etapa elegida. No llama rutas.
 */
import { Check, CircleAlert, Loader2, Lock } from 'lucide-vue-next';
import { nextTick, onMounted, ref, watch } from 'vue';

// Etapa activa con `bg-selected`, completadas con check verde discreto y
// conectores finos. En pantallas angostas la lista se desplaza dentro de su
// propio contenedor (nunca la página) y la etapa activa se mantiene a la vista.
// Una etapa bloqueada explica por qué no se puede abrir.
/** Etapa del flujo: clave, etiqueta, descripción (tooltip) y estatus visual. */
type Step = {
    key: string;
    label: string;
    description: string;
    status:
        | 'pending'
        | 'ready'
        | 'blocked'
        | 'running'
        | 'completed'
        | 'generated'
        | 'error';
};

/** Props: lista de etapas y clave de la etapa actual. */
const props = defineProps<{ steps: Step[]; current: string }>();
/** `select`: el usuario pulsó una etapa (clave). */
const emit = defineEmits<{ (event: 'select', key: string): void }>();

/** Texto corto en español bajo cada etapa según su estatus. */
const STATUS_TEXT: Record<Step['status'], string> = {
    pending: 'Pendiente',
    ready: 'Lista',
    blocked: 'Bloqueada',
    running: 'En proceso',
    completed: 'Completa',
    generated: 'Generado',
    error: 'Con error',
};

/** Color del texto de estatus (el color nunca es la única señal: va con texto). */
const STATUS_TONE: Record<Step['status'], string> = {
    pending: 'text-muted-foreground',
    ready: 'text-info',
    blocked: 'text-muted-foreground',
    running: 'text-info',
    completed: 'text-success',
    generated: 'text-success',
    error: 'text-danger',
};

const isDone = (step: Step) =>
    step.status === 'completed' || step.status === 'generated';

/** Clases del indicador circular de cada etapa. */
const indicatorClass = (step: Step) => {
    if (props.current === step.key && !isDone(step)) {
        return 'border-primary bg-primary text-primary-foreground';
    }

    if (isDone(step)) {
        return 'border-success-border bg-success-soft text-success';
    }

    if (step.status === 'running') {
        return 'border-info-border bg-info-soft text-info';
    }

    if (step.status === 'error') {
        return 'border-danger-border bg-danger-soft text-danger';
    }

    return 'border-border bg-card text-muted-foreground';
};

/** Lista desplazable: mantiene la etapa activa visible en móvil. */
const listRef = ref<HTMLOListElement | null>(null);

const revealCurrent = () => {
    const list = listRef.value;
    const item = list?.querySelector<HTMLElement>('[aria-current="step"]');

    if (!list || !item || list.scrollWidth <= list.clientWidth) {
        return;
    }

    const left = item.offsetLeft - 8;
    const right = item.offsetLeft + item.offsetWidth + 8;

    if (left < list.scrollLeft) {
        list.scrollLeft = left;
    } else if (right > list.scrollLeft + list.clientWidth) {
        list.scrollLeft = right - list.clientWidth;
    }
};

onMounted(revealCurrent);
watch(
    () => props.current,
    () => nextTick(revealCurrent),
);
</script>

<template>
    <nav
        aria-label="Etapas del flujo"
        class="app-section p-1.5"
        data-tour="carga-stepper"
    >
        <ol
            ref="listRef"
            class="scrollbar-none relative flex items-center overflow-x-auto scroll-smooth"
        >
            <li
                v-for="(step, index) in steps"
                :key="step.key"
                class="flex min-w-[8.25rem] flex-1 items-center"
            >
                <button
                    type="button"
                    class="flex w-full min-w-0 items-center gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors duration-150 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    :class="[
                        current === step.key ? 'bg-selected' : 'hover:bg-hover',
                        step.status === 'blocked'
                            ? 'cursor-not-allowed hover:bg-transparent'
                            : '',
                    ]"
                    :disabled="step.status === 'blocked'"
                    :aria-current="current === step.key ? 'step' : undefined"
                    :title="
                        step.status === 'blocked'
                            ? `Bloqueada: completa las etapas anteriores. ${step.description}`
                            : step.description
                    "
                    @click="emit('select', step.key)"
                >
                    <span
                        class="flex size-6 shrink-0 items-center justify-center rounded-full border text-xs font-semibold tabular-nums"
                        :class="indicatorClass(step)"
                    >
                        <Check
                            v-if="isDone(step)"
                            class="size-3.5"
                            stroke-width="2.5"
                            aria-hidden="true"
                        />
                        <Loader2
                            v-else-if="step.status === 'running'"
                            class="size-3.5 animate-spin"
                            aria-hidden="true"
                        />
                        <CircleAlert
                            v-else-if="step.status === 'error'"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        <Lock
                            v-else-if="step.status === 'blocked'"
                            class="size-3"
                            aria-hidden="true"
                        />
                        <span v-else>{{ index + 1 }}</span>
                    </span>
                    <span class="min-w-0">
                        <span
                            class="block text-[13px] leading-tight font-medium"
                            :class="
                                step.status === 'blocked'
                                    ? 'text-muted-foreground'
                                    : 'text-foreground'
                            "
                            >{{ step.label }}</span
                        >
                        <span
                            class="mt-0.5 block text-[11px] leading-tight"
                            :class="STATUS_TONE[step.status]"
                            >{{ STATUS_TEXT[step.status] ?? step.status }}</span
                        >
                    </span>
                </button>
                <span
                    v-if="index < steps.length - 1"
                    class="mx-0.5 h-px w-3 shrink-0"
                    :class="isDone(step) ? 'bg-success-border' : 'bg-border'"
                    aria-hidden="true"
                />
            </li>
        </ol>
    </nav>
</template>
