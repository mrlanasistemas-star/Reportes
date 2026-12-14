<script setup lang="ts">
/**
 * Pantalla: COLABORADORES (/asignaciones-empleado-sucursal).
 *
 * Eje: altas y bajas por periodo. Encabezado ligero (periodo y sucursal), 4
 * cifras clave y pestañas:
 * - Movimientos (por defecto): por confirmar, altas, bajas y demás
 *   movimientos, con la evidencia de People y la conciliación por fila o en lote.
 * - Plantilla: personas de la nómina NOI del periodo.
 * - Por sucursal: colaboradores por sucursal y asignación de sucursal/puesto.
 * - Histórico: altas vs bajas por periodo (clic abre el periodo).
 * - Identidades: quien tiene ingresos sin nómina (nombre distinto en Lendus y
 *   NOI); se decide si es la misma persona y cuál es el nombre correcto.
 * Si la plantilla del periodo no está calculada se muestra UN solo aviso con
 * el enlace a «Actualizar BD» y solo las pestañas que tienen datos.
 *
 * Origen de los datos: `EmployeeBranchAssignmentController@index` (periodo y
 * sucursal se filtran en el servidor). La conciliación la envía
 * useMovementReview; la asignación, AssignmentsTab.
 */
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AssignmentsTab from '@/components/asignaciones/AssignmentsTab.vue';
import ColaboradoresFilters from '@/components/asignaciones/ColaboradoresFilters.vue';
import IdentityReviewTab from '@/components/asignaciones/identities/IdentityReviewTab.vue';
import LaborHistoryPanel from '@/components/asignaciones/LaborHistoryPanel.vue';
import LaborSummaryStrip from '@/components/asignaciones/LaborSummaryStrip.vue';
import MovementsTab from '@/components/asignaciones/MovementsTab.vue';
import { peopleBacksBaja } from '@/components/asignaciones/people';
import PeopleStatusNote from '@/components/asignaciones/PeopleStatusNote.vue';
import RosterOverviewPanel from '@/components/asignaciones/RosterOverviewPanel.vue';
import RosterPendingNotice from '@/components/asignaciones/RosterPendingNotice.vue';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type {
    Assignment,
    Branch,
    ColaboradoresTab,
    LaborData,
    LaborHistoryRow,
    MovementView,
    PeopleStatus,
    PeriodOption,
    RosterMovementItem,
} from '@/types/asignaciones';

/**
 * Props de EmployeeBranchAssignmentController@index (con valores por defecto
 * para funcionar sin periodo). `summary`, `hires` y `leavers` se siguen
 * recibiendo por compatibilidad; las cifras salen de `labor`.
 */
const props = withDefaults(
    defineProps<{
        assignments: Assignment[];
        branches: Branch[];
        periods: PeriodOption[];
        selected_period_id?: number | null;
        selected_period_label?: string | null;
        selected_branch_id?: number | null;
        incidences?: Assignment[];
        labor?: LaborData | null;
        labor_history?: LaborHistoryRow[];
        can_reconcile?: boolean;
        people_status?: PeopleStatus;
        /** Compatibilidad (las cifras salen de `labor`). */
        summary?: Record<string, unknown>;
        hires?: RosterMovementItem[];
        leavers?: RosterMovementItem[];
    }>(),
    {
        assignments: () => [],
        branches: () => [],
        periods: () => [],
        selected_period_id: null,
        selected_period_label: null,
        selected_branch_id: null,
        incidences: () => [],
        labor: null,
        labor_history: () => [],
        can_reconcile: false,
        people_status: () => ({
            configured: false,
            connected: false,
            stale: false,
            synced_at: null,
        }),
        summary: () => ({}),
        hires: () => [],
        leavers: () => [],
    },
);

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Colaboradores', href: '/asignaciones-empleado-sucursal' },
        ],
    },
});

/** La plantilla del periodo está calculada (hay altas/bajas que mostrar). */
const calculated = computed(() => !!props.labor?.roster.calculado);

