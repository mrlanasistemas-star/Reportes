<script setup lang="ts">
/**
 * MesaToolbar — barra única de Mesa de Control: tipo de periodo (Día / Semana /
 * Mes / Rango), fecha ancla con ‹ › (o fechas del rango), filtros en un
 * popover (analista, departamento, sucursal, producto, tipo, resultado, con
 * las opciones que entrega Chat Manager) y, a la derecha, exportar.
 *
 * v-model: el periodo y los filtros (McQuery). Cada cambio vuelve a consultar.
 */
import { ChevronLeft, ChevronRight, SlidersHorizontal } from 'lucide-vue-next';
import { computed } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import SelectField from '@/components/forms/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    activeFilterCount,
    PERIOD_LABELS,
    rangeDays,
    shiftAnchor,
    todayIso,
} from '@/lib/mesaControl';
import type {
    McFilterOptions,
    McOutcome,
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
            from: query.value.from ?? shiftAnchor(anchor, 'week', -1),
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

const anchor = computed({
    get: () => query.value.date ?? '',
    set: (v: string | number) => {
        if (v) {
            query.value = { ...query.value, date: String(v) };
        }
    },
});

const from = computed({
    get: () => query.value.from ?? '',
    set: (v: string | number) => setRange('from', String(v)),
});
const to = computed({
    get: () => query.value.to ?? '',
    set: (v: string | number) => setRange('to', String(v)),
});

const rangeError = computed(() => {
    const q = query.value;

    if (q.period !== 'range' || !q.from || !q.to) {
        return null;
    }

    if (q.from > q.to) {
        return 'La fecha final es anterior a la inicial.';
    }

    return rangeDays(q.from, q.to) > 366 ? 'Máximo 366 días.' : null;
});

function setRange(key: 'from' | 'to', v: string): void {
    if (v) {
        query.value = { ...query.value, [key]: v };
    }
}

const STEP_LABEL: Record<McPeriodType, string> = {
    day: 'día',
    week: 'semana',
    month: 'mes',
    range: '',
};

// ── Filtros secundarios ────────────────────────────────────────────────────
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

function bind<K extends keyof McQuery>(key: K, numeric = false) {
    return computed({
        get: () => (query.value[key] ?? '') as string | number,
        set: (v: string | number | null | undefined) => {
            const value =
                v === '' || v === null || v === undefined
                    ? undefined
                    : numeric
                      ? Number(v)
                      : String(v);
            query.value = { ...query.value, [key]: value };
        },
    });
}

const analyst = bind('analyst', true);
const department = bind('department', true);
const branch = bind('branch');
const product = bind('product');
const type = bind('type');
const outcome = bind('outcome');

const all = (label: string) => ({ value: '', label });
const analystOptions = computed(() => [
    all('Todas las analistas'),
    ...(props.options?.analysts ?? []).map((a) => ({
        value: a.id,
        label: a.name,
    })),
]);
const departmentOptions = computed(() => [
    all('Todos los departamentos'),
    ...(props.options?.departments ?? []).map((d) => ({
        value: d.id,
        label: d.name,
    })),
]);
const listOptions = (list: string[] | undefined, label: string) => [
    all(label),
    ...(list ?? []).map((v) => ({ value: v, label: v })),
];
const branchOptions = computed(() =>
    listOptions(props.options?.branches, 'Todas las sucursales'),
);
const productOptions = computed(() =>
    listOptions(props.options?.products, 'Todos los productos'),
);
const typeOptions = computed(() =>
    listOptions(props.options?.types, 'Todos los tipos'),
);
const outcomeOptions = computed(() => [
    all('Todos los resultados'),
    ...(props.options?.outcomes ?? []).map((o) => ({
        value: o.value as McOutcome,
        label: o.label,
    })),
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
            class="inline-flex h-9 shrink-0 items-center rounded-md bg-muted p-0.5"
        >
            <button
                v-for="p in PERIODS"
                :key="p"
                type="button"
                role="radio"
                :aria-checked="query.period === p"
                class="h-8 rounded-[6px] px-3 text-sm font-medium transition-colors duration-150"
                :class="
                    query.period === p
                        ? 'bg-card text-foreground shadow-soft-xs'
                        : 'text-muted-foreground hover:text-foreground'
                "
                @click="setPeriod(p)"
            >
                {{ PERIOD_LABELS[p] }}
            </button>
        </div>

        <div v-if="query.period !== 'range'" class="flex items-center gap-1">
            <Button
                variant="ghost"
                size="icon"
                :aria-label="`${STEP_LABEL[query.period]} anterior`"
                @click="step(-1)"
            >
                <ChevronLeft />
            </Button>
            <Input
                v-model="anchor"
                type="date"
                class="h-9 w-[9.5rem]"
                aria-label="Fecha del periodo"
            />
            <Button
                variant="ghost"
                size="icon"
                :aria-label="`${STEP_LABEL[query.period]} siguiente`"
                @click="step(1)"
            >
                <ChevronRight />
            </Button>
        </div>
        <div v-else class="flex flex-wrap items-center gap-1.5">
            <Input
                v-model="from"
                type="date"
                class="h-9 w-[9.5rem]"
                aria-label="Fecha inicial"
            />
            <span class="text-sm text-muted-foreground">a</span>
            <Input
                v-model="to"
                type="date"
                class="h-9 w-[9.5rem]"
                aria-label="Fecha final"
                :aria-invalid="!!rangeError"
            />
            <span v-if="rangeError" class="text-xs text-danger" role="alert">
                {{ rangeError }}
            </span>
        </div>

        <Popover>
            <PopoverTrigger as-child>
                <Button :variant="activeCount ? 'soft' : 'outline'">
                    <SlidersHorizontal aria-hidden="true" />
                    Filtros
                    <span
                        v-if="activeCount"
                        class="ml-0.5 inline-flex h-5 min-w-5 items-center justify-center rounded-sm bg-primary px-1 text-[11px] font-semibold text-primary-foreground tabular-nums"
                        >{{ activeCount }}</span
                    >
                </Button>
            </PopoverTrigger>
            <PopoverContent align="start" class="w-[min(92vw,34rem)] p-0">
                <div class="grid gap-3 p-4 sm:grid-cols-2">
                    <SelectField
                        v-if="showAnalyst"
                        v-model="analyst"
                        label="Analista"
                        :options="analystOptions"
                    />
                    <SelectField
                        v-model="department"
                        label="Departamento"
                        :options="departmentOptions"
                    />
                    <SelectField
                        v-model="branch"
                        label="Sucursal"
                        :options="branchOptions"
                    />
                    <SelectField
                        v-model="product"
                        label="Producto"
                        :options="productOptions"
                    />
                    <SelectField
                        v-model="type"
                        label="Tipo de solicitud"
                        :options="typeOptions"
                    />
                    <SelectField
                        v-model="outcome"
                        label="Resultado"
                        :options="outcomeOptions"
                    />
                </div>
                <div
                    class="flex items-center justify-between gap-3 border-t border-border px-4 py-2.5"
                >
                    <span class="text-xs text-muted-foreground">
                        {{
                            options
                                ? 'Opciones de Chat Manager.'
                                : 'Cargando opciones…'
                        }}
                    </span>
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="!activeCount"
                        @click="clearFilters"
                    >
                        Quitar filtros
                    </Button>
                </div>
            </PopoverContent>
        </Popover>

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
