<script setup lang="ts">
/**
 * OkrKpiResultsTable — tabla "Resultados por KPI" en pages/Okr/Show
 * (15-oct-2026): base, meta, actual, esperado, desviación, cumplimiento,
 * proyección y semáforo, con una explicación sencilla por KR. La proyección
 * solo aparece cuando hay información semanal que la sustente.
 *
 * Props:
 * - keyResults: KR del OKR con sus valores calculados y snapshots.
 * - lifecycle: estado del OKR (habilita "Editar" si está activo o "Quitar" en borrador).
 * - canUpdate: el usuario puede modificar los KR.
 *
 * Emits:
 * - edit(kr): editar la meta de un KR activo.
 * - remove(kr): quitar un KR de un OKR en borrador.
 */
import {
    Info,
    PencilLine,
    Trash2,
    TrendingDown,
    TrendingUp,
} from 'lucide-vue-next';
import OkrHelpTooltip from '@/components/okr/OkrHelpTooltip.vue';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';
import { formatByUnit, formatPp } from '@/lib/okrFormat';

defineProps<{ keyResults: any[]; lifecycle: string; canUpdate: boolean }>();
const emit = defineEmits<{ edit: [kr: any]; remove: [kr: any] }>();

/** Explicación de la calidad de la fuente del último dato (source_quality del snapshot). */
const SOURCE: Record<string, string> = {
    exact: 'Colocación semanal real cargada en el OKR.',
    monthly_proxy:
        'Total MENSUAL de Reportería (el sistema no tiene dato semanal para este KPI): no cambia entre semanas del mismo mes y no se proyecta.',
    last_available:
        'Reportería aún no cierra el mes de esta semana: se muestra el último mes disponible (no sirve para evaluar incumplimiento).',
    missing:
        'Falta el archivo de alguna semana: no se calcula el acumulado ni se finge un cero.',
    manual_checkin: 'Capturado en el check-in semanal.',
};

/**
 * Último snapshot semanal del KR.
 * @param kr resultado clave.
 * @returns el snapshot más reciente o null.
 */
function latest(kr: any): any {
    const s = kr.snapshots ?? [];

    return s.length ? s[s.length - 1] : null;
}

/**
 * Frase sencilla de cómo va el KR frente a lo esperado a la fecha.
 * @param kr resultado clave.
 */
function explain(kr: any): string {
    if (kr.current_value === null) {
        return 'Sin datos todavía para esta semana.';
    }

    const dev = Number(kr.deviation_pp ?? 0);

    return dev >= 0
        ? `Va ${dev.toFixed(1)} pp por encima de lo esperado a la fecha.`
        : `Va ${Math.abs(dev).toFixed(1)} pp por debajo de lo esperado a la fecha.`;
}
</script>

