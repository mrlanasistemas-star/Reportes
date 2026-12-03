<script setup lang="ts">
/**
 * ClassifyDialog — diálogo para clasificar uno o varios movimientos
 * bancarios con un tratamiento financiero.
 *
 * Lo usa la página EstadoResultados/Index. Muestra el importe involucrado,
 * advierte si algún movimiento ya está conciliado con el ERP (y si el
 * tratamiento elegido duplicaría el gasto), ofrece como opción principal el
 * TIPO de gasto o ingreso (02-dic-2026; agrupado Gastos / Ingresos / Otros) y
 * como avanzado el tratamiento directo, con lo que toca en el ER, y exige un
 * motivo de al menos 3 caracteres. El dato original nunca se modifica.
 *
 * Props:
 * - open: si el diálogo está abierto (v-model:open).
 * - items: movimientos seleccionados.
 * - treatments: catálogo de tratamientos (sólo se ofrecen los asignables).
 * - saving: si se está guardando (bloquea cerrar).
 * - initialTreatment: destino ya elegido (p. ej. al arrastrar en el Cuadre).
 * - canCatalog: puede crear reglas automáticas (permiso estado_resultados.catalogo).
 *
 * Dos alcances (02-dic-2026): «Sólo este movimiento» (clasificación manual) o
 * «Este y los que vengan» (regla automática del catálogo con el texto del
 * movimiento; para pagos de crédito se define cuánto es interés/comisión).
 *
 * Emits:
 * - update:open(v): abrir o cerrar el diálogo.
 * - submit(payload): guardar con el tratamiento, el tipo (o null) y el motivo.
 * - makeRule(draft): continuar a la regla automática (vista previa y guardado en el catálogo).
 */
import { AlertOctagon, Loader2, Repeat, Hand } from 'lucide-vue-next';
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
import { useConceptTypes } from '@/composables/estado-resultados/useConceptTypes';
import {
    CREDIT_CAPITAL,
    CREDIT_FINANCIAL,
    draftFromMovement,
} from './conceptCatalog';
import type { RuleDraft, SplitMode } from './conceptCatalog';
import ConceptTypePicker from './ConceptTypePicker.vue';
import CreditSplitFields from './CreditSplitFields.vue';
import { isConciliated, mxn } from './types';
import type { Movement, TreatmentMeta } from './types';

const props = defineProps<{
    open: boolean;
    items: Movement[];
    treatments: TreatmentMeta[];
    saving: boolean;
    initialTreatment?: string | null;
    canCatalog?: boolean;
}>();

const emit = defineEmits<{
    'update:open': [v: boolean];
    submit: [
        payload: {
            treatment: string;
            notes: string;
            concept_type_id: number | null;
        },
    ];
    makeRule: [draft: Partial<RuleDraft>];
}>();

/** Tratamiento elegido (del tipo o directo). */
const treatment = ref('');
/** Tipo de gasto/ingreso elegido (null = tratamiento directo). */
const typeId = ref<number | null>(null);
/** Tipos de gasto e ingreso (lista compartida con el resto del ER). */
const conceptTypes = useConceptTypes();
/** Tipo elegido, o null. */
const chosenType = computed(
    () => conceptTypes.types.value.find((t) => t.id === typeId.value) ?? null,
);
/** Motivo capturado. */
const notes = ref('');
/** Alcance: sólo estos movimientos o regla automática para los que vengan. */
const scope = ref<'manual' | 'regla'>('manual');
/** Texto del estado de cuenta que dispara la regla. */
const ruleText = ref('');
/** Nombre del concepto en el reporte. */
const ruleName = ref('');
/** Reparto interés/capital (pago de crédito). */
const splitMode = ref<SplitMode>('');
const splitValue = ref('');

/**
 * Al abrir, propone el tratamiento sugerido (sólo con un movimiento) y
 * limpia el motivo.
 */
watch(
    () => props.open,
    (open) => {
        if (open) {
            const suggested =
                props.items.length === 1
                    ? props.items[0].suggested_treatment
                    : null;
            const initial = props.initialTreatment ?? null;
            void conceptTypes.load();
            // Un solo movimiento que ya tiene tipo: se propone el mismo tipo.
            const current =
                !initial && props.items.length === 1
                    ? (props.items[0].concept_type ?? null)
                    : null;
            typeId.value = current?.id ?? null;
            treatment.value = current
                ? props.items[0].treatment
                : (initial ?? suggested ?? '');
            scope.value = 'manual';
            splitMode.value = '';
            splitValue.value = '';
            const first = props.items[0];
            ruleText.value = first
                ? (draftFromMovement(first, []).match_text ?? '')
                : '';
            ruleName.value = '';
            notes.value = initial
                ? `Movido en el cuadre a «${props.treatments.find((t) => t.key === initial)?.label ?? initial}».`
                : '';
        }
    },
);

