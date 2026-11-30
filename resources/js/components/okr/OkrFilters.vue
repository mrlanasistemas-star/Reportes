<script setup lang="ts">
/**
 * OkrFilters — barra de filtros del tablero OKR (AppToolbar, DESIGN.md §13):
 * UNA fila compacta (Sucursal, Colaborador, Estatus, Periodo, Buscar). Los
 * filtros adicionales (KPI, Responsable, fechas) viven detrás de "Más
 * filtros" con contador; "Limpiar filtros" solo aparece si hay alguno
 * aplicado. Se usa en pages/Okr/Dashboard.
 *
 * Props:
 * - branches, statuses, kpis, responsibles, periods: opciones de cada filtro.
 *
 * v-model:
 * - (por defecto) estado de los filtros (FilterState).
 *
 * Emits:
 * - apply: aplicar los filtros actuales.
 * - clear: limpiar todos los filtros.
 */
import { ChevronDown, Search, SlidersHorizontal, X } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import DatePickerField from '@/components/forms/DatePickerField.vue';
import SearchableSelect from '@/components/forms/SearchableSelect.vue';
import SelectField from '@/components/forms/SelectField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/** Opción genérica de catálogo (sucursal, KPI, responsable). */
type Option = { id: number; name?: string; full_name?: string };
/** Valores de los filtros ('' = sin filtro). */
type FilterState = {
    branch_id: string;
    employee_id: string;
    status: string;
    search: string;
    period_id: string;
    start_date: string | null;
    end_date: string | null;
    kpi_id: string;
    responsible_user_id: string;
};

defineProps<{
    branches: Option[];
    statuses: string[];
    kpis: Option[];
    responsibles: Option[];
    periods: { id: number; label: string }[];
}>();

const emit = defineEmits<{ (e: 'apply'): void; (e: 'clear'): void }>();

const model = defineModel<FilterState>({ required: true });

/** Etiqueta en español de cada estatus. */
const statusLabel: Record<string, string> = {
    draft: 'Borrador',
    active: 'Activo',
    closed: 'Cerrado',
    cancelled: 'Cancelado',
};

/** Colaboradores que ofrece el buscador. */
const employeeOptions = ref<{ id: number; full_name: string }[]>([]);
let employeeSearchTimer: ReturnType<typeof setTimeout> | null = null;
// Parte C del cierre (17-sep-2026): token de versión — sin esto, una respuesta
// vieja que tarda más que una más nueva (ej. "Ana" tarda más que "Ana P") podía
// pisar el resultado correcto y dejar opciones equivocadas en el buscador.
let employeeSearchVersion = 0;

/**
 * Busca colaboradores (de la sucursal filtrada, si hay) en /okr/employees-lookup;
 * descarta respuestas que lleguen tarde.
 * @param search texto de búsqueda.
 */
async function loadEmployees(search = '') {
    const params = new URLSearchParams();

    if (model.value.branch_id) {
        params.set('branch_id', model.value.branch_id);
    }

    if (search) {
        params.set('search', search);
    }

    const myVersion = ++employeeSearchVersion;

    try {
        const res = await fetch(`/okr/employees-lookup?${params.toString()}`, {
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });

        if (myVersion !== employeeSearchVersion) {
            return;
        } // llegó tarde — una búsqueda más nueva ya ganó

        if (!res.ok) {
            return;
        }

        const json = await res.json();

        if (myVersion !== employeeSearchVersion) {
            return;
        }

        employeeOptions.value = json.employees ?? [];
    } catch {
        // Búsqueda opcional — un fallo de red no debe romper el resto del dashboard.
    }
}
/**
 * Busca colaboradores con una espera de 250 ms tras dejar de escribir.
 * @param term texto de búsqueda.
 */
function onEmployeeSearch(term: string) {
    if (employeeSearchTimer) {
        clearTimeout(employeeSearchTimer);
    }

    employeeSearchTimer = setTimeout(() => loadEmployees(term), 250);
}

/** Carga inicial de colaboradores. */
onMounted(() => loadEmployees());
/** Al cambiar la sucursal limpia el colaborador y recarga la lista. */
watch(
    () => model.value.branch_id,
    () => {
        model.value.employee_id = '';
        loadEmployees();
    },
);

/** Pide al padre aplicar los filtros. */
function apply() {
    emit('apply');
}
/**
 * El colaborador elegido pertenece a la sucursal anterior: se limpia ANTES de
 * aplicar (el watch corre después y la consulta viajaba con ese colaborador).
 */
function onBranchChange() {
    model.value.employee_id = '';
    apply();
}
/** Pide al padre limpiar los filtros. */
function clear() {
    emit('clear');
}