/** Pestañas disponibles: sin plantilla calculada solo las que tienen datos. */
const tabs = computed(() => {
    const all: {
        key: ColaboradoresTab;
        label: string;
        badge?: number;
    }[] = [
        {
            key: 'movimientos',
            label: 'Movimientos',
            badge: props.labor?.counts.pendientes ?? 0,
        },
        { key: 'plantilla', label: 'Plantilla' },
        { key: 'sucursales', label: 'Por sucursal' },
        { key: 'historico', label: 'Histórico' },
        { key: 'identidades', label: 'Identidades' },
    ];

    return calculated.value
        ? all
        : all.filter(
              (t) =>
                  t.key === 'sucursales' ||
                  t.key === 'identidades' ||
                  (t.key === 'historico' && props.labor_history.length > 0),
          );
});

/** Pestaña activa. */
const activeTab = ref<ColaboradoresTab>(
    typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('tab') === 'identidades'
        ? 'identidades'
        : calculated.value
          ? 'movimientos'
          : 'sucursales',
);

/** Vista inicial de Movimientos: lo pendiente primero, si hay. */
const movementView = ref<MovementView>(
    props.labor?.counts.pendientes ? 'pendientes' : 'altas',
);

/** Si al cambiar de periodo la pestaña activa ya no existe, se elige la primera. */
watch(tabs, (list) => {
    if (!list.some((t) => t.key === activeTab.value)) {
        activeTab.value = list[0]?.key ?? 'sucursales';
    }
});

/** Ausencias que People ya registra como baja (para la franja de cifras). */
const peopleBacked = computed(
    () =>
        (props.labor?.pending ?? []).filter(
            (i) => i.can_review && peopleBacksBaja(i),
        ).length,
);

/**
 * Lleva a la lista de una cifra de la franja.
 * @param target cifra elegida
 */
function onSelect(target: 'plantilla' | MovementView) {
    if (target === 'plantilla') {
        activeTab.value = 'plantilla';

        return;
    }

    movementView.value = target;
    activeTab.value = 'movimientos';
}
</script>

<template>
    <Head title="Colaboradores" />

    <div class="space-y-5 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Colaboradores"
            description="Altas, bajas y plantilla por periodo."
        />

        <!-- Encabezado ligero: periodo, sucursal y estado de People -->
        <div
            class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between"
        >
            <ColaboradoresFilters
                :periods="periods"
                :branches="branches"
                :period-id="selected_period_id"
                :branch-id="selected_branch_id"
            />
            <PeopleStatusNote :status="people_status" />
        </div>

        <!-- 4 cifras clave, o un solo aviso si falta calcular la plantilla -->
        <LaborSummaryStrip
            v-if="labor && calculated"
            :labor="labor"
            :people-backed="peopleBacked"
            @select="onSelect"
        />
        <RosterPendingNotice
            v-else-if="selected_period_id"
            :period-label="selected_period_label"
        />

        <Tabs v-model="activeTab" class="gap-4">
            <TabsList aria-label="Secciones de Colaboradores">
                <TabsTrigger
                    v-for="tab in tabs"
                    :key="tab.key"
                    :value="tab.key"
                >
                    {{ tab.label }}
                    <span
                        v-if="tab.badge"
                        class="rounded-sm bg-warning-soft px-1.5 text-xs font-semibold text-warning tabular-nums"
                        :aria-label="`${tab.badge} por confirmar`"
                        >{{ tab.badge }}</span
                    >
                </TabsTrigger>
            </TabsList>

            <TabsContent v-if="labor && calculated" value="movimientos">
                <MovementsTab
                    v-model:view="movementView"
                    :labor="labor"
                    :period-id="selected_period_id"
                    :can-reconcile="can_reconcile"
                    :people-status="people_status"
                />
            </TabsContent>

            <TabsContent v-if="labor && calculated" value="plantilla">
                <RosterOverviewPanel
                    :roster="labor.roster"
                    :active="labor.active"
                />
            </TabsContent>

            <TabsContent value="sucursales">
                <AssignmentsTab
                    :assignments="assignments"
                    :incidences="incidences"
                    :branches="branches"
                    :labor="labor"
                    :period-id="selected_period_id"
                    :period-label="selected_period_label"
                />
            </TabsContent>

            <TabsContent value="identidades">
                <IdentityReviewTab
                    :periods="periods"
                    :period-id="selected_period_id"
                    :branches="branches"
                />
            </TabsContent>

            <TabsContent v-if="labor_history.length" value="historico">
                <LaborHistoryPanel
                    :rows="labor_history"
                    :selected-period-id="selected_period_id"
                    :branch-id="selected_branch_id"
                />
            </TabsContent>
        </Tabs>
    </div>
</template>
