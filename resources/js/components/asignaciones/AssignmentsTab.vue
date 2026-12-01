<script setup lang="ts">
/**
 * AssignmentsTab — pestaña «Por sucursal»: colaboradores por sucursal y la
 * lista de asignaciones del periodo, donde se asigna o corrige la sucursal y
 * el puesto. El filtro «Por revisar» reúne los registros sin sucursal o con
 * match dudoso (antes «Registros sin sucursal»).
 *
 * Rutas que usa:
 * - POST /asignaciones-empleado-sucursal/match-automatico  cruce automático (lista vacía)
 * - POST /asignaciones-empleado-sucursal/{id}/match-manual registro sin colaborador
 * - POST /empleados/{id}/asignar-sucursal                  colaborador en el periodo
 * - POST /empleados/{id}/puesto                            puesto
 *
 * Props:
 * - assignments / incidences / branches: datos del controlador.
 * - labor: datos laborales (para contar personas por sucursal).
 * - periodId / periodLabel: periodo seleccionado.
 */
import { router, useForm } from '@inertiajs/vue3';
import { Search, UserRound, Wand2 } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AssignBranchModal from '@/components/asignaciones/AssignBranchModal.vue';
import BranchHeadcountPanel from '@/components/asignaciones/BranchHeadcountPanel.vue';
import EmployeeAssignmentCard from '@/components/asignaciones/EmployeeAssignmentCard.vue';
import RosterListPager from '@/components/asignaciones/RosterListPager.vue';
import SelectField from '@/components/forms/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type {
    Assignment,
    Branch,
    BranchHeadcount,
    LaborData,
} from '@/types/asignaciones';

const props = defineProps<{
    assignments: Assignment[];
    incidences: Assignment[];
    branches: Branch[];
    labor: LaborData | null;
    periodId: number | null;
    periodLabel: string | null;
}>();

/** Base del conteo por sucursal: personas de la plantilla o registros. */
const basis = computed<'plantilla' | 'asignaciones'>(() =>
    props.labor?.roster.calculado ? 'plantilla' : 'asignaciones',
);

/**
 * Conteo por sucursal (personas de la plantilla NOI; si aún no se calcula,
 * registros de asignación). Parte del catálogo de sucursales; mayor primero.
 */
