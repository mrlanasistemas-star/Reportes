<script setup lang="ts">
/**
 * CloseSection — sección «Cierre del mes» del Estado de Resultados: cargar, ajustar y validar.
 *
 * La usa pages/EstadoResultados/Index cuando la pestaña activa es de esta sección.
 * Pestañas, en el orden en que se trabaja el cierre: Fuentes, Ajustes, Gastos
 * financieros, Activos (D&A), Impuestos, Validación, Cuadre y Control. Toma el estado
 * compartido de la página con useErPage().
 *
 * Props:
 * - dataset: datos del periodo/alcance mostrados.
 * - tab: pestaña activa de la sección.
 */
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import { useErPage } from '@/composables/estado-resultados/erPageContext';
import AssetsPanel from '../activos/AssetsPanel.vue';
import AdjustmentsPanel from '../AdjustmentsPanel.vue';
import ControlPanel from '../ControlPanel.vue';
import CuadrePanel from '../CuadrePanel.vue';
import FinancialExpensesPanel from '../FinancialExpensesPanel.vue';
import SourcesPanel from '../SourcesPanel.vue';
import TaxesPanel from '../TaxesPanel.vue';
import type { Dataset } from '../types';
import ValidationPanel from '../ValidationPanel.vue';

defineProps<{ dataset: Dataset; tab: string }>();

const page = useErPage();
const {
    data,
    nav,
    actions,
    can,
    treatments,
    uploadRules,
    base,
    lockReason,
    canWrite,
    compRev,
    attemptsUrl,
} = page;
const { periodId, version } = data;
</script>

<template>
    <Transition name="er-fade" mode="out-in">
        <section
            v-if="tab === 'fuentes'"
            id="er-panel-fuentes"
            key="fuentes"
            role="tabpanel"
            aria-labelledby="er-tab-fuentes"
        >
            <SourcesPanel
                :sources="dataset.sources"
                :can-upload="can.cargar"
                :uploading-slot="actions.uploadingSlot.value"
                :uploading-part="actions.uploadingPart.value"
                :upload-rules="uploadRules"
                :lock-reason="lockReason"
                :attempts-url="attemptsUrl"
                :refresh-key="version + actions.uploadSeq.value"
                :period-id="periodId"
                :period-label="dataset.meta.period.label"
                :can-process="can.procesar"
                @upload="actions.upload"
                @remove-part="actions.removePart"
                @tab="(t: string) => nav.go(t)"
                @process="actions.process()"
            />
        </section>

        <section
            v-else-if="tab === 'ajustes'"
            id="er-panel-ajustes"
            key="ajustes"
            role="tabpanel"
            aria-labelledby="er-tab-ajustes"
        >
            <AdjustmentsPanel
                :adjustments="dataset.adjustments"
                :draft-key="`${dataset.meta.period.id}:${dataset.meta.scope.key}`"
                :can-edit="canWrite.ajustes"
                :lock-reason="lockReason"
                :saving-key="actions.savingAdjustment.value"
                :logs="actions.adjustmentLogs.value"
                :logs-loading="actions.logsLoading.value"
                @save="actions.saveAdjustment"
                @load-logs="actions.loadLogs"
                @open-financial="nav.go('gastos_financieros')"
                @open-assets="nav.go('activos')"
            />
        </section>

        <section
            v-else-if="tab === 'gastos_financieros'"
            id="er-panel-gastos_financieros"
            key="gastos_financieros"
            role="tabpanel"
            aria-labelledby="er-tab-gastos_financieros"
        >
            <FinancialExpensesPanel
                :base="base"
                :period-id="dataset.meta.period.id"
                :consolidated="dataset.meta.scope.consolidated"
                :can-upload="can.ajustes"
                :rev="compRev"
                :reload-dataset="data.loadDataset"
                @go-adjustments="nav.go('ajustes')"
            />
        </section>

        <section
            v-else-if="tab === 'activos'"
            id="er-panel-activos"
            key="activos"
            role="tabpanel"
            aria-labelledby="er-tab-activos"
        >
            <AssetsPanel
                :base="base"
                :period-id="dataset.meta.period.id"
                :consolidated="dataset.meta.scope.consolidated"
                :can-edit="!!can.ajustes"
                :rev="compRev"
                :reload-dataset="data.loadDataset"
            />
        </section>

        <section
            v-else-if="tab === 'impuestos'"
            id="er-panel-impuestos"
            key="impuestos"
            role="tabpanel"
            aria-labelledby="er-tab-impuestos"
        >
            <TaxesPanel
                :base="base"
                :period-id="dataset.meta.period.id"
                :consolidated="dataset.meta.scope.consolidated"
                :can-upload="canWrite.cargar"
                :can-edit="canWrite.ajustes"
                :can-catalog="!!can.catalogo"
                :rev="compRev"
                :reload-dataset="data.loadDataset"
            />
        </section>

        <section
            v-else-if="tab === 'validacion'"
            id="er-panel-validacion"
            key="validacion"
            role="tabpanel"
            aria-labelledby="er-tab-validacion"
        >
            <ValidationPanel
                v-if="dataset.validation"
                :validation="dataset.validation"
                :movements="dataset.movements"
                :can-classify="can.clasificar"
                :can-export="can.exportar"
                :lock-reason="lockReason"
                :url="data.url"
                :scope-query="data.scopeQuery"
                :groups="{
                    treatments,
                    canCatalog: !!can.catalogo,
                    periodId,
                    canProcess: can.procesar,
                    process: () => actions.process(false),
                }"
                @open="page.openByFingerprint"
                @classify="page.openClassify"
                @consider="page.openConsider"
                @reload="data.loadDataset()"
                @open-catalog="page.openCatalogWith"
            />
            <AppEmptyState
                v-else
                title="Sin detalle de validación"
                message="Esta versión se aprobó antes de que existiera la pantalla de validación: no trae ese detalle."
            />
        </section>

        <section
            v-else-if="tab === 'cuadre'"
            id="er-panel-cuadre"
            key="cuadre"
            role="tabpanel"
            aria-labelledby="er-tab-cuadre"
        >
            <CuadrePanel
                :cuadre="dataset.cuadre ?? null"
                :movements="dataset.movements"
                :treatments="treatments"
                :can-act="canWrite.clasificar"
                :can-catalog="!!can.catalogo"
                :lock-reason="lockReason"
                :consolidated="dataset.meta.scope.consolidated"
                @open="page.openDetail"
                @move="(fps, t) => page.openClassify(fps, t)"
                @consider="page.openConsider"
                @create-rule="page.createRuleFrom"
            />
        </section>

        <section
            v-else
            id="er-panel-control"
            key="control"
            role="tabpanel"
            aria-labelledby="er-tab-control"
        >
            <ControlPanel :dataset="dataset" />
        </section>
    </Transition>
</template>
