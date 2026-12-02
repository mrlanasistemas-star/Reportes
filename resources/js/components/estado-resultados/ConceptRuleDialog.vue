<script setup lang="ts">
/**
 * ConceptRuleDialog — diálogo para crear o editar una regla del catálogo de
 * conceptos.
 *
 * Lo usa ConceptCatalogPanel. Captura nombre, texto a buscar (con su modo y
 * campos), cuenta y dirección a las que aplica, tratamiento destino,
 * prioridad, notas y si está activa. A la derecha muestra ConceptRulePreview
 * con los movimientos del periodo que coincidirían; la vista previa se pide
 * con retardo (400 ms) cada vez que cambia algo que afecta la coincidencia.
 *
 * Props:
 * - open: si el diálogo está abierto (v-model:open).
 * - rule: regla a editar (null = alta).
 * - initial: valores iniciales para un alta (p. ej. desde un movimiento).
 * - options: opciones del formulario que manda el backend.
 * - treatments: catálogo de tratamientos (sólo se ofrecen los asignables).
 * - saving: si se está guardando (bloquea cerrar).
 * - periodLabel: periodo sobre el que se calcula la vista previa.
 * - preview / previewLoading / previewError: resultado, carga y error de la vista previa.
 *
 * Emits:
 * - update:open(v): abrir o cerrar el diálogo.
 * - submit(draft, id): guardar la regla (id null = alta).
 * - preview(draft, id): pedir la vista previa con los valores actuales.
 * - clearPreview(): descartar la vista previa (al abrir o si el texto es muy corto).
 */
import { useDebounceFn } from '@vueuse/core';
import { Landmark, Loader2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    CREDIT_CAPITAL,
    CREDIT_FINANCIAL,
    draftFromRule,
    emptyDraft,
    normalizeText,
} from './conceptCatalog';
import type {
    CatalogOptions,
    ConceptRule,
    PreviewResult,
    RuleDraft,
} from './conceptCatalog';
import ConceptRulePreview from './ConceptRulePreview.vue';
import CreditSplitFields from './CreditSplitFields.vue';
import type { TreatmentMeta } from './types';

const props = defineProps<{
    open: boolean;
    /** Regla a editar (null = alta). */
    rule: ConceptRule | null;
    /** Valores iniciales para un alta (p. ej. desde el detalle de un movimiento). */
    initial: Partial<RuleDraft> | null;
    options: CatalogOptions | null;
    treatments: TreatmentMeta[];
    saving: boolean;
    periodLabel: string;
    preview: PreviewResult | null;
    previewLoading: boolean;
    previewError: string | null;
}>();

const emit = defineEmits<{
    'update:open': [v: boolean];
    submit: [draft: RuleDraft, id: number | null];
    preview: [draft: RuleDraft, id: number | null];
    clearPreview: [];
}>();

// ── Estado (antes de cualquier watch) ─────────────────────────────────
/** Valores capturados en el formulario. */
const draft = ref<RuleDraft>(emptyDraft());
/** Largo mínimo del texto a buscar (por defecto 3). */
const minText = computed(() => props.options?.min_text ?? 3);
/** Texto a buscar normalizado igual que en el backend. */
const normalized = computed(() => normalizeText(draft.value.match_text));
/** Si el texto normalizado no alcanza el largo mínimo. */
const textTooShort = computed(() => normalized.value.length < minText.value);
/** Tratamientos que se pueden asignar con una regla. */
const assignable = computed(() => props.treatments.filter((t) => t.assignable));
/** Tratamientos agrupados para el selector. */
const groups = computed(() => [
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
/** Metadatos del tratamiento elegido, o null. */
const chosen = computed(
    () => assignable.value.find((t) => t.key === draft.value.treatment) ?? null,
);
/** ¿Es un pago de crédito? (capital o interés): muestra el reparto interés/capital. */
const isCredit = computed(() =>
    [CREDIT_CAPITAL, CREDIT_FINANCIAL].includes(draft.value.treatment),
);
/** Reparto capturado y válido (o sin reparto). */
const splitOk = computed(() => {
    const d = draft.value;

    if (!d.split_mode) {
        return true;
    }

    const v = Number(d.split_value);

    return v > 0 && (d.split_mode !== 'porcentaje' || v <= 100);
});
/** Se puede guardar: nombre de 3+ caracteres, texto suficiente, al menos un campo, tratamiento y reparto válidos. */
const valid = computed(
    () =>
        draft.value.name.trim().length >= 3 &&
        !textTooShort.value &&
        draft.value.fields.length > 0 &&
        !!chosen.value &&
        splitOk.value,
);

/** Atajo «Pago de crédito»: capital, sólo cargos y nombre sugerido. */
function presetCredit(): void {
    draft.value.treatment = CREDIT_CAPITAL;
    draft.value.direction = 'cargo';

    if (!draft.value.name.trim()) {
        draft.value.name = 'Pago de crédito';
    }
}
/** Título del diálogo según sea alta o edición. */
const title = computed(() =>
    props.rule
        ? `Editar regla «${props.rule.name}»`
        : 'Nueva regla del catálogo',
);
/** Sólo lo que cambia qué movimientos coinciden (el nombre o las notas no). */
const matchKey = computed(() =>
    JSON.stringify([
        normalized.value,
        draft.value.match_mode,
        draft.value.fields,
        draft.value.account_slot,
        draft.value.direction,
        draft.value.treatment,
        draft.value.split_mode,
        Number(draft.value.split_value) || 0,
        Number(draft.value.priority) || 0,
    ]),
);

/** Pide la vista previa con retardo, sólo con el diálogo abierto y texto suficiente. */
const requestPreview = useDebounceFn(() => {
    if (props.open && !textTooShort.value) {
        emit('preview', { ...draft.value }, props.rule?.id ?? null);
    }
}, 400);

/** Al abrir, carga la regla (o el borrador precargado), limpia y pide la vista previa. */
watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        draft.value = props.rule
            ? draftFromRule(props.rule)
            : emptyDraft(props.initial ?? {});
        emit('clearPreview');
        requestPreview();
    },
    { immediate: true },
);
/** Si cambia algo que afecta la coincidencia, vuelve a pedir la vista previa (o la limpia). */
watch(matchKey, () => {
    if (textTooShort.value) {
        emit('clearPreview');

        return;
    }

    requestPreview();
});

