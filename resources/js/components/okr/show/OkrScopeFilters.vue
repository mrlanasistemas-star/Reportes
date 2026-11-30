<script setup lang="ts">
/**
 * OkrScopeFilters — filtros de seguimiento en pages/Okr/Show (15-oct-2026):
 * sucursal → solo sus OKR; colaborador → los OKR en los que REALMENTE
 * participa (incluye excolaboradores, marcados "(baja)", porque es consulta
 * histórica, nunca asignación); periodo y búsqueda de OKR. Al elegir otro OKR
 * navega a /okr/{id}. Siempre indica si se ve la sucursal completa o un
 * gestor individual.
 *
 * Props:
 * - objective: OKR que se está viendo.
 * - branches: sucursales para el filtro.
 * - periods: periodos para el filtro.
 */
import { router } from '@inertiajs/vue3';
import { Building2, Eye, UserRound, X } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import SearchableSelect from '@/components/forms/SearchableSelect.vue';
import SelectField from '@/components/forms/SelectField.vue';
import { Button } from '@/components/ui/button';
import { okrRequest } from '@/lib/okrHttp';

const props = defineProps<{
    objective: any;
    branches: { id: number; name: string }[];
    periods: { id: number; label: string }[];
}>();

/** Sucursal filtrada (inicia con la del OKR actual). */
const branchId = ref<number | null>(props.objective.branch?.id ?? null);
/** Colaborador filtrado. */
const employeeId = ref<number | null>(null);
/** Periodo filtrado ('' = todos). */
const periodId = ref<string>('');
/** OKR elegido en el selector. */
const objectiveId = ref<number>(props.objective.id);
/** Colaboradores participantes disponibles para el filtro. */
const employees = ref<{ id: number; full_name: string }[]>([]);
/** OKR que cumplen los filtros (inicia con el actual). */
const objectives = ref<{ id: number; title: string; label?: string }[]>([
    {
        id: props.objective.id,
        title: props.objective.title,
        label: props.objective.title,
    },
]);
/** true mientras se buscan OKR. */
const loadingObjectives = ref(false);
/** Texto de búsqueda de OKR; timer de espera; contadores para ignorar respuestas viejas. */
let objectiveSearch = '';
let timer: ReturnType<typeof setTimeout> | null = null;
let ev = 0;
let ov = 0;

/** Carga los colaboradores (modo histórico) de la sucursal filtrada. */
async function loadEmployees() {
    const mine = ++ev;
    const params = new URLSearchParams({ mode: 'history' });

    if (branchId.value) {
        params.set('branch_id', String(branchId.value));
    }

    const res = await okrRequest(`/okr/employees-lookup?${params.toString()}`);

    if (mine === ev) {
        employees.value = res.ok ? (res.data.employees ?? []) : [];
    }
}

/** Carga los OKR que cumplen los filtros y la búsqueda. */
async function loadObjectives() {
    const mine = ++ov;
    const params = new URLSearchParams();

    if (branchId.value) {
        params.set('branch_id', String(branchId.value));
    }

    if (employeeId.value) {
        params.set('employee_id', String(employeeId.value));
    }

    if (periodId.value) {
        params.set('period_id', periodId.value);
    }

    if (objectiveSearch) {
        params.set('search', objectiveSearch);
    }

    loadingObjectives.value = true;
    const res = await okrRequest(`/okr/objectives-lookup?${params.toString()}`);

    if (mine === ov) {
        loadingObjectives.value = false;
        objectives.value = res.ok ? (res.data.objectives ?? []) : [];
    }
}

/** Carga inicial de colaboradores y OKR. */
onMounted(() => {
    loadEmployees();
    loadObjectives();
});
/** Al cambiar la sucursal limpia el colaborador y recarga ambas listas. */
watch(branchId, () => {
    employeeId.value = null;
    loadEmployees();
    loadObjectives();
});
/** Al cambiar colaborador o periodo recarga los OKR. */
watch([employeeId, periodId], loadObjectives);

