<script setup lang="ts">
/**
 * RosterOverviewPanel — panel "Plantilla del periodo": total de personas en la
 * nómina NOI, variación contra el periodo anterior, fuentes, avisos (caída
 * masiva, ausencias sin clasificar) y lista paginada de la plantilla.
 *
 * Se usa en pages/AsignacionSucursal/Index. Si la plantilla aún no se calcula,
 * indica ejecutar "Actualizar BD".
 *
 * Props:
 * - roster: resumen de la plantilla del periodo.
 * - active: personas de la plantilla (para la lista).
 * - periodLabel: nombre del periodo (para el subtítulo).
 */
import { AlertTriangle } from 'lucide-vue-next';
import { computed, toRef } from 'vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import RosterListPager from '@/components/asignaciones/RosterListPager.vue';
import RosterListToolbar from '@/components/asignaciones/RosterListToolbar.vue';
import RosterSourcesNote from '@/components/asignaciones/RosterSourcesNote.vue';
import { statusVariant } from '@/components/asignaciones/rosterStatus';
import { useRosterList } from '@/components/asignaciones/useRosterList';
import { Badge } from '@/components/ui/badge';
import type {
    LaborRosterSummary,
    RosterMovementItem,
} from '@/types/asignaciones';

const props = defineProps<{
    roster: LaborRosterSummary;
    active: RosterMovementItem[];
    periodLabel?: string | null;
}>();

/** Búsqueda, filtros y paginación de la plantilla (12 por página). */
const list = useRosterList(toRef(props, 'active'), 12);
const { query, category, branch, page } = list;

/** Diferencia de personas contra el periodo anterior. */
const variation = computed(
    () => props.roster.plantilla - props.roster.plantilla_anterior,
);
/** Subtítulo con el periodo, su rango de fechas y cómo se interpreta la nómina. */
const subtitle = computed(
    () =>
        `Personas en la nómina NOI de ${props.periodLabel || 'este periodo'}${props.roster.periodo_rango ? ` (${props.roster.periodo_rango})` : ''}. ` +
        'Estar en nómina indica presencia; la vigencia laboral se confirma con el directorio del periodo.',
);
</script>

<template>
    <AppSectionCard
        title="Plantilla del periodo"
        :subtitle="subtitle"
        :padded="false"
    >
        <p
            v-if="!roster.calculado"
            class="px-5 py-10 text-center text-sm text-muted-foreground"
        >
            La plantilla de este periodo aún no se ha calculado: ejecuta
            "Actualizar BD" en Histórico General.
        </p>

        <template v-else>
            <!-- Resumen: total, variación, fuentes y avisos -->
            <div class="space-y-3 border-b border-border px-5 py-4">
                <p class="text-sm text-muted-foreground">
                    <span class="font-semibold text-foreground tabular-nums">{{
                        roster.plantilla
                    }}</span>
                    personas este periodo
                    <template v-if="roster.periodo_anterior">
                        ·
                        <span class="tabular-nums">{{
                            roster.plantilla_anterior
                        }}</span>
                        en {{ roster.periodo_anterior }}
                        <span
                            v-if="roster.plantilla_anterior"
                            class="font-semibold tabular-nums"
                            :class="
                                variation < 0 ? 'text-danger' : 'text-success'
                            "
                        >
                            ({{ variation > 0 ? '+' : '' }}{{ variation }})
                        </span>
                    </template>
                </p>
                <RosterSourcesNote :roster="roster" />

                <div
                    v-if="roster.mass_drop_detected"
                    class="app-banner app-banner-warning py-2.5 text-xs"
                >
                    <AlertTriangle aria-hidden="true" />
                    <p>
                        La plantilla cayó
                        {{ Math.round(roster.drop_ratio * 100) }}% respecto al
                        periodo anterior. Una caída así suele indicar un archivo
                        NOI incompleto, no bajas simultáneas: las ausencias
                        quedan por conciliar, nunca como bajas confirmadas.
                    </p>
                </div>
                <div
                    v-if="roster.sin_clasificar"
                    class="app-banner app-banner-warning py-2.5 text-xs"
                >
                    <AlertTriangle aria-hidden="true" />
                    <p>
                        {{ roster.sin_clasificar }} ausencia(s) vienen de un
                        cálculo anterior a la conciliación y no están
                        clasificadas. Ejecuta "Actualizar BD" del periodo para
                        clasificarlas; mientras tanto no cuentan como bajas
                        confirmadas.
                    </p>
                </div>
            </div>

            <!-- Buscador y filtros -->
            <div class="border-b border-border px-5 py-3">
                <RosterListToolbar
                    v-model:query="query"
                    v-model:category="category"
                    v-model:branch="branch"
                    placeholder="Buscar en la plantilla..."
                    :category-options="list.categoryOptions.value"
                    :branch-options="list.branchOptions.value"
                />
            </div>
            <!-- Lista paginada de la plantilla -->
            <ul class="divide-y divide-border">
                <li
                    v-for="a in list.paged.value"
                    :key="`act-${a.identity_key ?? a.employee_id}`"
                    class="flex items-center justify-between gap-3 px-5 py-2.5 transition-colors duration-150 hover:bg-hover"
                >
                    <div class="min-w-0">
                        <p
                            class="truncate text-sm font-medium text-foreground"
                            :title="a.employee_name"
                        >
                            {{ a.employee_name }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ a.branch_name || 'Sin sucursal asignada' }}
                        </p>
                    </div>
                    <Badge
                        :variant="statusVariant(a.status)"
                        :title="a.reconciliation_note ?? ''"
                    >
                        {{ a.status_label }}
                    </Badge>
                </li>
                <li
                    v-if="!list.paged.value.length"
                    class="px-5 py-8 text-center text-sm text-muted-foreground"
                >
                    Sin coincidencias con los filtros.
                </li>
            </ul>
            <RosterListPager
                v-model="page"
                :total="list.filtered.value.length"
                :page-size="list.pageSize"
                :total-pages="list.totalPages.value"
            />
        </template>
    </AppSectionCard>
</template>
