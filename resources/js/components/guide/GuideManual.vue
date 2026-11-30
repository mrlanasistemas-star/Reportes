<script setup lang="ts">
/**
 * GuideManual — manual paso a paso del flujo de Reportería (19 pasos).
 *
 * Se usa en pages/SystemGuide/Index. En escritorio, a la izquierda un índice
 * tipo línea de tiempo agrupado por etapas, con barra de avance; en móvil y
 * tableta, un selector compacto. A la derecha el paso actual con ancho de
 * lectura cómodo (≤ 70 caracteres por renglón), su ilustración y los botones
 * Anterior / Siguiente. El contenido vive en manualSteps.ts.
 *
 * Props:
 * - focus: id del paso a abrir directamente (p. ej. 's4'), elegido desde el
 *   Centro de ayuda.
 */
import {
    AlertTriangle,
    Check,
    ChevronLeft,
    ChevronRight,
    Download,
    Info,
    Lightbulb,
} from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import GuideButtonChip from './GuideButtonChip.vue';
import GuideManualMockup from './GuideManualMockup.vue';
import GuideRichText from './GuideRichText.vue';
import GuideStepList from './GuideStepList.vue';
import { MANUAL_PHASES, MANUAL_STEPS } from './manualSteps';

const props = defineProps<{ focus?: string | null }>();

const total = MANUAL_STEPS.length;
/** Índice del paso visible. */
const currentIndex = ref(0);
/** Dirección de la última navegación (define hacia dónde se desliza el contenido). */
const direction = ref<'forward' | 'back'>('forward');
/** Paso visible. */
const current = computed(() => MANUAL_STEPS[currentIndex.value]);
const prevStep = computed(() => MANUAL_STEPS[currentIndex.value - 1] ?? null);
const nextStep = computed(() => MANUAL_STEPS[currentIndex.value + 1] ?? null);
/** Avance en el manual de 0 a 1 (escala de la barra de progreso). */
const progress = computed(() => (currentIndex.value + 1) / total);

/** Id del paso visible, enlazado al selector compacto (móvil / tableta). */
const selectedId = computed({
    get: () => current.value.id,
    set: (id: string) => goTo(MANUAL_STEPS.findIndex((s) => s.id === id)),
});

/**
 * Muestra el paso indicado. Si el inicio del manual quedó arriba de la
 * pantalla, regresa la vista a él para leer el paso desde su título.
 *
 * @param index Índice del paso destino.
 */
