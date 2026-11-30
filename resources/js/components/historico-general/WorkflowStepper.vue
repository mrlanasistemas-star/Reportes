<script setup lang="ts">
/**
 * Stepper horizontal del flujo Histórico general. Muestra cada etapa con su ícono y su
 * estado y permite saltar a ella (las bloqueadas se deshabilitan).
 * Props: `steps` (de useHistoricWorkflow) y `current` (clave de la etapa activa).
 * Emits: `select` con la clave de la etapa elegida. No llama rutas.
 */
import { Check, Circle, Loader2, Lock } from 'lucide-vue-next';
import { nextTick, onMounted, ref, watch } from 'vue';
import { STEP_ICONS } from './stepMeta';

// Cada etapa tiene su ícono; el color del ícono y la insignia de la esquina dicen el
// estado (activa = verde sólido, lista = check, en proceso, con error, bloqueada). Los
// conectores se llenan al completar la etapa. En pantallas angostas la lista se desplaza
// dentro de su propio contenedor (nunca la página) y la etapa activa queda visible.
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

/** Clases del ícono de cada etapa: el color dice el estado de un vistazo. */
const tileClass = (step: Step) => {
    if (props.current === step.key) {
        return 'border-primary bg-primary text-primary-foreground shadow-soft-xs';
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

    if (step.status === 'ready') {
        return 'border-border bg-card text-foreground';
    }

    return 'border-border bg-muted text-muted-foreground';
};

/** Insignia de la esquina del ícono (refuerza el estado sin depender del color). */
const markClass = (step: Step) => {
    if (isDone(step)) {
        return 'bg-success text-card';
    }

    if (step.status === 'error') {
        return 'bg-danger text-card';
    }

    if (step.status === 'running') {
        return 'bg-info text-card';
    }

    return 'bg-card text-muted-foreground';
};

/** Etiqueta visible sin «(opcional)» (se muestra aparte, como dato pequeño). */
const shortLabel = (step: Step) =>
    step.label.replace(/\s*\(opcional\)\s*$/i, '');
/** La etapa es opcional (su etiqueta lo dice). */
const isOptional = (step: Step) => /\(opcional\)/i.test(step.label);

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
        class="app-section px-1.5 py-2"
        data-tour="carga-stepper"
    >
        <ol
            ref="listRef"
            class="scrollbar-none relative flex overflow-x-auto scroll-smooth"
        >
            <li
                v-for="(step, index) in steps"
                :key="step.key"
                class="relative min-w-[6.5rem] flex-1"
            >
                <!-- Conector hacia la siguiente etapa: se llena al completarla -->
                <span
                    v-if="index < steps.length - 1"
                    class="absolute top-[25px] left-[calc(50%+26px)] h-0.5 w-[calc(100%-52px)] overflow-hidden rounded-full bg-border"
                    aria-hidden="true"
                >
                    <span
                        class="stepper-fill block h-full origin-left bg-success-border"
                        :class="isDone(step) ? 'scale-x-100' : 'scale-x-0'"
                    />
                </span>
                <button
                    type="button"
                    class="group relative flex w-full flex-col items-center gap-1.5 rounded-lg px-1.5 py-1.5 text-center outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed"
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
                        class="stepper-tile relative flex size-10 items-center justify-center rounded-xl border"
                        :class="[
                            tileClass(step),
                            current === step.key
                                ? 'ring-4 ring-primary/15'
                                : 'group-enabled:group-hover:border-foreground/20',
                        ]"
                        aria-hidden="true"
                    >
                        <component
                            :is="STEP_ICONS[step.key] ?? Circle"
                            class="size-[18px]"
                        />
                        <span
                            v-if="
                                isDone(step) ||
                                step.status === 'running' ||
                                step.status === 'error' ||
                                step.status === 'blocked'
                            "
                            class="absolute -top-1.5 -right-1.5 flex size-[18px] items-center justify-center rounded-full border-2 border-card"
                            :class="markClass(step)"
                        >
                            <Check
                                v-if="isDone(step)"
                                class="size-2.5"
                                :stroke-width="3.5"
                            />
                            <Loader2
                                v-else-if="step.status === 'running'"
                                class="size-2.5 animate-spin"
                                :stroke-width="3"
                            />
                            <span
                                v-else-if="step.status === 'error'"
                                class="text-[10px] leading-none font-bold"
                                >!</span
                            >
                            <Lock v-else class="size-2.5" :stroke-width="2.5" />
                        </span>
                    </span>
                    <span class="w-full min-w-0">
                        <span
                            class="line-clamp-2 block text-xs leading-tight font-medium"
                            :class="
                                step.status === 'blocked' ||
                                step.status === 'pending'
                                    ? 'text-muted-foreground'
                                    : 'text-foreground'
                            "
                            >{{ shortLabel(step) }}</span
                        >
                        <span
                            class="mt-0.5 block text-[11px] leading-tight"
                            :class="STATUS_TONE[step.status]"
                            >{{ STATUS_TEXT[step.status] ?? step.status
                            }}<span
                                v-if="isOptional(step)"
                                class="text-muted-foreground"
                            >
                                · opcional</span
                            ></span
                        >
                    </span>
                </button>
            </li>
        </ol>
    </nav>
</template>

<style scoped>
/* El conector se llena de izquierda a derecha cuando la etapa se completa. */
.stepper-fill {
    transition: transform var(--duration-slow) var(--ease-out);
}
/* El ícono cambia de color al cambiar de etapa (sin mover el layout). */
.stepper-tile {
    transition:
        background-color var(--duration-fast) var(--ease-out),
        border-color var(--duration-fast) var(--ease-out),
        color var(--duration-fast) var(--ease-out),
        box-shadow var(--duration-fast) var(--ease-out);
}
</style>
