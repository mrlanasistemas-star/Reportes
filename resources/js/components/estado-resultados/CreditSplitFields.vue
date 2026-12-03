<script setup lang="ts">
/**
 * CreditSplitFields — «¿Cuánto de cada pago es interés/comisión?» para una regla
 * automática de pago de crédito (02-dic-2026).
 *
 * Lo usan ConceptRuleDialog y ClassifyDialog. Cuatro opciones:
 * - Todo es capital (treatment capital_deuda, sin reparto): el interés viene de
 *   la tabla de amortización o no hay interés.
 * - Un porcentaje de cada pago / un monto fijo por pago: esa parte va a
 *   «Gasto financiero» (EBT) y el resto queda como capital (fuera del ER).
 * - Todo es interés/comisión (treatment gasto_financiero).
 * Muestra un ejemplo con un pago real (o $10,000) y avisa del doble conteo con
 * las tablas de amortización de LEROM/BBVA.
 *
 * Modelos: treatment, splitMode, splitValue.
 * Props: exampleAmount (importe del ejemplo; por defecto 10,000); lockTreatment
 * (el tratamiento lo fija un tipo de gasto: sin la opción «Todo es interés»).
 */
import {
    AlertTriangle,
    Landmark,
    Percent,
    PiggyBank,
    Receipt,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { Input } from '@/components/ui/input';
import {
    CREDIT_CAPITAL,
    CREDIT_FINANCIAL,
    financialPart,
} from './conceptCatalog';
import type { SplitMode } from './conceptCatalog';
import { mxn } from './types';

const treatment = defineModel<string>('treatment', { required: true });
const splitMode = defineModel<SplitMode>('splitMode', { required: true });
const splitValue = defineModel<string>('splitValue', { required: true });

const props = withDefaults(
    defineProps<{
        exampleAmount?: number;
        /** El tratamiento lo fija un tipo (02-dic-2026): no se ofrece «Todo es interés/comisión». */
        lockTreatment?: boolean;
    }>(),
    { exampleAmount: 10000, lockTreatment: false },
);

type Choice = 'capital' | 'porcentaje' | 'monto' | 'interes';

/** Opciones visibles, con su ícono y explicación corta. */
const CHOICES: Array<{
    key: Choice;
    title: string;
    hint: string;
    icon: typeof Landmark;
}> = [
    {
        key: 'capital',
        title: 'Todo es capital',
        hint: 'No hay interés en el pago, o ya entra desde la tabla de amortización.',
        icon: Landmark,
    },
    {
        key: 'porcentaje',
        title: 'Un % es interés/comisión',
        hint: 'Ej. 7% de cada pago es interés; el resto, capital.',
        icon: Percent,
    },
    {
        key: 'monto',
        title: 'Un monto fijo es interés/comisión',
        hint: 'Ej. $966.12 de cada pago; el resto, capital.',
        icon: Receipt,
    },
    {
        key: 'interes',
        title: 'Todo es interés/comisión',
        hint: 'Todo el pago es costo financiero (baja el EBT).',
        icon: PiggyBank,
    },
];

/** Opciones visibles (sin «todo interés» si un tipo fija el tratamiento). */
const choices = computed(() =>
    props.lockTreatment ? CHOICES.filter((c) => c.key !== 'interes') : CHOICES,
);

/** Opción elegida según el tratamiento y el reparto. */
const choice = computed<Choice>({
    get: () =>
        treatment.value === CREDIT_FINANCIAL
            ? 'interes'
            : splitMode.value === 'porcentaje'
              ? 'porcentaje'
              : splitMode.value === 'monto'
                ? 'monto'
                : 'capital',
    set: (c) => {
        treatment.value = c === 'interes' ? CREDIT_FINANCIAL : CREDIT_CAPITAL;
        splitMode.value = c === 'porcentaje' || c === 'monto' ? c : '';

        if (c === 'capital' || c === 'interes') {
            splitValue.value = '';
        }
    },
});

/** Número capturado (0 si no es válido). */
const value = computed(() => Number(splitValue.value) || 0);
/** Error del valor capturado, o null. */
const valueError = computed(() => {
    if (!splitMode.value) {
        return null;
    }

    if (value.value <= 0) {
        return 'Escribe un valor mayor a 0.';
    }

    return splitMode.value === 'porcentaje' && value.value > 100
        ? 'El porcentaje no puede pasar de 100.'
        : null;
});
/** Ejemplo: interés y capital de un pago. */
const example = computed(() => {
    const amount = props.exampleAmount;
    const fin =
        choice.value === 'interes'
            ? amount
            : financialPart(splitMode.value, value.value, amount);

    return { amount, fin, capital: Math.max(0, amount - fin) };
});
</script>

<template>
    <fieldset
        class="space-y-2 rounded-2xl border border-info-border bg-info-soft/40 p-3"
    >
        <legend class="px-1 text-sm font-semibold">
            ¿Cuánto de cada pago es interés/comisión?
        </legend>

        <div class="grid gap-2 sm:grid-cols-2">
            <button
                v-for="c in choices"
                :key="c.key"
                type="button"
                class="flex items-start gap-2 rounded-xl border bg-card p-2.5 text-left text-xs shadow-sm transition hover:border-success/60"
                :class="
                    choice === c.key
                        ? 'border-success ring-2 ring-success/30'
                        : ''
                "
                :aria-pressed="choice === c.key"
                @click="choice = c.key"
            >
                <component
                    :is="c.icon"
                    class="mt-0.5 size-4 shrink-0"
                    :class="
                        choice === c.key
                            ? 'text-success'
                            : 'text-muted-foreground'
                    "
                />
                <span>
                    <span class="block font-semibold">{{ c.title }}</span>
                    <span class="text-muted-foreground">{{ c.hint }}</span>
                </span>
            </button>
        </div>

        <label v-if="splitMode" class="block space-y-1 text-sm">
            <span class="font-semibold">{{
                splitMode === 'porcentaje'
                    ? 'Porcentaje de interés/comisión'
                    : 'Interés/comisión por pago (pesos)'
            }}</span>
            <div class="flex items-center gap-2">
                <span v-if="splitMode === 'monto'" class="text-muted-foreground"
                    >$</span
                >
                <Input
                    v-model="splitValue"
                    type="number"
                    min="0"
                    :max="splitMode === 'porcentaje' ? 100 : undefined"
                    step="0.01"
                    class="max-w-40"
                    :placeholder="
                        splitMode === 'porcentaje' ? 'Ej. 7' : 'Ej. 966.12'
                    "
                />
                <span
                    v-if="splitMode === 'porcentaje'"
                    class="text-muted-foreground"
                    >%</span
                >
            </div>
            <span v-if="valueError" class="text-[11px] text-warning">{{
                valueError
            }}</span>
        </label>

        <p class="rounded-xl bg-card p-2.5 text-xs leading-relaxed">
            Ejemplo con un pago de <b>{{ mxn(example.amount) }}</b
            >: <b class="text-danger">{{ mxn(example.fin) }}</b> de
            interés/comisión (baja el EBT) y
            <b>{{ mxn(example.capital) }}</b> de capital (no es gasto: queda
            fuera del Estado de Resultados).
        </p>

        <p
            v-if="choice !== 'capital'"
            class="flex gap-2 rounded-xl border border-warning-border bg-warning-soft p-2.5 text-xs text-warning"
        >
            <AlertTriangle class="size-4 shrink-0" />
            <span>
                Si es un pago a <b>LEROM</b> o <b>BBVA</b> y ya cargaste su
                tabla de amortización, elige «Todo es capital»: su interés ya
                entra desde la tabla y lo contarías dos veces.
            </span>
        </p>
    </fieldset>
</template>