const distribution = computed<BranchHeadcount[]>(() => {
    const counts = new Map<string, number>();

    for (const b of props.branches) {
        counts.set(b.name, 0);
    }

    const names =
        basis.value === 'plantilla'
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

/** Filtros locales de la lista: texto y estado. */
const filters = reactive({ query: '', status: 'all' });

/** Ids de los registros por revisar (sin sucursal o match dudoso). */
const incidenceIds = computed(() => new Set(props.incidences.map((i) => i.id)));

/** Opciones del filtro de estado (con conteo de «Por revisar»). */
const statusOptions = computed(() => [
    { value: 'all', label: 'Todos' },
    { value: 'review', label: `Por revisar (${props.incidences.length})` },
    { value: 'matched', label: 'Match correcto' },
    { value: 'manual', label: 'Manual' },
    { value: 'pending', label: 'Pendiente' },
    { value: 'unmatched', label: 'Sin match' },
]);

/** Asignaciones que cumplen búsqueda (nombre, alias, sucursal, notas) y estado. */
const filtered = computed(() => {
    const q = filters.query.trim().toLowerCase();

    return props.assignments.filter((item) => {
        const aliases = (item.aliases ?? [])
            .map((a) => a.employee_name.toLowerCase())
            .join(' ');
        const matchesQuery =
            !q ||
            item.employee_name.toLowerCase().includes(q) ||
            (item.normalized_name ?? '').toLowerCase().includes(q) ||
            (item.branch_name ?? '').toLowerCase().includes(q) ||
            (item.notes ?? '').toLowerCase().includes(q) ||
            aliases.includes(q);
        const matchesStatus =
            filters.status === 'all' ||
            (filters.status === 'review'
                ? incidenceIds.value.has(item.id)
                : item.ui_status === filters.status);

        return matchesQuery && matchesStatus;
    });
});

/** Registros por página. */
const PAGE_SIZE = 12;
/** Página actual. */
const page = ref(1);

/** Cambio de filtros o de datos → página 1. */
watch(
    [() => filters.query, () => filters.status, () => props.assignments],
    () => {
        page.value = 1;
    },
);

/** Total de páginas (mínimo 1). */
const totalPages = computed(() =>
    Math.max(1, Math.ceil(filtered.value.length / PAGE_SIZE)),
);
/** Registros de la página actual. */
const paged = computed(() =>
    filtered.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE),
);

/** El periodo no tiene registros (habilita el cruce automático). */
const hasNoAssignments = computed(() => props.assignments.length === 0);

/** Formulario del cruce automático. */
const autoMatchForm = useForm({ period_id: props.periodId });

/** Lanza el cruce automático del periodo seleccionado. */
function runAutoMatch() {
    autoMatchForm.period_id = props.periodId;
    autoMatchForm.post('/asignaciones-empleado-sucursal/match-automatico', {
        preserveScroll: true,
    });
}

/** Estado del modal de asignación. */
const modal = reactive({
    open: false,
    saving: false,
    employeeId: null as number | null,
    assignmentId: null as number | null,
    employeeName: '',
    branchId: '',
    notes: '',
});

/** Abre el modal con el registro, su sucursal actual y sus notas. */
function openModal(item: Assignment) {
    modal.open = true;
    modal.saving = false;
    modal.employeeId = item.employee_id ?? null;
    modal.assignmentId = item.id;
    modal.employeeName = item.employee_name;
    modal.branchId = item.branch_id ? String(item.branch_id) : '';
    modal.notes = item.notes ?? '';
}

/** Cierra el modal. */
function closeModal() {
    modal.open = false;
    modal.saving = false;
}

/**
 * Guarda la asignación: con colaborador y periodo usa asignar-sucursal; si no,
 * corrige el registro con match-manual. Cierra solo si el servidor aceptó.
 */
function saveModal(payload: { branchId: string; notes: string }) {
    modal.saving = true;
    const options = {
        preserveScroll: true,
        onSuccess: () => closeModal(),
        onFinish: () => {
            modal.saving = false;
        },
    };

    if (modal.employeeId && props.periodId) {
        router.post(
            `/empleados/${modal.employeeId}/asignar-sucursal`,
            {
                branch_id: payload.branchId,
                period_id: props.periodId,
                notes: payload.notes || null,
            },
            options,
        );

        return;
    }

    router.post(
        `/asignaciones-empleado-sucursal/${modal.assignmentId}/match-manual`,
        { branch_id: payload.branchId, notes: payload.notes || null },
        options,
    );
}

/** Guarda el puesto del colaborador (vacío = null). */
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
</script>

<template>
    <section class="app-section">
        <!-- Colaboradores por sucursal -->
        <div class="border-b border-border">
            <BranchHeadcountPanel
                :distribution="distribution"
                :basis="basis"
                :without-branch="labor?.roster.sin_sucursal ?? 0"
            />
        </div>

        <!-- Búsqueda y estado -->
        <div
            class="flex flex-col gap-2 border-b border-border px-4 py-3 sm:flex-row sm:flex-wrap sm:items-center sm:px-5"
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
                    placeholder="Buscar colaborador, sucursal o nota..."
                    aria-label="Buscar colaborador, sucursal o nota"
                />
            </div>
            <div class="w-full sm:w-48">
                <SelectField
                    v-model="filters.status"
                    aria-label="Filtrar por estado"
                    :options="statusOptions"
                    placeholder="Todos"
                />
            </div>
        </div>

        <!-- Lista de asignaciones -->
        <template v-if="filtered.length">
            <ul class="divide-y divide-border">
                <EmployeeAssignmentCard
                    v-for="item in paged"
                    :key="item.id"
                    :item="item"
                    @assign="openModal(item)"
                    @update-position="
                        (value) => updatePosition(item.employee_id, value)
                    "
                />
            </ul>
            <RosterListPager
                v-if="totalPages > 1"
                v-model="page"
                :total="filtered.length"
                :page-size="PAGE_SIZE"
                :total-pages="totalPages"
            />
        </template>

        <AppEmptyState
            v-else
            bare
            :title="hasNoAssignments ? 'Sin asignaciones' : 'Sin coincidencias'"
            :message="
                hasNoAssignments
                    ? 'Este periodo aún no tiene asignaciones de sucursal.'
                    : 'Cambia la búsqueda o el filtro de estado.'
            "
        >
            <template #icon>
                <UserRound />
            </template>
            <Button
                v-if="hasNoAssignments && periodId"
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
    </section>

    <AssignBranchModal
        :open="modal.open"
        :saving="modal.saving"
        :employee-name="modal.employeeName"
        :period-label="periodLabel"
        :branches="branches"
        :initial-branch-id="modal.branchId"
        :initial-notes="modal.notes"
        @close="closeModal"
        @save="saveModal"
    />
</template>
