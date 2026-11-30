<script setup lang="ts">
/**
 * PeriodMovementsPanel — panel "Movimientos laborales" del periodo con pestañas
 * (altas, reingresos, bajas confirmadas, cambios de sucursal, regresos sin baja
 * y registros de asignación sin sucursal), cada una con búsqueda y paginación.
 *
 * Se usa en pages/AsignacionSucursal/Index.
 *
 * Props:
 * - incidences: registros de asignación sin sucursal.
 * - hires / reentries / leavers / branchChanges / returns: movimientos de cada pestaña.
 * - rosterCalculado: la plantilla del periodo ya se calculó (cambia el mensaje vacío).
 *
 * Emits:
 * - assign: se pidió asignar sucursal a un registro sin sucursal.
 */
import { PenSquare } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import RosterListPager from '@/components/asignaciones/RosterListPager.vue';
import RosterListToolbar from '@/components/asignaciones/RosterListToolbar.vue';
import RosterMovementCard from '@/components/asignaciones/RosterMovementCard.vue';
import { useRosterList } from '@/components/asignaciones/useRosterList';
import { Button } from '@/components/ui/button';
import type { Assignment, RosterMovementItem } from '@/types/asignaciones';

const props = withDefaults(
    defineProps<{
        incidences: Assignment[];
        hires: RosterMovementItem[];
        reentries?: RosterMovementItem[];
        /** Solo bajas CONFIRMADAS con evidencia — las ausencias sin confirmar van a "Por conciliar". */
        leavers: RosterMovementItem[];
        branchChanges?: RosterMovementItem[];
        returns?: RosterMovementItem[];
        rosterCalculado: boolean;
    }>(),
    { reentries: () => [], branchChanges: () => [], returns: () => [] },
);

defineEmits<{ assign: [item: Assignment] }>();

// Un solo panel con tabs (una lista visible a la vez, paginada) para que
// periodos grandes no "desparramen" la página.
/** Clave de cada pestaña del panel. */
type TabKey =
    | 'incidencias'
    | 'altas'
    | 'reingresos'
    | 'bajas'
    | 'cambios'
    | 'regresos';

/** Pestañas con su texto y cantidad de registros. */
const tabs = computed(() => [
    {
        key: 'altas' as TabKey,
        label: 'Altas confirmadas',
        count: props.hires.length,
    },
    {
        key: 'reingresos' as TabKey,
        label: 'Reingresos',
        count: props.reentries.length,
    },
    {
        key: 'bajas' as TabKey,
        label: 'Bajas confirmadas',
        count: props.leavers.length,
    },
    {
        key: 'cambios' as TabKey,
        label: 'Cambios de sucursal',
        count: props.branchChanges.length,
    },
    {
        key: 'regresos' as TabKey,
        label: 'Regresos sin baja',
        count: props.returns.length,
    },
    {
        key: 'incidencias' as TabKey,
        label: 'Registros sin sucursal',
        count: props.incidences.length,
    },
]);

/** Pestaña visible. */
const activeTab = ref<TabKey>('altas');

/** Si la pestaña activa queda vacía, salta a la primera que tenga datos (también al montar). */
watch(
    () => tabs.value.map((t) => t.count).join(','),
    () => {
        const current = tabs.value.find((t) => t.key === activeTab.value);

        if (current && current.count > 0) {
            return;
        }

        const firstWithData = tabs.value.find((t) => t.count > 0);

        if (firstWithData) {
            activeTab.value = firstWithData.key;
        }
    },
    { immediate: true },
);

/** Movimientos de la pestaña activa (la de incidencias se maneja aparte). */
const listByTab = computed<RosterMovementItem[]>(() => {
    switch (activeTab.value) {
        case 'altas':
            return props.hires;
        case 'reingresos':
            return props.reentries;
        case 'bajas':
            return props.leavers;
        case 'cambios':
            return props.branchChanges;
        case 'regresos':
            return props.returns;
        default:
            return [];
    }
});

/** Búsqueda, filtro de sucursal y paginación de la pestaña activa. */
const list = useRosterList(listByTab, 8);
const { query, branch, page } = list;

// Registros de asignación sin sucursal: misma paginación, filtrados por la búsqueda.
/** Página actual de los registros sin sucursal. */
const incidencePage = ref(1);
/** Registros sin sucursal por página. */
const INCIDENCE_PAGE = 8;
/** Registros sin sucursal que coinciden con la búsqueda. */
const filteredIncidences = computed(() => {
    const q = query.value.trim().toLowerCase();

    return q
        ? props.incidences.filter((i) =>
              `${i.employee_name} ${i.branch_name ?? ''}`
                  .toLowerCase()
                  .includes(q),
          )
        : props.incidences;
});
/** Total de páginas de registros sin sucursal (mínimo 1). */
const incidenceTotalPages = computed(() =>
    Math.max(1, Math.ceil(filteredIncidences.value.length / INCIDENCE_PAGE)),
);
/** Registros sin sucursal de la página actual. */
const pagedIncidences = computed(() =>
    filteredIncidences.value.slice(
        (incidencePage.value - 1) * INCIDENCE_PAGE,
        incidencePage.value * INCIDENCE_PAGE,
    ),
);

