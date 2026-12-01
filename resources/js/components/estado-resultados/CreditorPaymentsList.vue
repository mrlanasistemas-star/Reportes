<script setup lang="ts">
/**
 * CreditorPaymentsList — cuotas de la tabla del periodo contra el banco.
 *
 * La usa CreditStatusCard (dentro de un colapsable). Cada cuota muestra su estado de
 * PAGO según el banco (pagada / parcial / sin pago, con fechas programada y bancaria y,
 * si un cargo pagó varias cuotas, «1 cargo · N cuotas»); la cobertura de FONDOS
 * (aportaciones, FIFO) queda como dato secundario: nunca marca una cuota como pagada.
 * Debajo: cargos al acreedor sin cuota del periodo (otro periodo, ambiguo, extraordinario,
 * sin referencia) y reversos.
 *
 * Props:
 * - payments: pagos al acreedor del periodo (CreditPeriod.creditor_payments).
 * - basis: de dónde salieron los fondos (CreditApplication.basis).
 */
import {
    CheckCircle2,
    CircleAlert,
    CircleDashed,
    PieChart,
    Undo2,
} from 'lucide-vue-next';
import type { Component } from 'vue';
import { dmy } from './financialExpenses';
import type {
    CreditApplication,
    CreditorPaymentRow,
    CreditorPayments,
} from './financialExpenses';
import { mxn, num } from './types';

const props = defineProps<{
    payments: CreditorPayments;
    basis?: CreditApplication['basis'];
}>();

/** Ícono, color y texto corto del estado de PAGO de la cuota (sólo banco). */
function meta(r: CreditorPaymentRow): {
    icon: Component;
    cls: string;
    bar: string;
    label: string;
} {
    switch (r.paid_state) {
        case 'pagada':
            return {
                icon: CheckCircle2,
                cls: 'text-success',
                bar: 'bg-success',
                label:
                    r.status === 'atrasado'
                        ? 'Pagada (atrasada)'
                        : r.status === 'adelantado'
                          ? 'Pagada (adelantada)'
                          : 'Pagada',
            };
        case 'parcial':
            return {
                icon: PieChart,
                cls: 'text-warning',
                bar: 'bg-warning',
                label: 'Pago parcial',
            };
        default:
            return r.due
                ? {
                      icon: CircleAlert,
                      cls: 'text-danger',
                      bar: 'bg-danger',
                      label: r.ambiguous
                          ? 'Sin pago (cargo ambiguo)'
                          : 'Sin pago',
                  }
                : {
                      icon: CircleDashed,
                      cls: 'text-muted-foreground',
                      bar: 'bg-muted-foreground',
                      label: 'Aún no vence',
                  };
    }
}

/** Texto corto de la cobertura de FONDOS de la cuota (indicador). */
function fundsLabel(r: CreditorPaymentRow): string {
    if (r.coverage === 'cubierto') {
        return props.basis === 'aportaciones'
            ? 'con fondos de aportaciones'
            : 'con fondos';
    }

    return r.coverage === 'parcial' ? 'fondos parciales' : 'sin fondos';
}

/** % pagado (banco) de la cuota (barra). */
const pct = (r: CreditorPaymentRow) => {
    const exp = num(r.expected_payment);

    return exp > 0 ? Math.min(100, (num(r.detected_payment) / exp) * 100) : 0;
};

/** Rótulo del tipo de cargo sin cuota del periodo. */
const KIND: Record<string, string> = {
    otro_periodo: 'Otro periodo',
    ambiguo: 'Ambiguo',
    extraordinario: 'Extraordinario',
    sin_referencia: 'Sin referencia',
};
</script>

