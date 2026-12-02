<script setup lang="ts">
/**
 * GuideExample — vista «Ejemplo práctico» de la guía del Estado de Resultados.
 *
 * Se usa en Pages/EstadoResultados/Guia. Muestra la cascada con las cifras de
 * la infografía aprobada (ejemplo ilustrativo) y permite cambiar los importes
 * de cada paso para ver cómo se recalculan los subtotales. Todo en el
 * navegador: no consulta ni guarda nada.
 */
import { Calculator, RotateCcw } from 'lucide-vue-next';
import { computed, reactive } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CASCADE, computeExample, EXAMPLE_DEFAULTS, money } from './guideData';
import type { ExampleKey } from './guideData';
import GuideStep from './GuideStep.vue';

/** Importes capturados como texto (v-model del Input). */
const inputs = reactive<Record<ExampleKey, string>>(
    Object.fromEntries(
        Object.entries(EXAMPLE_DEFAULTS).map(([k, v]) => [k, String(v)]),
    ) as Record<ExampleKey, string>,
);

/** Convierte lo capturado en número (acepta comas, espacios y «$»). */
function toNumber(raw: string): number {
    const n = Number(String(raw).replace(/[$,\s]/g, ''));

    return Number.isFinite(n) ? n : 0;
}

const values = computed(
    () =>
        Object.fromEntries(
            Object.entries(inputs).map(([k, v]) => [k, toNumber(v)]),
        ) as Record<ExampleKey, number>,
);

const totals = computed(() => computeExample(values.value));

const isDefault = computed(() =>
    (Object.keys(EXAMPLE_DEFAULTS) as ExampleKey[]).every(
        (k) => values.value[k] === EXAMPLE_DEFAULTS[k],
    ),
);

function reset(): void {
    (Object.keys(EXAMPLE_DEFAULTS) as ExampleKey[]).forEach((k) => {
        inputs[k] = String(EXAMPLE_DEFAULTS[k]);
    });
}

/** Operación de cada subtotal: «$1,000,000 − $600,000 =». */
const formulas = computed<Record<string, string>>(() => {
    const v = values.value;
    const t = totals.value;

    return {
        ebitda: `${money(v.ingresos)} − ${money(v.opex)} =`,
        ebit: `${money(t.ebitda)} − ${money(v.depreciacion)} =`,
        ebt: `${money(t.ebit)} − ${money(v.financiero)} =`,
        utilidad: `${money(t.ebt)} − ${money(v.isr)} =`,
        'despues-retiros': `${money(t.utilidad)} − ${money(v.retiros)} =`,
    };
});

/** Importe que se muestra en cada fila (capturado o calculado). */
function amountFor(id: string): string {
    if (id in totals.value) {
        return money(totals.value[id as keyof typeof totals.value]);
    }

    return money(values.value[id as ExampleKey] ?? 0);
}

/** Filas con campo editable, en el orden de la cascada. */
const editable = CASCADE.filter((r) => r.exampleKey);
</script>

<template>
    <section
        aria-label="Ejemplo práctico del Estado de Resultados"
        class="space-y-5"
    >
        <p class="text-center text-sm font-medium text-muted-foreground">
            Ejemplo ilustrativo
            <span v-if="!isDefault" class="text-teal-600 dark:text-teal-400"
                >· con tus cifras</span
            >
        </p>

        <!-- Captura de importes -->
        <div
            class="rounded-2xl border border-teal-200/70 bg-gradient-to-br from-emerald-50 to-cyan-50 p-4 shadow-sm dark:border-teal-900/60 dark:from-emerald-950/30 dark:to-cyan-950/30"
        >
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <p class="flex items-center gap-2 text-sm font-semibold">
                    <Calculator
                        class="size-4 text-teal-600 dark:text-teal-400"
                    />
                    Cambia las cifras y mira cómo se recalcula
                </p>
                <Button
                    variant="ghost"
                    size="sm"
                    :disabled="isDefault"
                    @click="reset"
                >
                    <RotateCcw /> Volver al ejemplo
                </Button>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="row in editable" :key="row.id" class="space-y-1">
                    <Label :for="`ex-${row.id}`" class="text-xs">
                        {{ row.badge }}. {{ row.title }}
                    </Label>
                    <Input
                        :id="`ex-${row.id}`"
                        v-model="inputs[row.exampleKey!]"
                        inputmode="decimal"
                        class="tabular-nums"
                    />
                </div>
            </div>
            <p class="mt-2 text-xs text-muted-foreground">
                El paso 6 (retiros) no venía en la infografía; aquí empieza en
                $0 para que puedas probarlo.
            </p>
        </div>

        <!-- Cascada con importes -->
        <div>
            <GuideStep
                v-for="(row, i) in CASCADE"
                :key="row.id"
                :row="row"
                compact
                :amount="amountFor(row.id)"
                :amount-formula="formulas[row.id] ?? null"
                :connector="i < CASCADE.length - 1"
            />
        </div>
    </section>
</template>
