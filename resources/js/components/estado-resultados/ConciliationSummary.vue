<script setup lang="ts">
/**
 * ConciliationSummary — bloque «Del banco al resultado»: a dónde fueron los
 * movimientos bancarios del periodo.
 *
 * Lo usan SummaryView y la página EstadoResultados/Index. Muestra los
 * totales de cargos y abonos, el % clasificado (anillo de avance), una barra
 * apilada por importe (suman al ER, conciliados con ERP, transferencias,
 * fuera del ER y pendientes) y su leyenda; cada tramo filtra la tabla de
 * movimientos. Sin modo compacto añade los casos especiales (emparejamientos,
 * parciales, reversos, reembolsos, saldo ERP sin pago) y lo incorporado del
 * ERP fuera de Radiografía.
 *
 * Props:
 * - c: resumen de conciliación del dataset.
 * - movements: movimientos (para contar los que suman al ER).
 * - activeFilter: filtro de segmento activo en la tabla, o null.
 * - compact: versión reducida (sin ayudas ni casos especiales).
 * - canAccept: puede aceptar sugerencias (permiso y periodo abierto).
 *
 * Indicadores (01-dic-2026): devoluciones identificadas / aplicadas / ya en ERP / en
 * revisión, aportaciones LEROM y BBVA, pagos a acreedores, pagos sin conciliar e impuestos
 * por clasificar. Cada uno filtra la tabla (`ind:<clave>`); «Aplicar sugeridas» acepta en
 * lote las devoluciones en revisión que tienen sugerencia.
 *
 * Emits:
 * - filter(key): se eligió un segmento o indicador para filtrar la tabla.
 * - accept-suggestions(fingerprints): aplicar las sugerencias de devoluciones en revisión.
 */
import { ArrowDownToLine, Sparkles } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { INDICATOR_FILTERS, SEGMENT_FILTERS } from './movementFilters';
import { mxn, num } from './types';
import type { Dataset, Movement } from './types';

const props = defineProps<{
    c: Dataset['conciliation'];
    movements: Movement[];
    activeFilter: string | null;
    compact?: boolean;
    canAccept?: boolean;
}>();

const emit = defineEmits<{
    filter: [key: string];
    acceptSuggestions: [fingerprints: string[]];
}>();

/** Grupos de indicadores (claves de ConciliationIndicators::LABELS). */
const INDICATOR_GROUPS = [
    {
        label: 'Devoluciones',
        keys: ['dev_identificada', 'dev_aplicada', 'dev_erp', 'dev_ambigua'],
    },
    {
        label: 'Créditos',
        keys: [
            'aport_lerom',
            'aport_bbva',
            'pago_acreedor',
            'pago_sin_conciliar',
        ],
    },
    { label: 'Impuestos', keys: ['impuesto_pendiente'] },
];

/** Indicadores agrupados; un grupo sin movimientos no se muestra. */
const indicatorGroups = computed(() => {
    const list = props.c.indicadores ?? [];
    const byKey = new Map(list.map((i) => [i.key, i]));

    return INDICATOR_GROUPS.map((g) => ({
        label: g.label,
        items: g.keys
            .map((k) => byKey.get(k))
            .filter((i): i is NonNullable<typeof i> => !!i),
    })).filter((g) => g.items.some((i) => i.count > 0));
});

/** Devoluciones en revisión con sugerencia lista («Aplicar sugeridas»). */
const suggested = computed(
    () => props.c.devoluciones?.suggested_fingerprints ?? [],
);

/**
 * Tono del indicador: en revisión / sin conciliar / por clasificar = advertencia.
 * @param key clave del indicador.
 * @param count movimientos.
 */
function indicatorTone(key: string, count: number): string {
    if (!count) {
        return 'text-muted-foreground';
    }

    return ['dev_ambigua', 'pago_sin_conciliar', 'impuesto_pendiente'].includes(
        key,
    )
        ? 'text-warning'
        : 'text-foreground';
}

/** Color o patrón de cada segmento de la barra. */
const SWATCH: Record<string, string> = {
    reconocidos: 'bg-success',
    conciliados: 'bg-info',
    transferencias: 'bg-muted-foreground',
    fuera: 'bg-muted-foreground/45',
    pendientes: 'bg-warning',
};