/** Tratamientos que el usuario puede asignar. */
const assignable = computed(() => props.treatments.filter((t) => t.assignable));
/** Metadatos del tratamiento elegido, o null. */
const chosen = computed(
    () => assignable.value.find((t) => t.key === treatment.value) ?? null,
);
/** Importe involucrado (suma de cargos y abonos de los movimientos). */
const total = computed(() =>
    props.items.reduce((s, m) => s + Number(m.cargo) + Number(m.abono), 0),
);
/** Movimientos que ya están conciliados con el ERP. */
const riskyDup = computed(() =>
    props.items.filter(
        (m) => m.treatment === 'conciliado_erp' || isConciliated(m),
    ),
);
/** Si el tratamiento elegido sumaría al ER movimientos ya conciliados (duplicaría). */
const riskyAddsToEr = computed(
    () => riskyDup.value.length > 0 && chosen.value?.group === 'er',
);
/** Se puede guardar: hay tratamiento y motivo de al menos 3 caracteres. */
const valid = computed(
    () => !!treatment.value && notes.value.trim().length >= 3,
);
/** ¿El destino es un pago de crédito (capital o interés)? */
const isCredit = computed(() =>
    [CREDIT_CAPITAL, CREDIT_FINANCIAL].includes(treatment.value),
);
/** Importe del primer movimiento (para el ejemplo del reparto). */
const exampleAmount = computed(() => {
    const m = props.items[0];

    return m ? Number(m.cargo) || Number(m.abono) || 10000 : 10000;
});
/** La regla se puede continuar: texto de 3+ caracteres, destino y reparto válido. */
const ruleValid = computed(() => {
    if (
        ruleText.value.trim().length < 3 ||
        !treatment.value ||
        treatment.value === 'pendiente'
    ) {
        return false;
    }

    if (!splitMode.value) {
        return true;
    }

    const v = Number(splitValue.value);

    return v > 0 && (splitMode.value !== 'porcentaje' || v <= 100);
});

/** Con reparto, el destino es capital (si cambian a otro tratamiento, se limpia). */
watch(treatment, (t) => {
    if (t !== CREDIT_CAPITAL) {
        splitMode.value = '';
        splitValue.value = '';
    }
});

/** «¿Es un pago de crédito?»: tipo de capital si existe; si no, tratamiento directo. */
function presetCredit(): void {
    const creditType = conceptTypes.types.value.find(
        (t) => t.active && t.treatment === CREDIT_CAPITAL,
    );
    typeId.value = creditType?.id ?? null;
    treatment.value = CREDIT_CAPITAL;
}

