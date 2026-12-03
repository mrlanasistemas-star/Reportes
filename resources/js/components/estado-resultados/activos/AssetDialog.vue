<script setup lang="ts">
/**
 * AssetDialog — alta o edición de un activo (pestaña «Activos (D&A)»).
 *
 * Lo usa AssetsPanel. SIEMPRE pide nombre, tipo (depreciación/amortización, con la diferencia
 * en una línea), categoría, vida útil en años (meses opcionales), mes de inicio y costo
 * (prellenado con la suma de los movimientos) y muestra la cuota mensual resultante antes de
 * guardar: «$60,000 ÷ 24 meses = $2,500 por mes, de abr 2026 a mar 2028». Al cambiar la
 * categoría propone su vida útil por defecto (del catálogo del servidor).
 *
 * Props:
 * - open (v-model:open), title, description.
 * - catalog: tipos y categorías (AssetsPanelData['catalog']).
 * - initial: valores iniciales del formulario.
 * - perMovement: modo «un activo por movimiento» (el costo es el de cada movimiento).
 * - movements: cuántos movimientos se ligan (0 = alta manual / edición).
 * - saving: guardando.
 *
 * Emits: update:open, submit(form).
 */
import { Calculator, PackagePlus } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';
import ErModal from '../ErModal.vue';
import { mxn } from '../types';
import { monthLabel, quotaPreview } from './assets';
import type { AssetForm, AssetKind, AssetsPanelData } from './assets';

const props = defineProps<{
    open: boolean;
    title: string;
    description?: string | null;
    catalog: AssetsPanelData['catalog'];
    initial: AssetForm;
    perMovement?: boolean;
    movements?: number;
    saving?: boolean;
}>();

const emit = defineEmits<{
    'update:open': [v: boolean];
    submit: [form: AssetForm];
}>();

/** Formulario editable (copia de `initial` al abrir). */
const form = reactive<AssetForm>({ ...props.initial });
/** Se intentó guardar: muestra los errores en línea. */
const tried = ref(false);

watch(
    () => props.open,
    (v) => {
        if (v) {
            Object.assign(form, props.initial);
            tried.value = false;
        }
    },
);

/** Categorías del tipo elegido. */
const categories = computed(() =>
    props.catalog.categories.filter((c) => c.kind === form.kind),
);

/**
 * Cambia el tipo: si la categoría no corresponde, toma la primera del tipo y su vida útil.
 * @param kind Tipo elegido.
 */
function setKind(kind: AssetKind): void {
    form.kind = kind;

    if (!categories.value.some((c) => c.key === form.category)) {
        const first = categories.value[0];
        form.category = first?.key ?? '';
        form.years = first ? String(first.years) : form.years;
        form.months = '';
    }
}

/**
 * Al elegir otra categoría se propone su vida útil por defecto (lee el valor del evento: no
 * depende del orden en que se actualiza el v-model).
 * @param e Evento change del select.
 */
function onCategory(e: Event): void {
    const key = (e.target as HTMLSelectElement | null)?.value ?? form.category;
    const c = props.catalog.categories.find((x) => x.key === key);

    if (c) {
        form.years = String(c.years);
        form.months = '';
    }
}

const preview = computed(() =>
    quotaPreview(
        props.perMovement ? { ...form, cost: form.cost || '1' } : form,
    ),
);