/** Segmentos con importes tal cual vienen del dataset. */
const segments = computed(() => {
    const c = props.c;
    const reconocidosCount = props.movements.filter(
        SEGMENT_FILTERS.reconocidos.test,
    ).length;
    const list = [
        {
            key: 'reconocidos',
            count: reconocidosCount,
            amount: c.incorporado_bancos,
        },
        {
            key: 'conciliados',
            count: c.conciliados_erp.count,
            amount: c.conciliados_erp.amount,
        },
        {
            key: 'transferencias',
            count: c.transferencias.count,
            amount: c.transferencias.amount,
        },
        { key: 'fuera', count: c.fuera_er.count, amount: c.fuera_er.amount },
        {
            key: 'pendientes',
            count: c.pendientes.count,
            amount: c.pendientes.amount,
        },
    ].map((s) => ({ ...s, ...SEGMENT_FILTERS[s.key], swatch: SWATCH[s.key] }));
    const total = list.reduce((acc, s) => acc + Math.abs(num(s.amount)), 0);

    return list.map((s) => ({
        ...s,
        // Proporción visual; los segmentos con movimientos nunca desaparecen.
        width: total
            ? Math.max(
                  (Math.abs(num(s.amount)) / total) * 100,
                  s.count ? 1.5 : 0,
              )
            : 0,
    }));
});

/** Segmento bajo el cursor o con foco (muestra su tarjeta flotante). */
const hovered = ref<string | null>(null);

/** Casos especiales que trae el dataset (sólo se muestran si existen). */
const extras = computed(() => {
    const c = props.c;
    const out: Array<{
        label: string;
        value: string;
        hint: string;
        warn?: boolean;
    }> = [];

    for (const m of c.por_tipo_emparejamiento ?? []) {
        out.push({
            label: 'Emparejamiento ' + m.key,
            value: m.count + ' · ' + mxn(m.applied),
            hint: 'Pagos del banco conciliados con el ERP por tipo de emparejamiento.',
        });
    }

    if (c.parciales?.count) {
        out.push({
            label: 'Conciliaciones parciales',
            value:
                c.parciales.count +
                ' · excedente ' +
                mxn(c.parciales.excedente_pendiente),
            hint: 'Parte del pago concilió con el ERP; el excedente queda por clasificar.',
            warn: true,
        });
    }

    if (c.reversos?.count) {
        out.push({
            label: 'Reversos',
            value: c.reversos.count + ' · ' + mxn(c.reversos.amount),
            hint: 'Cargos y su devolución en el mismo periodo: se anulan entre sí.',
        });
    }

    if (c.reembolsos_vinculados?.count) {
        out.push({
            label: 'Reembolsos vinculados',
            value:
                c.reembolsos_vinculados.count +
                ' · ' +
                mxn(c.reembolsos_vinculados.amount),
            hint: 'Reembolsos que reducen la misma línea del gasto original.',
        });
    }

    if (c.erp_saldo_pendiente_pago && num(c.erp_saldo_pendiente_pago)) {
        out.push({
            label: 'Saldo ERP sin pago',
            value: mxn(c.erp_saldo_pendiente_pago),
            hint: 'Requisiciones ERP pagadas sólo en parte según el banco.',
            warn: true,
        });
    }

    return out;
});
/** % clasificado; null = no llegó nada del banco (no se presume 100%). */
const reviewed = computed<number | null>(() => {
    const total = Math.max(
        props.c.movimientos_en_periodo || 0,
        props.c.pendientes.count,
    );

    return total === 0
        ? null
        : Math.round(((total - props.c.pendientes.count) / total) * 100);
});
</script>

