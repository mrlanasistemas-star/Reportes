<script setup lang="ts">
/**
 * Pantalla: VALIDACIONES (/validaciones) — revisión de consistencia.
 *
 * Para qué sirve: muestra, en una tabla, las incidencias detectadas en nombres,
 * sucursales, match y consistencia de información antes de consolidar
 * (NOI sin sucursal, asignaciones de sucursal pendientes, gastos sin empleado o
 * sin sucursal, cargas de archivo con problemas, resúmenes excluidos y periodos
 * con exclusiones), con contadores y filtros de búsqueda/severidad/estado.
 *
 * Origen de los datos: `App\Http\Controllers\ValidationController@index`
 * arma la lista `validations` (ordenada de más reciente a más antigua) y
 * renderiza `Validaciones/Index`. Es una pantalla de solo lectura: el filtrado
 * ocurre en el navegador (composable useValidacionesIndex) y no llama a
 * ninguna otra ruta.
 */
import { Head } from '@inertiajs/vue3';
import { Search, ShieldCheck } from 'lucide-vue-next';
import { computed } from 'vue';

import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useValidacionesIndex } from '@/composables/useValidacionesIndex';
import AppLayout from '@/layouts/AppLayout.vue';

/**
 * Props de ValidationController@index.
 * - validations: incidencias con tipo, título, descripción, colaborador y
 *   periodo relacionados, severidad (low/medium/high), estado
 *   (open/reviewed/resolved) y fecha de actualización ya formateada (d/m/Y H:i).
 * Por defecto lista vacía.
 */
const props = withDefaults(
    defineProps<{
        validations: Array<{
            /** Llave compuesta del backend (ej. "noi-no-branch-123"), no un id numérico. */
            id: string;
            type: string;
            title: string;
            description?: string | null;
            employee_name?: string | null;
            period_label?: string | null;
            severity: 'low' | 'medium' | 'high';
            status: 'open' | 'reviewed' | 'resolved';
            updated_at?: string | null;
        }>;
    }>(),
    {
        validations: () => [],
    },
);

defineOptions({
    layout: AppLayout,
});

/**
 * Estado y derivados de la pantalla (composable useValidacionesIndex):
 * texto de búsqueda, filtros de severidad/estado, lista filtrada y contadores.
 */
const {
    filters,
    selectedSeverity,
    selectedStatus,
    filteredValidations,
    totalValidations,
    openValidations,
    resolvedValidations,
    highValidations,
} = useValidacionesIndex(props);

type BadgeTone = 'success' | 'warning' | 'danger' | 'info' | 'muted';
type Tag = { label: string; tone: BadgeTone };

/** Etiqueta en español y tono de la severidad. Los valores internos siguen en inglés (low/medium/high). */
const SEVERITY: Record<string, Tag> = {
    low: { label: 'Baja', tone: 'info' },
    medium: { label: 'Media', tone: 'warning' },
    high: { label: 'Alta', tone: 'danger' },
};
/** Etiqueta en español y tono del estado (open/reviewed/resolved). */
const STATUS: Record<string, Tag> = {
    open: { label: 'Abierta', tone: 'warning' },
    reviewed: { label: 'Revisada', tone: 'info' },
    resolved: { label: 'Resuelta', tone: 'success' },
};

const severityOf = (s: string): Tag =>
    SEVERITY[s] ?? { label: s, tone: 'muted' };
const statusOf = (s: string): Tag => STATUS[s] ?? { label: s, tone: 'muted' };

/** true si hay algún filtro aplicado (para ofrecer «Quitar filtros» en el vacío). */
const hasFilters = computed(
    () =>
        filters.value.query.trim() !== '' ||
        selectedSeverity.value !== 'all' ||
        selectedStatus.value !== 'all',
);

/** Regresa los tres filtros a su valor inicial. */
function clearFilters() {
    filters.value.query = '';
    selectedSeverity.value = 'all';
    selectedStatus.value = 'all';
}
</script>