/** Con reparto interés/capital la regla sólo aplica a cargos (un pago es una salida). */
watch(
    () => [draft.value.split_mode, draft.value.treatment] as const,
    ([mode, treatment]) => {
        if (mode && treatment !== CREDIT_CAPITAL) {
            draft.value.split_mode = '';
            draft.value.split_value = '';
        } else if (mode && draft.value.direction !== 'cargo') {
            draft.value.direction = 'cargo';
        }
    },
);

/**
 * Cierra o abre el diálogo, salvo mientras se guarda.
 * @param v nuevo estado de apertura.
 */
function close(v: boolean): void {
    if (!props.saving) {
        emit('update:open', v);
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="close">
        <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>
                    Cuando el estado de cuenta traiga este texto, el movimiento
                    se clasifica en el concepto que elijas. Se aplica al
                    procesar la conciliación y nunca toca lo conciliado con el
                    ERP, los traspasos entre cuentas ni lo que se clasificó a
                    mano.
                </DialogDescription>
            </DialogHeader>

            <!-- Formulario de la regla (izquierda) y vista previa (derecha) -->
            <div class="grid gap-4 md:grid-cols-2">
                <div class="space-y-3">
                    <label class="block space-y-1 text-sm">
                        <span class="font-semibold">Concepto del reporte</span>
                        <Input
                            v-model="draft.name"
                            maxlength="120"
                            placeholder="Ej. Renta de oficinas"
                        />
                        <span class="text-[11px] text-muted-foreground"
                            >Así aparecerá la línea en el Estado de Resultados
                            («Bancos · …»).</span
                        >
                    </label>

                    <label class="block space-y-1 text-sm">
                        <span class="font-semibold">Texto a buscar</span>
                        <Input
                            v-model="draft.match_text"
                            maxlength="200"
                            placeholder="Ej. RENTA OFICINA"
                        />
                        <span
                            class="text-[11px]"
                            :class="
                                textTooShort && draft.match_text
                                    ? 'text-warning'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{
                                textTooShort && draft.match_text
                                    ? `Escribe al menos ${minText} caracteres para no atrapar movimientos de más.`
                                    : 'No importan mayúsculas, acentos ni espacios dobles.'
                            }}
                        </span>
                    </label>

                    <div class="grid grid-cols-2 gap-3">
                        <label class="block space-y-1 text-sm">
                            <span class="font-semibold">Cómo coincide</span>
                            <select
                                v-model="draft.match_mode"
                                class="h-9 w-full rounded-md border bg-background px-2 text-sm"
                            >
                                <option
                                    v-for="o in options?.modes ?? []"
                                    :key="o.key"
                                    :value="o.key"
                                >
                                    {{ o.label }}
                                </option>
                            </select>
                        </label>
                        <label class="block space-y-1 text-sm">
                            <span class="font-semibold">Prioridad</span>
                            <Input
                                v-model="draft.priority"
                                type="number"
                                min="0"
                                max="1000"
                                step="1"
                            />
                        </label>
                    </div>
                    <p class="-mt-1 text-[11px] text-muted-foreground">
                        Si dos reglas coinciden gana la de prioridad más alta;
                        si empatan, la del texto más largo.
                    </p>

                    <fieldset class="space-y-1 text-sm">
                        <legend class="font-semibold">Buscar en</legend>
                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                            <label
                                v-for="f in options?.fields ?? []"
                                :key="f.key"
                                class="flex items-center gap-1.5 text-xs"
                            >
                                <input
                                    v-model="draft.fields"
                                    type="checkbox"
                                    :value="f.key"
                                    class="size-4 rounded border accent-primary"
                                />
                                {{ f.label }}
                            </label>
                        </div>
                        <span
                            v-if="!draft.fields.length"
                            class="text-[11px] text-warning"
                            >Elige al menos un campo.</span
                        >
                    </fieldset>

                    <div class="grid grid-cols-2 gap-3">
                        <label class="block space-y-1 text-sm">
                            <span class="font-semibold">Cuenta</span>
                            <select
                                v-model="draft.account_slot"
                                class="h-9 w-full rounded-md border bg-background px-2 text-sm"
                            >
                                <option
                                    v-for="o in options?.accounts ?? []"
                                    :key="o.key"
                                    :value="o.key"
                                >
                                    {{ o.label }}
                                </option>
                            </select>
                        </label>
                        <label class="block space-y-1 text-sm">
                            <span class="font-semibold">Movimientos</span>
                            <select
                                v-model="draft.direction"
                                class="h-9 w-full rounded-md border bg-background px-2 text-sm"
                            >
                                <option
                                    v-for="o in options?.directions ?? []"
                                    :key="o.key"
                                    :value="o.key"
                                >
                                    {{ o.label }}
                                </option>
                            </select>
                        </label>
                    </div>

                    <label class="block space-y-1 text-sm">
                        <span class="flex items-center justify-between gap-2">
                            <span class="font-semibold">A dónde va</span>
                            <button
                                v-if="!isCredit"
                                type="button"
                                class="inline-flex items-center gap-1 rounded-full border border-info-border bg-info-soft px-2 py-0.5 text-[11px] font-semibold text-info transition hover:bg-info/15"
                                @click="presetCredit"
                            >
                                <Landmark class="size-3" /> Es un pago de
                                crédito
                            </button>
                        </span>
                        <select
                            v-model="draft.treatment"
                            class="h-9 w-full rounded-md border bg-background px-2 text-sm"
                        >
                            <option value="" disabled>Selecciona…</option>
                            <optgroup
                                v-for="g in groups"
                                :key="g.label"
                                :label="g.label"
                            >
                                <option
                                    v-for="t in g.items"
                                    :key="t.key"
                                    :value="t.key"
                                >
                                    {{ t.label }}
                                </option>
                            </optgroup>
                        </select>
                    </label>
                    <p
                        v-if="chosen && !isCredit"
                        class="rounded-xl bg-muted/50 p-2.5 text-xs leading-relaxed"
                    >
                        {{ chosen.explain }}
                    </p>
                    <CreditSplitFields
                        v-if="isCredit"
                        v-model:treatment="draft.treatment"
                        v-model:split-mode="draft.split_mode"
                        v-model:split-value="draft.split_value"
                    />

                    <label class="block space-y-1 text-sm">
                        <span class="font-semibold">Notas (opcional)</span>
                        <textarea
                            v-model="draft.notes"
                            rows="2"
                            maxlength="2000"
                            placeholder="Ej. Contrato de arrendamiento de la oficina central."
                            class="w-full rounded-xl border bg-background p-2.5 text-sm outline-none focus:border-success focus:ring-2 focus:ring-ring/50"
                        />
                    </label>

                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="draft.active"
                            type="checkbox"
                            class="size-4 rounded border accent-primary"
                        />
                        Regla activa
                    </label>
                </div>

                <ConceptRulePreview
                    :preview="preview"
                    :loading="previewLoading"
                    :error="previewError"
                    :period-label="periodLabel"
                    :waiting="textTooShort"
                />
            </div>

            <DialogFooter>
                <Button
                    variant="outline"
                    :disabled="saving"
                    @click="close(false)"
                >
                    Cancelar
                </Button>
                <Button
                    :disabled="!valid || saving"
                    @click="emit('submit', { ...draft }, rule?.id ?? null)"
                >
                    <Loader2 v-if="saving" class="size-4 animate-spin" />
                    {{ rule ? 'Guardar cambios' : 'Crear regla' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
