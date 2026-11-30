<script setup lang="ts">
/**
 * OkrWeeklyHistory — histórico semanal por KR (snapshots congelados semana a
 * semana): esperado vs real, cumplimiento, desviación y semáforo. Las semanas
 * sin dato se muestran como "Sin dato", nunca como 0. Se usa en pages/Okr/Show
 * y solo aparece si algún KR tiene snapshots.
 *
 * Props:
 * - keyResults: KR del OKR, cada uno con su kpi (nombre y unidad) y snapshots.
 */
import { ref } from 'vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { formatByUnit, formatPp } from '@/lib/okrFormat';

const props = defineProps<{ keyResults: any[] }>();
/** Id del KR cuya tabla se muestra (por defecto el primero). */
const selected = ref<number | null>(props.keyResults[0]?.id ?? null);
</script>

<template>
    <AppSectionCard
        v-if="keyResults.some((kr) => (kr.snapshots ?? []).length)"
        title="Histórico semanal"
        :subtitle="keyResults.length === 1 ? keyResults[0].kpi.name : null"
        :padded="false"
    >
        <!-- Selector de KR (control segmentado) -->
        <template v-if="keyResults.length > 1" #actions>
            <div
                class="inline-flex max-w-full flex-wrap gap-0.5 rounded-lg bg-muted p-0.5"
                role="tablist"
                aria-label="Key Result"
            >
                <button
                    v-for="kr in keyResults"
                    :key="kr.id"
                    type="button"
                    role="tab"
                    :aria-selected="selected === kr.id"
                    class="h-7 rounded-md px-2.5 text-xs font-medium transition-colors duration-150"
                    :class="
                        selected === kr.id
                            ? 'bg-card text-foreground shadow-soft-xs'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    @click="selected = kr.id"
                >
                    {{ kr.kpi.name }}
                </button>
            </div>
        </template>

        <!-- Tabla de snapshots del KR seleccionado -->
        <template v-for="kr in keyResults" :key="kr.id">
            <div v-if="kr.id === selected" class="app-table-content">
                <table class="app-table min-w-[620px] text-[13px]">
                    <thead>
                        <tr>
                            <th>Semana</th>
                            <th class="text-right">Esperado</th>
                            <th class="text-right">Real acumulado</th>
                            <th class="text-right">Cumplimiento</th>
                            <th class="text-right">Desviación</th>
                            <th>Semáforo</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in kr.snapshots" :key="s.week_number">
                            <td class="font-medium text-foreground">
                                S{{ s.week_number }}
                            </td>
                            <td class="text-right text-muted-foreground">
                                {{
                                    formatByUnit(s.expected_value, kr.kpi.unit)
                                }}
                            </td>
                            <td class="text-right font-medium">
                                <Badge
                                    v-if="s.actual_value === null"
                                    variant="warning"
                                    >Sin dato</Badge
                                >
                                <span v-else>{{
                                    formatByUnit(s.actual_value, kr.kpi.unit)
                                }}</span>
                            </td>
                            <td class="text-right">
                                {{
                                    s.actual_progress_percentage === null
                                        ? '—'
                                        : `${s.actual_progress_percentage}%`
                                }}
                            </td>
                            <td
                                class="text-right font-medium"
                                :class="
                                    (s.deviation_pp ?? 0) < 0
                                        ? 'text-danger'
                                        : 'text-success'
                                "
                            >
                                {{ formatPp(s.deviation_pp) }}
                            </td>
                            <td>
                                <OkrStatusBadge
                                    v-if="s.health_status"
                                    kind="health"
                                    :value="s.health_status"
                                /><span v-else class="text-muted-foreground"
                                    >—</span
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </AppSectionCard>
</template>
