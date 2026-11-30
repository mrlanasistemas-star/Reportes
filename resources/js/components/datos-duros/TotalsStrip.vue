<script setup lang="ts">
/**
 * TotalsStrip — resumen del conjunto FILTRADO (cambia con cada letra o chip).
 * Son sumas de las filas visibles, no el consolidado de la empresa.
 *
 * Izquierda: EBITDA y margen con el reparto del ingreso (nómina, OPEX y lo que
 * queda). Derecha: la operación — colocación, recuperación, cartera y mora.
 */
import { computed } from 'vue';
import AnimatedValue from '@/components/datos-duros/AnimatedValue.vue';
import ProfitSplitBar from '@/components/datos-duros/ProfitSplitBar.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { money, moneyCompact, num, percent } from '@/lib/format';
import { moraTone } from '@/lib/hardData';

const props = defineProps<{
    totals: {
        count: number;
        active: number;
        placement: number;
        operations: number;
        recovery: number;
        portfolio: number;
        overdue: number;
        moraPct: number;
        payroll: number;
        opex: number;
        income: number;
        totalExpenses: number;
        ebitda: number;
        marginPct: number;
    };
    loading?: boolean;
}>();

const MORA_TEXT = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;

const share = (part: number) =>
    props.totals.income > 0 ? (part / props.totals.income) * 100 : 0;

const legend = computed(() => [
    { label: 'Nómina', value: props.totals.payroll, dot: 'bg-slate-400' },
    { label: 'OPEX', value: props.totals.opex, dot: 'bg-amber-400' },
    {
        label: props.totals.ebitda < 0 ? 'Pérdida' : 'EBITDA',
        value: props.totals.ebitda,
        dot: props.totals.ebitda < 0 ? 'bg-danger' : 'bg-success',
    },
]);

const operation = computed(() => {
    const t = props.totals;

    return [
        {
            label: 'Colocación',
            n: t.placement,
            fmt: moneyCompact,
            full: money(t.placement),
            hint: `${num(t.operations)} créditos`,
        },
        {
            label: 'Recuperación',
            n: t.recovery,
            fmt: moneyCompact,
            full: money(t.recovery),
            hint: 'Cobrado en el periodo',
        },
        {
            label: 'Cartera',
            n: t.portfolio,
            fmt: moneyCompact,
            full: money(t.portfolio),
            hint: `${moneyCompact(t.overdue)} vencida`,
        },
    ];
});
</script>

<template>
    <section
        aria-label="Resumen de lo que estás viendo"
        class="grid overflow-hidden rounded-2xl border border-border bg-card lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]"
    >
        <!-- Rentabilidad -->
        <div class="p-5 sm:p-6">
            <div
                class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1"
            >
                <p class="text-sm font-medium text-muted-foreground">
                    EBITDA de
                    <span class="font-semibold text-foreground tabular-nums">{{
                        num(totals.count)
                    }}</span>
                    colaborador{{ totals.count === 1 ? '' : 'es' }}
                </p>
                <p
                    v-if="!loading"
                    class="text-sm text-muted-foreground tabular-nums"
                >
                    Margen
                    <AnimatedValue
                        :class="[
                            'font-semibold',
                            totals.marginPct < 0
                                ? 'text-danger'
                                : 'text-foreground',
                        ]"
                        :value="totals.marginPct"
                        :format="percent"
                    />
                </p>
            </div>

            <Skeleton v-if="loading" class="mt-3 h-11 w-52" />
            <p
                v-else
                :class="[
                    'mt-1 text-4xl font-bold tracking-tight tabular-nums sm:text-[2.75rem] sm:leading-tight',
                    totals.ebitda < 0 ? 'text-danger' : 'text-foreground',
                ]"
                :title="money(totals.ebitda)"
            >
                <AnimatedValue :value="totals.ebitda" :format="money" />
            </p>

            <div class="mt-5">
                <Skeleton v-if="loading" class="h-3 w-full rounded-full" />
                <ProfitSplitBar
                    v-else
                    size="lg"
                    :income="totals.income"
                    :payroll="totals.payroll"
                    :opex="totals.opex"
                    :total-expenses="totals.totalExpenses"
                    :ebitda="totals.ebitda"
                />
                <div
                    class="mt-3 flex flex-wrap gap-x-5 gap-y-1.5 text-xs text-muted-foreground"
                >
                    <span class="tabular-nums">
                        Ingreso
                        <span class="font-semibold text-foreground">{{
                            moneyCompact(totals.income)
                        }}</span>
                    </span>
                    <span
                        v-for="l in legend"
                        :key="l.label"
                        class="inline-flex items-center gap-1.5 tabular-nums"
                        :title="money(l.value)"
                    >
                        <span
                            :class="['size-2 rounded-sm', l.dot]"
                            aria-hidden="true"
                        />
                        {{ l.label }}
                        <span class="font-semibold text-foreground">{{
                            moneyCompact(Math.abs(l.value))
                        }}</span>
                        <span v-if="totals.income > 0"
                            >({{ percent(Math.abs(share(l.value))) }})</span
                        >
                    </span>
                </div>
            </div>
        </div>

        <!-- Operación -->
        <dl
            class="grid grid-cols-2 border-t border-border bg-muted/30 lg:border-t-0 lg:border-l"
        >
            <div
                v-for="(m, i) in operation"
                :key="m.label"
                :class="[
                    'p-4 sm:p-5',
                    i % 2 === 0 ? 'border-r border-border' : '',
                    'border-b border-border',
                ]"
                :title="m.full"
            >
                <dt class="text-xs font-medium text-muted-foreground">
                    {{ m.label }}
                </dt>
                <dd class="mt-1">
                    <Skeleton v-if="loading" class="h-6 w-24" />
                    <template v-else>
                        <span
                            class="block text-xl font-semibold tracking-tight text-foreground tabular-nums"
                        >
                            <AnimatedValue :value="m.n" :format="m.fmt" />
                        </span>
                        <span class="text-xs text-muted-foreground">{{
                            m.hint
                        }}</span>
                    </template>
                </dd>
            </div>
            <div class="border-b border-border p-4 sm:p-5">
                <dt class="text-xs font-medium text-muted-foreground">Mora</dt>
                <dd class="mt-1">
                    <Skeleton v-if="loading" class="h-6 w-16" />
                    <template v-else>
                        <span
                            :class="[
                                'block text-xl font-semibold tracking-tight tabular-nums',
                                MORA_TEXT[moraTone(totals.moraPct)],
                            ]"
                        >
                            <AnimatedValue
                                :value="totals.moraPct"
                                :format="percent"
                            />
                        </span>
                        <span class="text-xs text-muted-foreground"
                            >Vencida sobre cartera</span
                        >
                    </template>
                </dd>
            </div>
            <div
                class="col-span-2 flex items-center justify-between gap-3 px-4 py-3 text-xs text-muted-foreground sm:px-5"
            >
                <span>
                    <span class="font-semibold text-foreground tabular-nums">{{
                        num(totals.active)
                    }}</span>
                    activos<template v-if="totals.count !== totals.active"
                        >,
                        <span class="tabular-nums">{{
                            num(totals.count - totals.active)
                        }}</span>
                        con baja</template
                    >
                </span>
                <span class="tabular-nums" :title="money(totals.payroll)"
                    >Nómina {{ moneyCompact(totals.payroll) }}</span
                >
            </div>
        </dl>
    </section>
</template>
