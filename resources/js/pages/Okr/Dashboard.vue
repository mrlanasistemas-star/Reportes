<script setup lang="ts">
/**
 * Pantalla: DASHBOARD OKR (/okr) — módulo OKR.
 *
 * Sistema visual 30-nov-2026 (DESIGN.md §13): encabezado → UNA barra de
 * filtros → franja de 6 indicadores → grid 67/33 (Objetivos y Key Results |
 * Cumplimiento general + Riesgo y proyección). En móvil la tabla de objetivos
 * se vuelve una lista de filas (una por OKR); cada fila abre el detalle.
 *
 * Origen de los datos: `App\Http\Controllers\Okr\DashboardController@index`
 * renderiza `Okr/Dashboard`. Todo (tabla, indicadores, donut, proyección) sale
 * del MISMO conjunto ya filtrado por el alcance de visibilidad del usuario.
 * Sin filtro de estado la tabla trae solo borradores + activos.
 *
 * Rutas que usa: GET /okr (aplicar/limpiar filtros), /okr/history,
 * /okr/{id} (detalle). El asistente OkrAssignDialog hace sus propias
 * peticiones de creación.
 */
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronRight, History, SearchX, UserPlus } from 'lucide-vue-next';
import { computed, reactive, ref } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import OkrComplianceDonut from '@/components/okr/OkrComplianceDonut.vue';
import OkrFilters from '@/components/okr/OkrFilters.vue';
import OkrProgressBar from '@/components/okr/OkrProgressBar.vue';
import OkrRiskProjectionPanel from '@/components/okr/OkrRiskProjectionPanel.vue';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';
import OkrAssignDialog from '@/components/okr/wizard/OkrAssignDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatFriendlyDate } from '@/lib/okrFormat';

defineOptions({
    layout: { breadcrumbs: [{ title: 'OKR', href: '/okr' }] },
});

/**
 * Props de DashboardController@index.
 * - objectives: filas de OKR (título, sucursal/colaborador, KR, KPIs, plazo, avance, semáforo).
 * - has_any_objectives: hay OKR visibles para el usuario ignorando filtros
 *   (distingue "sistema vacío" de "filtros sin resultados").
 * - cards: cifras de los 6 indicadores (riesgo/promedio solo con OKR activos).
 * - compliance_breakdown: datos del donut "Cumplimiento general".
 * - risk_projection: filas del panel "Riesgo y proyección".
 * - filters: catálogos de la barra de filtros.
 * - query: filtros vigentes en la URL.
 * - wizard*: datos para el asistente "Asignar OKR".
 */
const props = defineProps<{
    objectives: any[];
    has_any_objectives: boolean;
    cards: {
        active: number;
        risk: number;
        not_met: number;
        avg_compliance: number;
        branches_with_okr: number;
        employees_with_okr: number;
        total_branches: number;
        total_employees: number;
    };
    compliance_breakdown: {
        total: number;
        completed: number;
        completed_pct: number;
        on_track: number;
        on_track_pct: number;
        at_risk: number;
        at_risk_pct: number;
        off_track: number;
        off_track_pct: number;
    };
    risk_projection: {
        id: number;
        label: string;
        health_status: string | null;
        projected_compliance: number | null;
    }[];
    filters: {
        branches: { id: number; name: string }[];
        statuses: string[];
        kpis: { id: number; name: string }[];
        responsibles: { id: number; name: string }[];
        periods: { id: number; label: string }[];
    };
    query: Record<string, string | undefined>;
    wizardBranches: { id: number; name: string }[];
    wizardKpis: any[];
    wizardCurrentUser: { id: number; full_name: string };
    wizardUsers: { id: number; full_name: string }[];
}>();

/** Estado de la barra de filtros, inicializado desde la URL (props.query). */
const filterState = reactive({
    branch_id: props.query.branch_id ?? '',
    employee_id: props.query.employee_id ?? '',
    status: props.query.status ?? '',
    search: props.query.search ?? '',
    period_id: props.query.period_id ?? '',
    start_date: props.query.start_date ?? null,
    end_date: props.query.end_date ?? null,
    kpi_id: props.query.kpi_id ?? '',
    responsible_user_id: props.query.responsible_user_id ?? '',
});

/** Recarga /okr con todos los filtros actuales (mantiene estado local y reemplaza el historial). */
function applyFilters() {
    router.get(
        '/okr',
        { ...filterState },
        { preserveState: true, replace: true },
    );
}
/** Restablece todos los filtros a vacío y recarga /okr sin parámetros. */
function clearFilters() {
    Object.assign(filterState, {
        branch_id: '',
        employee_id: '',
        status: '',
        search: '',
        period_id: '',
        start_date: null,
        end_date: null,
        kpi_id: '',
        responsible_user_id: '',
    });
    router.get('/okr', {}, { replace: true });
}

