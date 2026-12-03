<script setup lang="ts">
/**
 * ResultSection — sección «Resultado» del Estado de Resultados: leer el mes.
 *
 * La usa pages/EstadoResultados/Index cuando la pestaña activa es de esta sección.
 * Arriba, las tarjetas KPI (con variación contra el periodo anterior); abajo, el
 * panel de la pestaña activa: Resumen, Estado de resultados, Comparativas o
 * Indicadores. Toma el estado compartido de la página con useErPage().
 *
 * Props:
 * - dataset: datos del periodo/alcance mostrados.
 * - tab: pestaña activa de la sección.
 */
import { useErPage } from '@/composables/estado-resultados/erPageContext';
import ComparativesPanel from '../ComparativesPanel.vue';
import IndicatorsPanel from '../IndicatorsPanel.vue';
import KpiStrip from '../KpiStrip.vue';
import StatementTable from '../StatementTable.vue';
import SummaryView from '../SummaryView.vue';
import type { Dataset } from '../types';

defineProps<{ dataset: Dataset; tab: string }>();

const { nav, periods, compRev, kpiPair, kpiLoading } = useErPage();
</script>

<template>
    <div class="space-y-6">
        <!-- Tarjetas KPI con variación contra el periodo anterior -->
        <KpiStrip
            :dataset="dataset"
            :comparison="dataset.meta.model ? kpiPair : null"
            :comparison-loading="kpiLoading"
            :active-step="nav.selectedStep.value"
            @select="nav.selectStep"
        />

        <Transition name="er-fade" mode="out-in">
            <section
                v-if="tab === 'comparativas'"
                id="er-panel-comparativas"
                key="comparativas"
                role="tabpanel"
                aria-labelledby="er-tab-comparativas"
            >
                <ComparativesPanel
                    v-model:mode="nav.compMode.value"
                    v-model:contra="nav.compContra.value"
                    :period-id="dataset.meta.period.id"
                    :scope="dataset.meta.scope.key"
                    :periods="periods"
                    :rev="compRev"
                />
            </section>

            <section
                v-else-if="tab === 'estado'"
                id="er-panel-estado"
                key="estado"
                role="tabpanel"
                aria-labelledby="er-tab-estado"
            >
                <StatementTable
                    :blocks="dataset.statement"
                    :movements="dataset.movements"
                    :highlight="nav.statementFocus.value"
                    :withdrawals="dataset.withdrawals ?? null"
                    @open-movements="nav.openMovements"
                />
            </section>

            <section
                v-else-if="tab === 'indicadores'"
                id="er-panel-indicadores"
                key="indicadores"
                role="tabpanel"
                aria-labelledby="er-tab-indicadores"
            >
                <IndicatorsPanel
                    :financial="dataset.indicators.financial"
                    :informative="dataset.indicators.informative"
                />
            </section>

            <section
                v-else
                id="er-panel-resumen"
                key="resumen"
                role="tabpanel"
                aria-labelledby="er-tab-resumen"
            >
                <SummaryView
                    v-model:selected="nav.selectedStep.value"
                    :dataset="dataset"
                    @open-statement="nav.openStatement"
                    @open-movements="nav.openMovements"
                />
            </section>
        </Transition>
    </div>
</template>
