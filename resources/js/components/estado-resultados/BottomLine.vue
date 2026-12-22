<script setup lang="ts">
/**
 * BottomLine — bloque «Utilidad neta» del resumen del Estado de Resultados.
 *
 * Lo usa KpiStrip. Muestra la utilidad neta en grande (con animación de
 * conteo y su variación contra la comparativa) y, debajo, la cascada del
 * EBITDA a la utilidad neta. Cada línea se puede seleccionar para ver su
 * detalle. Un importe sin información se muestra como «Pendiente» (nunca
 * $0) y se marca qué falta capturar en Ajustes. En el consolidado cierra con
 * los retiros de Dirección General y socios y el resultado después de retiros
 * (en rojo si quedó negativo, con la frase que lo explica).
 *
 * Props:
 * - dataset: dataset del reporte (resultados y completitud).
 * - active: clave de la línea seleccionada, o null.
 * - rows: renglones de la comparativa por clave (para la variación).
 * - comparable: si hay contra qué comparar.
 * - loading: si la comparativa se está cargando.
 * - against: nombre del periodo contra el que se compara.
 *
 * Emits:
 * - select(key): se eligió una línea (o la utilidad neta).
 */
import { CircleHelp } from 'lucide-vue-next';
import { computed } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useCountUp } from '@/composables/estado-resultados/useCountUp';
import type { CompRow } from './comparativas';
import { CONCEPT_HELP } from './conceptHelp';
import DeltaChip from './DeltaChip.vue';
import { isNegative, mxn, num } from './types';
import type { Dataset } from './types';

/**
 * Del EBITDA a la utilidad neta, como un renglón de libro: cada línea dice qué se
 * resta o se suma y el resultado final queda abajo. Un importe sin información
 * (null) se presenta como «Pendiente», nunca como $0.
 */
const props = defineProps<{
    dataset: Dataset;
    active: string | null;
    rows: Map<string, CompRow>;
    comparable: boolean;
    loading?: boolean;
    against?: string | null;
}>();

const emit = defineEmits<{ select: [key: string] }>();

/** Resultados calculados del periodo. */
const r = computed(() => props.dataset.results);
/** Utilidad neta, o null si falta información. */
const neta = computed(() => r.value.utilidad_neta ?? null);
/** Utilidad neta animada (conteo progresivo) para la cifra grande. */
const shown = useCountUp(() => num(neta.value));
/** Conceptos que faltan para calcular la utilidad neta. */
const missing = computed(
    () => props.dataset.completeness.utilidad_neta?.missing ?? [],
);
/** Conceptos que faltan para el EBIT (se marcan en Depreciación y amortización). */
const ebitMissing = computed(
    () => props.dataset.completeness.ebit?.missing ?? [],
);
/** Conceptos que faltan para el EBT y que no faltaban ya en el EBIT. */
const ebtMissing = computed(() =>
    (props.dataset.completeness.ebt?.missing ?? []).filter(
        (m) => !ebitMissing.value.includes(m),
    ),
);

/** Motivo corto de «Pendiente»: lo que falta, empezando por el ISR si es el caso. */
const pendingWhy = computed(() => {
    const m = missing.value;

    if (r.value.isr === null || r.value.isr === undefined) {
        return 'Falta capturar el ISR del periodo.';
    }

    return m.length
        ? `Falta: ${m[0]}${m.length > 1 ? ` y ${m.length - 1} más` : ''}.`
        : 'Falta información.';
});

/** De qué activos sale la depreciación (los primeros, para no alargar el bloque). */
const daParts = computed(() => {
    const all = props.dataset.statement.flatMap((b) =>
        b.type === 'section' && b.key === 'da'
            ? b.lines.flatMap((l) => l.details ?? [])
            : [],
    );

    return { shown: all.slice(0, 3), more: Math.max(0, all.length - 3) };
});

/** Líneas de la cascada EBITDA → ISR con su signo, importe y lo que falta. */
const lines = computed(() => [
    {
        key: 'ebitda',
        sign: '',
        label: 'EBITDA',
        // Versiones con el modelo anterior guardan el EBITDA como ebitda_final.
        value: r.value.ebitda ?? r.value.ebitda_final ?? null,
        total: true,
        gap: [] as string[],
    },
    {
        key: 'depreciacion_amortizacion',
        sign: '−',
        label: 'Depreciación y amortización',
        value: r.value.depreciacion_amortizacion ?? null,
        total: false,
        gap: ebitMissing.value,
    },
    {
        key: 'ebit',
        sign: '=',
        label: 'EBIT',
        value: r.value.ebit ?? null,
        total: true,
        gap: [],
    },
    {
        key: 'resultado_financiero_neto',
        sign: '±',
        label: 'Resultado financiero neto',
        value: r.value.resultado_financiero_neto ?? null,
        total: false,
        gap: ebtMissing.value,
    },
    {
        key: 'ebt',
        sign: '=',
        label: 'Antes de impuestos (EBT)',
        value: r.value.ebt ?? null,
        total: true,
        gap: [],
    },
    {
        key: 'isr',
        sign: '−',
        label: 'ISR',
        value: r.value.isr ?? null,
        total: false,
        gap: [],
    },
]);

