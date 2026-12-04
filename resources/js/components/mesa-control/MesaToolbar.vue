<script setup lang="ts">
/**
 * MesaToolbar — barra única de Mesa de Control, sin calendarios ni selects:
 * tipo de periodo (Día / Semana / Mes / Rango), el periodo escrito con ‹ ›
 * para moverse (y «Hoy»), rangos rápidos (7, 30, 90 días, este año) y los
 * filtros como píldoras (analista, departamento, sucursal, producto, tipo,
 * resultado, con las opciones que entrega Chat Manager). A la derecha, exportar.
 *
 * v-model: el periodo y los filtros (McQuery). Cada cambio vuelve a consultar.
 */
import {
    Building2,
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    Layers,
    MapPin,
    Package,
    UserRound,
    X,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import FilterPill from '@/components/mesa-control/FilterPill.vue';
import {
    activeFilterCount,
    PERIOD_LABELS,
    shiftAnchor,
    todayIso,
} from '@/lib/mesaControl';
import type {
    McFilterOptions,
    McPeriodType,
    McQuery,
} from '@/types/mesaControl';

const props = withDefaults(
    defineProps<{
        options: McFilterOptions | null;
        /** En el tablero individual no se filtra por analista (va en la ruta). */
        showAnalyst?: boolean;
        busy?: boolean;
    }>(),
    { showAnalyst: true, busy: false },
);

const query = defineModel<McQuery>({ required: true });

const PERIODS: McPeriodType[] = ['day', 'week', 'month', 'range'];

function setPeriod(period: McPeriodType): void {
    if (period === query.value.period) {
        return;
    }

    const anchor = query.value.date ?? query.value.to ?? todayIso();

    if (period === 'range') {
        query.value = {
            ...query.value,
            period,
            date: undefined,
            from: query.value.from ?? addDays(anchor, -29),
            to: query.value.to ?? anchor,
        };
    } else {
        query.value = {
            ...query.value,
            period,
            date: anchor,
            from: undefined,
            to: undefined,
        };
    }
}

function step(dir: -1 | 1): void {
    query.value = {
        ...query.value,
        date: shiftAnchor(
            query.value.date ?? todayIso(),
            query.value.period,
            dir,
        ),
    };
}

function goToday(): void {
    query.value = { ...query.value, date: todayIso() };
}

// ── Periodo escrito ─────────────────────────────────────────────────────────
function toDate(iso: string): Date {
    const [y, m, d] = iso.split('-').map(Number);

    return new Date(Date.UTC(y, m - 1, d));
}

function addDays(iso: string, days: number): string {
    const date = toDate(iso);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
}

const fmt = (iso: string, options: Intl.DateTimeFormatOptions): string =>
    new Intl.DateTimeFormat('es-MX', { timeZone: 'UTC', ...options })
        .format(toDate(iso))
        .replace('.', '');

function span(from: string, to: string): string {
    const sameYear = from.slice(0, 4) === to.slice(0, 4);
    const sameMonth = sameYear && from.slice(5, 7) === to.slice(5, 7);
    const start = sameMonth
        ? fmt(from, { day: 'numeric' })
        : fmt(from, {
              day: 'numeric',
              month: 'short',
              ...(sameYear ? {} : { year: 'numeric' }),
          });

    return `${start} – ${fmt(to, { day: 'numeric', month: 'short', year: 'numeric' })}`;
}

const periodText = computed(() => {
    const q = query.value;

    if (q.period === 'range') {
        return q.from && q.to ? span(q.from, q.to) : 'Elige un rango';
    }

    const anchor = q.date ?? todayIso();

    if (q.period === 'day') {
        return fmt(anchor, {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        });
    }

    if (q.period === 'month') {
        return fmt(anchor, { month: 'long', year: 'numeric' });
    }

    const monday = addDays(anchor, -((toDate(anchor).getUTCDay() + 6) % 7));

    return span(monday, addDays(monday, 6));
});

const isToday = computed(
    () => (query.value.date ?? todayIso()) === todayIso(),
);

const PRESETS = [
    { key: '7', label: '7 días', days: 7 },
    { key: '30', label: '30 días', days: 30 },
    { key: '90', label: '90 días', days: 90 },
    { key: 'year', label: 'Este año', days: 0 },
] as const;

function presetRange(days: number): { from: string; to: string } {
    const to = todayIso();

    return {
        from: days ? addDays(to, -(days - 1)) : `${to.slice(0, 4)}-01-01`,
        to,
    };
}

function applyPreset(days: number): void {
    query.value = { ...query.value, ...presetRange(days) };
}

function presetActive(days: number): boolean {
    const r = presetRange(days);

    return query.value.from === r.from && query.value.to === r.to;
}

// ── Filtros ─────────────────────────────────────────────────────────────────
const filterKeys = computed<(keyof McQuery)[]>(() => [
    ...(props.showAnalyst ? (['analyst'] as const) : []),
    'department',
    'branch',
    'product',
    'type',
    'outcome',
]);
const activeCount = computed(() =>
    activeFilterCount(query.value, filterKeys.value),
);

function setFilter(
    key: keyof McQuery,
    value: string | number | undefined,
): void {
    query.value = { ...query.value, [key]: value };
}

const strings = (list: string[] | undefined) =>
    (list ?? []).map((v) => ({ value: v, label: v }));

const pills = computed(() => [
    ...(props.showAnalyst
        ? [
              {
                  key: 'analyst' as const,
                  label: 'Analista',
                  icon: UserRound,
                  options: (props.options?.analysts ?? []).map((a) => ({
                      value: a.id,
                      label: a.name,
                  })),
              },
          ]
        : []),
    {
        key: 'department' as const,
        label: 'Departamento',
        icon: Building2,
        options: (props.options?.departments ?? []).map((d) => ({
            value: d.id,
            label: d.name,
        })),
    },
    {
        key: 'branch' as const,
        label: 'Sucursal',
        icon: MapPin,
        options: strings(props.options?.branches),
    },
    {
        key: 'product' as const,
        label: 'Producto',
        icon: Package,
        options: strings(props.options?.products),
    },
    {
        key: 'type' as const,
        label: 'Tipo',
        icon: Layers,
        options: strings(props.options?.types),
    },
    {
        key: 'outcome' as const,
        label: 'Resultado',
        icon: CircleCheck,
        options: (props.options?.outcomes ?? []).map((o) => ({
            value: o.value,
            label: o.label,
        })),
    },
]);

function clearFilters(): void {
    const next = { ...query.value };

    for (const k of filterKeys.value) {
        delete next[k];
    }

    query.value = next;
}
</script>

<template>
    <AppToolbar sticky label="Periodo, filtros y exportación">
        <div
            role="radiogroup"
            aria-label="Tipo de periodo"
            class="inline-flex h-9 shrink-0 items-center rounded-full bg-muted p-0.5"
        >
            <button
                v-for="p in PERIODS"
                :key="p"
                type="button"
                role="radio"
                :aria-checked="query.period === p"
                class="h-8 rounded-full px-3.5 text-sm font-semibold transition-colors duration-150"
                :class="
                    query.period === p
                        ? 'bg-[#1E6672] text-white shadow-sm'
                        : 'text-muted-foreground hover:text-foreground'
                "
                @click="setPeriod(p)"
            >
                {{ PERIOD_LABELS[p] }}
            </button>
        </div>

        <div
            v-if="query.period !== 'range'"
            class="inline-flex h-9 shrink-0 items-center rounded-full border border-border bg-card"
        >
            <button
                type="button"
                class="grid size-9 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground"
                aria-label="Periodo anterior"
                @click="step(-1)"
            >
                <ChevronLeft class="size-4" />
            </button>
            <span
                class="min-w-36 px-1 text-center text-sm font-bold text-foreground tabular-nums first-letter:uppercase"
                aria-live="polite"
                >{{ periodText }}</span
            >
            <button
                type="button"
                class="grid size-9 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground"
                aria-label="Periodo siguiente"
                @click="step(1)"
            >
                <ChevronRight class="size-4" />
            </button>
        </div>
        <button
            v-if="query.period !== 'range' && !isToday"
            type="button"
            class="h-9 shrink-0 rounded-full border border-border bg-card px-3 text-sm font-semibold text-[#1E6672] hover:border-[#1E6672]/50 dark:text-[#80D8E8]"
            @click="goToday"
        >
            Hoy
        </button>

        <div
            v-if="query.period === 'range'"
            class="flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="preset in PRESETS"
                :key="preset.key"
                type="button"
                class="h-9 rounded-full border px-3.5 text-sm font-semibold transition"
                :class="
                    presetActive(preset.days)
                        ? 'border-[#1E6672] bg-[#1E6672] text-white'
                        : 'border-border bg-card text-foreground hover:border-[#1E6672]/50'
                "
                :aria-pressed="presetActive(preset.days)"
                @click="applyPreset(preset.days)"
            >
                {{ preset.label }}
            </button>
            <span
                class="px-1.5 text-sm font-bold text-foreground tabular-nums"
                aria-live="polite"
                >{{ periodText }}</span
            >
        </div>

        <span class="hidden h-6 w-px bg-border sm:block" aria-hidden="true" />

        <slot />

        <FilterPill
            v-for="pill in pills"
            :key="pill.key"
            :label="pill.label"
            :icon="pill.icon"
            :options="pill.options"
            :value="query[pill.key] as string | number | undefined"
            @change="setFilter(pill.key, $event)"
        />
        <button
            v-if="activeCount > 1"
            type="button"
            class="inline-flex h-9 shrink-0 items-center gap-1 rounded-full px-3 text-sm font-semibold text-muted-foreground hover:text-foreground"
            @click="clearFilters"
        >
            <X class="size-3.5" aria-hidden="true" />
            Quitar todos
        </button>

        <span
            v-if="busy"
            class="app-spinner size-4 text-primary"
            role="status"
            aria-label="Actualizando"
        />

        <template v-if="$slots.actions" #actions>
            <slot name="actions" />
        </template>
    </AppToolbar>
</template>
