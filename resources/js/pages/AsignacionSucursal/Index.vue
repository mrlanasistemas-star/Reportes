<script setup lang="ts">
/**
 * Pantalla: COLABORADORES / Asignación de sucursal (/asignaciones-empleado-sucursal).
 *
 * Para qué sirve: para el periodo elegido muestra la plantilla laboral (roster
 * NOI deduplicado), los pendientes por conciliar, los movimientos (altas,
 * reingresos, bajas confirmadas, cambios de sucursal, retornos), el histórico
 * laboral, la distribución por sucursal y las tarjetas de asignación de
 * sucursal por colaborador, donde se asigna/corrige la sucursal y el puesto.
 *
 * Origen de los datos: `App\Http\Controllers\EmployeeBranchAssignmentController@index`
 * renderiza `AsignacionSucursal/Index` con asignaciones, sucursales, periodos,
 * selección actual (periodo/sucursal), resumen de conteos, incidencias,
 * altas/bajas, datos laborales (`labor`), histórico y permiso de conciliar.
 * El filtro de sucursal y el periodo se aplican en el SERVIDOR.
 *
 * Rutas que usa:
 * - GET  /asignaciones-empleado-sucursal?period_id&branch_id   cambiar periodo/sucursal
 * - POST /asignaciones-empleado-sucursal/match-automatico      inicializar cruce automático
 * - POST /asignaciones-empleado-sucursal/{id}/match-manual     asignar sucursal a un registro sin colaborador
 * - POST /empleados/{id}/asignar-sucursal                      asignar sucursal a un colaborador en el periodo
 * - POST /empleados/{id}/puesto                                actualizar el puesto
 * (La conciliación de pendientes la hace PendingReconciliationPanel.)
 */
import { Head, router, useForm } from '@inertiajs/vue3';
import { Search, UserRound, Wand2 } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import AssignBranchModal from '@/components/asignaciones/AssignBranchModal.vue';
import BranchHeadcountPanel from '@/components/asignaciones/BranchHeadcountPanel.vue';
import EmployeeAssignmentCard from '@/components/asignaciones/EmployeeAssignmentCard.vue';
import LaborHistoryPanel from '@/components/asignaciones/LaborHistoryPanel.vue';
import PendingReconciliationPanel from '@/components/asignaciones/PendingReconciliationPanel.vue';
import PeriodMovementsPanel from '@/components/asignaciones/PeriodMovementsPanel.vue';
import RosterKpiStrip from '@/components/asignaciones/RosterKpiStrip.vue';
import RosterListPager from '@/components/asignaciones/RosterListPager.vue';
import RosterOverviewPanel from '@/components/asignaciones/RosterOverviewPanel.vue';
import SelectField from '@/components/forms/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type {
    Assignment,
    BranchHeadcount,
    Branch,
    LaborData,
    LaborHistoryRow,
    PeriodOption,
    RosterMovementItem,
} from '@/types/asignaciones';

/**
 * Props de EmployeeBranchAssignmentController@index (todas con valor por defecto
 * para que la pantalla funcione sin periodo seleccionado).
 * - assignments: registros de asignación del periodo (con alias, estado UI, confianza).
 * - branches / periods: catálogos (periodos con fechas de inicio y fin).
 * - selected_period_id / selected_period_label / selected_branch_id: selección vigente.
 * - summary: conteos (asignaciones, match, plantilla, bajas confirmadas/pendientes, caída masiva).
 * - incidences: registros sin sucursal o por revisar.
 * - hires / leavers: altas y bajas (respaldo cuando no hay `labor`).
 * - labor: plantilla, activos, pendientes y movimientos calculados del periodo.
 * - labor_history: histórico laboral por periodo.
 * - can_reconcile: el usuario puede conciliar pendientes.
 */