<template>
    <Head title="Validaciones" />

    <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Validaciones"
            subtitle="Consulta incidencias detectadas en nombres, sucursales, match y consistencia de información antes de consolidar."
        />

        <AppKpiStrip :columns="4">
            <AppKpi label="Total" :value="totalValidations" />
            <AppKpi
                label="Abiertas"
                :value="openValidations"
                :tone="openValidations > 0 ? 'warning' : 'default'"
            />
            <AppKpi
                label="Altas"
                :value="highValidations"
                :tone="highValidations > 0 ? 'danger' : 'default'"
            />
            <AppKpi label="Resueltas" :value="resolvedValidations" />
        </AppKpiStrip>

        <AppToolbar sticky label="Filtrar validaciones">
            <div class="relative w-full sm:w-auto sm:flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    v-model="filters.query"
                    type="search"
                    autocomplete="off"
                    aria-label="Buscar validación"
                    class="pl-9"
                    placeholder="Buscar validación..."
                />
            </div>

            <select
                v-model="selectedSeverity"
                aria-label="Filtrar por severidad"
                class="app-select h-9 min-w-0 flex-1 sm:w-[200px] sm:flex-none"
            >
                <option value="all">Todas las severidades</option>
                <option value="low">Baja</option>
                <option value="medium">Media</option>
                <option value="high">Alta</option>
            </select>

            <select
                v-model="selectedStatus"
                aria-label="Filtrar por estado"
                class="app-select h-9 min-w-0 flex-1 sm:w-[200px] sm:flex-none"
            >
                <option value="all">Todos los estados</option>
                <option value="open">Abierta</option>
                <option value="reviewed">Revisada</option>
                <option value="resolved">Resuelta</option>
            </select>
        </AppToolbar>

        <AppSectionCard
            title="Incidencias detectadas"
            subtitle="Filtra por severidad o estado para enfocarte en lo importante."
            :padded="false"
        >
            <template #actions>
                <span
                    class="text-xs text-muted-foreground tabular-nums"
                    aria-live="polite"
                >
                    {{ filteredValidations.length }} de {{ totalValidations }}
                </span>
            </template>

            <template v-if="filteredValidations.length">
                <!-- Escritorio / tableta: tabla con scroll horizontal propio -->
                <div class="app-table-content hidden md:block">
                    <table class="app-table">
                        <thead>
                            <tr>
                                <th>Incidencia</th>
                                <th>Colaborador</th>
                                <th>Periodo</th>
                                <th>Severidad</th>
                                <th>Estado</th>
                                <th class="text-right">Actualizado</th>
                                <th><span class="sr-only">Acciones</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="item in filteredValidations"
                                :key="item.id"
                            >
                                <td class="max-w-sm min-w-60 py-3 align-top">
                                    <p class="font-medium text-foreground">
                                        {{ item.title }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ item.type }}
                                    </p>
                                    <p
                                        class="mt-1 line-clamp-2 text-[13px] leading-relaxed text-muted-foreground"
                                        :title="item.description || undefined"
                                    >
                                        {{
                                            item.description ||
                                            'Sin descripción adicional.'
                                        }}
                                    </p>
                                </td>
                                <td
                                    class="min-w-40 py-3 align-top"
                                    :class="
                                        item.employee_name
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    {{
                                        item.employee_name ||
                                        'Sin empleado relacionado'
                                    }}
                                </td>
                                <td
                                    class="min-w-36 py-3 align-top text-muted-foreground"
                                >
                                    {{ item.period_label || 'Sin periodo' }}
                                </td>
                                <td class="py-3 align-top">
                                    <Badge
                                        :variant="
                                            severityOf(item.severity).tone
                                        "
                                    >
                                        {{ severityOf(item.severity).label }}
                                    </Badge>
                                </td>
                                <td class="py-3 align-top">
                                    <Badge
                                        :variant="statusOf(item.status).tone"
                                    >
                                        {{ statusOf(item.status).label }}
                                    </Badge>
                                </td>
                                <td
                                    class="py-3 text-right align-top whitespace-nowrap text-muted-foreground"
                                >
                                    {{ item.updated_at ?? '—' }}
                                </td>
                                <td class="py-2 text-right align-top">
                                    <!-- Aún no existe una acción de revisión en el backend: el botón queda
                                         deshabilitado con aviso en lugar de no hacer nada al dar clic. -->
                                    <span title="Próximamente">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            disabled
                                        >
                                            Revisar
                                        </Button>
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Móvil: una fila por incidencia (sin 7 columnas apretadas) -->
                <ul class="divide-y divide-border md:hidden">
                    <li
                        v-for="item in filteredValidations"
                        :key="item.id"
                        class="space-y-2 px-4 py-4"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-foreground">
                                    {{ item.title }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ item.type }}
                                </p>
                            </div>
                            <div class="flex shrink-0 flex-col items-end gap-1">
                                <Badge
                                    :variant="severityOf(item.severity).tone"
                                >
                                    {{ severityOf(item.severity).label }}
                                </Badge>
                                <Badge :variant="statusOf(item.status).tone">
                                    {{ statusOf(item.status).label }}
                                </Badge>
                            </div>
                        </div>
                        <p
                            class="text-[13px] leading-relaxed text-muted-foreground"
                        >
                            {{
                                item.description || 'Sin descripción adicional.'
                            }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            <span class="text-foreground">{{
                                item.employee_name || 'Sin empleado relacionado'
                            }}</span>
                            · {{ item.period_label || 'Sin periodo' }}
                        </p>
                        <div class="flex items-center justify-between gap-3">
                            <p
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                Actualizado: {{ item.updated_at ?? '—' }}
                            </p>
                            <span title="Próximamente">
                                <Button variant="outline" size="sm" disabled>
                                    Revisar
                                </Button>
                            </span>
                        </div>
                    </li>
                </ul>
            </template>

            <AppEmptyState
                v-else
                bare
                title="Sin incidencias"
                message="No se encontraron validaciones con los filtros actuales."
            >
                <template #icon>
                    <ShieldCheck />
                </template>
                <Button
                    v-if="hasFilters"
                    variant="outline"
                    size="sm"
                    @click="clearFilters"
                >
                    Quitar filtros
                </Button>
            </AppEmptyState>
        </AppSectionCard>
    </div>
</template>