function goTo(index: number): void {
    if (index < 0 || index >= total || index === currentIndex.value) {
        return;
    }

    direction.value = index > currentIndex.value ? 'forward' : 'back';
    currentIndex.value = index;

    const el = document.getElementById('guide-manual');

    if (el && el.getBoundingClientRect().top < 0) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

/** Abre el paso indicado por la prop `focus` cuando cambia (y al montar). */
watch(
    () => props.focus,
    (id) => {
        const i = MANUAL_STEPS.findIndex((s) => s.id === id);

        if (i >= 0) {
            direction.value = i > currentIndex.value ? 'forward' : 'back';
            currentIndex.value = i;
        }
    },
    { immediate: true },
);

/** Índice global de un paso (para numerarlo en el índice agrupado). */
const indexOf = (id: string): number =>
    MANUAL_STEPS.findIndex((s) => s.id === id);
</script>

<template>
    <div
        id="guide-manual"
        class="scroll-mt-4 overflow-clip rounded-xl border border-border bg-card lg:grid lg:grid-cols-[272px_minmax(0,1fr)]"
    >
        <!-- Índice (escritorio): línea de tiempo por etapas -->
        <nav
            aria-label="Pasos del manual"
            class="hidden border-r border-border bg-muted/30 lg:block"
        >
            <div class="sticky top-4 p-4">
                <div class="px-1">
                    <div
                        class="flex items-baseline justify-between text-xs text-muted-foreground"
                    >
                        <span>Tu avance</span>
                        <span class="tabular-nums"
                            >{{ currentIndex + 1 }} de {{ total }}</span
                        >
                    </div>
                    <div
                        class="mt-2 h-1 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        :aria-valuenow="currentIndex + 1"
                        aria-valuemin="1"
                        :aria-valuemax="total"
                        aria-label="Avance en el manual"
                    >
                        <div
                            class="guide-progress h-full origin-left rounded-full bg-primary"
                            :style="{ transform: `scaleX(${progress})` }"
                        />
                    </div>
                </div>

                <div class="mt-5 space-y-4">
                    <div v-for="phase in MANUAL_PHASES" :key="phase.name">
                        <p
                            class="px-1 text-xs font-medium text-muted-foreground"
                        >
                            {{ phase.name }}
                        </p>
                        <ol class="mt-1.5">
                            <li
                                v-for="s in phase.steps"
                                :key="s.id"
                                class="guide-tl-item relative"
                            >
                                <button
                                    type="button"
                                    :data-guide-step="s.id"
                                    :aria-current="
                                        indexOf(s.id) === currentIndex
                                            ? 'step'
                                            : undefined
                                    "
                                    class="relative flex w-full items-center gap-3 rounded-md px-1 py-1.5 text-left text-sm transition-colors duration-150"
                                    :class="
                                        indexOf(s.id) === currentIndex
                                            ? 'bg-selected font-medium text-foreground'
                                            : indexOf(s.id) < currentIndex
                                              ? 'text-foreground hover:bg-hover'
                                              : 'text-muted-foreground hover:bg-hover hover:text-foreground'
                                    "
                                    @click="goTo(indexOf(s.id))"
                                >
                                    <span
                                        class="relative z-10 flex size-6 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold tabular-nums ring-4 transition-colors duration-150"
                                        :class="[
                                            indexOf(s.id) === currentIndex
                                                ? 'bg-primary text-primary-foreground ring-selected'
                                                : indexOf(s.id) < currentIndex
                                                  ? 'bg-selected text-primary ring-transparent'
                                                  : 'border border-border bg-card text-muted-foreground ring-transparent',
                                        ]"
                                    >
                                        <Check
                                            v-if="indexOf(s.id) < currentIndex"
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        <template v-else>{{
                                            indexOf(s.id) + 1
                                        }}</template>
                                    </span>
                                    <span class="truncate">{{ s.label }}</span>
                                </button>
                            </li>
                        </ol>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Selector compacto (móvil / tableta) -->
        <div class="border-b border-border p-4 lg:hidden">
            <label
                for="guide-step-select"
                class="flex items-baseline justify-between text-xs text-muted-foreground"
            >
                <span>Paso del manual</span>
                <span class="tabular-nums"
                    >{{ currentIndex + 1 }} de {{ total }}</span
                >
            </label>
            <select
                id="guide-step-select"
                v-model="selectedId"
                class="app-select mt-2"
            >
                <optgroup
                    v-for="phase in MANUAL_PHASES"
                    :key="phase.name"
                    :label="phase.name"
                >
                    <option v-for="s in phase.steps" :key="s.id" :value="s.id">
                        {{ indexOf(s.id) + 1 }}. {{ s.label }}
                    </option>
                </optgroup>
            </select>
            <div
                class="mt-3 h-1 overflow-hidden rounded-full bg-muted"
                aria-hidden="true"
            >
                <div
                    class="guide-progress h-full origin-left rounded-full bg-primary"
                    :style="{ transform: `scaleX(${progress})` }"
                />
            </div>
        </div>

        <!-- Paso actual -->
        <div class="min-w-0 px-5 py-6 sm:px-8 sm:py-8">
            <!-- Rejilla de una celda: el paso que sale y el que entra se
                 superponen (crossfade) sin brincos de posición. -->
            <div class="grid">
                <Transition
                    :name="
                        direction === 'forward'
                            ? 'guide-step-fwd'
                            : 'guide-step-back'
                    "
                >
                    <article
                        :key="current.id"
                        class="col-start-1 row-start-1 min-w-0"
                        :aria-labelledby="`guide-step-title-${current.id}`"
                    >
                        <header class="flex items-center gap-3.5">
                            <span
                                class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-selected text-primary"
                                aria-hidden="true"
                            >
                                <component :is="current.icon" class="size-5" />
                            </span>
                            <div class="min-w-0">
                                <p class="text-xs text-muted-foreground">
                                    Paso {{ currentIndex + 1 }} de {{ total }} ·
                                    {{ current.phase }}
                                </p>
                                <h3
                                    :id="`guide-step-title-${current.id}`"
                                    class="mt-0.5 text-xl font-semibold tracking-[-0.015em] text-balance text-foreground"
                                >
                                    {{ current.label }}
                                </h3>
                            </div>
                        </header>

                        <div
                            class="mt-6 grid gap-8"
                            :class="
                                current.mockup
                                    ? 'xl:grid-cols-[minmax(0,68ch)_minmax(260px,1fr)]'
                                    : ''
                            "
                        >
                            <div class="max-w-[68ch] min-w-0 space-y-6">
                                <p
                                    v-if="current.lead"
                                    class="text-base leading-7 text-pretty text-foreground"
                                >
                                    <GuideRichText :text="current.lead" />
                                </p>

                                <ul v-if="current.points" class="space-y-2">
                                    <li
                                        v-for="p in current.points"
                                        :key="p"
                                        class="flex gap-3 text-[15px] leading-7 text-foreground"
                                    >
                                        <span
                                            class="mt-[11px] size-1.5 shrink-0 rounded-full bg-primary"
                                            aria-hidden="true"
                                        />
                                        <span><GuideRichText :text="p" /></span>
                                    </li>
                                </ul>

                                <section v-if="current.howTo">
                                    <h4
                                        class="mb-3 text-sm font-semibold text-foreground"
                                    >
                                        Cómo hacerlo
                                    </h4>
                                    <GuideStepList :steps="current.howTo" />
                                </section>

                                <section v-if="current.buttons">
                                    <h4
                                        class="text-sm font-semibold text-foreground"
                                    >
                                        Botones de la pantalla
                                    </h4>
                                    <div class="divide-y divide-border">
                                        <GuideButtonChip
                                            v-for="b in current.buttons"
                                            :key="b.name"
                                            :name="b.name"
                                            :desc="b.desc"
                                        />
                                    </div>
                                </section>

                                <section
                                    v-for="g in current.groups ?? []"
                                    :key="g.title"
                                >
                                    <h4
                                        class="mb-2 text-sm font-semibold text-foreground"
                                    >
                                        {{ g.title }}
                                    </h4>
                                    <ul class="space-y-2">
                                        <li
                                            v-for="item in g.items"
                                            :key="item.term"
                                            class="flex gap-3 text-[15px] leading-7"
                                        >
                                            <span
                                                class="mt-[11px] size-1.5 shrink-0 rounded-full bg-primary"
                                                aria-hidden="true"
                                            />
                                            <span class="text-muted-foreground"
                                                ><strong
                                                    class="font-semibold text-foreground"
                                                    >{{ item.term }}</strong
                                                >: {{ item.text }}</span
                                            >
                                        </li>
                                    </ul>
                                </section>

                                <ul
                                    v-if="current.problems"
                                    class="divide-y divide-border"
                                >
                                    <li
                                        v-for="p in current.problems"
                                        :key="p.title"
                                        class="flex gap-3 py-4 first:pt-0 last:pb-0"
                                    >
                                        <AlertTriangle
                                            class="mt-1 size-4 shrink-0 text-warning"
                                            aria-hidden="true"
                                        />
                                        <div>
                                            <p
                                                class="text-[15px] leading-7 font-semibold text-foreground"
                                            >
                                                {{ p.title }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-[15px] leading-7 text-muted-foreground"
                                            >
                                                {{ p.fix }}
                                            </p>
                                        </div>
                                    </li>
                                </ul>

                                <ul v-if="current.tips" class="space-y-3">
                                    <li
                                        v-for="tip in current.tips"
                                        :key="tip"
                                        class="flex gap-3 text-[15px] leading-7 text-foreground"
                                    >
                                        <Lightbulb
                                            class="mt-1.5 size-4 shrink-0 text-primary"
                                            aria-hidden="true"
                                        />
                                        <span
                                            ><GuideRichText :text="tip"
                                        /></span>
                                    </li>
                                </ul>

                                <pre
                                    v-if="current.example"
                                    class="rounded-lg border border-border bg-muted/50 px-4 py-3 font-mono text-[13px] leading-6 whitespace-pre-wrap text-foreground"
                                    >{{ current.example.join('\n') }}</pre
                                >

                                <p
                                    v-if="current.note"
                                    class="flex gap-3 rounded-lg bg-muted/60 px-4 py-3 text-sm leading-6 text-muted-foreground"
                                >
                                    <Info
                                        class="mt-1 size-4 shrink-0"
                                        aria-hidden="true"
                                    />
                                    <span
                                        ><GuideRichText :text="current.note"
                                    /></span>
                                </p>
                            </div>

                            <div v-if="current.mockup" class="min-w-0 xl:pt-1">
                                <GuideManualMockup
                                    :step="current.id"
                                    class="max-w-md"
                                />
                            </div>
                        </div>

                        <!-- Conceptos con icono (flujo general, KPIs): rejilla a todo el ancho -->
                        <ol
                            v-if="current.cards"
                            class="mt-6 grid gap-x-8 gap-y-5 sm:grid-cols-2"
                            :class="
                                current.cards.length <= 4
                                    ? 'xl:grid-cols-4'
                                    : 'xl:grid-cols-3'
                            "
                        >
                            <li
                                v-for="(c, i) in current.cards"
                                :key="c.title"
                                class="flex gap-3"
                            >
                                <span
                                    class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-muted text-foreground"
                                    aria-hidden="true"
                                >
                                    <component :is="c.icon" class="size-4" />
                                </span>
                                <div class="min-w-0">
                                    <p
                                        class="text-[15px] leading-6 font-semibold text-foreground"
                                    >
                                        <span
                                            v-if="current.cards.length <= 4"
                                            class="text-muted-foreground tabular-nums"
                                            >{{ i + 1 }}.
                                        </span>
                                        {{ c.title }}
                                    </p>
                                    <p
                                        class="mt-0.5 text-sm leading-6 text-muted-foreground"
                                    >
                                        {{ c.text }}
                                    </p>
                                </div>
                            </li>
                        </ol>
                    </article>
                </Transition>
            </div>

            <!-- Anterior / Siguiente -->
            <div
                class="mt-8 flex items-center justify-between gap-3 border-t border-border pt-5"
            >
                <Button
                    type="button"
                    variant="outline"
                    :disabled="!prevStep"
                    @click="goTo(currentIndex - 1)"
                >
                    <ChevronLeft aria-hidden="true" /> Anterior
                </Button>
                <Button
                    v-if="nextStep"
                    type="button"
                    class="min-w-0"
                    @click="goTo(currentIndex + 1)"
                >
                    <span class="truncate"
                        >Siguiente<span class="hidden sm:inline"
                            >: {{ nextStep.label }}</span
                        ></span
                    >
                    <ChevronRight aria-hidden="true" />
                </Button>
                <Button v-else as-child>
                    <a href="/guia-sistema/pdf">
                        <Download aria-hidden="true" /> Descargar guía completa
                    </a>
                </Button>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Barra de avance: se anima con transform (no con width). */
.guide-progress {
    transition: transform var(--duration-slow) var(--ease-out);
}

/* Línea de tiempo: trazo vertical que une los círculos de cada etapa. */
.guide-tl-item:not(:last-child)::before {
    content: '';
    position: absolute;
    top: 50%;
    bottom: -50%;
    left: calc(0.25rem + 0.75rem - 0.5px);
    z-index: 1;
    width: 1px;
    background: var(--input);
}

/* Cambio de paso: el que entra se desliza desde el lado de la navegación
   mientras el que sale se desvanece rápido (crossfade en la misma celda). */
.guide-step-fwd-enter-active,
.guide-step-back-enter-active {
    transition:
        opacity var(--duration-base) var(--ease-out),
        transform var(--duration-base) var(--ease-out);
}
.guide-step-fwd-leave-active,
.guide-step-back-leave-active {
    transition:
        opacity 120ms var(--ease-out),
        transform 120ms var(--ease-out);
    pointer-events: none;
}
.guide-step-fwd-enter-from {
    opacity: 0;
    transform: translateX(16px);
}
.guide-step-fwd-leave-to {
    opacity: 0;
    transform: translateX(-8px);
}
.guide-step-back-enter-from {
    opacity: 0;
    transform: translateX(-16px);
}
.guide-step-back-leave-to {
    opacity: 0;
    transform: translateX(8px);
}

@media (prefers-reduced-motion: reduce) {
    .guide-step-fwd-enter-from,
    .guide-step-fwd-leave-to,
    .guide-step-back-enter-from,
    .guide-step-back-leave-to {
        transform: none;
    }
}
</style>
