<script setup lang="ts">
/**
 * StepInspector — panel lateral que explica el paso elegido de la cascada.
 *
 * Se usa en SummaryView, junto a ResultWaterfall. Muestra tipo de paso,
 * importe (o «Pendiente»), % sobre ingresos, cómo se obtiene (fórmula y, para
 * resultados, la ecuación con los pasos anteriores), qué información falta, las
 * líneas que lo forman y botones para ir al estado de resultados o a los
 * movimientos del banco que suman ahí.
 *
 * Props:
 * - meta: StepMeta del paso a explicar (null = invita a elegir uno).
 * - steps: todos los pasos de la cascada (para armar la ecuación).
 * - pinned: false cuando se muestra una vista previa (hover) y no el paso fijado.
 *
 * Emits:
 * - openStatement(sectionKey): abrir el bloque del estado de resultados.
 * - openMovements(filterKey): abrir movimientos con filtro `line:<clave>`.
 */
import {
    ArrowUpRight,
    CircleAlert,
    CircleCheck,
    ListTree,
    Lock,
    MousePointerClick,
    Rows3,
} from 'lucide-vue-next';
import { computed } from 'vue';
import LineDetails from './LineDetails.vue';
import type { StepMeta } from './storyline';
import { isNegative, isZero, mxn, num, pct } from './types';
import type { WaterfallStep } from './types';

const props = defineProps<{
    meta: StepMeta | null;
    steps: WaterfallStep[];
    pinned: boolean;
}>();

const emit = defineEmits<{
    openStatement: [sectionKey: string];
    openMovements: [filterKey: string];
}>();

/** Para un resultado: el saldo anterior y los pasos que se le restan (todo del dataset). */
const equation = computed(() => {
    const m = props.meta;

    if (!m || m.step.type === 'delta') {
        return [];
    }

    const i = props.steps.findIndex((s) => s.key === m.step.key);
    const rows: WaterfallStep[] = [];

    for (let j = i - 1; j >= 0; j--) {
        let s = props.steps[j];

        // Con ISR pendiente el resultado después de retiros parte del EBT, no de la utilidad (pendiente).
        if (
            s.type !== 'delta' &&
            m.step.base === 'ebt' &&
            s.key === 'utilidad_neta'
        ) {
            s = props.steps.find((x) => x.key === 'ebt') ?? s;
        }

        rows.unshift(s);

        if (s.type !== 'delta') {
            break;
        }
    }

    return rows;
});

/** Líneas del paso: las de su categoría de OPEX o las de su sección. */
const source = computed(() => {
    const m = props.meta;

    if (!m) {
        return null;
    }

    if (m.category) {
        return {
            title: m.category.label,
            applies: m.category.applies,
            note: m.category.note,
            lines: m.category.lines,
        };
    }

    return m.section
        ? {
              title: m.section.title,
              applies: m.section.applies,
              note: m.section.note,
              lines: m.section.lines,
          }
        : null;
});

/** Líneas con el ancho relativo de su barra (vacío si la sección no aplica). */
const lines = computed(() => {
    const s = source.value;

    if (!s || !s.applies) {
        return [];
    }

    const max = Math.max(1, ...s.lines.map((l) => Math.abs(num(l.amount))));

    return s.lines.map((l) => ({
        ...l,
        width: (Math.abs(num(l.amount)) / max) * 100,
    }));
});

/** El paso no tiene importe todavía. */
const pending = computed(
    () =>
        !!props.meta &&
        (props.meta.step.amount === null || props.meta.step.pending === true),
);
/** Filtro de movimientos: la categoría de OPEX o la sección. */
const lineKey = computed(() =>
    props.meta?.category
        ? props.meta.category.key
        : (props.meta?.section?.key ?? ''),
);
</script>