/** Arma la regla y la manda al catálogo (allí se ve la vista previa y se guarda). */
function continueToRule(): void {
    const first = props.items[0];
    const isCargo = first ? Number(first.cargo) > 0 : true;
    emit('makeRule', {
        name:
            ruleName.value.trim() ||
            chosenType.value?.name ||
            (isCredit.value ? 'Pago de crédito' : (chosen.value?.label ?? '')),
        match_text: ruleText.value.trim(),
        match_mode: 'contiene',
        direction:
            splitMode.value || isCredit.value
                ? 'cargo'
                : isCargo
                  ? 'cargo'
                  : 'abono',
        treatment: treatment.value,
        concept_type_id: typeId.value,
        split_mode: splitMode.value,
        split_value: splitValue.value,
        notes: notes.value.trim(),
    });
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(v: boolean) => !saving && emit('update:open', v)"
    >
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle
                    >Clasificar {{ items.length }} movimiento(s)</DialogTitle
                >
                <DialogDescription>
                    Importe involucrado {{ mxn(total) }}. El dato original nunca
                    se modifica: se guarda una clasificación nueva con tu
                    usuario, fecha y motivo.
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-3">
                <div
                    v-if="riskyDup.length"
                    class="flex gap-2 rounded-xl border p-3 text-xs"
                    :class="
                        riskyAddsToEr
                            ? 'border-danger-border bg-danger-soft text-danger'
                            : 'border-warning-border bg-warning-soft text-warning'
                    "
                >
                    <AlertOctagon class="size-4 shrink-0" />
                    <p>
                        <b
                            >{{ riskyDup.length }} movimiento(s) ya están
                            conciliados con el ERP.</b
                        >
                        <template v-if="riskyAddsToEr">
                            Clasificarlos en una línea del Estado de Resultados
                            <b>duplicaría el gasto</b> (ya se cuenta desde el
                            ERP). Hazlo sólo si confirmaste que la conciliación
                            es incorrecta.
                        </template>
                        <template v-else>
                            Cambiar su tratamiento no debería ser necesario.
                        </template>
                    </p>
                </div>

                <div
                    v-if="canCatalog"
                    class="grid grid-cols-2 gap-2"
                    role="radiogroup"
                    aria-label="Alcance de la clasificación"
                >
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="scope === 'manual'"
                        class="flex items-start gap-2 rounded-xl border p-2.5 text-left text-xs transition"
                        :class="
                            scope === 'manual'
                                ? 'border-success bg-success-soft ring-2 ring-success/30'
                                : 'hover:border-success/50'
                        "
                        @click="scope = 'manual'"
                    >
                        <Hand class="mt-0.5 size-4 shrink-0" />
                        <span>
                            <b class="block"
                                >Sólo
                                {{
                                    items.length > 1
                                        ? 'estos movimientos'
                                        : 'este movimiento'
                                }}</b
                            >
                            <span class="text-muted-foreground"
                                >Clasificación a mano, una vez.</span
                            >
                        </span>
                    </button>
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="scope === 'regla'"
                        class="flex items-start gap-2 rounded-xl border p-2.5 text-left text-xs transition"
                        :class="
                            scope === 'regla'
                                ? 'border-success bg-success-soft ring-2 ring-success/30'
                                : 'hover:border-success/50'
                        "
                        @click="scope = 'regla'"
                    >
                        <Repeat class="mt-0.5 size-4 shrink-0" />
                        <span>
                            <b class="block">Este y todos los que vengan</b>
                            <span class="text-muted-foreground"
                                >Regla automática: este y los siguientes
                                periodos.</span
                            >
                        </span>
                    </button>
                </div>

                <label v-if="scope === 'regla'" class="block space-y-1 text-sm">
                    <span class="font-semibold"
                        >Cuando el estado de cuenta diga…</span
                    >
                    <Input
                        v-model="ruleText"
                        maxlength="200"
                        placeholder="Ej. PAGO CREDITO"
                    />
                    <span class="text-[11px] text-muted-foreground">
                        Todo movimiento que contenga este texto se clasificará
                        solo. Puedes recortarlo (p. ej. «PAGO CREDITO» en vez de
                        «PAGO CREDITO3 06/04»).
                    </span>
                </label>

                <ConceptTypePicker
                    v-model:type-id="typeId"
                    v-model:treatment="treatment"
                    :types="conceptTypes.types.value"
                    :treatments="treatments"
                    :loading="conceptTypes.loading.value"
                />

                <template v-if="scope === 'regla'">
                    <button
                        v-if="!isCredit"
                        type="button"
                        class="text-xs font-semibold text-info underline-offset-2 hover:underline"
                        @click="presetCredit"
                    >
                        ¿Es un pago de crédito? Definir cuánto es
                        interés/comisión
                    </button>
                    <CreditSplitFields
                        v-else
                        v-model:treatment="treatment"
                        v-model:split-mode="splitMode"
                        v-model:split-value="splitValue"
                        :lock-treatment="typeId !== null"
                        :example-amount="exampleAmount"
                    />
                    <label class="block space-y-1 text-sm">
                        <span class="font-semibold"
                            >Nombre en el reporte (opcional)</span
                        >
                        <Input
                            v-model="ruleName"
                            maxlength="120"
                            :placeholder="
                                chosenType?.name ??
                                (isCredit
                                    ? 'Pago de crédito'
                                    : 'Ej. Renta de oficinas')
                            "
                        />
                    </label>
                </template>

                <label
                    v-if="scope === 'manual'"
                    class="block space-y-1 text-sm"
                >
                    <span class="font-semibold">Motivo (obligatorio)</span>
                    <textarea
                        v-model="notes"
                        rows="3"
                        maxlength="2000"
                        placeholder="Ej. Factura de servicio de internet de Corporativo, verificada contra CFDI."
                        class="w-full rounded-xl border bg-background p-2.5 text-sm outline-none focus:border-success focus:ring-2 focus:ring-ring/50"
                    />
                </label>
            </div>

            <DialogFooter>
                <Button
                    variant="outline"
                    :disabled="saving"
                    @click="emit('update:open', false)"
                >
                    Cancelar
                </Button>
                <Button
                    v-if="scope === 'regla'"
                    :disabled="!ruleValid || saving"
                    @click="continueToRule"
                >
                    <Repeat class="size-4" />
                    Continuar: ver a cuáles aplica
                </Button>
                <Button
                    v-else
                    :disabled="!valid || saving"
                    @click="
                        emit('submit', {
                            treatment,
                            notes: notes.trim(),
                            concept_type_id: typeId,
                        })
                    "
                >
                    <Loader2 v-if="saving" class="size-4 animate-spin" />
                    Guardar clasificación
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