/** Alias reactivo de has_any_objectives para elegir el estado vacío correcto. */
const hasAnyObjective = computed(() => props.has_any_objectives);

/**
 * Prioridad de orden por severidad de semáforo (menor = más urgente).
 * Determinista: compara health_status de AMBAS filas, nunca solo una.
 */
const HEALTH_PRIORITY: Record<string, number> = {
    off_track: 0,
    risk: 1,
    on_track: 2,
    ahead: 3,
};
/** Devuelve la prioridad del semáforo; estados nulos o desconocidos van al final (4). */
function healthPriority(status: string | null): number {
    return status !== null && status in HEALTH_PRIORITY
        ? HEALTH_PRIORITY[status]
        : 4;
}
/**
 * Objetivos ordenados: primero por semáforo (fuera de rumbo → adelantado),
 * luego por fecha fin más próxima (sin fecha al final) y, en empate, el más reciente.
 */
const sortedObjectives = computed(() =>
    [...props.objectives].sort((a, b) => {
        const byHealth =
            healthPriority(a.health_status) - healthPriority(b.health_status);

        if (byHealth !== 0) {
            return byHealth;
        }

        const byEndDate = (a.end_date ?? '9999-12-31').localeCompare(
            b.end_date ?? '9999-12-31',
        );

        if (byEndDate !== 0) {
            return byEndDate;
        }

        return b.id - a.id;
    }),
);

/** Visibilidad del asistente "Asignar OKR". */
const assignOpen = ref(false);

/** Abre el detalle de un OKR (clic en cualquier parte de la fila). */
function openObjective(id: number) {
    router.visit(`/okr/${id}`);
}
</script>

