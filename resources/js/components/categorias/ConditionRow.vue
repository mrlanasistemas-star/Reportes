<script setup lang="ts">
/**
 * ConditionRow — una condición de un nivel: indicador + comparación + número.
 * Al elegir el indicador se sugiere la comparación («o más» si conviene que
 * suba, «o menos» si conviene que baje). El número se escribe sin formato; la
 * unidad ($, %, meses) se ve junto al campo.
 */
import { Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';
import OkrNumberInput from '@/components/okr/OkrNumberInput.vue';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type {
    CategoryMetric,
    CategoryOperator,
    CategoryOperatorOption,
    ConditionDraft,
} from '@/types/categorias';
import { OPERATOR_WORDS, suggestedOperator } from './categorias';

const props = defineProps<{
    metrics: CategoryMetric[];
    operators: CategoryOperatorOption[];
    /** Se puede quitar (un nivel conserva al menos una condición). */
    removable: boolean;
    /** Posición dentro del nivel (para «y además»). */
    index: number;
    invalid?: boolean;
}>();
const emit = defineEmits<{ remove: [] }>();
const condition = defineModel<ConditionDraft>({ required: true });

const metric = computed(() =>
    props.metrics.find((m) => m.key === condition.value.metric),
);

/** Indicadores agrupados («Del colaborador», «De su sucursal»). */
const groups = computed(() => {
    const out: { name: string; items: CategoryMetric[] }[] = [];

    for (const m of props.metrics) {
        const group = out.find((g) => g.name === m.group);

        if (group) {
            group.items.push(m);
        } else {
            out.push({ name: m.group, items: [m] });
        }
    }

    return out;
});

const unit = computed(() => metric.value?.unit ?? 'number');
const decimals = computed(() =>
    unit.value === 'months' || unit.value === 'number' ? 0 : 2,
);
const suffix = computed(() =>
    unit.value === 'percent' ? '%' : unit.value === 'months' ? 'meses' : '',
);

function patch(changes: Partial<ConditionDraft>): void {
    condition.value = { ...condition.value, ...changes };
}

function onMetric(value: unknown): void {
    const key = String(value ?? '');

    patch({
        metric: key,
        op: suggestedOperator(props.metrics.find((m) => m.key === key)),
    });
}

function onOperator(value: unknown): void {
    patch({ op: String(value ?? 'gte') as CategoryOperator });
}
</script>

<template>
    <div class="flex flex-col gap-1.5">
        <p
            v-if="index > 0"
            class="text-[11px] font-medium text-muted-foreground"
        >
            y además
        </p>
        <div
            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 sm:grid-cols-[minmax(0,1.5fr)_minmax(0,1.1fr)_minmax(0,1fr)_auto]"
        >
            <Select
                :model-value="condition.metric || undefined"
                @update:model-value="onMetric"
            >
                <SelectTrigger
                    class="col-span-2 w-full min-w-0 sm:col-span-1"
                    aria-label="Indicador"
                    :aria-invalid="invalid && !condition.metric"
                >
                    <SelectValue placeholder="Elige un indicador" />
                </SelectTrigger>
                <SelectContent>
                    <SelectGroup v-for="g in groups" :key="g.name">
                        <SelectLabel>{{ g.name }}</SelectLabel>
                        <SelectItem
                            v-for="m in g.items"
                            :key="m.key"
                            :value="m.key"
                            >{{ m.label }}</SelectItem
                        >
                    </SelectGroup>
                </SelectContent>
            </Select>

            <Select
                :model-value="condition.op"
                @update:model-value="onOperator"
            >
                <SelectTrigger
                    class="col-span-2 w-full min-w-0 sm:col-span-1"
                    aria-label="Comparación"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="o in operators"
                        :key="o.key"
                        :value="o.key"
                        >{{ o.symbol }}
                        {{ OPERATOR_WORDS[o.key] ?? '' }}</SelectItem
                    >
                </SelectContent>
            </Select>

            <div class="relative min-w-0">
                <span
                    v-if="unit === 'money'"
                    class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-muted-foreground"
                    aria-hidden="true"
                    >$</span
                >
                <OkrNumberInput
                    :model-value="condition.value"
                    :decimals="decimals"
                    :class="[
                        'tabular-nums',
                        unit === 'money' ? 'pl-6' : '',
                        unit === 'percent' ? 'pr-7' : '',
                        unit === 'months' ? 'pr-14' : '',
                    ]"
                    step="any"
                    placeholder="0"
                    aria-label="Número"
                    :aria-invalid="invalid && condition.value === ''"
                    @update:model-value="(v: string) => patch({ value: v })"
                />
                <span
                    v-if="suffix"
                    class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-muted-foreground"
                    aria-hidden="true"
                    >{{ suffix }}</span
                >
            </div>

            <button
                type="button"
                class="flex size-9 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-hover hover:text-danger focus-visible:ring-[3px] focus-visible:ring-ring/25 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-40"
                :disabled="!removable"
                :title="
                    removable
                        ? 'Quitar condición'
                        : 'El nivel necesita al menos una condición'
                "
                aria-label="Quitar condición"
                @click="emit('remove')"
            >
                <Trash2 class="size-4" aria-hidden="true" />
            </button>
        </div>
    </div>
</template>
