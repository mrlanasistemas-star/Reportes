<script setup lang="ts">
/**
 * GuideStep — una fila de la cascada del Estado de Resultados en la guía.
 *
 * Se usa en GuideCascade (arquitectura) y GuideExample (ejemplo práctico).
 * Izquierda: insignia (número o «=»), ícono, título, fórmula y explicación.
 * Derecha: la nota de la infografía o, si llega `amount`, el importe.
 *
 * Props:
 * - row: fila de guideData.CASCADE.
 * - amount: importe ya formateado (modo ejemplo); si falta se muestra la nota.
 * - amountFormula: operación del subtotal (ej. «$1,000,000 − $600,000 =»).
 * - compact: oculta la explicación larga (modo ejemplo).
 * - connector: dibuja la flecha hacia la siguiente fila.
 */
import { ChevronDown, Sparkles } from 'lucide-vue-next';
import { computed } from 'vue';
import type { GuideRow } from './guideData';

const props = withDefaults(
    defineProps<{
        row: GuideRow;
        amount?: string | null;
        amountFormula?: string | null;
        compact?: boolean;
        connector?: boolean;
    }>(),
    { amount: null, amountFormula: null, compact: false, connector: true },
);

const isStrong = computed(
    () => props.row.tone === 'highlight' || props.row.tone === 'final',
);

/** Clases de la tarjeta izquierda según el tono. */
const cardClass = computed(() => {
    switch (props.row.tone) {
        case 'highlight':
            return 'border-transparent bg-gradient-to-r from-emerald-500 via-teal-500 to-cyan-400 text-white shadow-lg shadow-teal-500/20';
        case 'final':
            return 'border-transparent bg-gradient-to-r from-slate-900 via-teal-900 to-emerald-800 text-white shadow-lg shadow-emerald-900/20';
        case 'result':
            return 'border-border bg-muted/70 dark:bg-muted/40';
        default:
            return 'border-border bg-card';
    }
});

/** Clases de la insignia (número o «=»). */
const badgeClass = computed(() => {
    switch (props.row.tone) {
        case 'highlight':
        case 'final':
            return 'bg-slate-950 text-white ring-2 ring-white/30';
        case 'result':
            return 'bg-zinc-500 text-white dark:bg-zinc-600';
        default:
            return 'bg-gradient-to-br from-green-500 to-emerald-600 text-white shadow-md shadow-emerald-500/30';
    }
});

/** Clases del panel derecho (nota o importe). */
const sideClass = computed(() => {
    if (isStrong.value) {
        return 'bg-cyan-50 font-semibold text-slate-900 ring-1 ring-cyan-200 dark:bg-cyan-950/40 dark:text-cyan-50 dark:ring-cyan-800';
    }

    return 'bg-emerald-50/70 text-slate-700 ring-1 ring-emerald-100 dark:bg-emerald-950/20 dark:text-slate-200 dark:ring-emerald-900/50';
});

const iconClass = computed(() =>
    isStrong.value
        ? 'text-white'
        : props.row.tone === 'result'
          ? 'text-zinc-500 dark:text-zinc-400'
          : 'text-emerald-600 dark:text-emerald-400',
);
</script>

<template>
    <div>
        <div class="grid gap-2 md:grid-cols-[minmax(0,1fr)_15rem] md:gap-3">
            <!-- Tarjeta principal -->
            <div
                class="flex items-start gap-3 rounded-2xl border p-3 sm:gap-4 sm:p-4"
                :class="cardClass"
            >
                <span
                    class="grid size-10 shrink-0 place-items-center rounded-xl text-lg font-black sm:size-12 sm:text-xl"
                    :class="badgeClass"
                    aria-hidden="true"
                    >{{ row.badge ?? '=' }}</span
                >
                <component
                    :is="row.icon"
                    class="mt-1 hidden size-8 shrink-0 sm:block"
                    :class="iconClass"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3
                            class="font-extrabold tracking-tight uppercase"
                            :class="
                                row.tone === 'step'
                                    ? 'text-base sm:text-lg'
                                    : 'text-lg sm:text-2xl'
                            "
                        >
                            {{ row.title }}
                        </h3>
                        <span
                            v-if="row.systemOnly"
                            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold"
                            :class="
                                isStrong
                                    ? 'bg-white/15 text-white'
                                    : 'bg-teal-100 text-teal-800 dark:bg-teal-900/50 dark:text-teal-200'
                            "
                        >
                            <Sparkles class="size-3" /> Propio de este sistema
                        </span>
                    </div>
                    <p
                        v-if="amountFormula"
                        class="mt-0.5 text-sm tabular-nums sm:text-base"
                        :class="
                            isStrong ? 'text-white/90' : 'text-muted-foreground'
                        "
                    >
                        {{ amountFormula }}
                    </p>
                    <p
                        v-else-if="row.formula"
                        class="mt-0.5 text-sm font-semibold sm:text-base"
                    >
                        {{ row.formula }}
                    </p>
                    <p
                        v-if="!compact || row.tone === 'step'"
                        class="mt-0.5 text-sm"
                        :class="
                            isStrong ? 'text-white/85' : 'text-muted-foreground'
                        "
                    >
                        {{ row.description }}
                    </p>
                </div>
            </div>

            <!-- Nota o importe -->
            <div
                class="flex items-center rounded-2xl px-4 py-3 text-sm"
                :class="[
                    sideClass,
                    amount ? 'justify-end md:justify-center' : '',
                ]"
            >
                <span
                    v-if="amount"
                    class="text-xl font-black tabular-nums sm:text-2xl"
                    :class="
                        isStrong
                            ? 'text-emerald-600 dark:text-emerald-300'
                            : 'text-slate-900 dark:text-slate-100'
                    "
                    >{{ amount }}</span
                >
                <span v-else>{{ row.note }}</span>
            </div>
        </div>

        <!-- Flecha hacia la siguiente fila -->
        <div
            v-if="connector"
            class="flex justify-center py-0.5 md:pr-[15.75rem]"
            aria-hidden="true"
        >
            <ChevronDown
                class="size-5 text-emerald-500 dark:text-emerald-400"
                stroke-width="3"
            />
        </div>
    </div>
</template>
