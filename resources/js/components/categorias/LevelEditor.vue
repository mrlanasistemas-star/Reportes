<script setup lang="ts">
/**
 * LevelEditor — un nivel del esquema: nombre, color y sus condiciones (todas
 * deben cumplirse). El último nivel se muestra como «El resto (sin
 * condiciones)». Se puede subir, bajar o quitar.
 */
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';
import { Input } from '@/components/ui/input';
import type {
    CategoryMetric,
    CategoryOperatorOption,
    ConditionDraft,
    LevelDraft,
} from '@/types/categorias';
import {
    MAX_CONDITIONS,
    MAX_LEVEL_NAME,
    describeCondition,
    newCondition,
    softColor,
} from './categorias';
import ConditionRow from './ConditionRow.vue';
import LevelColorPicker from './LevelColorPicker.vue';

const props = defineProps<{
    /** Lugar en el orden (0 = el primero que se revisa). */
    index: number;
    total: number;
    metrics: CategoryMetric[];
    operators: CategoryOperatorOption[];
    canRemove: boolean;
    labelError?: string | null;
    conditionsError?: string | null;
}>();
const emit = defineEmits<{ move: [dir: -1 | 1]; remove: [] }>();
const level = defineModel<LevelDraft>('level', { required: true });

const isLast = computed(() => props.index === props.total - 1);
const canAddCondition = computed(
    () => level.value.conditions.length < MAX_CONDITIONS,
);

/** «Oro si EBITDA ≥ $300,000 y Mora ≤ 8%» con lo ya escrito. */
const summary = computed(() => {
    const parts = level.value.conditions
        .filter((c) => c.metric && c.value !== '')
        .map((c) =>
            describeCondition(
                { metric: c.metric, op: c.op, value: Number(c.value) },
                props.metrics,
            ),
        )
        .filter(Boolean);

    if (!parts.length) {
        return null;
    }

    return `${level.value.label.trim() || 'Este nivel'} si ${parts.join(' y ')}.`;
});

function patch(changes: Partial<LevelDraft>): void {
    level.value = { ...level.value, ...changes };
}

function setCondition(i: number, condition: ConditionDraft): void {
    const conditions = [...level.value.conditions];
    conditions[i] = condition;
    patch({ conditions });
}

function addCondition(): void {
    if (canAddCondition.value) {
        patch({ conditions: [...level.value.conditions, newCondition()] });
    }
}

function removeCondition(i: number): void {
    patch({ conditions: level.value.conditions.filter((_, x) => x !== i) });
}
</script>

<template>
    <li
        class="rounded-xl border border-border bg-card"
        :style="{ borderLeft: `3px solid ${level.color}` }"
    >
        <div class="flex flex-col gap-3 p-3 sm:p-4">
            <!-- Nombre, color y orden -->
            <div class="flex flex-wrap items-start gap-2">
                <span
                    class="mt-1.5 flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold text-foreground tabular-nums"
                    :style="{ backgroundColor: softColor(level.color, 22) }"
                    :title="`Nivel ${index + 1} de ${total}`"
                    >{{ index + 1 }}</span
                >
                <div
                    class="order-last w-full min-w-0 sm:order-none sm:w-auto sm:flex-1"
                >
                    <div class="flex items-center gap-2">
                        <Input
                            :model-value="level.label"
                            class="min-w-0 flex-1 font-medium"
                            :maxlength="MAX_LEVEL_NAME"
                            :placeholder="
                                isLast
                                    ? 'Nombre (p. ej. En desarrollo)'
                                    : 'Nombre del nivel (p. ej. Oro)'
                            "
                            :aria-label="`Nombre del nivel ${index + 1}`"
                            :aria-invalid="!!labelError"
                            @update:model-value="
                                (v: string | number) =>
                                    patch({ label: String(v) })
                            "
                        />
                        <LevelColorPicker
                            :model-value="level.color"
                            :label="level.label.trim() || `nivel ${index + 1}`"
                            @update:model-value="
                                (v: string) => patch({ color: v })
                            "
                        />
                    </div>
                    <p
                        v-if="labelError"
                        class="mt-1 text-xs text-danger"
                        role="alert"
                    >
                        {{ labelError }}
                    </p>
                </div>
                <div class="ml-auto flex shrink-0 items-center">
                    <button
                        type="button"
                        class="flex size-9 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-hover hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/25 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-30"
                        :disabled="index === 0"
                        title="Subir: se revisa antes"
                        :aria-label="`Subir el nivel ${index + 1}`"
                        @click="emit('move', -1)"
                    >
                        <ArrowUp class="size-4" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        class="flex size-9 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-hover hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/25 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-30"
                        :disabled="isLast"
                        title="Bajar: se revisa después"
                        :aria-label="`Bajar el nivel ${index + 1}`"
                        @click="emit('move', 1)"
                    >
                        <ArrowDown class="size-4" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        class="flex size-9 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-hover hover:text-danger focus-visible:ring-[3px] focus-visible:ring-ring/25 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-30"
                        :disabled="!canRemove"
                        :title="
                            canRemove
                                ? 'Quitar nivel'
                                : 'Un esquema necesita al menos dos niveles'
                        "
                        :aria-label="`Quitar el nivel ${index + 1}`"
                        @click="emit('remove')"
                    >
                        <Trash2 class="size-4" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <!-- El resto -->
            <div
                v-if="isLast"
                class="rounded-lg bg-muted/60 px-3 py-2.5 text-sm text-muted-foreground"
            >
                <p class="font-medium text-foreground">
                    El resto (sin condiciones)
                </p>
                <p class="mt-0.5 text-xs">
                    Aquí queda quien no alcanza ninguno de los niveles
                    anteriores.
                </p>
            </div>

            <!-- Condiciones -->
            <div v-else class="flex flex-col gap-2.5">
                <p class="text-xs text-muted-foreground">
                    Se obtiene cuando se cumple
                    {{
                        level.conditions.length > 1
                            ? 'todo lo siguiente'
                            : 'lo siguiente'
                    }}:
                </p>
                <ConditionRow
                    v-for="(c, i) in level.conditions"
                    :key="c.uid"
                    :model-value="c"
                    :index="i"
                    :metrics="metrics"
                    :operators="operators"
                    :removable="level.conditions.length > 1"
                    :invalid="!!conditionsError"
                    @update:model-value="
                        (v: ConditionDraft) => setCondition(i, v)
                    "
                    @remove="removeCondition(i)"
                />
                <p
                    v-if="conditionsError"
                    class="text-xs text-danger"
                    role="alert"
                >
                    {{ conditionsError }}
                </p>
                <div
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5"
                >
                    <button
                        v-if="canAddCondition"
                        type="button"
                        class="inline-flex items-center gap-1 rounded-md py-1 text-xs font-medium text-primary hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/25 focus-visible:outline-none"
                        @click="addCondition"
                    >
                        <Plus class="size-3.5" aria-hidden="true" /> Agregar
                        otra condición
                    </button>
                    <p v-else class="text-xs text-muted-foreground">
                        Máximo {{ MAX_CONDITIONS }} condiciones por nivel.
                    </p>
                    <p
                        v-if="summary"
                        class="min-w-0 text-xs text-muted-foreground"
                        aria-live="polite"
                    >
                        {{ summary }}
                    </p>
                </div>
            </div>
        </div>
    </li>
</template>
