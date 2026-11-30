<script setup lang="ts">
/**
 * SummaryBand — una sola franja con las cifras de lo que se está viendo
 * (cambia con cada filtro): EBITDA y margen al frente, luego de dónde sale
 * (ingreso, nómina, OPEX) y la operación (colocación, recuperación, cartera,
 * mora). Debajo, la barra con el reparto del ingreso.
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

const MORA = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;

const cells = computed(() => {
    const t = props.totals;

    return [
        {
            label: 'Ingreso base',
            n: t.income,
            fmt: moneyCompact,
            full: money(t.income),
            cls: '',
        },
        {
            label: 'Nómina',
            n: t.payroll,
            fmt: moneyCompact,
            full: money(t.payroll),
            cls: '',
            dot: 'bg-slate-400',
        },
        {
            label: 'OPEX',
            n: t.opex,
            fmt: moneyCompact,
            full: money(t.opex),
            cls: '',
            dot: 'bg-amber-400',
        },
        {
            label: 'Colocación',
            n: t.placement,
            fmt: moneyCompact,
            full: `${money(t.placement)} en ${num(t.operations)} créditos`,
            cls: '',
        },
        {
            label: 'Recuperación',
            n: t.recovery,
            fmt: moneyCompact,
            full: money(t.recovery),
            cls: '',
        },
        {
            label: 'Cartera',
            n: t.portfolio,
            fmt: moneyCompact,
            full: `${money(t.portfolio)}, vencida ${money(t.overdue)}`,
            cls: '',
        },
        {
            label: 'Mora',
            n: t.moraPct,
            fmt: percent,
            full: `Vencida ${money(t.overdue)}`,
            cls: MORA[moraTone(t.moraPct)],
        },
    ];
});
</script>

<template>
    <section
        aria-label="Resumen de lo que estás viendo"
        class="rounded-xl border border-border bg-card"
    >
        <div class="flex flex-col lg:flex-row">
            <div
                class="shrink-0 border-b border-border px-5 py-4 lg:w-72 lg:border-r lg:border-b-0"
            >
                <p class="text-xs text-muted-foreground">EBITDA</p>
                <Skeleton v-if="loading" class="mt-2 h-9 w-44" />
                <template v-else>
                    <p
                        :class="[
                            'mt-0.5 text-[1.85rem] leading-tight font-bold tracking-tight tabular-nums',
                            totals.ebitda < 0
                                ? 'text-danger'
                                : 'text-foreground',
                        ]"
                        :title="money(totals.ebitda)"
                    >
                        <AnimatedValue :value="totals.ebitda" :format="money" />
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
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
                        sobre ingreso
                    </p>
                </template>
            </div>

            <dl class="grid flex-1 grid-cols-2 sm:grid-cols-4 xl:grid-cols-7">
                <div
                    v-for="c in cells"
                    :key="c.label"
                    class="px-5 py-4"
                    :title="c.full"
                >
                    <dt
                        class="flex items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        <span
                            v-if="c.dot"
                            :class="['size-2 rounded-sm', c.dot]"
                            aria-hidden="true"
                        />{{ c.label }}
                    </dt>
                    <dd class="mt-1">
                        <Skeleton v-if="loading" class="h-6 w-20" />
                        <span
                            v-else
                            :class="[
                                'text-lg font-semibold tracking-tight tabular-nums',
                                c.cls || 'text-foreground',
                            ]"
                        >
                            <AnimatedValue :value="c.n" :format="c.fmt" />
                        </span>
                    </dd>
                </div>
            </dl>
        </div>
        <div class="border-t border-border px-5 py-3">
            <Skeleton v-if="loading" class="h-2 w-full rounded-full" />
            <ProfitSplitBar
                v-else
                size="lg"
                :income="totals.income"
                :payroll="totals.payroll"
                :opex="totals.opex"
                :total-expenses="totals.totalExpenses"
                :ebitda="totals.ebitda"
            />
        </div>
    </section>
</template>
