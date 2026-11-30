<script setup lang="ts">
/**
 * Pantalla: HISTÓRICO DE OKR (/okr/history) — módulo OKR. Sistema visual
 * 30-nov-2026: encabezado → barra de filtros → tabla (lista de filas en
 * móvil) con paginación en el pie de la sección.
 *
 * Para qué sirve: lista paginada (20 por página) de objetivos YA CERRADOS
 * con su resultado final, filtrable por sucursal, colaborador y resultado.
 *
 * Origen de los datos: `App\Http\Controllers\Okr\HistoryController@index`
 * renderiza `Okr/History` con `objectives` (paginador Laravel, ya filtrado por
 * el alcance del usuario con applyScope), `filters.branches` y `query` (filtros
 * vigentes en la URL).
 *
 * Rutas que usa: GET /okr/history (recarga con filtros), GET
 * /okr/employees-lookup (colaboradores bajo demanda) y /okr/{id} (detalle).
 */
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ChevronRight,
    History as HistoryIcon,
} from 'lucide-vue-next';
import { onMounted, ref, watch } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import SearchableSelect from '@/components/forms/SearchableSelect.vue';
import SelectField from '@/components/forms/SelectField.vue';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { formatFriendlyDate } from '@/lib/okrFormat';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'OKR', href: '/okr' },
            { title: 'Histórico', href: '/okr/history' },
        ],
    },
});

/** Abre el detalle de un OKR cerrado (clic en cualquier parte de la fila). */
function openObjective(id: number) {
    router.visit(`/okr/${id}`);
}

/**
 * Props de HistoryController@index.
 * - objectives: página actual del paginador (data + links de paginación).
 * - filters.branches: sucursales disponibles para el filtro.
 * - query: filtros que vienen en la URL (para restaurar los selects).
 */
const props = defineProps<{
    objectives: { data: any[]; links: any[] };
    filters: { branches: { id: number; name: string }[] };
    query: { branch_id?: string; employee_id?: string; final_status?: string };
}>();

/** Filtro de sucursal (id como texto; '' = todas). */
const branchId = ref(props.query.branch_id ?? '');
/** Filtro de colaborador (id como texto; '' = todos). */
const employeeId = ref(props.query.employee_id ?? '');
/** Filtro de resultado final (completed / partially_completed / not_completed; '' = cualquiera). */
const finalStatus = ref(props.query.final_status ?? '');

/**
 * Cambio de sucursal: el colaborador elegido ya no aplica, así que se limpia
 * ANTES de consultar (el watch de abajo corre después y la petición viajaba
 * con el colaborador de la sucursal anterior → tabla vacía).
 */
function onBranchChange() {
    employeeId.value = '';
    applyFilters();
}

/**
 * Recarga la página con los filtros actuales (omite los vacíos), conservando
 * el estado local y reemplazando la entrada del historial.
 */
function applyFilters() {
    router.get(
        '/okr/history',
        {
            branch_id: branchId.value || undefined,
            employee_id: employeeId.value || undefined,
            final_status: finalStatus.value || undefined,
        },
        { preserveState: true, replace: true },
    );
}

/** Opciones del buscador de colaboradores (se cargan bajo demanda). */
const employeeOptions = ref<{ id: number; full_name: string }[]>([]);
/**
 * Parte C del cierre (17-sep-2026): token de versión — un cambio rápido de
 * sucursal no debe dejar que una respuesta vieja pise a la más nueva.
 */
let employeesVersion = 0;
/**
 * Consulta /okr/employees-lookup (filtrado por la sucursal elegida, sin caché)
 * y llena las opciones de colaborador. Descarta respuestas obsoletas comparando
 * el token de versión antes y después de leer el JSON.
 */
async function loadEmployees() {
    const myVersion = ++employeesVersion;
    const res = await fetch(
        `/okr/employees-lookup${branchId.value ? `?branch_id=${branchId.value}` : ''}`,
        { cache: 'no-store', headers: { Accept: 'application/json' } },
    );

    if (myVersion !== employeesVersion) {
        return;
    }

    const data = await res.json();

    if (myVersion !== employeesVersion) {
        return;
    }

    employeeOptions.value = data.employees ?? [];
}
// Carga inicial de colaboradores al montar la pantalla.
onMounted(loadEmployees);
/** Al cambiar la sucursal: limpia el colaborador y recarga la lista de colaboradores de esa sucursal. */
watch(branchId, () => {
    employeeId.value = '';
    loadEmployees();
});
</script>

