<script setup lang="ts">
/**
 * BranchCategoriesCard — sección «Sucursales»: las 5 categorías fijas y el
 * EBITDA mínimo de cada una (la última, Mantenido, es «el resto»). Deja claro
 * si son los valores predeterminados y permite volver a ellos.
 *
 * Emits: save(thresholds) con los 4 mínimos y restore.
 */
import { CheckCircle2, Info, RotateCcw } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import OkrNumberInput from '@/components/okr/OkrNumberInput.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { BranchCategories, SchemeErrors } from '@/types/categorias';
import { moneyPlain, softColor } from './categorias';

const props = defineProps<{
    branch: BranchCategories;
    canEdit: boolean;
    saving: boolean;
    /** Errores del servidor por categoría (DIAMANTE…) o generales (`levels`). */
    errors: SchemeErrors;
}>();
const emit = defineEmits<{
    save: [thresholds: Record<string, number>];
    restore: [];
}>();

/** Categorías con mínimo (todas menos la última). */
const editable = computed(() =>
    props.branch.levels.filter((l) => l.default_min !== null),
);
const fallback = computed(
    () => props.branch.levels.find((l) => l.default_min === null) ?? null,
);

const fromProps = (): Record<string, string> =>
    Object.fromEntries(
        editable.value.map((l) => [l.key, l.min === null ? '' : String(l.min)]),
    );

/** Lo que se está escribiendo (texto sin formato; '' = vacío). */
const values = ref<Record<string, string>>(fromProps());
const tried = ref(false);

const numberOf = (key: string): number | null => {
    const text = values.value[key];

    return text === '' || text === undefined || !Number.isFinite(Number(text))
        ? null
        : Number(text);
};

const dirty = computed(() =>
    editable.value.some((l) => numberOf(l.key) !== l.min),
);

/** Misma revisión que el servidor: todos con número y de mayor a menor. */
const localErrors = computed<SchemeErrors>(() => {
    const out: SchemeErrors = {};

    for (const level of editable.value) {
        if (numberOf(level.key) === null) {
            out[level.key] = `Escribe el EBITDA mínimo de ${level.label}.`;
        }
    }

    if (!Object.keys(out).length) {
        const ordered = editable.value.every((level, i) => {
            const next = editable.value[i + 1];

            return (
                !next ||
                (numberOf(level.key) as number) > (numberOf(next.key) as number)
            );
        });

        if (!ordered) {
            out.levels = `Los mínimos deben ir de mayor a menor: ${editable.value.map((l) => l.label).join(' > ')}.`;
        }
    }

    return out;
});

const shownErrors = computed<SchemeErrors>(() =>
    dirty.value || tried.value
        ? { ...props.errors, ...localErrors.value }
        : props.errors,
);

/** «De $600,000 a menos de $1,000,000» con lo que hay escrito. */
function rangeText(index: number): string {
    const level = editable.value[index];
    const min = numberOf(level.key);

    if (min === null) {
        return 'Falta el mínimo';
    }

    const above = index > 0 ? numberOf(editable.value[index - 1].key) : null;

    return above === null
        ? `${moneyPlain(min)} o más`
        : `De ${moneyPlain(min)} a menos de ${moneyPlain(above)}`;
}

const fallbackText = computed(() => {
    const lowest = editable.value[editable.value.length - 1];
    const min = lowest ? numberOf(lowest.key) : null;

    return min === null
        ? 'El resto de las sucursales'
        : `El resto: menos de ${moneyPlain(min)}`;
});

function submit(): void {
    tried.value = true;

    if (Object.keys(localErrors.value).length || props.saving) {
        return;
    }

    emit(
        'save',
        Object.fromEntries(
            editable.value.map((l) => [l.key, numberOf(l.key) as number]),
        ),
    );
}

function discard(): void {
    values.value = fromProps();
    tried.value = false;
}

// Al guardar o restablecer llegan mínimos nuevos: el formulario parte de ellos.
watch(
    () => props.branch.levels.map((l) => l.min).join('|'),
    () => discard(),
);
</script>

