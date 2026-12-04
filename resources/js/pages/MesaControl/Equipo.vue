<script setup lang="ts">
/**
 * Pantalla: MESA DE CONTROL · Panel de Gerencia (/mesa-de-control).
 *
 * Desempeño consolidado de las analistas de Mesa de Control, leído de la API
 * de Chat Manager (solo lectura; hallazgos y metas se editan allá): resultados,
 * avance del equipo contra la suma de metas, cumplimiento por analista,
 * capacidad, comparativo ordenable, Pareto de solicitudes procesadas, flujo,
 * tiempos, calidad y hallazgos. Toda cifra con detalle abre sus solicitudes;
 * el nombre de una analista abre su tablero con el mismo periodo y filtros.
 *
 * Origen: MesaControlController@index (conexión, filtros de la URL, permiso de
 * exportar) + GET /mesa-de-control/datos/{equipo,filtros,solicitudes}.
 */
import { Head } from '@inertiajs/vue3';
import { AlertCircle, RefreshCw } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { vReveal } from '@/components/app/reveal';
import AnalystTable from '@/components/mesa-control/AnalystTable.vue';
import CapacityStrip from '@/components/mesa-control/CapacityStrip.vue';
import ComplianceBars from '@/components/mesa-control/ComplianceBars.vue';
import CreditBreakdown from '@/components/mesa-control/CreditBreakdown.vue';
import ConnectPanel from '@/components/mesa-control/ConnectPanel.vue';
import DrillDialog from '@/components/mesa-control/DrillDialog.vue';
import ExportMenu from '@/components/mesa-control/ExportMenu.vue';
import FindingsList from '@/components/mesa-control/FindingsList.vue';
import FlowBlock from '@/components/mesa-control/FlowBlock.vue';
import GoalRadial from '@/components/mesa-control/GoalRadial.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import MesaToolbar from '@/components/mesa-control/MesaToolbar.vue';
import ParetoBlock from '@/components/mesa-control/ParetoBlock.vue';
import PeriodMeta from '@/components/mesa-control/PeriodMeta.vue';
import ResultsStrip from '@/components/mesa-control/ResultsStrip.vue';
import TimesQuality from '@/components/mesa-control/TimesQuality.vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import type { McDrillRequest } from '@/composables/useMesaControl';
import {
    initialQuery,
    provideDrill,
    useMesaResource,
    useQueryInUrl,
} from '@/composables/useMesaControl';
import { count, rangeDays, toSearch } from '@/lib/mesaControl';
import type {
    McFilterOptions,
    McPageProps,
    McQuery,
    McTeamBoard,
} from '@/types/mesaControl';

const props = defineProps<McPageProps>();

const query = ref<McQuery>(initialQuery(props.query));
useQueryInUrl(query);

/** Un rango incompleto o inválido no se consulta (la barra ya avisa). */
const queryValid = computed(() => {
    const q = query.value;

    return (
        q.period !== 'range' ||
        (!!q.from && !!q.to && q.from <= q.to && rangeDays(q.from, q.to) <= 366)
    );
});

const board = useMesaResource<McTeamBoard>(() =>
    props.connection.configured && queryValid.value
        ? `/mesa-de-control/datos/equipo?${toSearch(query.value)}`
        : null,
);
const options = useMesaResource<McFilterOptions>(() =>
    props.connection.configured ? '/mesa-de-control/datos/filtros' : null,
);

const data = computed(() => board.data.value);
const firstLoad = computed(() => board.loading.value && !data.value);

function analystHref(id: number): string {
    const qs = toSearch({ ...query.value, analyst: undefined });

    return `/mesa-de-control/analistas/${id}${qs ? `?${qs}` : ''}`;
}

// ── Detalle de solicitudes (drill-down) ──────────────────────────────────────
const drillOpen = ref(false);
const drillRequest = ref<McDrillRequest | null>(null);
provideDrill((request) => {
    drillRequest.value = request;
    drillOpen.value = true;
});
</script>

