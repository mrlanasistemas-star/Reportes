<script setup lang="ts">
/**
 * StatementTable — tabla del Estado de Resultados (pestaña «Estado de resultados»).
 *
 * Se usa en pages/EstadoResultados/Index. Recorre los bloques en orden: las
 * secciones (Ingresos, OPEX con sus categorías, D&A, financiero, ISR) son
 * colapsables y muestran líneas, total, subtotales y cuántos movimientos del
 * banco suman ahí; los resultados (EBITDA, EBIT, EBT, Utilidad neta) son
 * renglones oscuros con fórmula y aviso «Preliminar» si les falta información.
 * Cada renglón trae la barra de peso sobre ingresos (ShareBar). En el
 * consolidado, después de la utilidad neta vienen los retiros de Dirección
 * General y socios (no son OPEX; con la lista de sus movimientos) y el
 * resultado después de retiros (en rojo si quedó negativo).
 *
 * Props:
 * - blocks: bloques del statement (secciones y resultados).
 * - movements: movimientos del dataset, para contar los que suman a cada línea.
 * - highlight: bloque a revelar y resaltar al cambiar ('ebitda', 'da', 'opex:<categoría>'…).
 * - withdrawals: bloque de retiros del dataset (opcional; versiones anteriores no lo traen).
 *
 * Emits:
 * - openMovements(filterKey): abrir movimientos con filtro `line:<clave>`.
 */
import {
    ChevronDown,
    ChevronsDownUp,
    ChevronsUpDown,
    Info,
    Lock,
    Rows3,
} from 'lucide-vue-next';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import LineDetails from './LineDetails.vue';
import ShareBar from './ShareBar.vue';
import { isNegative, isZero, mxn, pct } from './types';
import type {
    Movement,
    StatementBlock,
    StatementLine,
    StatementResult,
    Withdrawals,
} from './types';
import WithdrawalItemsList from './WithdrawalItemsList.vue';

const props = defineProps<{
    blocks: StatementBlock[];
    movements: Movement[];
    /** Bloque a resaltar: 'ebitda', 'da', u 'opex:<categoría>'. */
    highlight: string | null;
    /** Retiros de DG y socios (sólo consolidado; ausente en versiones anteriores). */
    withdrawals?: Withdrawals | null;
}>();

const emit = defineEmits<{ openMovements: [filterKey: string] }>();

/** Estado colapsado por clave de sección o `opex:<categoría>`. */
const collapsed = reactive<Record<string, boolean>>({});
/** Contenedor de la tabla (para buscar el bloque a resaltar). */
const root = ref<HTMLElement | null>(null);
/** Bloque que parpadea tras revelarlo (null = ninguno). */
const flash = ref<string | null>(null);

/** Movimientos incluidos en el resultado por clave de línea/sección. */
const movementCount = computed(() => {
    const map: Record<string, number> = {};

    for (const m of props.movements) {
        if (m.impact.included && m.impact.line) {
            map[m.impact.line] = (map[m.impact.line] ?? 0) + 1;
        }
    }

    return map;
});

/** Claves colapsables: secciones y categorías de OPEX. */
const collapsible = computed(() =>
    props.blocks.flatMap((b) =>
        b.type === 'section'
            ? [b.key, ...(b.categories ?? []).map((c) => `opex:${c.key}`)]
            : [],
    ),
);
/** true si todas las secciones y categorías están contraídas. */
const allCollapsed = computed(() =>
    collapsible.value.every((k) => collapsed[k]),
);

/** Contrae todo o expande todo según el estado actual. */
function toggleAll(): void {
    const v = !allCollapsed.value;
    collapsible.value.forEach((k) => (collapsed[k] = v));
}

/** Temporizador que apaga el resaltado. */
let flashTimer: ReturnType<typeof setTimeout> | undefined;

/**
 * Expande el bloque (y el OPEX si es una categoría), lo desplaza a la vista y
 * lo resalta 1.8 s.
 * @param key clave del bloque (null = nada).
 */
async function reveal(key: string | null): Promise<void> {
    if (!key) {
        return;
    }

    collapsed[key] = false;

    if (key.startsWith('opex:')) {
        collapsed.opex = false;
    }

    await nextTick();
    const el = root.value?.querySelector<HTMLElement>(
        `[data-er-block="${CSS.escape(key)}"]`,
    );

    if (!el) {
        return;
    }

    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    flash.value = key;
    clearTimeout(flashTimer);
    flashTimer = setTimeout(() => (flash.value = null), 1800);
}

