<script setup lang="ts">
/**
 * SchemePreview — «así quedaría tu gente»: reparte a los colaboradores de un
 * mes entre los niveles del esquema (el guardado o el que se está editando),
 * sin guardar nada. Barra apilada + conteo y algunos nombres por nivel.
 *
 * Emits:
 * - invalid(errors): el servidor rechazó el borrador; el editor marca los campos.
 */
import { AlertCircle, CalendarX2, Users } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useCategoryActions } from '@/composables/useCategoryActions';
import { num } from '@/lib/format';
import type {
    CategoryPeriod,
    SchemeErrors,
    SchemePayload,
    SchemePreviewResult,
} from '@/types/categorias';
import LevelChip from './LevelChip.vue';

const props = defineProps<{
    payload: SchemePayload;
    schemeId: number | null;
    periods: CategoryPeriod[];
    /** Revisión previa del editor: si devuelve false no se consulta. */
    validate?: () => boolean;
    /** Calcula en cuanto se muestra (para ver un esquema ya guardado). */
    auto?: boolean;
}>();
const emit = defineEmits<{ invalid: [errors: SchemeErrors] }>();

const { previewScheme } = useCategoryActions();

const periodId = ref<string>(
    props.periods.length ? String(props.periods[0].id) : '',
);
const result = ref<SchemePreviewResult | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
/** Las reglas cambiaron después de calcular. */
const stale = ref(false);
let seq = 0;

const bars = computed(() => {
    const data = result.value;

    if (!data || data.total <= 0) {
        return [];
    }

    return data.levels
        .filter((l) => l.count > 0)
        .map((l) => ({ ...l, pct: (l.count / data.total) * 100 }));
});

const share = (count: number) => {
    const total = result.value?.total ?? 0;

    return total > 0 ? `${Math.round((count / total) * 100)}%` : '0%';
};

function names(level: SchemePreviewResult['levels'][number]): string {
    const shown = level.people
        .map((p) => (p.branch ? `${p.name} (${p.branch})` : p.name))
        .join(', ');
    const rest = level.count - level.people.length;

    return rest > 0 ? `${shown} y ${num(rest)} más` : shown;
}

async function run(): Promise<void> {
    if (!periodId.value || (props.validate && !props.validate())) {
        return;
    }

    const mySeq = ++seq;
    loading.value = true;
    error.value = null;

    const res = await previewScheme(
        props.payload,
        Number(periodId.value),
        props.schemeId,
    );

    if (mySeq !== seq) {
        return;
    }

    loading.value = false;

    if (res.ok) {
        result.value = res.data;
        stale.value = false;

        return;
    }

    if (Object.keys(res.errors).length) {
        emit('invalid', res.errors);
        error.value =
            'Revisa los campos marcados arriba y vuelve a intentarlo.';
    } else {
        error.value = res.message;
    }
}

function onPeriod(value: unknown): void {
    periodId.value = String(value ?? '');

    if (result.value || props.auto) {
        run();
    }
}

watch(
    () => JSON.stringify(props.payload),
    () => {
        if (result.value) {
            stale.value = true;
        }
    },
);

if (props.auto && periodId.value) {
    run();
}
</script>