<template>
    <Head title="Histórico de OKR" />

    <div class="w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Histórico de OKR"
            subtitle="Objetivos ya cerrados, con su resultado final."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <Link href="/okr">
                        <ArrowLeft aria-hidden="true" /> Volver a OKR
                    </Link>
                </Button>
            </template>
        </AppPageHeader>

        <AppToolbar label="Filtros del histórico">
            <div class="w-full sm:w-48">
                <SelectField
                    v-model="branchId"
                    aria-label="Sucursal"
                    placeholder="Todas las sucursales"
                    :options="[
                        { value: '', label: 'Todas las sucursales' },
                        ...filters.branches.map((b) => ({
                            value: String(b.id),
                            label: b.name,
                        })),
                    ]"
                    @update:model-value="onBranchChange"
                />
            </div>
            <div class="w-full sm:w-56">
                <SearchableSelect
                    v-model="employeeId as any"
                    placeholder="Todos los colaboradores"
                    :options="employeeOptions"
                    label-key="full_name"
                    secondary-key="__none"
                    allow-null
                    null-label="Todos los colaboradores"
                    @change="applyFilters"
                />
            </div>
            <div class="w-full sm:w-52">
                <SelectField
                    v-model="finalStatus"
                    aria-label="Resultado"
                    placeholder="Cualquier resultado"
                    :options="[
                        { value: '', label: 'Cualquier resultado' },
                        { value: 'completed', label: 'Cumplido' },
                        {
                            value: 'partially_completed',
                            label: 'Parcialmente cumplido',
                        },
                        { value: 'not_completed', label: 'No cumplido' },
                    ]"
                    @update:model-value="applyFilters"
                />
            </div>
            <template #actions>
                <span
                    class="hidden items-center gap-1.5 px-2 text-xs text-muted-foreground sm:inline-flex"
                    ><HistoryIcon class="size-3.5" aria-hidden="true" /> Solo
                    OKR cerrados</span
                >
            </template>
        </AppToolbar>

        <AppSectionCard :padded="false">
            <template v-if="objectives.data.length">
                <!-- Tableta y escritorio: tabla -->
                <div class="app-table-content hidden md:block">
                    <table class="app-table min-w-[760px]">
                        <thead>
                            <tr>
                                <th>Objective</th>
                                <th>Sucursal / Colaborador</th>
                                <th>Responsable</th>
                                <th>Cerrado</th>
                                <th>Resultado</th>
                                <th class="w-8">
                                    <span class="sr-only">Abrir</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="o in objectives.data"
                                :key="o.id"
                                class="group cursor-pointer"
                                @click="openObjective(o.id)"
                            >
                                <td class="max-w-[280px]">
                                    <Link
                                        :href="`/okr/${o.id}`"
                                        class="line-clamp-2 font-medium text-foreground group-hover:text-primary"
                                        @click.stop
                                        >{{ o.title }}</Link
                                    >
                                </td>
                                <td class="text-muted-foreground">
                                    {{
                                        o.branch?.name ??
                                        o.employee?.full_name ??
                                        '—'
                                    }}
                                </td>
                                <td class="text-muted-foreground">
                                    {{ o.responsible_user?.name ?? '—' }}
                                </td>
                                <td
                                    class="whitespace-nowrap text-muted-foreground"
                                >
                                    {{ formatFriendlyDate(o.closed_at) }}
                                </td>
                                <td class="whitespace-nowrap">
                                    <OkrStatusBadge
                                        kind="final"
                                        :value="o.final_status"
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
                    <li v-for="o in objectives.data" :key="o.id">
                        <Link
                            :href="`/okr/${o.id}`"
                            class="flex items-start gap-3 px-4 py-3.5 transition-colors duration-150 active:bg-hover"
                        >
                            <div class="min-w-0 flex-1">
                                <p
                                    class="line-clamp-2 text-sm font-medium text-foreground"
                                >
                                    {{ o.title }}
                                </p>
                                <p
                                    class="mt-0.5 truncate text-xs text-muted-foreground"
                                >
                                    {{
                                        o.branch?.name ??
                                        o.employee?.full_name ??
                                        '—'
                                    }}
                                    · cerrado
                                    {{ formatFriendlyDate(o.closed_at) }}
                                </p>
                                <div class="mt-2">
                                    <OkrStatusBadge
                                        kind="final"
                                        :value="o.final_status"
                                    />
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
                v-else
                bare
                title="No hay OKR cerrados"
                message="Cuando un OKR termine su plazo y se cierre, aparecerá aquí con su resultado final."
            >
                <template #icon><HistoryIcon /></template>
            </AppEmptyState>

            <template v-if="objectives.links?.length > 3" #footer>
                <nav
                    class="flex flex-wrap items-center gap-1"
                    aria-label="Paginación"
                >
                    <Link
                        v-for="(link, i) in objectives.links"
                        :key="i"
                        :href="link.url ?? '#'"
                        :aria-current="link.active ? 'page' : undefined"
                        :aria-disabled="!link.url ? 'true' : undefined"
                        :tabindex="!link.url ? -1 : undefined"
                        preserve-scroll
                        class="inline-flex h-8 min-w-8 items-center justify-center rounded-md px-2.5 text-xs font-medium tabular-nums transition-colors duration-150"
                        :class="[
                            link.active
                                ? 'bg-selected text-foreground'
                                : 'text-muted-foreground hover:bg-hover hover:text-foreground',
                            !link.url ? 'pointer-events-none opacity-50' : '',
                        ]"
                    >
                        <span v-html="link.label" />
                    </Link>
                </nav>
            </template>
        </AppSectionCard>
    </div>
</template>