<template>
    <div class="space-y-3">
        <p
            v-if="!payments.rows.length"
            class="flex items-center gap-2 rounded-xl bg-muted/40 p-3 text-sm text-muted-foreground"
        >
            <CircleDashed class="size-4" /> Sin pagos programados en el periodo.
        </p>

        <ul v-else class="space-y-1.5">
            <li
                v-for="r in payments.rows"
                :key="r.row_id"
                class="grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-1 rounded-xl border px-3 py-2 text-sm"
            >
                <component
                    :is="meta(r).icon"
                    class="size-5 shrink-0"
                    :class="meta(r).cls"
                    aria-hidden="true"
                />
                <div class="min-w-0">
                    <p class="font-semibold tabular-nums">
                        Pago {{ r.number ?? '—' }}
                        <span class="font-normal text-muted-foreground"
                            >· {{ dmy(r.scheduled_date) }}</span
                        >
                    </p>
                    <p class="text-xs" :class="meta(r).cls">
                        {{ meta(r).label }}
                        <span
                            v-if="r.bank_date"
                            class="text-muted-foreground"
                            :title="
                                r.movements.map((m) => m.concept).join(' · ')
                            "
                            >· banco {{ dmy(r.bank_date) }}</span
                        >
                        <span
                            v-if="r.group"
                            class="ml-1 rounded-sm bg-info-soft px-1.5 text-[10px] text-info"
                            :title="`Cargo de ${mxn(r.group.amount)} por las cuotas ${r.group.numbers.join(', ')}`"
                            >1 cargo · {{ r.group.size }} cuotas</span
                        >
                    </p>
                    <p
                        v-if="r.coverage"
                        class="text-[11px] text-muted-foreground"
                    >
                        {{ fundsLabel(r) }}
                    </p>
                </div>
                <div class="text-right tabular-nums">
                    <p class="font-semibold">{{ mxn(r.detected_payment) }}</p>
                    <p class="text-xs text-muted-foreground">
                        de {{ mxn(r.expected_payment) }}
                    </p>
                </div>
                <div
                    class="col-span-3 flex items-center gap-2 text-xs tabular-nums"
                >
                    <div
                        class="h-1.5 flex-1 overflow-hidden rounded-full bg-muted"
                        role="img"
                        :aria-label="`Pagado ${pct(r).toFixed(0)}%`"
                    >
                        <span
                            class="block h-full rounded-full"
                            :class="meta(r).bar"
                            :style="{ width: `${pct(r)}%` }"
                        />
                    </div>
                    <span
                        v-if="num(r.difference) < 0 && r.due"
                        class="font-semibold text-danger"
                        >faltan {{ mxn(-num(r.difference)) }}</span
                    >
                </div>
            </li>
        </ul>

        <div v-if="payments.unscheduled.length" class="space-y-1">
            <p class="text-xs font-semibold">
                Cargos al acreedor sin cuota del periodo
            </p>
            <ul class="flex flex-wrap gap-1.5">
                <li
                    v-for="u in payments.unscheduled"
                    :key="u.fingerprint"
                    class="rounded-sm px-2.5 py-0.5 text-xs tabular-nums"
                    :class="
                        u.kind === 'otro_periodo'
                            ? 'bg-info-soft text-info'
                            : 'bg-warning-soft text-warning'
                    "
                    :title="u.reason ?? u.concept ?? ''"
                >
                    {{ dmy(u.date) }} · {{ mxn(u.amount) }}
                    <span v-if="u.kind" class="font-semibold"
                        >· {{ KIND[u.kind] ?? u.kind }}</span
                    >
                </li>
            </ul>
        </div>
        <div v-if="payments.reversals.length" class="space-y-1">
            <p class="flex items-center gap-1 text-xs font-semibold">
                <Undo2 class="size-3.5" /> Reversos del acreedor
            </p>
            <ul class="flex flex-wrap gap-1.5">
                <li
                    v-for="u in payments.reversals"
                    :key="u.fingerprint"
                    class="rounded-sm bg-info-soft px-2.5 py-0.5 text-xs text-info tabular-nums"
                    :title="u.concept ?? ''"
                >
                    {{ dmy(u.date) }} · {{ mxn(u.amount) }}
                </li>
            </ul>
        </div>
    </div>
</template>
