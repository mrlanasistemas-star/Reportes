<script setup lang="ts">
/**
 * ConfigSection — sección «Configuración» del Estado de Resultados.
 *
 * La usa pages/EstadoResultados/Index cuando la pestaña activa es «catalogo»: el
 * catálogo de conceptos (reglas «este y todos los que vengan» y tipos de gasto e
 * ingreso). Toma el estado compartido de la página con useErPage().
 *
 * Props:
 * - dataset: datos del periodo/alcance mostrados.
 */
import { useErPage } from '@/composables/estado-resultados/erPageContext';
import ConceptCatalogPanel from '../ConceptCatalogPanel.vue';
import type { Dataset } from '../types';

defineProps<{ dataset: Dataset }>();

const page = useErPage();
const { actions, can, treatments, lockReason, catalogPrefill, data } = page;
const { periodId } = data;
</script>

<template>
    <section
        id="er-panel-catalogo"
        role="tabpanel"
        aria-labelledby="er-tab-catalogo"
    >
        <ConceptCatalogPanel
            :period-id="periodId"
            :period-label="dataset.meta.period.label"
            :treatments="treatments"
            :can-edit="!!can.catalogo"
            :can-process="can.procesar"
            :lock-reason="lockReason"
            :prefill="catalogPrefill"
            :process="() => actions.process(false)"
            @prefill-used="page.catalogPrefill.value = null"
        />
    </section>
</template>
