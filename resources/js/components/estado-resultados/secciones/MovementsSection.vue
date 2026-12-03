<script setup lang="ts">
/**
 * MovementsSection — sección «Movimientos» del Estado de Resultados: lo que pasó por el banco.
 *
 * La usa pages/EstadoResultados/Index cuando la pestaña activa es de esta sección.
 * Pestañas: «Por revisar» (cola guiada de pendientes), «Todos los movimientos»
 * (resumen de conciliación + tabla con filtros) y «Fuera del ER». Las hojas y
 * diálogos (detalle, clasificar, ya considerado) los abre la página vía useErPage().
 *
 * Props:
 * - dataset: datos del periodo/alcance mostrados.
 * - tab: pestaña activa de la sección.
 */
import { onBeforeUnmount } from 'vue';
import type { ComponentPublicInstance } from 'vue';
import { useErPage } from '@/composables/estado-resultados/erPageContext';
import type { ClearableTable } from '@/composables/estado-resultados/erPageContext';
import ConciliationSummary from '../ConciliationSummary.vue';
import MovementsTable from '../MovementsTable.vue';
import OutsidePanel from '../OutsidePanel.vue';
import ReviewQueue from '../ReviewQueue.vue';
import type { Dataset } from '../types';

defineProps<{ dataset: Dataset; tab: string }>();

const page = useErPage();
const { nav, actions, can, lockReason, canWrite, hiddenNote } = page;

/** Registra la tabla de movimientos en la página (para limpiar su selección tras clasificar). */
function bindTable(el: Element | ComponentPublicInstance | null): void {
    page.table.value = (el as unknown as ClearableTable | null) ?? null;
}

/** Alterna un filtro de la barra de conciliación (el mismo filtro dos veces lo quita). */
function toggleFilter(k: string): void {
    nav.movementFilter.value = nav.movementFilter.value === k ? null : k;
}

// Al salir de la sección, la página ya no tiene tabla que limpiar.
onBeforeUnmount(() => {
    page.table.value = null;
});
</script>

<template>
    <Transition name="er-fade" mode="out-in">
        <section
            v-if="tab === 'conciliacion'"
            id="er-panel-conciliacion"
            key="conciliacion"
            role="tabpanel"
            aria-labelledby="er-tab-conciliacion"
            class="space-y-4"
        >
            <ConciliationSummary
                :c="dataset.conciliation"
                :movements="dataset.movements"
                :active-filter="nav.movementFilter.value"
                :can-accept="can.clasificar && !lockReason"
                @accept-suggestions="(fps) => page.accept(fps, true)"
                @filter="toggleFilter"
            />
            <MovementsTable
                :ref="bindTable"
                v-model:filter="nav.movementFilter.value"
                :movements="dataset.movements"
                :can-classify="can.clasificar"
                :lock-reason="lockReason"
                :hidden-note="hiddenNote"
                :dimension-catalog="dataset.dimensions"
                :tone-of="page.toneOf"
                :resolve="page.resolve"
                @open="page.openDetail"
                @classify="page.openClassify"
                @accept-suggestions="page.accept"
            />
            <p class="text-xs text-muted-foreground">
                Haz clic en un movimiento para ver por qué suma o no. Los tramos
                de la barra filtran la tabla.
            </p>
        </section>

        <section
            v-else-if="tab === 'fuera'"
            id="er-panel-fuera"
            key="fuera"
            role="tabpanel"
            aria-labelledby="er-tab-fuera"
        >
            <OutsidePanel
                :outside="dataset.outside"
                @open-movements="nav.openMovements"
            />
        </section>

        <section
            v-else
            id="er-panel-revision"
            key="revision"
            role="tabpanel"
            aria-labelledby="er-tab-revision"
        >
            <ReviewQueue
                :movements="dataset.movements"
                :c="dataset.conciliation"
                :can-classify="canWrite.clasificar"
                :lock-reason="lockReason"
                :accepting="actions.accepting.value"
                @accept="page.accept"
                @classify="page.openClassify"
                @consider="page.openConsider"
                @open="page.openDetail"
                @show-all="nav.openMovements('pendientes')"
                @go-sources="nav.go('fuentes')"
            />
        </section>
    </Transition>
</template>
