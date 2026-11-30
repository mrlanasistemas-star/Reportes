<script setup lang="ts">
/**
 * BranchStrip — selector de sucursal en UNA fila deslizable (vista global):
 * «Todas» + una tarjeta compacta por sucursal con EBITDA, margen,
 * colaboradores y una barra proporcional a la sucursal con más EBITDA.
 * Ocupa poco alto para llegar rápido a los colaboradores. Clic = ver solo esa
 * sucursal; volver a «Todas» quita el filtro.
 */
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import type { BranchSummary } from '@/composables/useHardDataFilters';
import { money, moneyCompact, num, percent } from '@/lib/format';

const props = defineProps<{
    branches: BranchSummary[];
    selected: string | null;
    totalEbitda: number;
    totalCount: number;
}>();
const emit = defineEmits<{ select: [name: string | null] }>();

const rail = ref<HTMLElement | null>(null);
const canLeft = ref(false);
const canRight = ref(false);
const ready = ref(false);

const maxAbs = computed(() =>
    Math.max(1, ...props.branches.map((b) => Math.abs(b.ebitda))),
);

function edges(): void {
    const el = rail.value;

    if (!el) {
        return;
    }

    canLeft.value = el.scrollLeft > 4;
    canRight.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
}

function scrollBy(dir: -1 | 1): void {
    rail.value?.scrollBy({
        left: dir * rail.value.clientWidth * 0.8,
        behavior: 'smooth',
    });
}

/** Mantiene a la vista la tarjeta elegida (p. ej. al elegirla desde la búsqueda). */
async function reveal(): Promise<void> {
    await nextTick();
    rail.value
        ?.querySelector<HTMLElement>('[aria-pressed="true"]')
        ?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    edges();
}

onMounted(() => {
    requestAnimationFrame(() => (ready.value = true));
    reveal();
});
watch(() => props.selected, reveal);
watch(
    () => props.branches.length,
    () => nextTick(edges),
);
</script>

<template>
    <div class="relative">
        <div
            ref="rail"
            role="group"
            aria-label="Elegir sucursal"
            :class="[
                'flex snap-x gap-2 overflow-x-auto pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden',
                canLeft && canRight
                    ? '[mask-image:linear-gradient(90deg,transparent,#000_3rem,#000_calc(100%-3rem),transparent)]'
                    : canLeft
                      ? '[mask-image:linear-gradient(90deg,transparent,#000_3rem)]'
                      : canRight
                        ? '[mask-image:linear-gradient(90deg,#000_calc(100%-3rem),transparent)]'
                        : '',
            ]"
            @scroll.passive="edges"
        >
            <button
                type="button"
                :aria-pressed="selected === null"
                :class="[
                    'flex w-40 shrink-0 snap-start flex-col justify-between rounded-xl border px-3.5 py-3 text-left transition-[background-color,border-color,transform] duration-150 active:scale-[0.98]',
                    selected === null
                        ? 'border-foreground bg-foreground text-background'
                        : 'border-border bg-card hover:border-foreground/25',
                ]"
                @click="emit('select', null)"
            >
                <span class="text-sm font-semibold">Todas</span>
                <span class="mt-2 block">
                    <span
                        class="block text-base font-semibold tracking-tight tabular-nums"
                        :title="money(totalEbitda)"
                        >{{ moneyCompact(totalEbitda) }}</span
                    >
                    <span
                        :class="[
                            'text-xs tabular-nums',
                            selected === null
                                ? 'text-background/70'
                                : 'text-muted-foreground',
                        ]"
                        >{{ num(totalCount) }} colaboradores</span
                    >
                </span>
            </button>

            <button
                v-for="(b, i) in branches"
                :key="b.name"
                type="button"
                :aria-pressed="selected === b.name"
                :title="`Ver solo ${b.name}`"
                :class="[
                    'flex w-44 shrink-0 snap-start flex-col rounded-xl border px-3.5 py-3 text-left transition-[background-color,border-color,transform] duration-150 active:scale-[0.98]',
                    selected === b.name
                        ? 'border-primary bg-selected'
                        : 'border-border bg-card hover:border-foreground/25',
                ]"
                @click="emit('select', selected === b.name ? null : b.name)"
            >
                <span class="flex items-baseline justify-between gap-2">
                    <span
                        class="truncate text-sm font-semibold text-foreground"
                        >{{ b.name }}</span
                    >
                    <span class="text-[11px] text-muted-foreground tabular-nums"
                        >#{{ i + 1 }}</span
                    >
                </span>
                <span class="mt-2 flex items-baseline justify-between gap-2">
                    <span
                        :class="[
                            'text-base font-semibold tracking-tight tabular-nums',
                            b.ebitda < 0 ? 'text-danger' : 'text-foreground',
                        ]"
                        :title="money(b.ebitda)"
                        >{{ moneyCompact(b.ebitda) }}</span
                    >
                    <span
                        :class="[
                            'text-xs tabular-nums',
                            b.marginPct < 0
                                ? 'text-danger'
                                : 'text-muted-foreground',
                        ]"
                        >{{ percent(b.marginPct) }}</span
                    >
                </span>
                <span class="mt-2 h-1 overflow-hidden rounded-full bg-muted">
                    <span
                        :class="[
                            'rs-grow block h-full rounded-full',
                            b.ebitda < 0 ? 'bg-danger' : 'bg-success',
                        ]"
                        :style="{
                            width: ready
                                ? `${Math.max(3, (Math.abs(b.ebitda) / maxAbs) * 100)}%`
                                : '0%',
                            transitionDelay: `${Math.min(i, 10) * 30}ms`,
                        }"
                    />
                </span>
                <span class="mt-1.5 text-xs text-muted-foreground tabular-nums"
                    >{{ num(b.count) }} colaborador{{
                        b.count === 1 ? '' : 'es'
                    }}</span
                >
            </button>
        </div>

        <button
            v-show="canLeft"
            type="button"
            aria-label="Ver sucursales anteriores"
            class="absolute top-1/2 -left-3 hidden size-8 -translate-y-1/2 items-center justify-center rounded-full border border-border bg-card shadow-soft-sm transition-transform duration-150 hover:scale-105 active:scale-95 sm:flex"
            @click="scrollBy(-1)"
        >
            <ChevronLeft class="size-4" />
        </button>
        <button
            v-show="canRight"
            type="button"
            aria-label="Ver más sucursales"
            class="absolute top-1/2 -right-3 hidden size-8 -translate-y-1/2 items-center justify-center rounded-full border border-border bg-card shadow-soft-sm transition-transform duration-150 hover:scale-105 active:scale-95 sm:flex"
            @click="scrollBy(1)"
        >
            <ChevronRight class="size-4" />
        </button>
    </div>
</template>

<style scoped>
.rs-grow {
    transition: width 600ms cubic-bezier(0.22, 1, 0.36, 1);
}

@media (prefers-reduced-motion: reduce) {
    .rs-grow {
        transition: none;
    }
}
</style>