/**
 * Retiros de DG y socios (sólo consolidado; versiones aprobadas antes del
 * 25-nov-2026 no los traen y no se muestran).
 */
const retiros = computed(() => {
    const w = props.dataset.withdrawals;

    if (!w?.applies || !('retiros_dg_socios' in r.value)) {
        return null;
    }

    const after = r.value.resultado_despues_retiros ?? null;

    return {
        amount: r.value.retiros_dg_socios ?? null,
        after,
        label:
            w.base === 'ebt'
                ? 'Después de retiros (antes de ISR)'
                : 'Después de retiros',
        negative: w.negative || (after !== null && isNegative(after)),
        explain: w.explain,
        count: w.count,
        parts: w.by_category ?? [],
    };
});

/** Renglón de comparativa de la utilidad neta (para DeltaChip). */
const netaRow = computed(() => props.rows.get('utilidad_neta') ?? null);
</script>

<template>
    <div class="flex h-full flex-col gap-4">
        <div>
            <div class="flex items-center gap-1.5">
                <h3 class="text-[13px] font-medium text-muted-foreground">
                    Utilidad neta
                </h3>
                <Tooltip>
                    <TooltipTrigger as-child>
                        <button
                            type="button"
                            class="rounded-full text-muted-foreground transition hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                            aria-label="Qué es la utilidad neta"
                        >
                            <CircleHelp class="size-3.5" />
                        </button>
                    </TooltipTrigger>
                    <TooltipContent class="max-w-xs">{{
                        CONCEPT_HELP.utilidad_neta
                    }}</TooltipContent>
                </Tooltip>
            </div>
            <button
                type="button"
                class="mt-1 block rounded-lg text-left transition focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                :aria-pressed="active === 'utilidad_neta'"
                :aria-label="`Utilidad neta: ${neta === null ? 'pendiente. ' + pendingWhy : mxn(neta)}`"
                @click="emit('select', 'utilidad_neta')"
            >
                <span
                    v-if="neta !== null"
                    class="block text-[2rem] leading-none font-semibold tracking-tight tabular-nums"
                    :class="
                        isNegative(neta) ? 'text-danger' : 'text-foreground'
                    "
                    >{{ mxn(shown) }}</span
                >
                <span
                    v-else
                    class="inline-flex items-center rounded-sm border border-warning-border bg-warning-soft px-2.5 py-1 text-xl leading-none font-semibold text-warning"
                    >Pendiente</span
                >
            </button>
            <p v-if="neta === null" class="mt-2 text-sm text-warning">
                {{ pendingWhy }} No se presenta como $0.
            </p>
            <p v-else class="mt-1.5">
                <DeltaChip
                    :row="netaRow"
                    :comparable="comparable"
                    :loading="loading"
                    :against="against"
                />
            </p>
        </div>

        <!-- Cascada del EBITDA a la utilidad neta -->
        <ol
            class="mt-auto divide-y divide-border overflow-hidden rounded-lg bg-card text-sm shadow-soft-xs"
            aria-label="Del EBITDA a la utilidad neta"
        >
            <li v-for="l in lines" :key="l.key">
                <button
                    type="button"
                    class="grid w-full grid-cols-[1rem_minmax(0,1fr)_auto] items-baseline gap-2 px-3 py-1.5 text-left transition hover:bg-hover focus-visible:bg-hover focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none focus-visible:ring-inset"
                    :class="[
                        active === l.key ? 'bg-selected' : '',
                        l.total ? 'font-semibold' : '',
                    ]"
                    :aria-pressed="active === l.key"
                    @click="emit('select', l.key)"
                >
                    <span
                        class="text-center text-muted-foreground"
                        aria-hidden="true"
                        >{{ l.sign }}</span
                    >
                    <span class="min-w-0 truncate" :title="l.label">
                        {{ l.label }}
                        <span
                            v-if="l.gap.length"
                            class="ml-1 inline-block size-1.5 -translate-y-0.5 rounded-full bg-warning"
                            :title="`Sin información: ${l.gap.join(', ')}`"
                        />
                        <span v-if="l.gap.length" class="sr-only"
                            >(sin información: {{ l.gap.join(', ') }})</span
                        >
                    </span>
                    <span
                        class="text-right tabular-nums"
                        :class="
                            l.value === null
                                ? 'font-semibold text-warning'
                                : isNegative(l.value)
                                  ? 'text-danger'
                                  : ''
                        "
                        >{{
                            l.value === null ? 'Pendiente' : mxn(l.value)
                        }}</span
                    >
                    <span
                        v-if="
                            l.key === 'depreciacion_amortizacion' &&
                            daParts.shown.length
                        "
                        class="col-span-2 col-start-2 text-xs text-muted-foreground"
                    >
                        <span
                            v-for="(d, i) in daParts.shown"
                            :key="i"
                            class="block"
                            >{{ d.label }}: {{ mxn(d.amount) }} ({{
                                d.note
                            }})</span
                        >
                        <span v-if="daParts.more" class="block"
                            >y {{ daParts.more }} más: haz clic para
                            verlos</span
                        >
                    </span>
                </button>
            </li>
            <li>
                <button
                    type="button"
                    class="grid w-full grid-cols-[1rem_minmax(0,1fr)_auto] items-baseline gap-2 bg-muted/50 px-3 py-2 text-left font-semibold transition hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none focus-visible:ring-inset"
                    :aria-pressed="active === 'utilidad_neta'"
                    @click="emit('select', 'utilidad_neta')"
                >
                    <span
                        class="text-center text-muted-foreground"
                        aria-hidden="true"
                        >=</span
                    >
                    <span>Utilidad neta</span>
                    <span
                        class="text-right tabular-nums"
                        :class="
                            neta === null
                                ? 'text-warning'
                                : isNegative(neta)
                                  ? 'text-danger'
                                  : 'text-success'
                        "
                        >{{ neta === null ? 'Pendiente' : mxn(neta) }}</span
                    >
                </button>
            </li>
            <!-- Consolidado: retiros de DG y socios, después de la utilidad -->
            <template v-if="retiros">
                <li>
                    <button
                        type="button"
                        class="grid w-full grid-cols-[1rem_minmax(0,1fr)_auto] items-baseline gap-2 px-3 py-1.5 text-left transition hover:bg-hover focus-visible:bg-hover focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none focus-visible:ring-inset"
                        :class="
                            active === 'retiros_dg_socios' ? 'bg-selected' : ''
                        "
                        :aria-pressed="active === 'retiros_dg_socios'"
                        :title="CONCEPT_HELP.retiros_dg_socios"
                        @click="emit('select', 'retiros_dg_socios')"
                    >
                        <span
                            class="text-center text-muted-foreground"
                            aria-hidden="true"
                            >−</span
                        >
                        <span class="min-w-0 truncate"
                            >Retiros DG y otras marcas
                            <span class="text-xs text-muted-foreground"
                                >· {{ retiros.count }} mov.</span
                            ></span
                        >
                        <span
                            class="text-right tabular-nums"
                            :class="
                                retiros.amount === null
                                    ? 'font-semibold text-warning'
                                    : ''
                            "
                            >{{
                                retiros.amount === null
                                    ? 'Pendiente'
                                    : mxn(retiros.amount)
                            }}</span
                        >
                        <span
                            v-if="retiros.parts.length"
                            class="col-span-2 col-start-2 text-xs text-muted-foreground"
                        >
                            <span
                                v-for="p in retiros.parts"
                                :key="p.label"
                                class="block"
                                >{{ p.label }}: {{ mxn(p.amount) }} ({{
                                    p.count
                                }}
                                mov.)</span
                            >
                        </span>
                    </button>
                </li>
                <li>
                    <button
                        type="button"
                        class="w-full px-3 py-2 text-left font-semibold transition focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none focus-visible:ring-inset"
                        :class="
                            retiros.negative
                                ? 'bg-danger-soft hover:bg-danger-soft dark:hover:bg-danger-soft'
                                : 'bg-muted/50 hover:bg-muted'
                        "
                        :aria-pressed="active === 'resultado_despues_retiros'"
                        @click="emit('select', 'resultado_despues_retiros')"
                    >
                        <span
                            class="grid grid-cols-[1rem_minmax(0,1fr)_auto] items-baseline gap-2"
                        >
                            <span
                                class="text-center text-muted-foreground"
                                aria-hidden="true"
                                >=</span
                            >
                            <span class="min-w-0 truncate">{{
                                retiros.label
                            }}</span>
                            <span
                                class="text-right tabular-nums"
                                :class="
                                    retiros.after === null
                                        ? 'text-warning'
                                        : retiros.negative
                                          ? 'text-danger'
                                          : 'text-success'
                                "
                                >{{
                                    retiros.after === null
                                        ? 'Pendiente'
                                        : mxn(retiros.after)
                                }}</span
                            >
                        </span>
                        <span
                            v-if="retiros.explain"
                            class="mt-0.5 block pl-6 text-xs font-medium"
                            :class="
                                retiros.negative
                                    ? 'text-danger'
                                    : 'text-muted-foreground'
                            "
                            >{{ retiros.explain }}</span
                        >
                    </button>
                </li>
            </template>
        </ol>
        <p
            v-if="ebitMissing.length || ebtMissing.length"
            class="-mt-2 flex items-center gap-1.5 text-xs text-muted-foreground"
        >
            <span class="size-1.5 rounded-full bg-warning" aria-hidden="true" />
            Línea sin información capturada: se registra en Ajustes.
        </p>
    </div>
</template>
