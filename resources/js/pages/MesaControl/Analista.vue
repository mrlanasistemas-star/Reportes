<script setup lang="ts">
/**
 * Pantalla: MESA DE CONTROL · Tablero individual (/mesa-de-control/analistas/{id}).
 *
 * Desempeño de UNA analista, leído de la API de Chat Manager (solo lectura):
 * resultados, cumplimiento de la meta diaria con el % bajo cada día, avance
 * del periodo, detalle diario con totales, tiempos, calidad, flujo y
 * hallazgos. Llega desde el panel de Gerencia con el mismo periodo y filtros;
 * el selector de la barra cambia de analista sin perderlos.
 *
 * Origen: MesaControlController@analyst + GET
 * /mesa-de-control/datos/{analistas/{id},filtros,solicitudes}.
 */
import { Head, Link, router } from '@inertiajs/vue3';
import { AlertCircle, ArrowLeft, RefreshCw, UserRound } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { vReveal } from '@/components/app/reveal';
import ConnectPanel from '@/components/mesa-control/ConnectPanel.vue';
import CreditBreakdown from '@/components/mesa-control/CreditBreakdown.vue';
import DailyDetailTable from '@/components/mesa-control/DailyDetailTable.vue';
import DailyGoalChart from '@/components/mesa-control/DailyGoalChart.vue';
import DrillDialog from '@/components/mesa-control/DrillDialog.vue';
import ExportMenu from '@/components/mesa-control/ExportMenu.vue';
import FilterPill from '@/components/mesa-control/FilterPill.vue';
import FindingsList from '@/components/mesa-control/FindingsList.vue';
import FlowBlock from '@/components/mesa-control/FlowBlock.vue';
import GoalRadial from '@/components/mesa-control/GoalRadial.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import MesaToolbar from '@/components/mesa-control/MesaToolbar.vue';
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
import { rangeDays, toSearch } from '@/lib/mesaControl';
import type {
    McAnalystBoard,
    McFilterOptions,
    McPageProps,
    McPeriodType,
    McQuery,
} from '@/types/mesaControl';

const props = defineProps<McPageProps & { analystId: number }>();

const query = ref<McQuery>({
    ...initialQuery(props.query),
    analyst: undefined,
});
useQueryInUrl(query);

const queryValid = computed(() => {
    const q = query.value;

    return (
        q.period !== 'range' ||
        (!!q.from && !!q.to && q.from <= q.to && rangeDays(q.from, q.to) <= 366)
    );
});

const board = useMesaResource<McAnalystBoard>(() =>
    props.connection.configured && queryValid.value
        ? `/mesa-de-control/datos/analistas/${props.analystId}?${toSearch(query.value)}`
        : null,
);
const options = useMesaResource<McFilterOptions>(() =>
    props.connection.configured ? '/mesa-de-control/datos/filtros' : null,
);

const data = computed(() => board.data.value);
const firstLoad = computed(() => board.loading.value && !data.value);
const notFound = computed(
    () => board.error.value?.code === 'not_found' && !data.value,
);

const analystName = computed(
    () =>
        data.value?.analyst.name ??
        options.data.value?.analysts.find((a) => a.id === props.analystId)
            ?.name ??
        'Tablero de analista',
);

const backHref = computed(() => {
    const qs = toSearch(query.value);

    return `/mesa-de-control${qs ? `?${qs}` : ''}`;
});

// ── Cambiar de analista sin perder periodo ni filtros ──────────────────────
const analystOptions = computed(() =>
    (options.data.value?.analysts ?? []).map((a) => ({
        value: a.id,
        label: a.name,
    })),
);
const selectedAnalyst = computed({
    get: () => props.analystId,
    set: (id: string | number | null | undefined) => {
        if (id && Number(id) !== props.analystId) {
            const qs = toSearch(query.value);
            router.visit(
                `/mesa-de-control/analistas/${id}${qs ? `?${qs}` : ''}`,
            );
        }
    },
});

const CAPTIONS: Record<McPeriodType, string> = {
    day: 'Avance del día',
    week: 'Avance de la semana',
    month: 'Avance del mes',
    range: 'Avance del rango',
};
const periodCaption = computed(
    () => CAPTIONS[data.value?.period.type ?? query.value.period],
);

// ── Detalle de solicitudes (drill-down), siempre de esta analista ───────────
const drillOpen = ref(false);
const drillRequest = ref<McDrillRequest | null>(null);
provideDrill((request) => {
    drillRequest.value = request;
    drillOpen.value = true;
});
</script>

<template>
    <Head :title="`${analystName} · Mesa de Control`" />

    <div class="space-y-5 px-4 py-5 sm:px-6 lg:px-8">
        <AppPageHeader
            :title="analystName"
            description="Tablero individual de la analista, leído de Chat Manager."
        >
            <template #icon>
                <Link :href="backHref" aria-label="Volver al panel de Gerencia">
                    <ArrowLeft />
                </Link>
            </template>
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
                :show-analyst="false"
                :busy="board.loading.value && !!data"
            >
                <FilterPill
                    v-if="analystOptions.length > 1"
                    label="Analista"
                    :icon="UserRound"
                    :options="analystOptions"
                    :value="selectedAnalyst"
                    @change="(id) => id && (selectedAnalyst = Number(id))"
                />
                <template v-if="can.export" #actions>
                    <ExportMenu
                        :query="query"
                        :analyst-id="analystId"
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
                <Button v-if="notFound" variant="outline" size="sm" as-child>
                    <Link :href="backHref">Volver al panel</Link>
                </Button>
                <Button
                    v-else
                    variant="outline"
                    size="sm"
                    @click="board.reload()"
                >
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
                    class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,20rem)]"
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

                    <div
                        class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,20rem)]"
                    >
                        <AppSectionCard title="Cumplimiento de la meta diaria">
                            <DailyGoalChart :days="data.days" />
                        </AppSectionCard>
                        <AppSectionCard title="Avance del periodo">
                            <GoalRadial
                                :goal="data.goal"
                                :caption="periodCaption"
                            />
                        </AppSectionCard>
                    </div>

                    <AppSectionCard
                        v-reveal
                        title="Detalle diario"
                        :padded="false"
                    >
                        <DailyDetailTable
                            :days="data.days"
                            :results="data.results"
                            :goal="data.goal"
                        />
                    </AppSectionCard>

                    <div
                        class="grid gap-5 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]"
                    >
                        <AppSectionCard v-reveal title="Tiempos y calidad">
                            <TimesQuality
                                :times="data.times"
                                :quality="data.quality"
                            />
                        </AppSectionCard>
                        <AppSectionCard v-reveal title="Flujo de solicitudes">
                            <FlowBlock :flow="data.flow" />
                        </AppSectionCard>
                    </div>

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
        :analyst-id="analystId"
        :period-label="data?.period.label"
        :timezone="data?.period.timezone"
    />
</template>
