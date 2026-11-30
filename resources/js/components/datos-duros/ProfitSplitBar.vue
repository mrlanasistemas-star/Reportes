<script setup lang="ts">
/**
 * ProfitSplitBar — de cada peso de ingreso, cuánto se va a nómina, a OPEX y a
 * otros gastos, y cuánto queda de EBITDA. Si los gastos superan al ingreso la
 * barra se mide contra el gasto y el faltante se marca como pérdida.
 *
 * Las secciones crecen desde la izquierda al montarse o al cambiar los valores
 * (sin animación con movimiento reducido).
 */
import { computed, onMounted, ref } from 'vue';
import { money } from '@/lib/format';

const props = withDefaults(
    defineProps<{
        income: number;
        payroll: number;
        opex: number;
        totalExpenses: number;
        ebitda: number;
        size?: 'sm' | 'lg';
    }>(),
    { size: 'sm' },
);

const ready = ref(false);
onMounted(() => requestAnimationFrame(() => (ready.value = true)));

const parts = computed(() => {
    const income = Math.max(0, props.income);
    const payroll = Math.max(0, props.payroll);
    const opex = Math.max(0, props.opex);
    const other = Math.max(0, props.totalExpenses - payroll - opex);
    const base = Math.max(income, payroll + opex + other, 1);
    const profit = Math.max(0, props.ebitda);

    return [
        {
            key: 'payroll',
            label: 'Nómina',
            value: payroll,
            cls: 'bg-slate-400 dark:bg-slate-500',
        },
        {
            key: 'opex',
            label: 'OPEX',
            value: opex,
            cls: 'bg-amber-400 dark:bg-amber-500',
        },
        {
            key: 'other',
            label: 'Otros gastos',
            value: other,
            cls: 'bg-slate-300 dark:bg-slate-600',
        },
        { key: 'ebitda', label: 'EBITDA', value: profit, cls: 'bg-success' },
    ]
        .filter((p) => p.value > 0)
        .map((p) => ({ ...p, pct: (p.value / base) * 100 }));
});

/** Con pérdida: tramo del gasto que el ingreso ya no alcanza a cubrir (desde el ingreso hasta el final). */
const lossFrom = computed(() => {
    const expenses = Math.max(0, props.totalExpenses);

    if (props.ebitda >= 0 || expenses <= 0) {
        return null;
    }

    return (
        (Math.max(0, props.income) / Math.max(props.income, expenses, 1)) * 100
    );
});

const summary = computed(() =>
    [
        ...parts.value.map((p) => `${p.label} ${money(p.value)}`),
        ...(lossFrom.value !== null ? [`Pérdida ${money(-props.ebitda)}`] : []),
    ].join(', '),
);
</script>

<template>
    <div
        role="img"
        :aria-label="`Reparto del ingreso: ${summary}`"
        :class="[
            'relative flex w-full gap-px overflow-hidden rounded-full bg-muted',
            size === 'lg' ? 'h-3' : 'h-1.5',
        ]"
    >
        <span
            v-for="(p, i) in parts"
            :key="p.key"
            :class="['dd-seg h-full', p.cls]"
            :style="{
                width: ready ? `${p.pct}%` : '0%',
                transitionDelay: `${i * 70}ms`,
            }"
            :title="`${p.label}: ${money(p.value)}`"
        />
        <span
            v-if="lossFrom !== null"
            class="dd-loss absolute inset-y-0 right-0 border-l-2 border-danger"
            :style="{ left: `${lossFrom}%`, opacity: ready ? 1 : 0 }"
            :title="`Pérdida: ${money(-ebitda)} (el gasto supera al ingreso)`"
        />
    </div>
</template>

<style scoped>
.dd-seg {
    transition: width 700ms cubic-bezier(0.22, 1, 0.36, 1);
}

.dd-loss {
    background-image: repeating-linear-gradient(
        -45deg,
        rgb(220 38 38 / 0.55) 0 3px,
        transparent 3px 6px
    );
    transition: opacity 400ms ease 500ms;
}

@media (prefers-reduced-motion: reduce) {
    .dd-seg {
        transition: none;
    }
}
</style>