const props = withDefaults(
    defineProps<{
        assignments: Assignment[];
        branches: Branch[];
        periods: PeriodOption[];
        selected_period_id?: number | null;
        selected_period_label?: string | null;
        selected_branch_id?: number | null;
        summary?: {
            total: number;
            matched: number;
            manual: number;
            pending: number;
            unmatched: number;
            with_branch: number;
            without_branch: number;
            high_confidence: number;
            needs_review: number;
            hires: number;
            leavers: number;
            leavers_confirmadas: number;
            leavers_pendientes: number;
            pendientes_conciliacion: number;
            plantilla: number;
            roster_calculado: boolean;
            mass_drop_detected: boolean;
            drop_ratio: number;
        };
        incidences?: Assignment[];
        hires?: RosterMovementItem[];
        leavers?: RosterMovementItem[];
        labor?: LaborData | null;
        labor_history?: LaborHistoryRow[];
        can_reconcile?: boolean;
    }>(),
    {
        assignments: () => [],
        branches: () => [],
        periods: () => [],
        selected_period_id: null,
        selected_period_label: null,
        selected_branch_id: null,
        summary: () => ({
            total: 0,
            matched: 0,
            manual: 0,
            pending: 0,
            unmatched: 0,
            with_branch: 0,
            without_branch: 0,
            high_confidence: 0,
            needs_review: 0,
            hires: 0,
            leavers: 0,
            leavers_confirmadas: 0,
            leavers_pendientes: 0,
            pendientes_conciliacion: 0,
            plantilla: 0,
            roster_calculado: false,
            mass_drop_detected: false,
            drop_ratio: 0,
        }),
        incidences: () => [],
        hires: () => [],
        leavers: () => [],
        labor: null,
        labor_history: () => [],
        can_reconcile: false,
    },
);

/**
 * Breadcrumb en el navbar de arriba en vez de repetir el título en un div gigante
 * dentro de la página — mismo patrón que Dashboard.vue/Periodos/Index.vue.
 */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Colaboradores', href: '/asignaciones-empleado-sucursal' },
        ],
    },
});

/** Filtros locales (en el navegador) de la lista de asignaciones: texto y estado del match. */
const filters = reactive({
    query: '',
    status: 'all',
});

/**
 * Opciones del filtro de sucursal. Es un filtro en el SERVIDOR (`branch_id`):
 * conteos, plantilla, movimientos e historial se recalculan para la sucursal
 * elegida, no solo la tabla.
 */
const branchFilterOptions = computed(() => [
    { value: '', label: 'Todas las sucursales' },
    ...props.branches.map((b) => ({ value: String(b.id), label: b.name })),
]);

/** Sucursal elegida (texto). Al asignarla recarga la página con el periodo actual y la nueva sucursal. */
const selectedBranchId = computed({
    get: () =>
        props.selected_branch_id ? String(props.selected_branch_id) : '',
    set: (value: string) => {
        router.get(
            '/asignaciones-empleado-sucursal',
            {
                period_id: props.selected_period_id || undefined,
                branch_id: value || undefined,
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    },
});

/**
 * Base de la distribución por sucursal: 'plantilla' si el roster NOI del
 * periodo ya está calculado; si no, 'asignaciones' (y el panel lo indica).
 */
const distributionBasis = computed<'plantilla' | 'asignaciones'>(() =>
    props.labor?.roster.calculado ? 'plantilla' : 'asignaciones',
);

/**
 * Distribución EXACTA por sucursal — cuenta PERSONAS de la plantilla NOI (una
 * persona con varios registros de asignación cuenta una vez). Solo si el roster
 * del periodo aún no existe se cae a registros de asignación. Parte del
 * catálogo completo de sucursales reales: una sucursal con 0 también se ve.
 * Orden: mayor conteo primero y, en empate, alfabético.
 */
const branchDistribution = computed<BranchHeadcount[]>(() => {
    const counts = new Map<string, number>();

    for (const b of props.branches) {
        counts.set(b.name, 0);
    }

    const names =
        distributionBasis.value === 'plantilla'
            ? (props.labor?.active ?? []).map((a) => a.branch_name)
            : props.assignments.map((a) => a.branch_name);

    for (const name of names) {
        if (name) {
            counts.set(name, (counts.get(name) ?? 0) + 1);
        }
    }

    return Array.from(counts.entries())
        .map(([name, count]) => ({ name, count }))
        .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name));
});

