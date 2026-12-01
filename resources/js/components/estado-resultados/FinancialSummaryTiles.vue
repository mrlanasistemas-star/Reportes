<script setup lang="ts">
/**
 * FinancialSummaryTiles — cabecera visual de «Gastos financieros».
 *
 * La usa FinancialExpensesPanel. Fila de KPI (previsto, pagado conciliado en banco,
 * aportaciones con su cobertura de fondos, costo financiero reconocido —preliminar si
 * aplica— y efecto en EBT) y una barra que parte el pago en capital / interés /
 * comisión / IVA.
 *
 * Props:
 * - summary: resumen del periodo (FinancialExpenseService::panel → summary).
 * - scheduled: pago total según tablas (respaldo cuando aún no hay cargos observados).
 */
import { computed } from 'vue';
import type { FinancialSummary } from './financialExpenses';
import FinInfoTip from './FinInfoTip.vue';
import { mxn, num } from './types';

const props = defineProps<{ summary: FinancialSummary; scheduled: string }>();

/** Previsto que aún no tiene pago conciliado (para el subtítulo del pagado). */
const unpaid = computed(() => num(props.summary.unpaid_scheduled ?? '0'));

/** Partes del pago previsto; el ancho es proporcional a su suma (sólo visual). */
const parts = computed(() => {
    const s = props.summary;
    const list = [
        {
            key: 'capital',
            label: 'Capital',
            amount: s.principal_informative,
            cls: 'bg-muted-foreground',
        },
        {
            key: 'interes',
            label: 'Interés',
            amount: s.interest_recognized,
            cls: 'bg-danger',
        },
        {
            key: 'comision',
            label: 'Comisión',
            amount: s.commission_recognized,
            cls: 'bg-danger/70 dark:bg-danger/80',
        },
        {
            key: 'iva',
            label: 'IVA',
            amount: s.vat_separated,
            cls: 'bg-warning/70 dark:bg-warning/80',
        },
    ];
    const total = list.reduce((t, p) => t + Math.abs(num(p.amount)), 0) || 1;

    return list.map((p) => ({
        ...p,
        pct: (Math.abs(num(p.amount)) / total) * 100,
    }));
});

/** Tiles de la fila de KPI. */
const tiles = computed(() => {
    const s = props.summary;

    return [
        {
            key: 'previsto',
            label: 'Previsto',
            value: s.expected_payment ?? props.scheduled,
            sub: '',
            subCls: '',
            cls: '',
            box: 'bg-card',
            help: 'Cuotas de las tablas de amortización con fecha dentro del periodo.',
        },
        {
            key: 'pagado',
            label: 'Pagado conciliado',
            value: s.paid_reconciled ?? '0',
            sub:
                unpaid.value > 0
                    ? `Sin pago ${mxn(unpaid.value)}`
                    : 'Todo conciliado',
            subCls: unpaid.value > 0 ? 'text-danger' : 'text-success',
            cls: 'text-success',
            box: 'bg-card',
            help: `Cargos al acreedor conciliados contra la tabla en el banco.\nObservado al acreedor: ${mxn(s.observed_payment)}.`,
        },
        {
            key: 'aportado',
            label: 'Aportaciones',
            value: s.contributions_total,
            sub: `Fondos ${mxn(s.funds_coverage ?? s.applied_payment ?? '0')}`,
            subCls: 'text-muted-foreground',
            cls: 'text-info',
            box: 'bg-card',
            help: 'Depósitos de sucursales para el crédito.\nNo son ingreso ni pago: la cobertura de fondos es sólo un indicador.',
        },
        {
            key: 'costo',
            label: 'Costo financiero',
            value: s.financial_cost,
            sub: s.preliminary ? 'Preliminar' : '',
            subCls: 'text-warning',
            cls: 'text-danger',
            box: 'bg-card',
            help: `Interés ${mxn(s.interest_recognized)} + comisión ${mxn(s.commission_recognized)}.\nComisión programada ${mxn(s.commission_scheduled ?? '0')} · pagada ${mxn(s.commission_paid ?? '0')}.\nSegún la política de cada crédito; preliminar mientras no esté aprobada o falten pagos.`,
        },
        {
            key: 'ebt',
            label: 'Efecto en EBT',
            value: s.ebt_effect,
            sub: '',
            subCls: '',
            cls: 'text-danger',
            box: 'border-danger-border bg-danger-soft',
            help: 'Lo que reduce el resultado antes de impuestos (una sola vez, en el consolidado). Capital e IVA nunca.',
        },
    ];
});
</script>

<template>
    <section
        aria-label="Resumen de gastos financieros"
        class="space-y-3 rounded-xl border bg-card p-4 shadow-soft-xs"
    >
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
            <div
                v-for="t in tiles"
                :key="t.key"
                class="rounded-xl border p-3"
                :class="[
                    t.box,
                    t.key === 'ebt' ? 'col-span-2 sm:col-span-1' : '',
                ]"
            >
                <p
                    class="flex items-center gap-1 text-[11px] font-medium text-muted-foreground"
                >
                    {{ t.label }}
                    <FinInfoTip :text="t.help" :label="`Qué es ${t.label}`" />
                </p>
                <p
                    class="mt-0.5 truncate text-base font-semibold tabular-nums sm:text-lg"
                    :class="t.cls"
                >
                    {{ mxn(t.value) }}
                </p>
                <p
                    v-if="t.sub"
                    class="text-xs font-semibold tabular-nums"
                    :class="t.subCls"
                >
                    {{ t.sub }}
                </p>
            </div>
        </div>

        <div>
            <div
                class="flex h-3 w-full gap-px overflow-hidden rounded-full bg-muted"
                role="img"
                :aria-label="
                    parts.map((p) => `${p.label} ${mxn(p.amount)}`).join(', ')
                "
            >
                <span
                    v-for="p in parts.filter((x) => x.pct > 0)"
                    :key="p.key"
                    class="h-full transition-[width] duration-500"
                    :class="p.cls"
                    :style="{ width: `${p.pct}%` }"
                    :title="`${p.label}: ${mxn(p.amount)}`"
                />
            </div>
            <ul
                class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs"
            >
                <li
                    v-for="p in parts"
                    :key="p.key"
                    class="flex items-center gap-1.5"
                    :class="p.pct > 0 ? '' : 'opacity-45'"
                >
                    <span class="size-2.5 rounded-sm" :class="p.cls" />
                    {{ p.label }}
                    <b class="tabular-nums">{{ mxn(p.amount) }}</b>
                </li>
                <li class="ml-auto text-muted-foreground">
                    El capital queda fuera del Estado de Resultados
                </li>
            </ul>
        </div>
    </section>
</template>