<template>
    <section aria-labelledby="cat-branch-title" class="flex flex-col gap-4">
        <div class="max-w-3xl">
            <h2
                id="cat-branch-title"
                class="text-lg font-semibold tracking-tight text-foreground"
            >
                Categorías de sucursales
            </h2>
            <p class="mt-1 text-sm leading-relaxed text-muted-foreground">
                La categoría de una sucursal sale de su EBITDA del periodo: se
                queda con la más alta cuyo mínimo alcanza. Por ejemplo, con
                {{ moneyPlain(650000) }} de EBITDA y los valores
                predeterminados, la sucursal es Master.
            </p>
        </div>

        <form
            class="rounded-xl border border-border bg-card"
            novalidate
            @submit.prevent="submit"
        >
            <!-- Estado: predeterminados o personalizados -->
            <div
                class="flex flex-wrap items-center justify-between gap-3 border-b border-border px-4 py-3 sm:px-5"
            >
                <p
                    v-if="!branch.customized"
                    class="flex items-start gap-2 text-sm text-foreground"
                >
                    <CheckCircle2
                        class="mt-0.5 size-4 shrink-0 text-success"
                        aria-hidden="true"
                    />
                    <span
                        ><span class="font-semibold"
                            >Estás usando los valores predeterminados.</span
                        >
                        <span class="text-muted-foreground">
                            No necesitas cambiar nada; aquí puedes ajustarlos
                            cuando haga falta.</span
                        ></span
                    >
                </p>
                <p
                    v-else
                    class="flex items-start gap-2 text-sm text-foreground"
                >
                    <Info
                        class="mt-0.5 size-4 shrink-0 text-info"
                        aria-hidden="true"
                    />
                    <span
                        ><span class="font-semibold"
                            >Mínimos personalizados.</span
                        >
                        <span class="text-muted-foreground">
                            Ya no son los valores predeterminados.</span
                        ></span
                    >
                </p>
                <Button
                    v-if="canEdit && branch.customized"
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="saving"
                    @click="emit('restore')"
                >
                    <RotateCcw aria-hidden="true" /> Restablecer predeterminados
                </Button>
            </div>

            <ul class="divide-y divide-border">
                <li
                    v-for="(level, i) in editable"
                    :key="level.key"
                    class="grid grid-cols-1 gap-x-4 gap-y-2 px-4 py-3.5 sm:grid-cols-[minmax(0,1fr)_minmax(0,14rem)] sm:items-center sm:px-5"
                >
                    <div class="flex min-w-0 items-start gap-3">
                        <span
                            class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full"
                            :style="{
                                backgroundColor: softColor(level.color, 20),
                            }"
                            aria-hidden="true"
                        >
                            <span
                                class="size-2.5 rounded-full"
                                :style="{ backgroundColor: level.color }"
                            />
                        </span>
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-foreground">
                                {{ level.label }}
                            </p>
                            <p
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{ rangeText(i) }}
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-col gap-1 pl-10 sm:pl-0">
                        <template v-if="canEdit">
                            <label
                                :for="`cat-branch-${level.key}`"
                                class="text-xs font-medium text-muted-foreground"
                                >EBITDA mínimo</label
                            >
                            <div class="relative">
                                <span
                                    class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-muted-foreground"
                                    aria-hidden="true"
                                    >$</span
                                >
                                <OkrNumberInput
                                    :id="`cat-branch-${level.key}`"
                                    v-model="values[level.key]"
                                    class="pl-6 tabular-nums"
                                    step="any"
                                    :aria-invalid="!!shownErrors[level.key]"
                                />
                            </div>
                        </template>
                        <p
                            v-else
                            class="text-sm font-semibold text-foreground tabular-nums sm:text-right"
                        >
                            {{
                                level.min === null
                                    ? 'Sin mínimo'
                                    : `Desde ${moneyPlain(level.min)}`
                            }}
                        </p>
                        <p
                            v-if="shownErrors[level.key]"
                            class="text-xs text-danger"
                            role="alert"
                        >
                            {{ shownErrors[level.key] }}
                        </p>
                        <p
                            v-else-if="level.default_min !== null"
                            :class="[
                                'text-xs tabular-nums',
                                canEdit ? '' : 'sm:text-right',
                                numberOf(level.key) === level.default_min
                                    ? 'text-muted-foreground'
                                    : 'font-medium text-warning',
                            ]"
                        >
                            Predeterminado:
                            {{ moneyPlain(level.default_min) }}
                        </p>
                    </div>
                </li>

                <!-- El resto -->
                <li
                    v-if="fallback"
                    class="flex items-start gap-3 bg-muted/40 px-4 py-3.5 sm:px-5"
                >
                    <span
                        class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full"
                        :style="{
                            backgroundColor: softColor(fallback.color, 20),
                        }"
                        aria-hidden="true"
                    >
                        <span
                            class="size-2.5 rounded-full"
                            :style="{ backgroundColor: fallback.color }"
                        />
                    </span>
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-foreground">
                            {{ fallback.label }}
                        </p>
                        <p class="text-xs text-muted-foreground tabular-nums">
                            {{ fallbackText }}. No lleva mínimo.
                        </p>
                    </div>
                </li>
            </ul>

            <!-- Guardar -->
            <div
                v-if="canEdit && (dirty || shownErrors.levels)"
                class="flex flex-col gap-3 rounded-b-xl border-t border-border bg-muted/40 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5"
            >
                <p
                    v-if="shownErrors.levels"
                    class="text-xs text-danger"
                    role="alert"
                >
                    {{ shownErrors.levels }}
                </p>
                <p v-else class="text-xs leading-relaxed text-muted-foreground">
                    Las radiografías ya generadas toman los nuevos mínimos
                    cuando se vuelven a generar.
                </p>
                <div class="flex shrink-0 flex-col-reverse gap-2 sm:flex-row">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="saving || !dirty"
                        @click="discard"
                        >Descartar cambios</Button
                    >
                    <Button type="submit" :disabled="saving || !dirty">
                        <Spinner v-if="saving" />
                        {{ saving ? 'Guardando…' : 'Guardar mínimos' }}
                    </Button>
                </div>
            </div>
        </form>
    </section>
</template>
