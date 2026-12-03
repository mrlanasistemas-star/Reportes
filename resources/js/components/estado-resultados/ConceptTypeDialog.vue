<script setup lang="ts">
/**
 * ConceptTypeDialog — alta o edición de un tipo de gasto o ingreso (02-dic-2026).
 *
 * Lo usa ConceptTypesPanel. Captura nombre, naturaleza (gasto / ingreso /
 * otro), a qué sección del Estado de Resultados va (con lo que toca: EBITDA,
 * EBT, después de la utilidad o fuera del ER), descripción, orden y si está
 * activo. Si se cambia la sección de un tipo que ya usan reglas, avisa que los
 * periodos abiertos se recalculan (los aprobados nunca cambian).
 *
 * Props:
 * - open: si el diálogo está abierto (v-model:open).
 * - type: tipo a editar (null = alta).
 * - options: opciones del formulario (naturalezas y secciones permitidas).
 * - saving: si se está guardando (bloquea cerrar).
 *
 * Emits:
 * - update:open(v): abrir o cerrar.
 * - submit(draft, id): guardar (id null = alta).
 */
import { AlertTriangle, Loader2 } from 'lucide-vue-next';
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
import ConceptImpactBadge from './ConceptImpactBadge.vue';
import { draftFromType, emptyTypeDraft, IMPACT_GROUPS } from './conceptTypes';
import type {
    ConceptType,
    ConceptTypeDraft,
    ConceptTypeOptions,
} from './conceptTypes';

const props = defineProps<{
    open: boolean;
    type: ConceptType | null;
    options: ConceptTypeOptions | null;
    saving: boolean;
}>();

const emit = defineEmits<{
    'update:open': [v: boolean];
    submit: [draft: ConceptTypeDraft, id: number | null];
}>();

// ── Estado (antes de cualquier watch) ─────────────────────────────────
/** Valores capturados. */
const draft = ref<ConceptTypeDraft>(emptyTypeDraft());
/** Sección elegida con su efecto. */
const chosen = computed(
    () =>
        props.options?.treatments.find(
            (t) => t.key === draft.value.treatment,
        ) ?? null,
);
/** Secciones agrupadas por lo que tocan (EBITDA, EBT, después de la utilidad, fuera). */
const groups = computed(() =>
    IMPACT_GROUPS.map((g) => ({
        label: g.label,
        items: (props.options?.treatments ?? []).filter(
            (t) => t.impact.key === g.key,
        ),
    })).filter((g) => g.items.length),
);
/** Se cambia la sección de un tipo que ya usan reglas. */
const changesUsed = computed(
    () =>
        !!props.type &&
        props.type.treatment !== draft.value.treatment &&
        props.type.rules_count > 0,
);
/** Se puede guardar: nombre de 3+ caracteres, naturaleza y sección. */
const valid = computed(
    () =>
        draft.value.name.trim().length >= 3 &&
        !!draft.value.kind &&
        !!chosen.value,
);

/** Al abrir carga el tipo (o un borrador vacío). */
watch(
    () => props.open,
    (open) => {
        if (open) {
            draft.value = props.type
                ? draftFromType(props.type)
                : emptyTypeDraft();
        }
    },
    { immediate: true },
);

/**
 * Cierra o abre el diálogo, salvo mientras se guarda.
 * @param v nuevo estado.
 */
function close(v: boolean): void {
    if (!props.saving) {
        emit('update:open', v);
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="close">
        <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>{{
                    type ? `Editar tipo «${type.name}»` : 'Nuevo tipo'
                }}</DialogTitle>
                <DialogDescription>
                    Un tipo agrupa movimientos parecidos y decide a qué sección
                    del Estado de Resultados van. Lo eliges al clasificar o en
                    una regla del catálogo.
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-3">
                <label class="block space-y-1 text-sm">
                    <span class="font-semibold">Nombre</span>
                    <Input
                        v-model="draft.name"
                        maxlength="120"
                        placeholder="Ej. Software y suscripciones"
                    />
                    <span class="text-[11px] text-muted-foreground"
                        >Así se llamará la línea en el Estado de
                        Resultados.</span
                    >
                </label>

                <fieldset class="space-y-1 text-sm">
                    <legend class="font-semibold">Es un…</legend>
                    <div
                        class="grid grid-cols-3 gap-1 rounded-xl bg-muted/60 p-1 text-xs"
                    >
                        <button
                            v-for="k in options?.kinds ?? []"
                            :key="k.key"
                            type="button"
                            class="rounded-lg px-2 py-1.5 font-semibold transition"
                            :class="
                                draft.kind === k.key
                                    ? 'bg-card shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground'
                            "
                            :aria-pressed="draft.kind === k.key"
                            @click="draft.kind = k.key"
                        >
                            {{
                                k.key === 'gasto'
                                    ? 'Gasto'
                                    : k.key === 'ingreso'
                                      ? 'Ingreso'
                                      : 'Otro'
                            }}
                        </button>
                    </div>
                </fieldset>

                <label class="block space-y-1 text-sm">
                    <span class="font-semibold"
                        >Sección del Estado de Resultados</span
                    >
                    <select
                        v-model="draft.treatment"
                        class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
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
                    v-if="chosen"
                    class="flex flex-wrap items-center gap-1.5 rounded-xl bg-muted/50 p-2.5 text-xs leading-relaxed"
                >
                    <ConceptImpactBadge :impact="chosen.impact" />
                    {{ chosen.impact.label }}.
                </p>
                <p
                    v-if="changesUsed"
                    class="flex gap-2 rounded-xl border border-warning-border bg-warning-soft p-2.5 text-xs text-warning"
                >
                    <AlertTriangle class="size-4 shrink-0" />
                    <span>
                        {{ type?.rules_count }} regla(s) usan este tipo: al
                        guardar, ellas y las clasificaciones manuales con este
                        tipo pasan a la nueva sección en los periodos abiertos
                        (se recalculan al abrirlos). Los periodos aprobados no
                        cambian.
                    </span>
                </p>

                <label class="block space-y-1 text-sm">
                    <span class="font-semibold">Descripción (opcional)</span>
                    <textarea
                        v-model="draft.description"
                        rows="2"
                        maxlength="1000"
                        placeholder="Ej. Licencias, sistemas y servicios en la nube."
                        class="w-full rounded-xl border bg-background p-2.5 text-sm outline-none focus:border-success focus:ring-2 focus:ring-ring/50"
                    />
                </label>

                <div class="flex items-end justify-between gap-3">
                    <label class="block w-28 space-y-1 text-sm">
                        <span class="font-semibold">Orden</span>
                        <Input
                            v-model="draft.sort"
                            type="number"
                            min="0"
                            max="10000"
                            step="1"
                        />
                    </label>
                    <label class="flex items-center gap-2 pb-2 text-sm">
                        <input
                            v-model="draft.active"
                            type="checkbox"
                            class="size-4 rounded border accent-primary"
                        />
                        Activo (se ofrece al clasificar)
                    </label>
                </div>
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
                    @click="emit('submit', { ...draft }, type?.id ?? null)"
                >
                    <Loader2 v-if="saving" class="size-4 animate-spin" />
                    {{ type ? 'Guardar cambios' : 'Crear tipo' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