<template>
    <section
        class="rounded-xl border border-border bg-muted/40 p-3 sm:p-4"
        aria-labelledby="cat-preview-title"
    >
        <div class="flex items-start gap-2.5">
            <Users
                class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
            <div class="min-w-0">
                <h4
                    id="cat-preview-title"
                    class="text-sm font-semibold text-foreground"
                >
                    Así quedaría tu gente
                </h4>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    Reparte a los colaboradores de un mes con estas reglas. Es
                    solo una consulta: no guarda nada.
                </p>
            </div>
        </div>

        <!-- Sin meses con radiografía -->
        <p
            v-if="!periods.length"
            class="mt-3 flex items-start gap-2 rounded-lg border border-dashed border-border px-3 py-2.5 text-xs text-muted-foreground"
        >
            <CalendarX2 class="mt-px size-4 shrink-0" aria-hidden="true" />
            Todavía no hay meses con radiografía para hacer la prueba. Podrás
            verla en cuanto se genere la de un mes.
        </p>

        <template v-else>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <Select :model-value="periodId" @update:model-value="onPeriod">
                    <SelectTrigger
                        class="w-full min-w-0 sm:w-56"
                        aria-label="Mes de la prueba"
                    >
                        <SelectValue placeholder="Elige un mes" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="p in periods"
                            :key="p.id"
                            :value="String(p.id)"
                            >{{ p.name }}</SelectItem
                        >
                    </SelectContent>
                </Select>
                <Button
                    type="button"
                    variant="outline"
                    class="w-full sm:w-auto"
                    :disabled="loading"
                    @click="run"
                >
                    <Spinner v-if="loading" />
                    {{
                        loading
                            ? 'Calculando…'
                            : result
                              ? 'Volver a calcular'
                              : 'Ver cómo quedaría'
                    }}
                </Button>
            </div>

            <p
                v-if="error"
                class="mt-3 flex items-start gap-2 rounded-lg border border-danger-border bg-danger-soft px-3 py-2 text-xs text-danger"
                role="alert"
            >
                <AlertCircle class="mt-px size-4 shrink-0" aria-hidden="true" />
                {{ error }}
            </p>

            <div
                v-if="result"
                :class="[
                    'mt-4 transition-opacity duration-200',
                    loading || stale ? 'opacity-60' : '',
                ]"
                aria-live="polite"
            >
                <p
                    v-if="stale && !loading"
                    class="mb-2 text-xs font-medium text-warning"
                >
                    Cambiaste las reglas después de calcular. Vuelve a calcular
                    para ver el reparto actualizado.
                </p>
                <p class="text-xs text-muted-foreground">
                    <span class="font-semibold text-foreground"
                        >{{ num(result.total) }}
                        {{
                            result.total === 1 ? 'colaborador' : 'colaboradores'
                        }}</span
                    >
                    en {{ result.period.name }}
                </p>

                <p
                    v-if="result.total === 0"
                    class="mt-2 text-sm text-muted-foreground"
                >
                    Nadie de ese mes entra en este esquema. Revisa los puestos
                    elegidos o prueba con otro mes.
                </p>

                <template v-else>
                    <div
                        class="mt-2 flex h-3 w-full overflow-hidden rounded-full bg-muted"
                        role="img"
                        :aria-label="
                            result.levels
                                .map((l) => `${l.label}: ${l.count}`)
                                .join(', ')
                        "
                    >
                        <span
                            v-for="b in bars"
                            :key="b.key"
                            class="h-full transition-[width] duration-500 ease-out first:rounded-l-full last:rounded-r-full"
                            :style="{
                                width: `${b.pct}%`,
                                backgroundColor: b.color,
                            }"
                            :title="`${b.label}: ${b.count}`"
                        />
                    </div>

                    <ul class="mt-3 flex flex-col divide-y divide-border">
                        <li
                            v-for="l in result.levels"
                            :key="l.key"
                            class="flex flex-col gap-1 py-2 first:pt-0 last:pb-0"
                        >
                            <div
                                class="flex items-center justify-between gap-3"
                            >
                                <LevelChip :label="l.label" :color="l.color" />
                                <p
                                    class="shrink-0 text-sm font-semibold text-foreground tabular-nums"
                                >
                                    {{ num(l.count) }}
                                    <span
                                        class="text-xs font-normal text-muted-foreground"
                                        >({{ share(l.count) }})</span
                                    >
                                </p>
                            </div>
                            <p
                                v-if="l.people.length"
                                class="text-xs leading-relaxed text-muted-foreground"
                            >
                                {{ names(l) }}
                            </p>
                            <p v-else class="text-xs text-muted-foreground">
                                Nadie en este nivel.
                            </p>
                        </li>
                    </ul>
                </template>
            </div>
        </template>
    </section>
</template>