/** Filtros activos dentro de "Más filtros" (KPI, responsable, fechas). */
const moreCount = computed(
    () =>
        [
            model.value.kpi_id,
            model.value.responsible_user_id,
            model.value.start_date,
            model.value.end_date,
        ].filter(Boolean).length,
);
/** Hay algún filtro aplicado (muestra "Limpiar filtros"). */
const hasActive = computed(
    () =>
        moreCount.value > 0 ||
        [
            model.value.branch_id,
            model.value.employee_id,
            model.value.status,
            model.value.search,
            model.value.period_id,
        ].some(Boolean),
);

/** Si el panel "Más filtros" está abierto (abierto de inicio si ya hay filtros ahí). */
const showMore = ref(moreCount.value > 0);
</script>

<template>
    <AppToolbar label="Filtros de OKR">
        <div class="w-full sm:w-44">
            <SelectField
                v-model="model.branch_id"
                aria-label="Sucursal"
                placeholder="Todas las sucursales"
                :options="[
                    { value: '', label: 'Todas las sucursales' },
                    ...branches.map((b) => ({
                        value: String(b.id),
                        label: b.name!,
                    })),
                ]"
                @update:model-value="onBranchChange"
            />
        </div>
        <div class="w-full sm:w-52">
            <SearchableSelect
                v-model="model.employee_id"
                placeholder="Todos los colaboradores"
                search-placeholder="Buscar colaborador..."
                :options="employeeOptions"
                label-key="full_name"
                secondary-key="__none"
                allow-null
                null-label="Todos los colaboradores"
                @update:search="onEmployeeSearch"
                @change="apply"
            />
        </div>
        <div class="w-[calc(50%-0.25rem)] sm:w-40">
            <SelectField
                v-model="model.status"
                aria-label="Estatus"
                placeholder="Todos los estatus"
                :options="[
                    { value: '', label: 'Todos los estatus' },
                    ...statuses.map((s) => ({
                        value: s,
                        label: statusLabel[s] ?? s,
                    })),
                ]"
                @update:model-value="apply"
            />
        </div>
        <div class="w-[calc(50%-0.25rem)] sm:w-40">
            <SelectField
                v-model="model.period_id"
                aria-label="Periodo"
                placeholder="Periodo actual"
                :options="[
                    { value: '', label: 'Periodo actual' },
                    ...periods.map((p) => ({
                        value: String(p.id),
                        label: p.label,
                    })),
                ]"
                @update:model-value="apply"
            />
        </div>
        <div class="relative w-full min-w-0 sm:w-auto sm:min-w-48 sm:flex-1">
            <Search
                class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                aria-hidden="true"
            />
            <Input
                id="okr-filter-search"
                v-model="model.search"
                type="search"
                autocomplete="off"
                aria-label="Buscar objetivo, colaborador o KPI"
                placeholder="Objetivo, colaborador o KPI..."
                class="h-10 pl-9"
                @keyup.enter="apply"
            />
        </div>

        <div class="flex flex-wrap gap-2">
            <Button
                type="button"
                :variant="moreCount ? 'soft' : 'outline'"
                size="lg"
                :aria-expanded="showMore ? 'true' : 'false'"
                aria-controls="okr-more-filters"
                @click="showMore = !showMore"
            >
                <SlidersHorizontal aria-hidden="true" />
                Más filtros
                <Badge v-if="moreCount" variant="muted">{{ moreCount }}</Badge>
                <ChevronDown
                    class="transition-transform duration-150"
                    :class="showMore ? 'rotate-180' : ''"
                    aria-hidden="true"
                />
            </Button>
            <Button
                v-if="hasActive"
                type="button"
                variant="ghost"
                size="lg"
                class="text-muted-foreground"
                @click="clear"
            >
                <X aria-hidden="true" /> Limpiar filtros
            </Button>
        </div>

        <!-- Más filtros: KPI, responsable y fechas (fila completa) -->
        <div
            v-if="showMore"
            id="okr-more-filters"
            class="grid basis-full grid-cols-1 gap-3 border-t border-border px-1 pt-3 pb-1 sm:grid-cols-2 lg:grid-cols-4"
        >
            <SelectField
                v-model="model.kpi_id"
                label="KPI"
                placeholder="Todos"
                :options="[
                    { value: '', label: 'Todos' },
                    ...kpis.map((k) => ({
                        value: String(k.id),
                        label: k.name!,
                    })),
                ]"
                @update:model-value="apply"
            />
            <SelectField
                v-model="model.responsible_user_id"
                label="Responsable"
                placeholder="Todos"
                :options="[
                    { value: '', label: 'Todos' },
                    ...responsibles.map((u) => ({
                        value: String(u.id),
                        label: u.name!,
                    })),
                ]"
                @update:model-value="apply"
            />
            <!-- Rango coherente: el calendario no deja elegir un término anterior al inicio (ni al revés). -->
            <DatePickerField
                v-model="model.start_date"
                label="Fecha inicio"
                :max="model.end_date"
                clearable
                @update:model-value="apply"
            />
            <DatePickerField
                v-model="model.end_date"
                label="Fecha término"
                :min="model.start_date"
                clearable
                @update:model-value="apply"
            />
        </div>
    </AppToolbar>
</template>
