<script setup lang="ts">
/**
 * ConceptTypePicker — «¿Qué tipo de gasto o ingreso es?» (02-dic-2026).
 *
 * Lo usan ConceptRuleDialog y ClassifyDialog. La opción principal es elegir un
 * TIPO (agrupado en Gastos / Ingresos / Otros): el tratamiento sale del tipo y
 * la línea del Estado de Resultados lleva su nombre. Como opción avanzada se
 * puede elegir el tratamiento directo (sin tipo, como antes). Siempre muestra
 * en una línea qué toca la elección (EBITDA, EBT, después de la utilidad o
 * fuera del ER), calculado del catálogo de tratamientos.
 *
 * Modelos: typeId (number | null), treatment (string).
 * Props:
 * - types: tipos de gasto e ingreso (se ofrecen los activos y el ya elegido).
 * - treatments: catálogo de tratamientos (Treatment::catalog()).
 * - loading: los tipos se están leyendo.
 */
import { Layers, Loader2, SlidersHorizontal } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import ConceptImpactBadge from './ConceptImpactBadge.vue';
import { KIND_GROUPS, treatmentImpact } from './conceptTypes';
import type { ConceptType } from './conceptTypes';
import type { TreatmentMeta } from './types';

const typeId = defineModel<number | null>('typeId', { required: true });
const treatment = defineModel<string>('treatment', { required: true });

const props = defineProps<{
    types: ConceptType[];
    treatments: TreatmentMeta[];
    loading?: boolean;
}>();

// ── Estado (antes de cualquier watch) ─────────────────────────────────
/** Modo avanzado: tratamiento directo sin tipo. */
const advanced = ref(typeId.value === null && !!treatment.value);
/** Tipos ofrecidos: activos y el ya elegido (aunque esté desactivado). */
const offered = computed(() =>
    props.types.filter((t) => t.active || t.id === typeId.value),
);
/** Tipos agrupados Gastos / Ingresos / Otros (sin grupos vacíos). */
const typeGroups = computed(() =>
    KIND_GROUPS.map((g) => ({
        ...g,
        items: offered.value.filter((t) => t.kind === g.key),
    })).filter((g) => g.items.length),
);
/** Tipo elegido, o null. */
const chosenType = computed(
    () => props.types.find((t) => t.id === typeId.value) ?? null,
);
/** Tratamientos asignables agrupados (modo avanzado). */
const assignable = computed(() => props.treatments.filter((t) => t.assignable));
const treatmentGroups = computed(() => [
    {
        label: 'Afectan el Estado de Resultados',
        items: assignable.value.filter((t) => t.group === 'er'),
    },
    {
        label: 'Fuera del Estado de Resultados',
        items: assignable.value.filter((t) => t.group === 'fuera'),
    },
    {
        label: 'Pendiente',
        items: assignable.value.filter((t) => t.group === 'pendiente'),
    },
]);
/** Tratamiento vigente (del tipo o directo). */
const chosenTreatment = computed(
    () => props.treatments.find((t) => t.key === treatment.value) ?? null,
);
/** Qué toca la elección en el ER. */
const impact = computed(() => treatmentImpact(chosenTreatment.value));

/** Valor del selector de tipo ('' = sin elegir). */
const typeValue = computed({
    get: () => (typeId.value === null ? '' : String(typeId.value)),
    set: (v: string) => {
        const t = props.types.find((x) => String(x.id) === v) ?? null;
        typeId.value = t ? t.id : null;
        treatment.value = t ? t.treatment : '';
    },
});
/** Valor del selector de tratamiento directo (quita el tipo). */
const treatmentValue = computed({
    get: () => (typeId.value === null ? treatment.value : ''),
    set: (v: string) => {
        typeId.value = null;
        treatment.value = v;
    },
});

/**
 * Cambia entre «por tipo» y «tratamiento directo». Al volver a tipo se limpia
 * el tratamiento directo para que se elija un tipo.
 * @param v true = tratamiento directo.
 */
