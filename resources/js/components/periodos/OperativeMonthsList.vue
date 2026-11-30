<script setup lang="ts">
/**
 * OperativeMonthsList — línea de tiempo de los meses operativos (P13 … P01).
 *
 * Cada mes muestra: código P (nodo de la línea, con el color de su estado),
 * nombre corto renombrable, rango compacto, barra con sus semanas, avance de
 * archivos, estado con icono, pendientes de cierre como chips con número y el
 * acceso a «Revisar gastos». El detalle de semanas se despliega a demanda.
 *
 * Se usa en pages/Periodos/Index. Las acciones (renombrar / eliminar) se
 * emiten: la página las resuelve con `usePeriodosIndex` (piden confirmación).
 *
 * Props:
 * - periods: meses operativos del listado filtrado.
 * - canReviewExpenses: el usuario tiene el módulo «carga» (enlace «Revisar gastos»).
 *
 * Emits:
 * - rename: cambiar el nombre visible del periodo.
 * - destroy: eliminar el mes operativo (sus semanas vuelven a quedar libres).
 */
import { Link } from '@inertiajs/vue3';
import { ArrowRight, ChevronDown, Pencil, Trash2 } from 'lucide-vue-next';
import { ref } from 'vue';
import {
    formatCompactRange,
    formatDayMonth,
    getOperativeCode,
    getShortName,
    getStatusVariant,
    toIssueChip,
} from '@/components/periodos/periodFormat';
import type { PeriodRow } from '@/components/periodos/periodFormat';
import PeriodProgress from '@/components/periodos/PeriodProgress.vue';
import PeriodStatusBadge from '@/components/periodos/PeriodStatusBadge.vue';
import { Button } from '@/components/ui/button';

defineProps<{
    periods: PeriodRow[];
    canReviewExpenses: boolean;
}>();

defineEmits<{
    rename: [period: PeriodRow];
    destroy: [period: PeriodRow];
}>();

/** Meses con el detalle de semanas abierto (id → abierto). */
const expanded = ref<Record<number, boolean>>({});

/** Color del nodo de la línea de tiempo según el estado del mes. */
const nodeClass = {
    success: 'border-primary/25 bg-selected text-primary',
    warning: 'border-warning-border bg-warning-soft text-warning',
    muted: 'border-border bg-muted text-muted-foreground',
} as const;

/**
 * `true` si el mes tiene pendientes que impiden cerrarlo.
 *
 * @param period Mes operativo.
 */
function hasIssues(period: PeriodRow) {
    return (
        !period.is_closed &&
        period.can_close === false &&
        Boolean(period.close_issues_count)
    );
}

/**
 * Pendientes que el backend no detalló en la vista previa.
 *
 * @param period Mes operativo.
 */
function hiddenIssues(period: PeriodRow) {
    return Math.max(
        0,
        Number(period.close_issues_count ?? 0) -
            (period.close_issues_preview?.length ?? 0),
    );
}
</script>