/** Errores de validación del lado del cliente (el servidor vuelve a validar). */
const errors = computed(() => {
    const e: Partial<Record<keyof AssetForm | 'life', string>> = {};

    if (!props.perMovement && !form.name.trim()) {
        e.name = 'Escribe el nombre del activo.';
    }

    if (!form.kind) {
        e.kind = 'Elige depreciación o amortización.';
    }

    if (!form.category) {
        e.category = 'Elige la categoría.';
    }

    if (!/^\d{4}-\d{2}$/.test(form.start_month)) {
        e.start_month = 'Elige el mes de inicio.';
    }

    const months =
        Math.trunc(Number(form.years) || 0) * 12 +
        Math.trunc(Number(form.months) || 0);

    if (months < 1 || months > props.catalog.max_life_months) {
        e.life = `La vida útil debe ser de 1 mes a ${props.catalog.max_life_months / 12} años.`;
    }

    if (!props.perMovement && !(Number(form.cost) > 0)) {
        e.cost = 'El costo debe ser mayor a $0.';
    }

    if (
        form.residual_value !== '' &&
        (Number(form.residual_value) < 0 ||
            (!props.perMovement &&
                Number(form.residual_value) >= Number(form.cost)))
    ) {
        e.residual_value = 'El residual debe ser menor que el costo.';
    }

    return e;
});

/** Valida y emite. */
function submit(): void {
    tried.value = true;

    if (Object.keys(errors.value).length) {
        return;
    }

    emit('submit', { ...form });
}

const kindHint = computed(
    () => props.catalog.kinds.find((k) => k.key === form.kind)?.hint ?? null,
);
</script>