<template>
    <aside
        class="flex min-h-full flex-col border-t pt-4 lg:border-t-0 lg:border-l lg:pt-0 lg:pl-5"
        aria-live="polite"
    >
        <!-- Sin paso elegido -->
        <div
            v-if="!meta"
            class="flex flex-1 flex-col items-center justify-center gap-2 py-10 text-center text-sm text-muted-foreground"
        >
            <MousePointerClick class="size-7 text-info" />
            <p class="font-semibold text-foreground">
                Elige un paso de la cascada
            </p>
            <p class="max-w-64 text-xs">
                Verás de dónde sale la cifra, su fórmula y las líneas que la
                forman.
            </p>
        </div>

        <template v-else>
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <p
                        class="flex items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        {{
                            meta.category
                                ? 'Categoría de OPEX'
                                : meta.step.group === 'retiros'
                                  ? 'Se resta después de la utilidad (no es OPEX)'
                                  : meta.step.type === 'delta'
                                    ? 'Se resta o suma en este paso'
                                    : 'Resultado'
                        }}
                        <span v-if="!pinned" class="text-info"
                            >· vista previa</span
                        >
                    </p>
                    <h3 class="mt-0.5 text-lg leading-tight font-semibold">
                        {{ meta.step.label }}
                    </h3>
                </div>
                <span
                    class="inline-flex shrink-0 items-center gap-1 rounded-sm px-2 py-0.5 text-[11px] font-semibold"
                    :class="
                        meta.complete
                            ? 'bg-success-soft text-success'
                            : 'bg-warning-soft text-warning'
                    "
                >
                    <CircleCheck v-if="meta.complete" class="size-3.5" />
                    <CircleAlert v-else class="size-3.5" />
                    {{ meta.complete ? 'Completo' : 'Preliminar' }}
                </span>
            </div>

            <p
                v-if="pending"
                class="mt-2 inline-flex w-fit items-center rounded-sm border border-warning-border bg-warning-soft px-2.5 py-1 text-xl font-semibold text-warning"
            >
                Pendiente
            </p>
            <p
                v-else
                class="mt-2 text-3xl font-semibold tracking-tight tabular-nums"
                :class="isNegative(meta.step.amount) ? 'text-danger' : ''"
            >
                {{ mxn(meta.step.amount) }}
            </p>
            <p
                v-if="meta.result?.note || (pending && meta.section?.note)"
                class="mt-1 text-xs font-semibold"
                :class="meta.result?.negative ? 'text-danger' : 'text-warning'"
            >
                {{ meta.result?.note ?? meta.section?.note }}
            </p>
            <p
                v-if="
                    !pending &&
                    (meta.category?.total.pct ??
                        meta.result?.pct ??
                        meta.section?.total.pct)
                "
                class="text-xs text-muted-foreground"
            >
                {{
                    pct(
                        meta.category?.total.pct ??
                            meta.result?.pct ??
                            meta.section?.total.pct,
                    )
                }}
                de los ingresos operativos
            </p>

            <!-- Fórmula -->
            <div class="mt-4 rounded-xl bg-muted/50 p-3 text-xs">
                <p class="font-semibold">Cómo se obtiene</p>
                <p class="mt-0.5 text-muted-foreground">{{ meta.formula }}</p>
                <ul v-if="equation.length" class="mt-2 space-y-1 tabular-nums">
                    <li
                        v-for="s in equation"
                        :key="s.key"
                        class="flex justify-between gap-2"
                    >
                        <!-- El importe de un delta ya trae su signo (resta = negativo):
                             no se antepone «−» para no mostrar un doble negativo. -->
                        <span class="truncate">{{ s.label }}</span>
                        <span
                            :class="isNegative(s.amount) ? 'text-danger' : ''"
                            >{{
                                s.amount === null ? 'Pendiente' : mxn(s.amount)
                            }}</span
                        >
                    </li>
                    <li
                        class="flex justify-between gap-2 border-t pt-1 font-semibold"
                    >
                        <span>= {{ meta.step.label }}</span>
                        <span>{{
                            pending ? 'Pendiente' : mxn(meta.step.amount)
                        }}</span>
                    </li>
                </ul>
                <p
                    v-if="meta.sources.length"
                    class="mt-2 text-muted-foreground"
                >
                    <span class="font-semibold text-foreground">Fuente:</span>
                    {{ meta.sources.join(' · ') }}
                </p>
            </div>

            <!-- Qué falta -->
            <div
                v-if="!meta.complete && meta.missing.length"
                class="mt-3 rounded-lg border border-warning-border bg-warning-soft p-3 text-xs text-foreground"
            >
                <p class="font-semibold">Falta información (no se asume $0)</p>
                <p class="mt-0.5">{{ meta.missing.join(', ') }}</p>
            </div>

            <!-- Líneas de la sección -->
            <div v-if="source" class="mt-4 min-h-0 flex-1">
                <p class="mb-2 text-xs font-semibold">
                    Líneas que lo forman
                    <span class="font-normal text-muted-foreground"
                        >· {{ source.lines.length }}</span
                    >
                </p>
                <p
                    v-if="!source.applies"
                    class="text-xs text-muted-foreground italic"
                >
                    {{ source.note }}
                </p>
                <p
                    v-else-if="!lines.length"
                    class="text-xs text-muted-foreground"
                >
                    Sin líneas con importe en este periodo.
                </p>
                <ul v-else class="max-h-64 space-y-1.5 overflow-y-auto pr-1">
                    <li v-for="l in lines" :key="l.key" class="text-xs">
                        <span class="flex items-center justify-between gap-2">
                            <span
                                class="flex min-w-0 items-center gap-1 truncate"
                                :class="
                                    l.state === 'sin_informacion'
                                        ? 'text-muted-foreground italic'
                                        : ''
                                "
                                :title="l.hint ?? l.label"
                            >
                                <Lock
                                    v-if="
                                        l.redacted || l.state === 'restringido'
                                    "
                                    class="size-3 shrink-0"
                                />
                                {{ l.label }}
                            </span>
                            <span
                                class="shrink-0 tabular-nums"
                                :class="
                                    isZero(l.amount)
                                        ? 'text-muted-foreground'
                                        : 'font-semibold'
                                "
                                >{{
                                    l.state === 'sin_informacion'
                                        ? 'Sin información'
                                        : mxn(l.amount)
                                }}</span
                            >
                        </span>
                        <LineDetails :details="l.details" class="mt-1" />
                        <span
                            class="mt-0.5 block h-1 overflow-hidden rounded-full bg-muted"
                        >
                            <span
                                class="block h-full rounded-full bg-success/80 transition-[width] duration-500"
                                :style="{ width: `${l.width}%` }"
                            />
                        </span>
                    </li>
                </ul>
            </div>

            <!-- Acciones -->
            <div class="mt-4 flex flex-wrap gap-2 border-t pt-3">
                <button
                    v-if="meta.section || meta.result"
                    type="button"
                    class="inline-flex h-8 items-center gap-1.5 rounded-md border border-input bg-card px-3 text-xs font-medium shadow-soft-xs transition-colors hover:bg-hover focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                    @click="emit('openStatement', meta.blockKey)"
                >
                    <ListTree class="size-3.5" /> Ver en el estado de resultados
                    <ArrowUpRight class="size-3.5" />
                </button>
                <button
                    v-if="meta.movementCount"
                    type="button"
                    class="inline-flex h-8 items-center gap-1.5 rounded-md border border-input bg-card px-3 text-xs font-medium shadow-soft-xs transition-colors hover:bg-hover focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                    @click="emit('openMovements', `line:${lineKey}`)"
                >
                    <Rows3 class="size-3.5" />
                    {{ meta.movementCount }} movimiento(s) del banco suman aquí
                    <ArrowUpRight class="size-3.5" />
                </button>
            </div>
        </template>
    </aside>
</template>