/** Al cambiar de pestaña o de búsqueda regresa ambas listas a la página 1. */
watch([activeTab, query], () => {
    page.value = 1;
    incidencePage.value = 1;
});

/**
 * La sucursal elegida en una pestaña puede no existir en otra (o en la de registros
 * sin sucursal, que no ofrece ese filtro): se limpia para no dejar una lista vacía
 * filtrada por una sucursal que ya no aparece en el selector.
 */
watch(activeTab, () => {
    if (
        branch.value &&
        (activeTab.value === 'incidencias' ||
            !list.branchOptions.value.some((o) => o.value === branch.value))
    ) {
        branch.value = '';
    }
});

/** Si la lista de registros sin sucursal se achica (p. ej. tras asignar), la página no queda fuera de rango. */
watch(incidenceTotalPages, (total) => {
    if (incidencePage.value > total) {
        incidencePage.value = total;
    }
});

/** Mensaje cuando la lista está vacía, según la pestaña y si hay plantilla calculada. */
const emptyMessage = computed(() => {
    if (activeTab.value === 'incidencias') {
        return 'Sin registros pendientes: todo el periodo tiene sucursal asignada.';
    }

    if (!props.rosterCalculado) {
        return 'La plantilla de este periodo aún no se ha calculado: ejecuta "Actualizar BD" en Histórico General primero.';
    }

    return 'Sin movimientos de este tipo en el periodo.';
});
</script>

<template>
    <AppSectionCard
        title="Movimientos laborales"
        subtitle="Hechos confirmados respecto al periodo anterior. Las ausencias sin evidencia están en «Por conciliar»."
        :padded="false"
    >
        <!-- Pestañas y buscador -->
        <div class="space-y-3 border-b border-border px-5 py-3">
            <div
                class="flex flex-wrap gap-1"
                role="tablist"
                aria-label="Tipo de movimiento"
            >
                <Button
                    v-for="tab in tabs"
                    :key="tab.key"
                    variant="ghost"
                    size="sm"
                    role="tab"
                    :aria-selected="activeTab === tab.key"
                    :class="
                        activeTab === tab.key
                            ? 'bg-selected text-foreground hover:bg-selected'
                            : 'text-muted-foreground'
                    "
                    @click="activeTab = tab.key"
                >
                    {{ tab.label }}
                    <span
                        class="text-xs tabular-nums"
                        :class="
                            activeTab === tab.key
                                ? 'text-primary'
                                : 'text-muted-foreground'
                        "
                        >{{ tab.count }}</span
                    >
                </Button>
            </div>
            <RosterListToolbar
                v-model:query="query"
                v-model:branch="branch"
                placeholder="Buscar en esta lista..."
                :branch-options="
                    activeTab === 'incidencias' ? [] : list.branchOptions.value
                "
            />
        </div>

        <!-- Registros de asignación sin sucursal (no son personas del roster; son asignaciones por revisar) -->
        <template v-if="activeTab === 'incidencias'">
            <ul v-if="pagedIncidences.length" class="divide-y divide-border">
                <li
                    v-for="item in pagedIncidences"
                    :key="`inc-${item.id}`"
                    class="flex items-start justify-between gap-3 px-5 py-3"
                >
                    <div class="min-w-0">
                        <p
                            class="truncate text-sm font-semibold text-foreground"
                            :title="item.employee_name"
                        >
                            {{ item.employee_name }}
                        </p>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            {{ item.branch_name || 'Sin sucursal asignada' }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ item.notes || item.match_explanation }}
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        class="shrink-0"
                        :aria-label="`Asignar sucursal a ${item.employee_name}`"
                        @click="$emit('assign', item)"
                    >
                        <PenSquare aria-hidden="true" />
                        Asignar
                    </Button>
                </li>
            </ul>
            <p
                v-else
                class="px-5 py-8 text-center text-sm text-muted-foreground"
            >
                {{ emptyMessage }}
            </p>
            <RosterListPager
                v-model="incidencePage"
                :total="filteredIncidences.length"
                :page-size="INCIDENCE_PAGE"
                :total-pages="incidenceTotalPages"
            />
        </template>

        <template v-else>
            <!-- Movimientos de la pestaña activa -->
            <ul v-if="list.paged.value.length" class="divide-y divide-border">
                <RosterMovementCard
                    v-for="item in list.paged.value"
                    :key="`${activeTab}-${item.identity_key ?? item.nombre_normalizado ?? item.id}`"
                    :item="item"
                    :branch-prefix="
                        activeTab === 'bajas'
                            ? 'Última sucursal conocida'
                            : undefined
                    "
                />
            </ul>
            <p
                v-else
                class="px-5 py-8 text-center text-sm text-muted-foreground"
            >
                {{
                    listByTab.length
                        ? 'Sin coincidencias con la búsqueda.'
                        : emptyMessage
                }}
            </p>
            <RosterListPager
                v-model="page"
                :total="list.filtered.value.length"
                :page-size="list.pageSize"
                :total-pages="list.totalPages.value"
            />
        </template>
    </AppSectionCard>
</template>