<template>
    <ErModal
        :open="open"
        :title="title"
        :description="description"
        :icon="PackagePlus"
        size="md"
        @update:open="(v) => emit('update:open', v)"
    >
        <form class="space-y-4" @submit.prevent="submit">
            <label v-if="!perMovement" class="flex flex-col gap-1">
                <span class="text-xs font-semibold">Nombre del activo</span>
                <Input
                    v-model="form.name"
                    maxlength="160"
                    placeholder="Ej. Laptop Dell gerencia Córdoba"
                    :aria-invalid="tried && !!errors.name"
                />
                <span v-if="tried && errors.name" class="text-xs text-danger">{{
                    errors.name
                }}</span>
            </label>
            <label v-else class="flex flex-col gap-1">
                <span class="text-xs font-semibold"
                    >Prefijo del nombre (opcional)</span
                >
                <Input
                    v-model="form.name"
                    maxlength="80"
                    placeholder="Cada activo se llamará como su movimiento"
                />
            </label>

            <fieldset class="space-y-1.5">
                <legend class="text-xs font-semibold">Tipo</legend>
                <div class="grid gap-2 sm:grid-cols-2">
                    <button
                        v-for="k in catalog.kinds"
                        :key="k.key"
                        type="button"
                        class="rounded-2xl border p-3 text-left transition"
                        :class="
                            form.kind === k.key
                                ? 'border-success bg-success-soft'
                                : 'hover:bg-muted/50'
                        "
                        :aria-pressed="form.kind === k.key"
                        @click="setKind(k.key)"
                    >
                        <p class="text-sm font-semibold">{{ k.label }}</p>
                        <p class="text-[11px] text-muted-foreground">
                            {{ k.hint }}
                        </p>
                    </button>
                </div>
                <span v-if="tried && errors.kind" class="text-xs text-danger">{{
                    errors.kind
                }}</span>
            </fieldset>

            <div class="grid gap-3 sm:grid-cols-2">
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-semibold">Categoría</span>
                    <NativeSelect
                        v-model="form.category"
                        class="w-full"
                        :disabled="!form.kind"
                        @change="onCategory"
                    >
                        <NativeSelectOption value="" disabled
                            >Elige…</NativeSelectOption
                        >
                        <NativeSelectOption
                            v-for="c in categories"
                            :key="c.key"
                            :value="c.key"
                            >{{ c.label }} ({{
                                c.years
                            }}
                            años)</NativeSelectOption
                        >
                    </NativeSelect>
                    <span
                        v-if="tried && errors.category"
                        class="text-xs text-danger"
                        >{{ errors.category }}</span
                    >
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-semibold"
                        >Mes de inicio (primer mes que se reconoce)</span
                    >
                    <Input
                        v-model="form.start_month"
                        type="month"
                        :aria-invalid="tried && !!errors.start_month"
                    />
                    <span
                        v-if="tried && errors.start_month"
                        class="text-xs text-danger"
                        >{{ errors.start_month }}</span
                    >
                </label>
            </div>

            <div class="grid gap-3 sm:grid-cols-[1fr_1fr_1.4fr]">
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-semibold">Vida útil (años)</span>
                    <Input
                        v-model="form.years"
                        type="number"
                        min="0"
                        step="1"
                        inputmode="numeric"
                    />
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-semibold"
                        >+ meses (opcional)</span
                    >
                    <Input
                        v-model="form.months"
                        type="number"
                        min="0"
                        max="11"
                        step="1"
                        inputmode="numeric"
                    />
                </label>
                <label v-if="!perMovement" class="flex flex-col gap-1">
                    <span class="text-xs font-semibold">Costo (MXN)</span>
                    <Input
                        v-model="form.cost"
                        type="number"
                        min="0.01"
                        step="0.01"
                        inputmode="decimal"
                        class="tabular-nums"
                        :aria-invalid="tried && !!errors.cost"
                    />
                </label>
                <p
                    v-else
                    class="self-end rounded-xl bg-muted/50 p-2 text-[11px] text-muted-foreground"
                >
                    El costo de cada activo es el importe de su movimiento.
                </p>
            </div>
            <p
                v-if="tried && (errors.life || errors.cost)"
                class="text-xs text-danger"
            >
                {{ errors.life ?? errors.cost }}
            </p>
            <p
                v-if="!perMovement && movements"
                class="text-[11px] text-muted-foreground"
            >
                Costo prellenado con la suma de {{ movements }} movimiento(s);
                puedes ajustarlo (p. ej. si parte del pago no es del activo).
            </p>

            <div class="grid gap-3 sm:grid-cols-2">
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-semibold"
                        >Valor residual (opcional)</span
                    >
                    <Input
                        v-model="form.residual_value"
                        type="number"
                        min="0"
                        step="0.01"
                        inputmode="decimal"
                        placeholder="0.00"
                    />
                    <span
                        v-if="tried && errors.residual_value"
                        class="text-xs text-danger"
                        >{{ errors.residual_value }}</span
                    >
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-semibold">Notas (opcional)</span>
                    <Input
                        v-model="form.notes"
                        maxlength="2000"
                        placeholder="Factura, proveedor, MSI…"
                    />
                </label>
            </div>

            <div
                class="flex items-start gap-3 rounded-2xl border border-success-border bg-success-soft p-3 text-success"
                aria-live="polite"
            >
                <Calculator class="mt-0.5 size-4 shrink-0" />
                <div class="text-xs">
                    <template v-if="preview && !perMovement">
                        <p class="text-sm font-semibold tabular-nums">
                            {{ mxn(preview.base) }} ÷ {{ preview.months }} meses
                            = {{ mxn(preview.quota) }} por mes, de
                            {{ monthLabel(preview.from) }} a
                            {{ monthLabel(preview.to) }}
                        </p>
                        <p v-if="preview.last !== preview.quota" class="mt-0.5">
                            El último mes ajusta centavos:
                            {{ mxn(preview.last) }}.
                        </p>
                    </template>
                    <p v-else-if="preview" class="text-sm font-semibold">
                        Cada activo: su importe ÷ {{ preview.months }} meses, de
                        {{ monthLabel(preview.from) }} a
                        {{ monthLabel(preview.to) }}.
                    </p>
                    <p v-else class="font-semibold">
                        Completa costo, vida útil y mes de inicio para ver la
                        cuota mensual.
                    </p>
                    <p v-if="kindHint" class="mt-1 opacity-80">
                        {{
                            form.kind === 'amortizacion'
                                ? 'Amortización'
                                : 'Depreciación'
                        }}: baja el EBIT cada mes; el pago sigue fuera del ER
                        (CAPEX).
                    </p>
                </div>
            </div>

            <div class="flex justify-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    @click="emit('update:open', false)"
                    >Cancelar</Button
                >
                <Button type="submit" :disabled="saving">Guardar</Button>
            </div>
        </form>
    </ErModal>
</template>