/** Periodo seleccionado completo (con fechas). */
const selectedPeriod = computed(
    () => props.periods.find((p) => p.id === props.selected_period_id) ?? null,
);
/** Rango "dd/mm/aaaa – dd/mm/aaaa" del periodo seleccionado (null si le faltan fechas). */
const periodRange = computed(() => {
    const p = selectedPeriod.value;

    if (!p?.start_date || !p?.end_date) {
        return null;
    }

    const fmt = (d: string) => d.split('-').reverse().join('/');

    return `${fmt(p.start_date)} – ${fmt(p.end_date)}`;
});
/** Periodo elegido (texto). Al asignarlo recarga la página con el nuevo periodo y la sucursal actual. */
const selectedPeriodId = computed({
    get: () =>
        props.selected_period_id ? String(props.selected_period_id) : '',
    set: (value: string) => {
        router.get(
            '/asignaciones-empleado-sucursal',
            {
                period_id: value || undefined,
                branch_id: props.selected_branch_id || undefined,
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    },
});

/** Opciones del selector de periodo. */
const periodSelectOptions = computed(() =>
    props.periods.map((p) => ({ value: p.id, label: p.label })),
);

/** Opciones del filtro de estado de match (valores de `ui_status`). */
const statusFilterOptions = [
    { value: 'all', label: 'Todos' },
    { value: 'matched', label: 'Match correcto' },
    { value: 'manual', label: 'Manual' },
    { value: 'pending', label: 'Pendiente' },
    { value: 'unmatched', label: 'Sin match' },
];

/** Formulario del cruce automático — solo se usa desde el botón "Inicializar" del estado vacío. */
const autoMatchForm = useForm({
    period_id: props.selected_period_id ?? null,
});

/** Lanza el cruce automático de colaboradores con sucursal para el periodo seleccionado. */
function runAutoMatch() {
    autoMatchForm.period_id = props.selected_period_id ?? null;
    autoMatchForm.post('/asignaciones-empleado-sucursal/match-automatico', {
        preserveScroll: true,
    });
}

/** Estado del modal de asignación de sucursal por colaborador/registro. */
const modal = reactive({
    open: false,
    saving: false,
    employeeId: null as number | null,
    assignmentId: null as number | null,
    employeeName: '',
    branch_id: '',
    notes: '',
});

/** Abre el modal precargado con el colaborador/registro, su sucursal actual y sus notas. */
function openAssignModal(item: Assignment) {
    modal.open = true;
    modal.saving = false;
    modal.employeeId = item.employee_id ?? null;
    modal.assignmentId = item.id;
    modal.employeeName = item.employee_name;
    modal.branch_id = item.branch_id ? String(item.branch_id) : '';
    modal.notes = item.notes ?? '';
}

/** Cierra el modal de asignación. */
function closeModal() {
    modal.open = false;
    modal.saving = false;
}

/** Guarda el puesto del colaborador (vacío = null). Ignora registros sin colaborador ligado. */
function updatePosition(
    employeeId: number | null | undefined,
    position: string,
) {
    if (!employeeId) {
        return;
    }

    router.post(
        `/empleados/${employeeId}/puesto`,
        { position: position || null },
        { preserveScroll: true },
    );
}

/**
 * Guarda la asignación del modal. Con colaborador y periodo usa
 * /empleados/{id}/asignar-sucursal; si no, corrige el registro de asignación
 * con /match-manual. Cierra el modal solo si el servidor lo aceptó.
 */
function saveModal(payload: { branchId: string; notes: string }) {
    modal.saving = true;

    if (modal.employeeId && props.selected_period_id) {
        router.post(
            `/empleados/${modal.employeeId}/asignar-sucursal`,
            {
                branch_id: payload.branchId,
                period_id: props.selected_period_id,
                notes: payload.notes || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => closeModal(),
                onFinish: () => {
                    modal.saving = false;
                },
            },
        );
    } else {
        router.post(
            `/asignaciones-empleado-sucursal/${modal.assignmentId}/match-manual`,
            {
                branch_id: payload.branchId,
                notes: payload.notes || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => closeModal(),
                onFinish: () => {
                    modal.saving = false;
                },
            },
        );
    }
}

/** Asignaciones que cumplen la búsqueda (nombre, nombre normalizado, alias, sucursal, notas) y el estado. */
const filteredAssignments = computed(() => {
    const query = filters.query.trim().toLowerCase();

    return props.assignments.filter((item) => {
        const aliasNames = (item.aliases ?? [])
            .map((a) => a.employee_name.toLowerCase())
            .join(' ');
        const matchesQuery =
            !query ||
            item.employee_name.toLowerCase().includes(query) ||
            (item.normalized_name ?? '').toLowerCase().includes(query) ||
            (item.branch_name ?? '').toLowerCase().includes(query) ||
            (item.notes ?? '').toLowerCase().includes(query) ||
            aliasNames.includes(query);

        const matchesStatus =
            filters.status === 'all' || item.ui_status === filters.status;

        return matchesQuery && matchesStatus;
    });
});

/**
 * Paginado — con "Todos" seleccionado y sin buscar, la lista completa puede ser
 * enorme (cientos de filas de golpe). Nunca se oculta nada, solo se reparte en
 * páginas de PAGE_SIZE filas.
 */
const PAGE_SIZE = 12;
/** Página actual del listado de asignaciones. */
const page = ref(1);

/** Cualquier cambio de filtro o de datos (periodo/sucursal) regresa a la página 1. */
watch(
    [() => filters.query, () => filters.status, () => props.assignments],
    () => {
        page.value = 1;
    },
);

/** Total de páginas (mínimo 1). */
const totalPages = computed(() =>
    Math.max(1, Math.ceil(filteredAssignments.value.length / PAGE_SIZE)),
);
/** Asignaciones de la página actual. */
const paginatedAssignments = computed(() => {
    const start = (page.value - 1) * PAGE_SIZE;

    return filteredAssignments.value.slice(start, start + PAGE_SIZE);
});
/** Subtítulo de la lista de asignaciones con los conteos del periodo. */
const assignmentsSubtitle = computed(
    () =>
        `Registros de asignación del periodo (${props.summary.total}; ${props.summary.with_branch} con sucursal, ${props.summary.manual} manuales, ${props.summary.needs_review} por revisar). ` +
        'Son registros, no la plantilla: haz clic en «Asignar sucursal» para crear o corregir uno.',
);

/** El periodo no tiene ningún registro de asignación (habilita el cruce automático). */
const hasNoAssignments = computed(() => props.assignments.length === 0);
</script>

<template>
    <Head title="Colaboradores" />

    <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Colaboradores"
            subtitle="Plantilla laboral, movimientos y sucursal de cada colaborador en el periodo."
        >
            <template v-if="selected_period_label" #meta>
                <span class="font-medium text-foreground">{{
                    selected_period_label
                }}</span>
                <span v-if="periodRange" class="tabular-nums">{{
                    periodRange
                }}</span>
            </template>
        </AppPageHeader>

        <!-- Periodo y sucursal: filtros del SERVIDOR, todas las cifras de la página dependen de ellos. -->
        <AppToolbar sticky label="Periodo y sucursal">
            <label
                for="periodo-colaboradores"
                class="shrink-0 pl-1 text-[13px] font-medium text-muted-foreground"
                >Periodo</label
            >
            <div class="w-full sm:w-64">
                <SelectField
                    id="periodo-colaboradores"
                    v-model="selectedPeriodId"
                    :options="periodSelectOptions"
                    placeholder="Selecciona un periodo"
                />
            </div>
            <div class="w-full sm:w-56">
                <SelectField
                    v-model="selectedBranchId"
                    aria-label="Filtrar por sucursal"
                    :options="branchFilterOptions"
                    placeholder="Todas las sucursales"
                />
            </div>
        </AppToolbar>

        <!-- Franja de KPI laborales del periodo -->
        <RosterKpiStrip v-if="labor" :labor="labor" />

        <!-- 1. Plantilla del periodo + activos confirmados (roster NOI deduplicado) -->
        <RosterOverviewPanel
            v-if="labor"
            :roster="labor.roster"
            :active="labor.active"
            :period-label="selected_period_label"
        />

        <!-- 2. Por conciliar (nunca se muestran como bajas) -->
        <PendingReconciliationPanel
            v-if="labor"
            :items="labor.pending"
            :period-id="selected_period_id ?? null"
            :can-reconcile="can_reconcile"
        />

        <!-- 3. Movimientos laborales confirmados + registros sin sucursal -->
        <PeriodMovementsPanel
            :incidences="incidences"
            :hires="labor?.movements.altas ?? hires"
            :reentries="labor?.movements.reingresos ?? []"
            :leavers="labor?.movements.bajas ?? leavers"
            :branch-changes="labor?.movements.cambios_sucursal ?? []"
            :returns="labor?.movements.retornos ?? []"
            :roster-calculado="summary.roster_calculado"
            @assign="openAssignModal"
        />

        <!-- 4. Histórico laboral por periodo -->
        <LaborHistoryPanel
            v-if="labor_history.length"
            :rows="labor_history"
            :selected-period-id="selected_period_id ?? null"
        />

        <!-- 5. Asignación por sucursal -->
        <BranchHeadcountPanel
            :distribution="branchDistribution"
            :basis="distributionBasis"
            :without-branch="labor?.roster.sin_sucursal ?? 0"
            :pending-leavers="summary.leavers_pendientes"
            :mass-drop-detected="summary.mass_drop_detected"
            :drop-ratio="summary.drop_ratio"
        />

        <!-- Asignación por colaborador: filtros locales, lista paginada y estado vacío -->
        <AppSectionCard
            title="Asignación de sucursal por colaborador"
            :subtitle="assignmentsSubtitle"
            :padded="false"
        >
            <div
                class="flex flex-col gap-2 border-b border-border px-5 py-3 sm:flex-row sm:flex-wrap sm:items-center"
            >
                <div class="relative w-full sm:w-72">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <Input
                        v-model="filters.query"
                        type="search"
                        autocomplete="off"
                        class="pl-9"
                        placeholder="Buscar empleado, sucursal o nota..."
                        aria-label="Buscar empleado, sucursal o nota"
                    />
                </div>
                <div class="w-full sm:w-44">
                    <SelectField
                        v-model="filters.status"
                        aria-label="Filtrar por estado"
                        :options="statusFilterOptions"
                        placeholder="Todos"
                    />
                </div>
            </div>

            <template v-if="filteredAssignments.length">
                <ul class="divide-y divide-border">
                    <EmployeeAssignmentCard
                        v-for="item in paginatedAssignments"
                        :key="item.id"
                        :item="item"
                        @assign="openAssignModal(item)"
                        @update-position="
                            (value) => updatePosition(item.employee_id, value)
                        "
                    />
                </ul>

                <!-- Paginado: nunca se oculta nada, solo se reparte; «Todos» sin buscar
                     puede ser una lista enorme de golpe. -->
                <RosterListPager
                    v-if="totalPages > 1"
                    v-model="page"
                    :total="filteredAssignments.length"
                    :page-size="PAGE_SIZE"
                    :total-pages="totalPages"
                />
            </template>

            <!-- Estado vacío (con botón de cruce automático si no hay asignaciones) -->
            <AppEmptyState
                v-else
                bare
                :title="
                    hasNoAssignments
                        ? 'Sin asignaciones'
                        : 'No hay registros visibles'
                "
                :message="
                    hasNoAssignments
                        ? 'No se han generado asignaciones para este periodo todavía.'
                        : 'No se encontraron coincidencias con los filtros actuales.'
                "
            >
                <template #icon>
                    <UserRound />
                </template>
                <Button
                    v-if="hasNoAssignments && selected_period_id"
                    :disabled="autoMatchForm.processing"
                    @click="runAutoMatch"
                >
                    <Wand2 aria-hidden="true" />
                    {{
                        autoMatchForm.processing
                            ? 'Procesando...'
                            : 'Inicializar cruce automático'
                    }}
                </Button>
            </AppEmptyState>
        </AppSectionCard>
    </div>

    <!-- Modal para asignar o corregir la sucursal -->
    <AssignBranchModal
        :open="modal.open"
        :saving="modal.saving"
        :employee-name="modal.employeeName"
        :period-label="selected_period_label"
        :branches="branches"
        :initial-branch-id="modal.branch_id"
        :initial-notes="modal.notes"
        @close="closeModal"
        @save="saveModal"
    />
</template>