<template>
    <Head title="OKR" />

    <div class="w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="OKR (Objective Key Result)"
            subtitle="Gestiona objetivos, resultados clave y seguimiento por sucursal y colaborador."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <Link href="/okr/history">
                        <History aria-hidden="true" /> Histórico
                    </Link>
                </Button>
                <Button data-tour="okr-assign" @click="assignOpen = true">
                    <UserPlus aria-hidden="true" /> Asignar OKR
                </Button>
            </template>
        </AppPageHeader>

        <OkrFilters
            v-model="filterState"
            :branches="filters.branches"
            :statuses="filters.statuses"
            :kpis="filters.kpis"
            :responsibles="filters.responsibles"
            :periods="filters.periods"
            @apply="applyFilters"
            @clear="clearFilters"
        />

        <AppKpiStrip :columns="6">
            <AppKpi
                label="% cumplimiento promedio"
                :value="`${cards.avg_compliance}%`"
                meta="OKR activos"
                emphasis
            />
            <AppKpi label="OKR activos" :value="cards.active" />
            <AppKpi
                label="OKR en riesgo"
                :value="cards.risk"
                :tone="cards.risk > 0 ? 'warning' : 'default'"
            />
            <AppKpi
                label="No cumplidos"
                :value="cards.not_met"
                :tone="cards.not_met > 0 ? 'danger' : 'default'"
            />
            <AppKpi
                label="Sucursales con OKR"
                :value="`${cards.branches_with_okr} / ${cards.total_branches}`"
            />
            <AppKpi
                label="Colaboradores con OKR individual"
                :value="`${cards.employees_with_okr} / ${cards.total_employees}`"
            />
        </AppKpiStrip>

        <div
            class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(300px,1fr)]"
        >
            <AppSectionCard
                title="Objetivos y Key Results"
                :subtitle="
                    sortedObjectives.length
                        ? 'Primero los que van fuera de trayectoria; después, los que vencen antes.'
                        : null
                "
                :padded="false"
                data-tour="okr-table"
            >
                <template v-if="sortedObjectives.length">
                    <!-- Tableta y escritorio: tabla -->
                    <div class="app-table-content hidden md:block">
                        <table class="app-table min-w-[760px]">
                            <thead>
                                <tr>
                                    <th>Objetivo</th>
                                    <th>Key Results</th>
                                    <th>KPIs relacionados</th>
                                    <th>Plazo</th>
                                    <th>Avance</th>
                                    <th>Estado</th>
                                    <th class="w-8">
                                        <span class="sr-only">Abrir</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="o in sortedObjectives"
                                    :key="o.id"
                                    class="group cursor-pointer"
                                    @click="openObjective(o.id)"
                                >
                                    <td class="max-w-[240px]">
                                        <Link
                                            :href="`/okr/${o.id}`"
                                            class="line-clamp-2 font-medium text-foreground group-hover:text-primary"
                                            @click.stop
                                            >{{ o.title }}</Link
                                        >
                                        <p
                                            class="mt-0.5 truncate text-xs text-muted-foreground"
                                        >
                                            {{ o.branch ?? o.employee ?? '—' }}
                                        </p>
                                    </td>
                                    <td class="max-w-[220px]">
                                        <ul
                                            class="space-y-0.5 text-xs text-muted-foreground"
                                        >
                                            <li
                                                v-for="(
                                                    kr, i
                                                ) in o.key_results.slice(0, 3)"
                                                :key="i"
                                                class="truncate"
                                                :title="kr"
                                            >
                                                {{ kr }}
                                            </li>
                                        </ul>
                                    </td>
                                    <td class="max-w-[180px]">
                                        <div class="flex flex-wrap gap-1">
                                            <Badge
                                                v-for="kpi in o.kpis"
                                                :key="kpi"
                                                variant="muted"
                                                >{{ kpi }}</Badge
                                            >
                                        </div>
                                    </td>
                                    <td
                                        class="text-xs whitespace-nowrap text-muted-foreground"
                                    >
                                        {{ formatFriendlyDate(o.end_date) }}
                                    </td>
                                    <td class="w-44">
                                        <div class="flex items-center gap-2">
                                            <OkrProgressBar
                                                :value="o.compliance"
                                            />
                                            <span
                                                class="w-10 shrink-0 text-right text-xs font-medium text-foreground"
                                                >{{ o.compliance }}%</span
                                            >
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap">
                                        <OkrStatusBadge
                                            kind="health"
                                            :value="o.health_status"
                                        />
                                    </td>
                                    <td class="pr-3 pl-0">
                                        <ChevronRight
                                            class="size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5"
                                            aria-hidden="true"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Móvil: una fila por OKR -->
                    <ul class="divide-y divide-border md:hidden">
                        <li v-for="o in sortedObjectives" :key="o.id">
                            <Link
                                :href="`/okr/${o.id}`"
                                class="flex items-start gap-3 px-4 py-3.5 transition-colors duration-150 active:bg-hover"
                            >
                                <div class="min-w-0 flex-1 space-y-2.5">
                                    <div
                                        class="flex items-start justify-between gap-3"
                                    >
                                        <div class="min-w-0">
                                            <p
                                                class="line-clamp-2 text-sm font-medium text-foreground"
                                            >
                                                {{ o.title }}
                                            </p>
                                            <p
                                                class="mt-0.5 truncate text-xs text-muted-foreground"
                                            >
                                                {{
                                                    o.branch ??
                                                    o.employee ??
                                                    '—'
                                                }}
                                                · vence
                                                {{
                                                    formatFriendlyDate(
                                                        o.end_date,
                                                    )
                                                }}
                                            </p>
                                        </div>
                                        <OkrStatusBadge
                                            kind="health"
                                            :value="o.health_status"
                                        />
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <OkrProgressBar :value="o.compliance" />
                                        <span
                                            class="w-10 shrink-0 text-right text-xs font-medium text-foreground tabular-nums"
                                            >{{ o.compliance }}%</span
                                        >
                                    </div>
                                    <div
                                        v-if="o.kpis.length"
                                        class="flex flex-wrap gap-1"
                                    >
                                        <Badge
                                            v-for="kpi in o.kpis"
                                            :key="kpi"
                                            variant="muted"
                                            >{{ kpi }}</Badge
                                        >
                                    </div>
                                </div>
                                <ChevronRight
                                    class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                            </Link>
                        </li>
                    </ul>
                </template>

                <AppEmptyState
                    v-else-if="!hasAnyObjective"
                    bare
                    title="No hay OKR todavía"
                    message="Comienza creando el primer objetivo para una sucursal o colaborador."
                >
                    <Button @click="assignOpen = true"
                        ><UserPlus aria-hidden="true" /> Asignar OKR</Button
                    >
                </AppEmptyState>
                <AppEmptyState
                    v-else
                    bare
                    title="No encontramos OKR con esos filtros"
                    message="Ajusta o limpia los filtros para ver más resultados."
                >
                    <template #icon><SearchX /></template>
                    <Button variant="outline" @click="clearFilters"
                        >Limpiar filtros</Button
                    >
                </AppEmptyState>
            </AppSectionCard>

            <div class="space-y-6">
                <OkrComplianceDonut
                    :breakdown="compliance_breakdown"
                    :avg-compliance="cards.avg_compliance"
                />
                <OkrRiskProjectionPanel :rows="risk_projection" />
            </div>
        </div>

        <!-- Asistente "Asignar OKR" -->
        <OkrAssignDialog
            v-model:open="assignOpen"
            :branches="wizardBranches"
            :kpis="wizardKpis"
            :current-user="wizardCurrentUser"
            :users="wizardUsers"
        />
    </div>
</template>
