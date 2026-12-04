<script setup lang='ts'>
import { computed } from 'vue';
import type { McCreditBreakdown, McCreditGroup } from '@/types/mesaControl';

/**
 * Credits by sucursal, producto and tipo, side by side: for each group how
 * many requests, how they ended (authorized / rejected / cancelled, as one
 * stacked bar scaled to the largest group of its list), the approval rate
 * and the amount authorized. Llega de Chat Manager (API v1, campo «breakdown»).
 */
const props = withDefaults(
    defineProps<{
        data: McCreditBreakdown | null | undefined;
        /** Lists shown, in order. */
        lists?: ('by_branch' | 'by_product' | 'by_type')[];
    }>(),
    { lists: () => ['by_branch', 'by_product', 'by_type'] },
);

const titles: Record<string, string> = {
    by_branch: 'Por sucursal',
    by_product: 'Por producto',
    by_type: 'Por tipo de crédito',
};

const moneyFormat = new Intl.NumberFormat('es-MX', {
    style: 'currency',
    currency: 'MXN',
    maximumFractionDigits: 0,
});

const panels = computed(() =>
    props.lists.map((key) => {
        const groups: McCreditGroup[] = props.data?.[key] ?? [];
        const max = Math.max(1, ...groups.map((group) => group.total));

        return { key, title: titles[key], groups, max };
    }),
);

function width(value: number, max: number): string {
    return `${(value / max) * 100}%`;
}

function rateClass(rate: number | null): string {
    if (rate === null) {
        return 'text-muted-foreground';
    }

    if (rate >= 70) {
        return 'text-lime-700 dark:text-lime-300';
    }

    return rate >= 40
        ? 'text-amber-700 dark:text-amber-300'
        : 'text-rose-700 dark:text-rose-300';
}
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-border bg-card">
        <div
            class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 border-b border-border px-4 py-2.5"
        >
            <h2 class="text-sm font-semibold text-foreground">
                Créditos por sucursal, producto y tipo
            </h2>
            <ul
                class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
                aria-label="Colores de la barra"
            >
                <li class="flex items-center gap-1.5">
                    <span class="size-2.5 rounded-sm bg-[#7CC23A]" />
                    Autorizadas
                </li>
                <li class="flex items-center gap-1.5">
                    <span class="size-2.5 rounded-sm bg-rose-500" />
                    Rechazadas
                </li>
                <li class="flex items-center gap-1.5">
                    <span class="size-2.5 rounded-sm bg-slate-400" />
                    Canceladas
                </li>
            </ul>
        </div>

        <div
            class="grid gap-px bg-border"
            :class="{ 'lg:grid-cols-2': panels.length > 1 }"
        >
            <section
                v-for="(panel, index) in panels"
                :key="panel.key"
                class="min-w-0 bg-card px-4 py-3"
                :class="{
                    'lg:row-span-2': panels.length === 3 && index === 0,
                }"
                :aria-label="panel.title"
            >
                <div
                    class="mb-2 grid grid-cols-[minmax(0,1fr)_2.5rem_3rem_6.5rem] items-baseline gap-x-2 text-xs text-muted-foreground"
                >
                    <h3 class="font-semibold text-foreground">
                        {{ panel.title }}
                    </h3>
                    <span class="text-right">Sol.</span>
                    <span class="text-right">Aprob.</span>
                    <span class="text-right">Autorizado</span>
                </div>

                <!-- Loading -->
                <div v-if="data === undefined" class="space-y-2.5">
                    <div
                        v-for="n in 4"
                        :key="n"
                        class="h-8 animate-pulse rounded-md bg-muted"
                    />
                </div>

                <p
                    v-else-if="panel.groups.length === 0"
                    class="py-6 text-center text-sm text-muted-foreground"
                >
                    Sin solicitudes con resultado en el periodo.
                </p>

                <ol v-else class="space-y-2">
                    <li
                        v-for="group in panel.groups"
                        :key="group.label"
                        class="grid grid-cols-[minmax(0,1fr)_2.5rem_3rem_6.5rem] items-center gap-x-2 gap-y-1"
                        :title="`${group.label}: ${group.approved} autorizadas, ${group.rejected} rechazadas, ${group.cancelled} canceladas`"
                    >
                        <div class="min-w-0">
                            <p
                                class="text-[0.8rem] leading-tight font-semibold break-words"
                                :class="
                                    group.label === 'Sin dato'
                                        ? 'text-muted-foreground italic'
                                        : 'text-foreground'
                                "
                            >
                                {{ group.label }}
                            </p>
                            <div
                                class="mt-1 flex h-2 overflow-hidden rounded-full bg-muted"
                                :style="{
                                    width: width(group.total, panel.max),
                                }"
                                aria-hidden="true"
                            >
                                <span
                                    class="bar bg-[#7CC23A]"
                                    :style="{
                                        width: width(
                                            group.approved,
                                            group.total,
                                        ),
                                    }"
                                />
                                <span
                                    class="bar bg-rose-500"
                                    :style="{
                                        width: width(
                                            group.rejected,
                                            group.total,
                                        ),
                                    }"
                                />
                                <span
                                    class="bar bg-slate-400"
                                    :style="{
                                        width: width(
                                            group.cancelled,
                                            group.total,
                                        ),
                                    }"
                                />
                            </div>
                        </div>
                        <span
                            class="text-right text-sm font-semibold text-foreground tabular-nums"
                        >
                            {{ group.total }}
                        </span>
                        <span
                            class="text-right text-xs font-semibold tabular-nums"
                            :class="rateClass(group.approval_rate)"
                        >
                            {{
                                group.approval_rate === null
                                    ? '—'
                                    : `${Math.round(group.approval_rate)}%`
                            }}
                        </span>
                        <span
                            class="text-right text-sm font-semibold text-[#1E6672] tabular-nums dark:text-[#80D8E8]"
                        >
                            {{ moneyFormat.format(group.amount) }}
                        </span>
                    </li>
                </ol>
            </section>
        </div>
    </div>
</template>

<style scoped>
.bar {
    display: block;
    height: 100%;
    transform-origin: left;
    animation: grow 0.6s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes grow {
    from {
        transform: scaleX(0);
    }
    to {
        transform: scaleX(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .bar {
        animation: none;
    }
}
</style>
