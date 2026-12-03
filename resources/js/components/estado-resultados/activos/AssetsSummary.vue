<script setup lang="ts">
/**
 * AssetsSummary — cabecera de la pestaña «Activos (D&A)».
 *
 * La usa AssetsPanel. Muestra la depreciación y la amortización que reconoce el periodo, el valor
 * en libros total al cierre del periodo y los movimientos CAPEX por registrar. Si en Ajustes hay
 * una captura manual que gana sobre los activos, lo avisa con la diferencia.
 *
 * Props:
 * - summary: AssetsPanelData['summary'].
 * - periodLabel: nombre del periodo.
 */
import { computed } from 'vue';
import { mxn } from '../types';
import type { AssetsPanelData } from './assets';

const props = defineProps<{
    summary: AssetsPanelData['summary'];
    periodLabel: string;
}>();

/** Conceptos donde la captura manual de Ajustes gana sobre los activos. */
const manualWins = computed(() =>
    props.summary.adjustments.filter(
        (a) => a.origin === 'manual' && a.state !== 'sin_informacion',
    ),
);

/** Tarjetas del resumen. */
const tiles = computed(() => [
    {
        key: 'dep',
        label: 'Depreciación del periodo',
        value: mxn(props.summary.depreciation),
        hint: 'Bienes físicos',
    },
    {
        key: 'amo',
        label: 'Amortización del periodo',
        value: mxn(props.summary.amortization),
        hint: 'Intangibles',
    },
    {
        key: 'book',
        label: 'Valor en libros',
        value: mxn(props.summary.book_value),
        hint: `Al cierre de ${props.periodLabel} · costo ${mxn(props.summary.cost)}`,
    },
    {
        key: 'pending',
        label: 'Por registrar',
        value: String(props.summary.pending),
        hint:
            props.summary.pending > 0
                ? `${mxn(props.summary.pending_amount)} en compras CAPEX`
                : 'Sin compras pendientes',
    },
]);
</script>

<template>
    <div class="space-y-2">
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div
                v-for="t in tiles"
                :key="t.key"
                class="rounded-2xl border bg-card p-4 shadow-soft-xs"
                :class="
                    t.key === 'pending' && summary.pending > 0
                        ? 'border-warning-border'
                        : ''
                "
            >
                <p class="text-xs font-semibold text-muted-foreground">
                    {{ t.label }}
                </p>
                <p class="mt-1 text-xl font-semibold tabular-nums">
                    {{ t.value }}
                </p>
                <p class="mt-0.5 text-[11px] text-muted-foreground">
                    {{ t.hint }}
                </p>
            </div>
        </div>
        <p
            v-for="a in manualWins"
            :key="a.concept"
            class="rounded-2xl border border-warning-border bg-warning-soft p-3 text-xs text-warning"
        >
            En Ajustes hay una captura manual de
            <b>{{
                a.concept === 'depreciacion' ? 'depreciación' : 'amortización'
            }}</b>
            ({{ mxn(a.amount) }}) y gana sobre los activos<template
                v-if="a.difference && Number(a.difference) !== 0"
            >
                · diferencia {{ mxn(a.difference) }}</template
            >. Para usar el cálculo de activos, regresa ese concepto a «Sin
            información» en Ajustes.
        </p>
    </div>
</template>