<template>
    <ol class="app-stagger px-4 py-2 sm:px-5" style="--stagger-offset: 120ms">
        <li
            v-for="(period, index) in periods"
            :key="period.id"
            class="grid grid-cols-[2.75rem_minmax(0,1fr)] gap-x-3 sm:gap-x-4"
        >
            <!-- Nodo de la línea de tiempo: código P con el color del estado -->
            <div class="flex flex-col items-center pt-3.5">
                <span
                    class="grid h-8 w-11 shrink-0 place-items-center rounded-md border text-xs font-semibold tabular-nums"
                    :class="nodeClass[getStatusVariant(period)]"
                    :title="period.system_label ?? period.label"
                >
                    {{ getOperativeCode(period.month) || '—' }}
                </span>
                <span
                    v-if="index < periods.length - 1"
                    class="mt-1.5 w-px flex-1 bg-border"
                    aria-hidden="true"
                />
            </div>

            <div
                class="min-w-0 py-3.5"
                :class="
                    index < periods.length - 1 ? 'border-b border-border' : ''
                "
            >
                <!-- Nombre, rango, estado y acciones -->
                <div class="flex flex-wrap items-start gap-x-3 gap-y-1.5">
                    <div class="min-w-0 flex-1">
                        <div class="flex min-w-0 items-center gap-0.5">
                            <h3
                                class="truncate text-sm font-semibold text-foreground"
                                :title="period.label"
                            >
                                {{ getShortName(period.label) }}
                            </h3>
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="size-7 shrink-0 text-muted-foreground"
                                :aria-label="`Cambiar el nombre de ${period.label}`"
                                title="Cambiar nombre"
                                @click="$emit('rename', period)"
                            >
                                <Pencil class="size-3.5" aria-hidden="true" />
                            </Button>
                        </div>
                        <p class="text-xs text-muted-foreground tabular-nums">
                            {{
                                formatCompactRange(
                                    period.start_date,
                                    period.end_date,
                                )
                            }}
                            <template v-if="period.custom_name">
                                · Sistema: {{ period.system_label }}
                            </template>
                        </p>
                        <PeriodStatusBadge
                            :period="period"
                            class="mt-1.5 sm:hidden"
                        />
                    </div>

                    <div class="flex shrink-0 items-center gap-1">
                        <PeriodStatusBadge
                            :period="period"
                            class="hidden sm:inline-flex"
                        />
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="size-8 text-muted-foreground hover:bg-danger-soft hover:text-danger"
                            :aria-label="`Eliminar el mes operativo ${period.label}`"
                            title="Eliminar mes (sus semanas quedan libres)"
                            @click="$emit('destroy', period)"
                        >
                            <Trash2 class="size-4" aria-hidden="true" />
                        </Button>
                    </div>
                </div>

                <!-- Semanas como mini barra + avance de archivos -->
                <div
                    v-if="
                        period.component_weeks?.length ||
                        period.required_sources_count
                    "
                    class="mt-2.5 flex flex-wrap items-center gap-x-4 gap-y-2"
                >
                    <div
                        v-if="period.component_weeks?.length"
                        class="flex w-full max-w-sm min-w-0 items-center gap-2 sm:w-auto sm:flex-1"
                    >
                        <div
                            class="flex min-w-0 flex-1 gap-0.5"
                            :aria-label="`${period.component_weeks.length} semanas`"
                        >
                            <span
                                v-for="w in period.component_weeks"
                                :key="w.id"
                                class="grid h-6 min-w-0 flex-1 place-items-center rounded-sm text-[11px] font-medium tabular-nums first:rounded-l-md last:rounded-r-md"
                                :class="
                                    period.is_closed
                                        ? 'bg-muted text-muted-foreground'
                                        : 'bg-selected text-primary'
                                "
                                :title="`Semana ${w.sequence}: ${formatDayMonth(w.start_date)} – ${formatDayMonth(w.end_date)}`"
                            >
                                S{{ w.sequence }}
                            </span>
                        </div>
                        <Button
                            variant="ghost"
                            size="sm"
                            class="h-7 shrink-0 gap-1 px-2 text-xs text-muted-foreground"
                            :aria-expanded="Boolean(expanded[period.id])"
                            :aria-controls="`semanas-${period.id}`"
                            @click="expanded[period.id] = !expanded[period.id]"
                        >
                            {{ period.component_weeks.length }} semanas
                            <ChevronDown
                                class="size-3.5 transition-transform duration-200 ease-out"
                                :class="expanded[period.id] ? 'rotate-180' : ''"
                                aria-hidden="true"
                            />
                        </Button>
                    </div>

                    <PeriodProgress :period="period" />
                </div>

                <!-- Detalle de semanas (desplegable) -->
                <Transition
                    enter-active-class="transition-[opacity,transform] duration-200 ease-out motion-reduce:transition-none"
                    enter-from-class="opacity-0 -translate-y-1"
                    leave-active-class="transition-opacity duration-100 ease-out"
                    leave-to-class="opacity-0"
                >
                    <ul
                        v-if="
                            expanded[period.id] &&
                            period.component_weeks?.length
                        "
                        :id="`semanas-${period.id}`"
                        class="mt-2 grid max-w-xl gap-x-6 gap-y-1 text-xs sm:grid-cols-2"
                    >
                        <li
                            v-for="w in period.component_weeks"
                            :key="w.id"
                            class="flex justify-between gap-3 border-b border-dashed border-border py-1"
                        >
                            <span class="font-medium text-foreground"
                                >Semana {{ w.sequence }}</span
                            >
                            <span class="text-muted-foreground tabular-nums">
                                {{
                                    formatCompactRange(w.start_date, w.end_date)
                                }}
                            </span>
                        </li>
                    </ul>
                </Transition>

                <!-- Pendientes de cierre: chips con número + Revisar gastos -->
                <div
                    v-if="hasIssues(period)"
                    class="mt-3 flex flex-wrap items-center gap-1.5"
                >
                    <span
                        v-for="issue in (period.close_issues_preview ?? []).map(
                            toIssueChip,
                        )"
                        :key="issue.full"
                        class="inline-flex items-center gap-1 rounded-sm border border-warning-border bg-warning-soft px-1.5 py-0.5 text-xs text-warning"
                        :title="issue.full"
                    >
                        <strong
                            v-if="issue.count"
                            class="font-semibold tabular-nums"
                            >{{ issue.count }}</strong
                        >
                        {{ issue.text }}
                    </span>
                    <span
                        v-if="hiddenIssues(period)"
                        class="inline-flex items-center rounded-sm border border-warning-border bg-warning-soft px-1.5 py-0.5 text-xs text-warning tabular-nums"
                    >
                        +{{ hiddenIssues(period) }} más
                    </span>
                    <Link
                        v-if="canReviewExpenses"
                        :href="`/historico-general?periodo=${period.id}&paso=gastos`"
                        class="group/link ml-auto inline-flex items-center gap-1 rounded-sm px-1 py-0.5 text-xs font-semibold text-primary hover:underline"
                    >
                        Revisar gastos
                        <ArrowRight
                            class="size-3.5 transition-transform duration-150 ease-out group-hover/link:translate-x-0.5 motion-reduce:transition-none"
                            aria-hidden="true"
                        />
                    </Link>
                </div>
            </div>
        </li>
    </ol>
</template>