/**
 * Busca OKR con una espera de 250 ms tras dejar de escribir.
 * @param term texto de búsqueda.
 */
function onSearch(term: string) {
    objectiveSearch = term;

    if (timer) {
        clearTimeout(timer);
    }

    timer = setTimeout(loadObjectives, 250);
}

/**
 * Navega al OKR elegido si es distinto del actual.
 * @param id id del OKR elegido.
 */
function go(id: number | string | null) {
    if (id && Number(id) !== props.objective.id) {
        router.get(`/okr/${id}`);
    }
}

/** Hay algún filtro aplicado (muestra "Limpiar"). */
const hasActive = computed(
    () => !!branchId.value || !!employeeId.value || !!periodId.value,
);

/** Limpia todos los filtros y recarga las listas. */
function clear() {
    branchId.value = null;
    employeeId.value = null;
    periodId.value = '';
    objectiveSearch = '';
    loadEmployees();
    loadObjectives();
}
</script>

<template>
    <div class="space-y-2">
        <AppToolbar label="Filtros de seguimiento">
            <div class="w-full sm:w-44">
                <SelectField
                    v-model="branchId as any"
                    aria-label="Sucursal"
                    placeholder="Todas las sucursales"
                    :options="[
                        { value: '', label: 'Todas las sucursales' },
                        ...branches.map((b) => ({
                            value: b.id,
                            label: b.name,
                        })),
                    ]"
                />
            </div>
            <div class="w-full sm:w-52">
                <SearchableSelect
                    v-model="employeeId as any"
                    placeholder="Todos los participantes"
                    :options="employees"
                    label-key="full_name"
                    secondary-key="__none"
                    allow-null
                    null-label="Todos los participantes"
                />
            </div>
            <div class="w-full min-w-0 sm:w-auto sm:min-w-56 sm:flex-1">
                <SearchableSelect
                    v-model="objectiveId as any"
                    placeholder="Objective / OKR"
                    :options="objectives"
                    label-key="label"
                    secondary-key="__none"
                    @update:search="onSearch"
                    @change="go"
                />
            </div>
            <div class="w-full sm:w-40">
                <SelectField
                    v-model="periodId"
                    aria-label="Periodo"
                    placeholder="Todos los periodos"
                    :options="[
                        { value: '', label: 'Todos los periodos' },
                        ...periods.map((p) => ({
                            value: String(p.id),
                            label: p.label,
                        })),
                    ]"
                />
            </div>
            <template v-if="hasActive">
                <Button
                    type="button"
                    variant="ghost"
                    size="lg"
                    class="text-muted-foreground"
                    @click="clear"
                    ><X aria-hidden="true" /> Limpiar</Button
                >
            </template>
        </AppToolbar>

        <!-- "Estás viendo": sucursal completa o gestor individual -->
        <p
            class="flex flex-wrap items-center gap-x-1.5 gap-y-1 px-1 text-xs text-muted-foreground"
            aria-live="polite"
        >
            <Eye class="size-3.5" aria-hidden="true" />
            <span>Estás viendo:</span>
            <span
                v-if="objective.scope_type === 'branch'"
                class="inline-flex items-center gap-1 font-medium text-foreground"
                ><Building2 class="size-3.5" aria-hidden="true" /> Sucursal
                completa — {{ objective.branch?.name }}</span
            >
            <span
                v-else
                class="inline-flex items-center gap-1 font-medium text-foreground"
                ><UserRound class="size-3.5" aria-hidden="true" /> Gestor
                individual — {{ objective.employee?.full_name }}</span
            >
            <span v-if="employeeId && objectives.length"
                >· {{ objectives.length }} OKR donde participa el colaborador
                elegido (elige uno para abrirlo)</span
            >
            <span v-if="loadingObjectives">· buscando…</span>
        </p>
    </div>
</template>