/** Revela el bloque cada vez que cambia `highlight` (también al montar). */
watch(() => props.highlight, reveal, { immediate: true });

/**
 * Indica si la línea está restringida para el usuario (redactada o «restringido»).
 * @param l línea del estado.
 */
const restrictedLine = (l: StatementLine) =>
    l.redacted || l.state === 'restringido';
/** Colores de fondo por renglón de resultado; los demás usan pizarra. */
const RESULT_TONE: Record<string, string> = {
    ebitda: 'bg-selected',
    utilidad_neta: 'bg-selected',
    resultado_despues_retiros: 'bg-selected',
};

/**
 * Tono del renglón de resultado: el resultado después de retiros va en rojo si
 * quedó negativo (tomaron dinero del flujo siguiente).
 * @param b renglón de resultado.
 */
function resultTone(b: StatementResult): string {
    if (b.key === 'resultado_despues_retiros' && b.negative) {
        return 'bg-danger text-white dark:text-background dark:bg-danger-soft';
    }

    return RESULT_TONE[b.key] ?? 'bg-muted/60';
}
</script>

<template>
    <div ref="root" class="app-section overflow-clip">
        <!-- Encabezado fijo de columnas con «Expandir / Contraer todo» -->
        <div
            class="sticky top-[3.75rem] z-10 grid grid-cols-[minmax(0,1fr)_8.5rem] items-center gap-x-4 border-b bg-muted/95 px-4 py-2 text-xs font-medium text-muted-foreground backdrop-blur sm:grid-cols-[minmax(0,1fr)_8.5rem_4rem] xl:grid-cols-[minmax(0,1fr)_minmax(8rem,24rem)_9rem_4.5rem]"
        >
            <span class="flex items-center gap-2">
                Concepto
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium whitespace-nowrap transition-colors hover:bg-hover hover:text-foreground"
                    @click="toggleAll"
                >
                    <component
                        :is="allCollapsed ? ChevronsUpDown : ChevronsDownUp"
                        class="size-3.5"
                    />
                    {{ allCollapsed ? 'Expandir todo' : 'Contraer todo' }}
                </button>
            </span>
            <span class="hidden xl:block">Peso sobre los ingresos</span>
            <span class="text-right">Importe MXN</span>
            <span class="hidden text-right sm:block">% ingresos</span>
        </div>

        <template v-for="b in blocks" :key="b.key">
            <!-- Separador: lo que sigue va después de la utilidad neta -->
            <p
                v-if="b.type === 'section' && b.withdrawal"
                class="border-b bg-warning-soft px-4 py-1.5 text-xs font-medium text-warning"
            >
                Después de la utilidad neta · no es OPEX y no cambia el EBITDA
            </p>
            <!-- Sección (con categorías si es OPEX) -->
            <div
                v-if="b.type === 'section'"
                :data-er-block="b.key"
                class="border-b transition-colors duration-700 last:border-b-0"
                :class="flash === b.key ? 'bg-selected' : ''"
            >
                <div class="flex items-center gap-2 px-4 pt-4 pb-2">
                    <button
                        type="button"
                        class="flex min-w-0 flex-1 items-center gap-2.5 rounded-md text-left text-sm font-semibold transition-colors hover:text-foreground/80"
                        :aria-expanded="!collapsed[b.key]"
                        @click="collapsed[b.key] = !collapsed[b.key]"
                    >
                        <span
                            class="flex size-6 shrink-0 items-center justify-center rounded-sm border text-[11px] font-medium text-muted-foreground tabular-nums"
                            >{{ b.step ?? b.number }}</span
                        >
                        <span class="truncate">{{ b.title }}</span>
                        <span
                            v-if="b.restricted"
                            class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-muted px-1.5 py-px text-[11px] font-medium text-muted-foreground"
                            ><Lock class="size-3" /> Detalle restringido</span
                        >
                        <span
                            v-if="b.state === 'pendiente'"
                            class="shrink-0 rounded-sm border border-warning-border bg-warning-soft px-2 py-px text-[10px] font-semibold text-warning"
                            >Pendiente</span
                        >
                        <span
                            v-if="b.withdrawal"
                            class="shrink-0 rounded-sm border border-warning-border bg-warning-soft px-2 py-px text-[10px] font-semibold text-warning"
                            >No es OPEX</span
                        >
                        <ChevronDown
                            class="size-4 shrink-0 text-muted-foreground transition-transform"
                            :class="collapsed[b.key] ? '-rotate-90' : ''"
                        />
                    </button>
                    <button
                        v-if="movementCount[b.key]"
                        type="button"
                        class="inline-flex h-7 shrink-0 items-center gap-1 rounded-md px-2 text-xs font-medium text-muted-foreground tabular-nums transition-colors hover:bg-hover hover:text-foreground"
                        :title="`Ver los ${movementCount[b.key]} movimientos de banco que suman a esta sección`"
                        @click="emit('openMovements', `line:${b.key}`)"
                    >
                        <Rows3 class="size-3" /> {{ movementCount[b.key] }} mov.
                    </button>
                </div>

                <p
                    v-if="b.note"
                    class="px-4 pb-2 pl-12 text-xs"
                    :class="
                        b.state === 'pendiente'
                            ? 'font-semibold text-warning'
                            : 'text-muted-foreground italic'
                    "
                >
                    {{ b.note }}
                </p>

                <div v-show="!collapsed[b.key]">
                    <!-- OPEX: una sub-sección por categoría -->
                    <template v-if="b.categories?.length">
                        <div
                            v-for="c in b.categories"
                            :key="c.key"
                            :data-er-block="`opex:${c.key}`"
                            class="transition-colors duration-700"
                            :class="
                                flash === `opex:${c.key}` ? 'bg-selected' : ''
                            "
                        >
                            <div
                                class="grid grid-cols-[minmax(0,1fr)_8.5rem] items-center gap-x-4 px-4 py-1.5 text-sm sm:grid-cols-[minmax(0,1fr)_8.5rem_4rem] xl:grid-cols-[minmax(0,1fr)_minmax(8rem,24rem)_9rem_4.5rem]"
                            >
                                <span
                                    class="flex min-w-0 items-center gap-1.5 pl-4 sm:pl-8"
                                >
                                    <button
                                        type="button"
                                        class="flex min-w-0 items-center gap-1.5 rounded-sm font-medium transition-colors hover:text-foreground/80"
                                        :aria-expanded="
                                            !collapsed[`opex:${c.key}`]
                                        "
                                        @click="
                                            collapsed[`opex:${c.key}`] =
                                                !collapsed[`opex:${c.key}`]
                                        "
                                    >
                                        <ChevronDown
                                            class="size-3.5 shrink-0 text-muted-foreground transition-transform"
                                            :class="
                                                collapsed[`opex:${c.key}`]
                                                    ? '-rotate-90'
                                                    : ''
                                            "
                                        />
                                        <span class="truncate">{{
                                            c.label
                                        }}</span>
                                    </button>
                                    <Lock
                                        v-if="c.restricted"
                                        class="size-3.5 shrink-0 text-muted-foreground"
                                    />
                                    <button
                                        v-if="movementCount[c.key]"
                                        type="button"
                                        class="shrink-0 rounded-sm px-1.5 text-[11px] font-medium text-muted-foreground tabular-nums transition-colors hover:bg-hover hover:text-foreground"
                                        @click="
                                            emit(
                                                'openMovements',
                                                `line:${c.key}`,
                                            )
                                        "
                                    >
                                        {{ movementCount[c.key] }} mov.
                                    </button>
                                </span>
                                <ShareBar
                                    :pct="c.total.pct"
                                    tone="cost"
                                    strong
                                />
                                <span
                                    class="text-right font-semibold tabular-nums"
                                    >{{
                                        c.total.amount === null
                                            ? 'Pendiente'
                                            : mxn(c.total.amount)
                                    }}</span
                                >
                                <span
                                    class="hidden text-right text-xs text-muted-foreground tabular-nums sm:block"
                                    >{{ pct(c.total.pct) }}</span
                                >
                            </div>
                            <div v-show="!collapsed[`opex:${c.key}`]">
                                <p
                                    v-if="!c.lines.length"
                                    class="px-4 pb-1.5 pl-16 text-xs text-muted-foreground"
                                >
                                    Sin líneas en este periodo.
                                </p>
                                <div
                                    v-for="l in c.lines"
                                    :key="l.key"
                                    class="group grid grid-cols-[minmax(0,1fr)_8.5rem] items-center gap-x-4 px-4 py-1 text-[13px] transition-colors hover:bg-hover sm:grid-cols-[minmax(0,1fr)_8.5rem_4rem] xl:grid-cols-[minmax(0,1fr)_minmax(8rem,24rem)_9rem_4.5rem]"
                                >
                                    <span
                                        class="flex min-w-0 items-center gap-1.5 pl-8 sm:pl-16"
                                    >
                                        <Lock
                                            v-if="restrictedLine(l)"
                                            class="size-3 shrink-0 text-muted-foreground"
                                        />
                                        <span
                                            class="truncate"
                                            :class="
                                                restrictedLine(l) ||
                                                l.state === 'sin_informacion'
                                                    ? 'text-muted-foreground italic'
                                                    : ''
                                            "
                                            :title="l.hint ?? l.label"
                                            >{{ l.label }}</span
                                        >
                                    </span>
                                    <ShareBar :pct="l.pct" tone="cost" />
                                    <span
                                        class="text-right tabular-nums"
                                        :class="
                                            isZero(l.amount)
                                                ? 'text-muted-foreground'
                                                : ''
                                        "
                                        >{{ mxn(l.amount) }}</span
                                    >
                                    <span
                                        class="hidden text-right text-xs text-muted-foreground tabular-nums sm:block"
                                        >{{ pct(l.pct) }}</span
                                    >
                                </div>
                            </div>
                        </div>
                    </template>

                    <!-- Resto de secciones: líneas directas -->
                    <template v-else>
                        <p
                            v-if="!b.lines.length"
                            class="px-4 pb-2 pl-12 text-xs text-muted-foreground"
                        >
                            Sin líneas en este periodo.
                        </p>
                        <div
                            v-for="l in b.lines"
                            :key="l.key"
                            class="group grid grid-cols-[minmax(0,1fr)_8.5rem] items-center gap-x-4 px-4 py-1.5 text-sm transition-colors hover:bg-hover sm:grid-cols-[minmax(0,1fr)_8.5rem_4rem] xl:grid-cols-[minmax(0,1fr)_minmax(8rem,24rem)_9rem_4.5rem]"
                        >
                            <span
                                class="flex min-w-0 items-center gap-1.5 pl-4 sm:pl-8"
                            >
                                <Lock
                                    v-if="restrictedLine(l)"
                                    class="size-3.5 shrink-0 text-muted-foreground"
                                />
                                <span
                                    class="truncate"
                                    :class="
                                        l.state === 'sin_informacion' ||
                                        restrictedLine(l)
                                            ? 'text-muted-foreground italic'
                                            : ''
                                    "
                                    >{{ l.label }}</span
                                >
                                <span
                                    v-if="l.state === 'sin_informacion'"
                                    class="shrink-0 rounded-sm bg-warning-soft px-1.5 text-[11px] font-medium text-warning"
                                    >Sin información</span
                                >
                                <Tooltip v-if="l.hint || l.source">
                                    <TooltipTrigger as-child>
                                        <button
                                            type="button"
                                            class="shrink-0 rounded text-muted-foreground/60 opacity-60 transition group-hover:opacity-100 hover:text-foreground focus-visible:opacity-100"
                                            :aria-label="`De dónde sale: ${l.label}`"
                                        >
                                            <Info class="size-3.5" />
                                        </button>
                                    </TooltipTrigger>
                                    <TooltipContent class="max-w-xs">
                                        <p class="font-semibold">
                                            Fuente: {{ l.source }}
                                        </p>
                                        <p v-if="l.hint">{{ l.hint }}</p>
                                    </TooltipContent>
                                </Tooltip>
                            </span>
                            <ShareBar
                                :pct="l.pct"
                                :tone="b.key === 'ingresos' ? 'income' : 'cost'"
                            />
                            <span
                                class="text-right tabular-nums"
                                :class="
                                    l.state === 'sin_informacion' ||
                                    isZero(l.amount)
                                        ? 'text-muted-foreground'
                                        : isNegative(l.amount)
                                          ? 'text-danger'
                                          : ''
                                "
                                >{{
                                    l.state === 'sin_informacion'
                                        ? '—'
                                        : mxn(l.amount)
                                }}</span
                            >
                            <span
                                class="hidden text-right text-xs text-muted-foreground tabular-nums sm:block"
                                >{{ pct(l.pct) }}</span
                            >
                            <LineDetails
                                :details="l.details"
                                class="col-span-full mt-1 ml-4 max-w-xl sm:ml-8"
                            />
                        </div>
                        <!-- Retiros: movimientos que los forman -->
                        <WithdrawalItemsList
                            v-if="b.withdrawal && withdrawals?.applies"
                            :withdrawals="withdrawals"
                        />
                    </template>
                </div>

                <!-- Total de la sección y subtotales -->
                <div
                    class="mt-1 grid grid-cols-[minmax(0,1fr)_8.5rem] items-center gap-x-4 border-t px-4 py-2.5 text-sm font-semibold sm:grid-cols-[minmax(0,1fr)_8.5rem_4rem] xl:grid-cols-[minmax(0,1fr)_minmax(8rem,24rem)_9rem_4.5rem]"
                >
                    <span class="truncate pl-4 sm:pl-8">{{
                        b.total.label
                    }}</span>
                    <ShareBar
                        :pct="b.total.pct"
                        :tone="b.key === 'ingresos' ? 'income' : 'cost'"
                        strong
                    />
                    <span
                        class="text-right tabular-nums"
                        :class="
                            b.total.amount === null
                                ? 'text-warning'
                                : isNegative(b.total.amount)
                                  ? 'text-danger'
                                  : ''
                        "
                        >{{
                            b.total.amount === null
                                ? 'Pendiente'
                                : mxn(b.total.amount)
                        }}</span
                    >
                    <span
                        class="hidden text-right text-xs text-muted-foreground tabular-nums sm:block"
                        >{{ pct(b.total.pct) }}</span
                    >
                </div>
                <p
                    v-if="b.subtotals"
                    class="flex flex-wrap gap-x-4 px-4 pb-3 pl-12 text-xs text-muted-foreground"
                >
                    <span v-for="s in b.subtotals" :key="s.label"
                        >{{ s.label }}:
                        <b class="text-foreground tabular-nums">{{
                            mxn(s.amount)
                        }}</b></span
                    >
                </p>
            </div>

            <!-- Resultado: EBITDA (único), EBIT, EBT, Utilidad neta -->
            <div
                v-else
                :data-er-block="b.key"
                class="grid grid-cols-[minmax(0,1fr)_8.5rem] items-center gap-x-4 border-b px-4 py-3.5 transition-shadow duration-700 last:border-b-0 sm:grid-cols-[minmax(0,1fr)_8.5rem_4rem] xl:grid-cols-[minmax(0,1fr)_minmax(8rem,24rem)_9rem_4.5rem]"
                :class="[
                    resultTone(b),
                    flash === b.key ? 'ring-2 ring-ring ring-inset' : '',
                ]"
            >
                <div class="min-w-0">
                    <p
                        class="flex flex-wrap items-center gap-2 text-[15px] font-semibold"
                    >
                        {{ b.label }}
                        <Tooltip v-if="!b.complete && b.amount !== null">
                            <TooltipTrigger as-child>
                                <span
                                    class="cursor-help rounded-sm bg-warning-soft px-1.5 text-[11px] font-medium text-warning"
                                    >Preliminar</span
                                >
                            </TooltipTrigger>
                            <TooltipContent class="max-w-xs">
                                No se asume $0. Falta:
                                {{ b.missing.join(', ') }}.
                            </TooltipContent>
                        </Tooltip>
                    </p>
                    <p class="truncate text-xs text-muted-foreground">
                        {{ b.formula }}
                    </p>
                    <p
                        v-if="b.note"
                        class="text-xs font-medium"
                        :class="b.negative ? 'text-danger' : 'text-warning'"
                    >
                        {{ b.note }}
                    </p>
                </div>
                <ShareBar :pct="b.pct" tone="result" strong />
                <span
                    v-if="b.amount === null"
                    class="justify-self-end rounded-sm border border-warning-border bg-warning-soft px-2 py-0.5 text-sm font-medium text-warning"
                    >Pendiente</span
                >
                <span
                    v-else
                    class="text-right text-base font-semibold tabular-nums"
                    :class="isNegative(b.amount) ? 'text-danger' : ''"
                    >{{ mxn(b.amount) }}</span
                >
                <span
                    class="hidden text-right text-xs font-medium text-muted-foreground tabular-nums sm:block"
                    >{{ pct(b.pct) }}</span
                >
            </div>
        </template>
    </div>
</template>
