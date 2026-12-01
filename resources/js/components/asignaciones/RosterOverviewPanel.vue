<script setup lang="ts">
/**
 * RosterOverviewPanel — pestaña «Plantilla»: personas de la nómina NOI del
 * periodo (deduplicadas) con búsqueda, filtros y paginación. Arriba, una sola
 * línea con el total y la variación; las fuentes (nómina normal/fiscal y
 * directorio laboral) van en la «i». Avisos solo cuando aplican.
 *
 * Se usa en pages/AsignacionSucursal/Index (solo con plantilla calculada).
 *
 * Props:
 * - roster: resumen de la plantilla del periodo.
 * - active: personas de la plantilla.
 */
import { AlertTriangle } from 'lucide-vue-next';
import { computed, toRef } from 'vue';
import RosterListPager from '@/components/asignaciones/RosterListPager.vue';
import RosterListToolbar from '@/components/asignaciones/RosterListToolbar.vue';
import { statusVariant } from '@/components/asignaciones/rosterStatus';
import { useRosterList } from '@/components/asignaciones/useRosterList';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import { Badge } from '@/components/ui/badge';
import type {
    LaborRosterSummary,
    RosterMovementItem,
} from '@/types/asignaciones';

const props = defineProps<{
    roster: LaborRosterSummary;
    active: RosterMovementItem[];
}>();

/** Búsqueda, filtros y paginación de la plantilla (12 por página). */
const list = useRosterList(toRef(props, 'active'), 12);
const { query, category, branch, page } = list;

/** Diferencia de personas contra el periodo anterior. */
const variation = computed(
    () => props.roster.plantilla - props.roster.plantilla_anterior,
);

/** Fuentes de la plantilla, para la «i». */
const sourcesText = computed(() => {
    const r = props.roster;
    const lines = [
        `Nómina NOI: ${r.fuentes.ambos} en normal y fiscal, ${r.fuentes.solo_normal} solo normal, ${r.fuentes.solo_fiscal} solo fiscal.`,
        r.directorio?.vigente
            ? `Directorio laboral: ${r.directorio.vigente}.`
            : 'Sin directorio laboral con corte válido: ninguna ausencia se confirma por directorio.',
    ];

    if (r.directorio?.posterior) {
        lines.push(
            `Directorio posterior (solo informativo): ${r.directorio.posterior}.`,
        );
    }

    if (r.sin_sucursal) {
        lines.push(`${r.sin_sucursal} persona(s) sin sucursal resuelta.`);
    }

    return lines.join('\n');
});
</script>

<template>
    <section class="app-section">
        <!-- Total, variación y avisos -->
        <div class="space-y-2 border-b border-border px-4 py-3 sm:px-5">
            <p class="flex flex-wrap items-center gap-x-2 text-sm">
                <span
                    ><strong class="tabular-nums">{{
                        roster.plantilla
                    }}</strong>
                    personas</span
                >
                <template v-if="roster.periodo_anterior">
                    <span class="text-muted-foreground"
                        >· {{ roster.plantilla_anterior }} en
                        {{ roster.periodo_anterior }}</span
                    >
                    <span
                        v-if="roster.plantilla_anterior && variation"
                        class="font-semibold tabular-nums"
                        :class="variation < 0 ? 'text-danger' : 'text-success'"
                        >({{ variation > 0 ? '+' : '' }}{{ variation }})</span
                    >
                </template>
                <InfoTip :text="sourcesText" label="Fuentes de la plantilla" />
            </p>
            <div
                v-if="roster.mass_drop_detected"
                class="app-banner app-banner-warning py-2 text-xs"
                role="status"
            >
                <AlertTriangle aria-hidden="true" />
                <p>
                    Cayó {{ Math.round(roster.drop_ratio * 100) }}% vs el
                    periodo anterior: probablemente el archivo NOI está
                    incompleto. Las ausencias quedan por confirmar.
                </p>
            </div>
            <div
                v-if="roster.sin_clasificar"
                class="app-banner app-banner-warning py-2 text-xs"
                role="status"
            >
                <AlertTriangle aria-hidden="true" />
                <p>
                    {{ roster.sin_clasificar }} ausencia(s) sin clasificar:
                    ejecuta «Actualizar BD» del periodo.
                </p>
            </div>
        </div>

        <!-- Buscador y filtros -->
        <div class="border-b border-border px-4 py-3 sm:px-5">
            <RosterListToolbar
                v-model:query="query"
                v-model:category="category"
                v-model:branch="branch"
                placeholder="Buscar en la plantilla..."
                :category-options="list.categoryOptions.value"
                :branch-options="list.branchOptions.value"
            />
        </div>

        <!-- Personas -->
        <ul class="divide-y divide-border">
            <li
                v-for="a in list.paged.value"
                :key="`act-${a.identity_key ?? a.employee_id}`"
                class="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5"
            >
                <div class="min-w-0">
                    <p
                        class="truncate text-sm font-medium text-foreground"
                        :title="a.employee_name"
                    >
                        {{ a.employee_name }}
                    </p>
                    <p class="truncate text-xs text-muted-foreground">
                        {{ a.branch_name || 'Sin sucursal' }}
                    </p>
                </div>
                <Badge
                    :variant="statusVariant(a.status)"
                    :title="a.reconciliation_note ?? ''"
                    class="max-w-[45%] truncate"
                >
                    {{ a.status_label }}
                </Badge>
            </li>
            <li
                v-if="!list.paged.value.length"
                class="px-5 py-10 text-center text-sm text-muted-foreground"
            >
                {{
                    active.length
                        ? 'Sin coincidencias con los filtros.'
                        : 'Sin personas en la plantilla.'
                }}
            </li>
        </ul>
        <RosterListPager
            v-if="list.filtered.value.length > list.pageSize"
            v-model="page"
            :total="list.filtered.value.length"
            :page-size="list.pageSize"
            :total-pages="list.totalPages.value"
        />
    </section>
</template>