<template>
    <Head title="Mesa de Control" />

    <div class="space-y-5 px-4 py-5 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Panel de Gerencia"
            description="Desempeño de las analistas de Mesa de Control, leído de Chat Manager."
        >
            <template v-if="data || connection.sample" #meta>
                <PeriodMeta
                    :period="data?.period ?? null"
                    :sample="connection.sample"
                />
            </template>
        </AppPageHeader>

        <ConnectPanel v-if="!connection.configured" />

        <template v-else>
            <MesaToolbar
                v-model="query"
                :options="options.data.value"
                :busy="board.loading.value && !!data"
            >
                <template v-if="can.export" #actions>
                    <ExportMenu
                        :query="query"
                        :disabled="!data || !queryValid"
                    />
                </template>
            </MesaToolbar>

            <div
                v-if="board.error.value"
                class="app-banner app-banner-danger items-center"
                role="alert"
            >
                <AlertCircle aria-hidden="true" />
                <p class="min-w-0 flex-1">
                    {{ board.error.value.message }}
                    <template v-if="data">
                        Se muestran los últimos datos consultados.</template
                    >
                </p>
                <Button variant="outline" size="sm" @click="board.reload()">
                    <RefreshCw aria-hidden="true" /> Reintentar
                </Button>
            </div>

            <template v-if="data || firstLoad">
                <ResultsStrip
                    :results="data?.results ?? null"
                    :goal="data?.goal ?? null"
                    :loading="firstLoad"
                />

                <div
                    v-if="firstLoad"
                    class="grid gap-5 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)]"
                >
                    <Skeleton class="h-72 rounded-xl" />
                    <Skeleton class="h-72 rounded-xl" />
                </div>

                <template v-else-if="data">
                    <CreditBreakdown
                        v-if="data.breakdown"
                        v-reveal
                        :data="data.breakdown"
                    />

                    <AppSectionCard
                        title="Avance del equipo y cumplimiento por analista"
                        :padded="false"
                    >
                        <template #actions>
                            <span
                                class="inline-flex items-center gap-1.5 text-xs text-muted-foreground tabular-nums"
                            >
                                {{ count(data.capacity.analysts_in_goal) }} de
                                {{ count(data.capacity.analysts_evaluable) }}
                                analistas en meta
                                <InfoTip
                                    text="Cada barra es el avance de una analista contra SU meta (metas distintas por jornada). La línea vertical marca el 100 %: verde si llegó, rojo si no. Toca un nombre para abrir su tablero."
                                    label="Cómo leer el cumplimiento"
                                />
                            </span>
                        </template>
                        <div
                            class="grid gap-6 p-5 lg:grid-cols-[minmax(0,17rem)_minmax(0,1fr)] lg:items-center"
                        >
                            <GoalRadial
                                :goal="data.goal"
                                caption="Cumplimiento del equipo"
                            />
                            <ComplianceBars
                                v-if="data.analysts.length"
                                :analysts="data.analysts"
                                :href-for="analystHref"
                            />
                            <p v-else class="text-sm text-muted-foreground">
                                Ninguna analista tiene meta en este periodo.
                            </p>
                        </div>
                        <div class="border-t border-border">
                            <CapacityStrip
                                :capacity="data.capacity"
                                :processed="data.results.processed"
                            />
                        </div>
                    </AppSectionCard>

                    <AppSectionCard
                        v-reveal
                        title="Comparativa entre analistas"
                        :padded="false"
                    >
                        <AnalystTable
                            v-if="data.analysts.length"
                            :analysts="data.analysts"
                            :team-row="data.team_row"
                            :href-for="analystHref"
                        />
                        <p v-else class="p-5 text-sm text-muted-foreground">
                            Sin analistas con actividad o meta en este periodo.
                        </p>
                    </AppSectionCard>

                    <div
                        class="grid gap-5 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]"
                    >
                        <AppSectionCard
                            v-reveal
                            title="Pareto de solicitudes procesadas"
                        >
                            <ParetoBlock :pareto="data.pareto" />
                        </AppSectionCard>
                        <AppSectionCard v-reveal title="Flujo de solicitudes">
                            <FlowBlock :flow="data.flow" />
                        </AppSectionCard>
                    </div>

                    <AppSectionCard v-reveal title="Tiempos y calidad">
                        <TimesQuality
                            :times="data.times"
                            :quality="data.quality"
                        />
                    </AppSectionCard>

                    <AppSectionCard v-reveal title="Hallazgos y plan de acción">
                        <template #actions>
                            <InfoTip
                                text="Los hallazgos y el plan de acción se registran en Chat Manager; aquí solo se consultan. El PDF imprime los dos más recientes."
                                label="Acerca de los hallazgos"
                            />
                        </template>
                        <FindingsList
                            :findings="data.findings"
                            :timezone="data.period.timezone"
                        />
                    </AppSectionCard>
                </template>
            </template>
        </template>
    </div>

    <DrillDialog
        v-model:open="drillOpen"
        :request="drillRequest"
        :query="query"
        :period-label="data?.period.label"
        :timezone="data?.period.timezone"
    />
</template>
