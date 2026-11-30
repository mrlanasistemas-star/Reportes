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
        class="grid gap-2.5 xl:grid-cols-[minmax(0,2fr)_minmax(0,7fr)]"
    >
        <article
            class="flex flex-col justify-between rounded-xl border border-border bg-card px-4 py-3.5"
        >
            <div class="flex items-baseline justify-between gap-3">
                <p class="text-xs font-medium text-muted-foreground">EBITDA</p>
                <p
                    v-if="!loading"
                    class="text-xs text-muted-foreground tabular-nums"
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
            <Skeleton v-if="loading" class="mt-2 h-8 w-40" />
            <p
                v-else
                :class="[
                    'mt-1 text-2xl leading-tight font-bold tracking-tight tabular-nums',
                    totals.ebitda < 0 ? 'text-danger' : 'text-foreground',
                ]"
                :title="money(totals.ebitda)"
            >
                <AnimatedValue :value="totals.ebitda" :format="money" />
            </p>
            <Skeleton v-if="loading" class="mt-3 h-1.5 w-full rounded-full" />
            <ProfitSplitBar
                v-else
                class="mt-3"
                :income="totals.income"
                :payroll="totals.payroll"
                :opex="totals.opex"
                :total-expenses="totals.totalExpenses"
                :ebitda="totals.ebitda"
            />
        </article>

        <!-- En celular, una fila deslizable para no empujar la lista hacia abajo. -->
        <div
            class="-mx-4 flex snap-x gap-2.5 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:grid sm:grid-cols-4 sm:overflow-visible sm:px-0 xl:grid-cols-7 [&::-webkit-scrollbar]:hidden"
        >
            <article
                v-for="c in cells"
                :key="c.label"
                class="w-32 shrink-0 snap-start rounded-xl border border-border bg-card px-3.5 py-3 sm:w-auto"
                :title="c.full"
            >
                <p
                    class="flex items-center gap-1.5 text-xs font-medium text-muted-foreground"
                >
                    <span
                        v-if="c.dot"
                        :class="['size-2 rounded-sm', c.dot]"
                        aria-hidden="true"
                    />{{ c.label }}
                </p>
                <Skeleton v-if="loading" class="mt-2 h-6 w-20" />
                <p
                    v-else
                    :class="[
                        'mt-1 text-lg font-semibold tracking-tight tabular-nums',
                        c.cls || 'text-foreground',
                    ]"
                >
                    <AnimatedValue :value="c.n" :format="c.fmt" />
                </p>
            </article>
        </div>
    </section>
</template>