<template>
    <div class="app-table-content">
        <table class="app-table min-w-[1000px] text-[13px]">
            <thead>
                <tr>
                    <th>KPI</th>
                    <th class="text-right">
                        <span class="inline-flex items-center justify-end gap-1"
                            >Línea base<OkrHelpTooltip
                                text="Es el valor inicial que se conservará al activar este objetivo. A partir de ahí se mide todo el avance."
                        /></span>
                    </th>
                    <th class="text-right">Meta</th>
                    <th class="text-right">Actual</th>
                    <th class="text-right">
                        <span class="inline-flex items-center justify-end gap-1"
                            >Esperado a la fecha<OkrHelpTooltip
                                text="Muestra cuánto deberías haber avanzado hasta hoy de acuerdo con tu meta y el plazo del objetivo."
                        /></span>
                    </th>
                    <th class="text-right">
                        <span class="inline-flex items-center justify-end gap-1"
                            >Desviación<OkrHelpTooltip
                                text="Es la diferencia entre tu progreso real y el esperado a la fecha. Positiva = vas adelantado; negativa = vas atrasado."
                        /></span>
                    </th>
                    <th>
                        <span class="inline-flex items-center gap-1"
                            >Cumplimiento<OkrHelpTooltip
                                text="Qué porcentaje de la meta ya alcanzaste, comparado contra tu línea base."
                        /></span>
                    </th>
                    <th class="text-right">
                        <span class="inline-flex items-center justify-end gap-1"
                            >Proyección<OkrHelpTooltip
                                text="Con el ritmo de las últimas semanas, dónde terminarías al final del plazo si todo sigue igual."
                        /></span>
                    </th>
                    <th>
                        <span class="inline-flex items-center gap-1"
                            >Semáforo<OkrHelpTooltip
                                text="Indica visualmente si estás cumpliendo la meta: verde vas bien, amarillo alerta, rojo necesitas corregir."
                        /></span>
                    </th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="kr in keyResults" :key="kr.id" class="align-top">
                    <td class="max-w-[240px] py-3">
                        <p class="font-medium text-foreground">
                            {{ kr.kpi.name }}
                            <span class="font-normal text-muted-foreground"
                                >· {{ kr.weight }}%</span
                            >
                        </p>
                        <p class="truncate text-xs text-muted-foreground">
                            {{ kr.description }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ explain(kr) }}
                        </p>
                    </td>
                    <td class="py-3 text-right whitespace-nowrap">
                        {{ formatByUnit(kr.baseline_value, kr.kpi.unit) }}
                    </td>
                    <td
                        class="py-3 text-right font-medium whitespace-nowrap text-primary"
                    >
                        {{ formatByUnit(kr.target_value, kr.kpi.unit) }}
                    </td>
                    <td class="py-3 text-right font-medium whitespace-nowrap">
                        <span class="inline-flex items-center gap-1"
                            >{{ formatByUnit(kr.current_value, kr.kpi.unit)
                            }}<OkrHelpTooltip
                                v-if="SOURCE[latest(kr)?.source_quality ?? '']"
                                :text="
                                    SOURCE[latest(kr)?.source_quality ?? '']
                                "
                        /></span>
                    </td>
                    <td
                        class="py-3 text-right whitespace-nowrap text-muted-foreground"
                    >
                        {{ formatByUnit(kr.expected_value, kr.kpi.unit) }}
                    </td>
                    <td
                        class="py-3 text-right font-medium whitespace-nowrap"
                        :class="
                            (kr.deviation_pp ?? 0) < 0
                                ? 'text-danger'
                                : 'text-success'
                        "
                    >
                        <span class="inline-flex items-center gap-1"
                            ><component
                                :is="
                                    (kr.deviation_pp ?? 0) >= 0
                                        ? TrendingUp
                                        : TrendingDown
                                "
                                class="size-3.5"
                            />{{ formatPp(kr.deviation_pp) }}</span
                        >
                    </td>
                    <td class="w-44 py-3">
                        <div class="flex items-center gap-2">
                            <div
                                class="relative h-1.5 flex-1 overflow-hidden rounded-full bg-muted"
                            >
                                <div
                                    class="absolute inset-y-0 left-0 rounded-full bg-primary"
                                    :style="{
                                        width: `${Math.max(0, Math.min(100, kr.actual_progress_percentage ?? 0))}%`,
                                    }"
                                />
                                <div
                                    v-if="
                                        kr.expected_progress_percentage !== null
                                    "
                                    class="absolute inset-y-0 w-0.5 bg-foreground/60"
                                    :style="{
                                        left: `${Math.max(0, Math.min(100, kr.expected_progress_percentage))}%`,
                                    }"
                                    title="Esperado a la fecha"
                                />
                            </div>
                            <span class="w-12 text-right font-medium">{{
                                kr.actual_progress_percentage === null
                                    ? '—'
                                    : `${kr.actual_progress_percentage}%`
                            }}</span>
                        </div>
                    </td>
                    <td class="py-3 text-right whitespace-nowrap">
                        <span
                            v-if="kr.projected_value === null"
                            class="inline-flex items-center gap-1 text-xs text-muted-foreground"
                            ><Info class="size-3" /> Sin datos suficientes</span
                        >
                        <span v-else>{{
                            formatByUnit(kr.projected_value, kr.kpi.unit)
                        }}</span>
                    </td>
                    <td class="py-3">
                        <OkrStatusBadge
                            v-if="kr.health_status"
                            kind="health"
                            :value="kr.health_status"
                        /><span v-else class="text-muted-foreground">—</span>
                    </td>
                    <td class="py-2 text-right">
                        <button
                            v-if="lifecycle === 'active' && canUpdate"
                            type="button"
                            class="inline-flex h-8 items-center gap-1 rounded-md px-2 text-xs font-medium text-primary transition-colors duration-150 hover:bg-hover"
                            @click="emit('edit', kr)"
                        >
                            <PencilLine class="size-3.5" /> Editar
                        </button>
                        <button
                            v-if="lifecycle === 'draft' && canUpdate"
                            type="button"
                            class="inline-flex h-8 items-center gap-1 rounded-md px-2 text-xs font-medium text-danger transition-colors duration-150 hover:bg-danger-soft"
                            @click="emit('remove', kr)"
                        >
                            <Trash2 class="size-3.5" /> Quitar
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