function setAdvanced(v: boolean): void {
    advanced.value = v;

    if (v && typeId.value !== null) {
        typeId.value = null;
    } else if (!v && typeId.value === null) {
        treatment.value = '';
    }
}

/**
 * Si el padre fija un tipo (precarga) vuelve al modo «por tipo»; si fija un
 * tratamiento sin tipo (p. ej. la sugerencia automática), al directo.
 */
watch([typeId, treatment], ([id, t]) => {
    if (id !== null) {
        advanced.value = false;
    } else if (t) {
        advanced.value = true;
    }
});
</script>

<template>
    <div class="space-y-2">
        <div
            class="grid grid-cols-2 gap-1 rounded-xl bg-muted/60 p-1 text-xs"
            role="radiogroup"
            aria-label="Cómo elegir el destino"
        >
            <button
                type="button"
                role="radio"
                :aria-checked="!advanced"
                class="flex items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 font-semibold transition"
                :class="
                    !advanced
                        ? 'bg-card shadow-sm'
                        : 'text-muted-foreground hover:text-foreground'
                "
                @click="setAdvanced(false)"
            >
                <Layers class="size-3.5" /> Tipo de gasto o ingreso
            </button>
            <button
                type="button"
                role="radio"
                :aria-checked="advanced"
                class="flex items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 font-semibold transition"
                :class="
                    advanced
                        ? 'bg-card shadow-sm'
                        : 'text-muted-foreground hover:text-foreground'
                "
                @click="setAdvanced(true)"
            >
                <SlidersHorizontal class="size-3.5" /> Tratamiento directo
                (avanzado)
            </button>
        </div>

        <label v-if="!advanced" class="block space-y-1 text-sm">
            <span class="flex items-center gap-1.5 font-semibold"
                >Tipo
                <Loader2
                    v-if="loading"
                    class="size-3.5 animate-spin text-muted-foreground"
            /></span>
            <select
                v-model="typeValue"
                class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
            >
                <option value="" disabled>
                    {{
                        typeGroups.length || loading
                            ? 'Selecciona un tipo…'
                            : 'Aún no hay tipos: créalos en Catálogo → Tipos'
                    }}
                </option>
                <optgroup v-for="g in typeGroups" :key="g.key" :label="g.label">
                    <option
                        v-for="t in g.items"
                        :key="t.id"
                        :value="String(t.id)"
                    >
                        {{ t.name }}{{ t.active ? '' : ' (desactivado)' }}
                    </option>
                </optgroup>
            </select>
        </label>

        <label v-else class="block space-y-1 text-sm">
            <span class="font-semibold">Tratamiento financiero</span>
            <select
                v-model="treatmentValue"
                class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
            >
                <option value="" disabled>Selecciona…</option>
                <optgroup
                    v-for="g in treatmentGroups"
                    :key="g.label"
                    :label="g.label"
                >
                    <option v-for="t in g.items" :key="t.key" :value="t.key">
                        {{ t.label }}
                    </option>
                </optgroup>
            </select>
        </label>

        <div
            v-if="impact"
            class="space-y-1 rounded-xl bg-muted/50 p-2.5 text-xs leading-relaxed"
        >
            <p class="flex flex-wrap items-center gap-1.5">
                <ConceptImpactBadge :impact="impact" />
                <span>
                    Va a <b>{{ chosenTreatment?.label }}</b> ·
                    {{ impact.label }}.
                </span>
            </p>
            <p v-if="chosenType?.description" class="text-muted-foreground">
                {{ chosenType.description }}
            </p>
            <p v-if="advanced" class="text-muted-foreground">
                {{ chosenTreatment?.explain }}
            </p>
            <p
                v-else-if="chosenType && impact.key !== 'fuera'"
                class="text-muted-foreground"
            >
                La línea del Estado de Resultados se llamará «{{
                    chosenType.name
                }}».
            </p>
        </div>
    </div>
</template>