<template>
    <section class="app-section p-4 md:p-5" aria-label="Del banco al resultado">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="flex items-start gap-3">
                <div>
                    <h3 class="app-section-title">Del banco al resultado</h3>
                    <p class="text-xs text-muted-foreground">
                        {{ c.movimientos_en_periodo.toLocaleString('es-MX') }}
                        movimientos en el periodo · cargos
                        <b class="text-foreground tabular-nums">{{
                            mxn(c.total_cargos)
                        }}</b>
                        · abonos
                        <b class="text-foreground tabular-nums">{{
                            mxn(c.total_abonos)
                        }}</b>
                        <template v-if="c.fuera_periodo">
                            · {{ c.fuera_periodo }} fuera del periodo</template
                        >
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <div class="text-right">
                    <p class="text-xs text-muted-foreground">Clasificado</p>
                    <p
                        class="text-2xl font-semibold tabular-nums"
                        :class="
                            reviewed === null
                                ? 'text-muted-foreground'
                                : reviewed === 100
                                  ? 'text-success'
                                  : 'text-warning'
                        "
                    >
                        {{ reviewed === null ? '—' : `${reviewed}%` }}
                    </p>
                    <p
                        v-if="reviewed === null"
                        class="text-[11px] text-muted-foreground"
                    >
                        Sin movimientos todavía
                    </p>
                </div>
                <svg
                    viewBox="0 0 36 36"
                    class="size-12 -rotate-90"
                    aria-hidden="true"
                >
                    <circle
                        cx="18"
                        cy="18"
                        r="15.5"
                        fill="none"
                        class="stroke-muted"
                        stroke-width="4"
                    />
                    <circle
                        cx="18"
                        cy="18"
                        r="15.5"
                        fill="none"
                        stroke-width="4"
                        stroke-linecap="round"
                        class="transition-[stroke-dasharray] duration-700"
                        :class="
                            reviewed === 100
                                ? 'stroke-success'
                                : 'stroke-warning'
                        "
                        :stroke-dasharray="`${((reviewed ?? 0) / 100) * 97.4} 97.4`"
                    />
                </svg>
            </div>
        </div>

        <!-- Barra apilada: cada tramo es clicable y filtra la tabla -->
        <div
            class="relative mt-5 flex h-3 w-full gap-0.5 rounded-full"
            role="group"
            aria-label="Composición de los movimientos del banco por importe"
            @mouseleave="hovered = null"
        >
            <button
                v-for="(s, i) in segments.filter((x) => x.width > 0)"
                :key="s.key"
                type="button"
                class="group/seg relative h-full min-w-2 transition-[filter,opacity] duration-200 first:rounded-l-full last:rounded-r-full hover:brightness-110 focus-visible:z-10 focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                :class="[
                    s.swatch,
                    activeFilter && activeFilter !== s.key ? 'opacity-40' : '',
                    activeFilter === s.key
                        ? 'ring-2 ring-foreground ring-offset-2 ring-offset-card'
                        : '',
                ]"
                :style="{ width: `${s.width}%` }"
                :aria-label="`${s.label}: ${s.count} movimientos, ${mxn(s.amount)}. Filtrar tabla`"
                @mouseenter="hovered = s.key"
                @focus="hovered = s.key"
                @click="emit('filter', s.key)"
            >
                <span
                    class="pointer-events-none absolute top-[calc(100%+8px)] z-20 w-60 rounded-lg border bg-popover p-3 text-left text-xs text-popover-foreground shadow-soft-lg transition duration-150"
                    :class="[
                        hovered === s.key
                            ? 'translate-y-0 opacity-100'
                            : '-translate-y-1 opacity-0',
                        i === 0 ? 'left-0' : 'right-0',
                    ]"
                >
                    <span class="block font-semibold">{{ s.label }}</span>
                    <span
                        class="mt-0.5 block text-base font-semibold tabular-nums"
                        >{{ mxn(s.amount) }}</span
                    >
                    <span class="block text-muted-foreground"
                        >{{
                            s.count.toLocaleString('es-MX')
                        }}
                        movimiento(s)</span
                    >
                    <span class="mt-1.5 block text-muted-foreground">{{
                        s.hint
                    }}</span>
                    <span class="mt-1.5 block font-medium text-primary"
                        >Clic para verlos en la tabla</span
                    >
                </span>
            </button>
            <div
                v-if="!segments.some((x) => x.width > 0)"
                class="flex h-full w-full items-center rounded-full bg-muted text-xs text-muted-foreground"
            >
                Aún no hay movimientos de banco procesados en este periodo.
            </div>
        </div>

        <!-- Leyenda accionable -->
        <div
            class="mt-5 grid gap-px overflow-hidden rounded-lg border bg-border"
            :class="
                compact
                    ? 'grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5 [&>*:last-child:nth-child(odd)]:col-span-2 2xl:[&>*:last-child:nth-child(odd)]:col-span-1'
                    : 'grid-cols-2 lg:grid-cols-5 [&>*:last-child:nth-child(odd)]:col-span-2 lg:[&>*:last-child:nth-child(odd)]:col-span-1'
            "
        >
            <button
                v-for="s in segments"
                :key="s.key"
                type="button"
                class="group flex min-w-0 flex-col gap-1 bg-card p-3 text-left transition-colors hover:bg-hover focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none focus-visible:ring-inset"
                :class="[
                    activeFilter === s.key
                        ? 'bg-selected hover:bg-selected'
                        : '',
                    hovered === s.key && activeFilter !== s.key
                        ? 'bg-hover'
                        : '',
                ]"
                @mouseenter="hovered = s.key"
                @mouseleave="hovered = null"
                @click="emit('filter', s.key)"
            >
                <span
                    class="flex items-center gap-2 text-xs font-medium text-muted-foreground"
                >
                    <span
                        class="size-2 shrink-0 rounded-full"
                        :class="s.swatch"
                    />
                    {{ s.label }}
                </span>
                <span
                    class="font-semibold tabular-nums"
                    :class="compact ? 'text-sm' : 'text-lg'"
                    >{{ mxn(s.amount) }}</span
                >
                <span class="text-xs text-muted-foreground"
                    >{{ s.count.toLocaleString('es-MX') }} movimiento(s)</span
                >
                <span
                    v-if="!compact"
                    class="line-clamp-2 text-[11px] leading-snug text-muted-foreground"
                    >{{ s.hint }}</span
                >
            </button>
        </div>

        <!-- Indicadores: cada uno filtra la tabla -->
        <div
            v-if="!compact && indicatorGroups.length"
            class="mt-4 space-y-2"
            aria-label="Indicadores de conciliación"
        >
            <div
                v-for="g in indicatorGroups"
                :key="g.label"
                class="flex flex-wrap items-center gap-1.5"
            >
                <span
                    class="w-24 shrink-0 text-xs font-semibold text-muted-foreground"
                    >{{ g.label }}</span
                >
                <button
                    v-for="i in g.items"
                    :key="i.key"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs transition-colors hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none disabled:cursor-default disabled:opacity-50"
                    :class="
                        activeFilter === 'ind:' + i.key
                            ? 'border-foreground bg-selected'
                            : 'bg-card'
                    "
                    :aria-pressed="activeFilter === 'ind:' + i.key"
                    :disabled="!i.count && activeFilter !== 'ind:' + i.key"
                    :title="
                        (INDICATOR_FILTERS[i.key]?.hint ?? i.label) +
                        (i.tax_rows
                            ? ` Incluye ${i.tax_rows} renglón(es) del archivo de impuestos.`
                            : '')
                    "
                    @click="emit('filter', 'ind:' + i.key)"
                >
                    <span>{{ i.label }}</span>
                    <b
                        class="tabular-nums"
                        :class="indicatorTone(i.key, i.count)"
                        >{{ i.count.toLocaleString('es-MX') }}</b
                    >
                    <span
                        v-if="i.count"
                        class="text-muted-foreground tabular-nums"
                        >{{ mxn(i.amount) }}</span
                    >
                </button>
                <button
                    v-if="
                        g.label === 'Devoluciones' &&
                        canAccept &&
                        suggested.length
                    "
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-warning-border bg-warning-soft px-2.5 py-1 text-xs font-semibold text-warning transition hover:brightness-95 focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none"
                    title="Acepta la sugerencia de las devoluciones en revisión que tienen una"
                    @click="emit('acceptSuggestions', suggested)"
                >
                    <Sparkles class="size-3.5" />
                    Aplicar sugeridas ({{ suggested.length }})
                </button>
            </div>
        </div>

        <div
            v-if="!compact && extras.length"
            class="mt-3 flex flex-wrap gap-2"
            aria-label="Casos especiales de conciliación"
        >
            <span
                v-for="x in extras"
                :key="x.label"
                class="inline-flex items-center gap-1.5 rounded-sm border px-2 py-0.5 text-xs"
                :class="
                    x.warn
                        ? 'border-warning-border bg-warning-soft text-warning'
                        : 'bg-muted/40'
                "
                :title="x.hint"
            >
                <b>{{ x.label }}</b>
                <span class="tabular-nums">{{ x.value }}</span>
            </span>
        </div>
        <p
            v-if="
                !compact &&
                (c.erp_fuera_radiografia.count ||
                    num(c.incorporado_erp_fuera_radiografia))
            "
            class="mt-3 flex items-start gap-1.5 text-xs text-muted-foreground"
        >
            <ArrowDownToLine class="mt-0.5 size-3.5 shrink-0" />
            Además, del ERP fuera de Radiografía se incorporan
            <b class="text-foreground tabular-nums">{{
                mxn(c.incorporado_erp_fuera_radiografia)
            }}</b>
            ({{ c.erp_fuera_radiografia.count }} registros por
            {{ mxn(c.erp_fuera_radiografia.amount) }}).
        </p>
    </section>
</template>
