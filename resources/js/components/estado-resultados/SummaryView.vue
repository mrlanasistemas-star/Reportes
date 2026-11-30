<script setup lang="ts">
/**
 * SummaryView — pestaña «Resumen» del Estado de Resultados.
 *
 * Se usa en pages/EstadoResultados/Index. Arriba muestra la cascada que lleva
 * de los ingresos a la utilidad neta (ResultWaterfall) junto al inspector del
 * paso elegido (StepInspector); abajo, el resumen de conciliación y la
 * composición del OPEX.
 *
 * Props:
 * - dataset: datos completos del reporte del periodo/alcance actual.
 *
 * v-model:selected: clave del paso de la cascada fijado con clic (null = ninguno).
 *
 * Emits:
 * - openStatement(key): abrir el estado de resultados en el bloque indicado.
 * - openMovements(filterKey): abrir la lista de movimientos con ese filtro.
 */
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import ConciliationSummary from './ConciliationSummary.vue';
import OpexComposition from './OpexComposition.vue';
import ResultWaterfall from './ResultWaterfall.vue';
import StepInspector from './StepInspector.vue';
import { buildStepMeta } from './storyline';
import type { Dataset } from './types';

const props = defineProps<{ dataset: Dataset }>();
const selected = defineModel<string | null>('selected', { default: null });

const emit = defineEmits<{
    openStatement: [key: string];
    openMovements: [filterKey: string];
}>();

/** Paso sobre el que está el cursor (vista previa temporal, no fijada). */
const preview = ref<string | null>(null);
/** Metadatos explicativos (fórmula, origen) de cada paso de la cascada. */
const meta = computed(() => buildStepMeta(props.dataset));
/**
 * Paso que se explica en el inspector: el de la vista previa, luego el fijado,
 * luego EBITDA y, si no existe, el último paso.
 */
const shownKey = computed(
    () =>
        preview.value ??
        selected.value ??
        // Por defecto se explica el EBITDA: la utilidad neta ya está en la cabecera.
        props.dataset.waterfall.find((w) => w.key === 'ebitda')?.key ??
        props.dataset.waterfall.at(-1)?.key ??
        null,
);
</script>

<template>
    <div class="space-y-6">
        <!-- Historia: cascada de resultados + inspector del paso -->
        <section
            class="app-section p-4 md:p-5"
            aria-labelledby="er-story-title"
        >
            <div class="mb-4 flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h2 id="er-story-title" class="app-section-title">
                        Cómo se llega a la utilidad neta
                    </h2>
                    <p class="mt-0.5 text-[13px] text-muted-foreground">
                        Pasa el cursor por cada paso para ver su fórmula y de
                        dónde sale; haz clic para fijarlo y abrir su detalle.
                    </p>
                </div>
                <Button
                    v-if="selected"
                    variant="ghost"
                    size="sm"
                    @click="selected = null"
                >
                    Soltar selección
                </Button>
            </div>
            <div
                class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px] 2xl:grid-cols-[minmax(0,1fr)_380px]"
            >
                <div class="min-w-0">
                    <ResultWaterfall
                        :steps="dataset.waterfall"
                        :meta="meta"
                        :selected="selected"
                        :preview="preview"
                        @select="(k) => (selected = selected === k ? null : k)"
                        @preview="(k) => (preview = k)"
                    />
                </div>
                <StepInspector
                    :meta="shownKey ? (meta[shownKey] ?? null) : null"
                    :steps="dataset.waterfall"
                    :pinned="!preview || preview === selected"
                    @open-statement="(k) => emit('openStatement', k)"
                    @open-movements="(k) => emit('openMovements', k)"
                />
            </div>
        </section>

        <!-- Conciliación y composición del OPEX -->
        <div
            class="grid gap-6 xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] [&>*]:min-w-0"
        >
            <ConciliationSummary
                :c="dataset.conciliation"
                :movements="dataset.movements"
                :active-filter="null"
                compact
                @filter="(k) => emit('openMovements', k)"
            />
            <OpexComposition
                :dataset="dataset"
                @open="(k) => emit('openStatement', k)"
            />
        </div>
    </div>
</template>
