<script setup lang="ts">
/**
 * OperativeMonthsList — bloque «Periodos mensuales operativos» del listado de
 * Periodos: una fila por mes operativo con nombre (renombrable), semanas que lo
 * forman, rango, avance de archivos, estado, pendientes de cierre y eliminar.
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
import { ChevronRight, Info, Pencil, Trash2 } from 'lucide-vue-next';
import {
    formatShortDate,
    getStatusLabel,
    getStatusVariant,
} from '@/components/periodos/periodFormat';
import type { PeriodRow } from '@/components/periodos/periodFormat';
import PeriodProgress from '@/components/periodos/PeriodProgress.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

defineProps<{
    periods: PeriodRow[];
    canReviewExpenses: boolean;
}>();

defineEmits<{
    rename: [period: PeriodRow];
    destroy: [period: PeriodRow];
}>();
</script>

<template>
    <ul class="divide-y divide-border">
        <li v-for="period in periods" :key="period.id" class="px-5 py-4">
            <div
                class="grid gap-3 md:grid-cols-[minmax(0,1.3fr)_minmax(0,1.2fr)_minmax(0,0.8fr)_auto] md:items-start md:gap-6"
            >
                <!-- Nombre (renombrable) -->
                <div class="min-w-0">
                    <div class="flex items-start gap-1">
                        <p
                            class="min-w-0 pt-1 text-sm font-semibold text-pretty text-foreground"
                            :title="period.label"
                        >
                            {{ period.label }}
                        </p>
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
                    <p
                        v-if="period.custom_name"
                        class="text-xs text-muted-foreground"
                    >
                        Nombre del sistema: {{ period.system_label }}
                    </p>
                </div>

                <!-- Semanas y rango -->
                <div class="min-w-0 text-sm">
                    <p
                        v-if="period.component_weeks?.length"
                        class="text-foreground"
                    >
                        Semana {{ period.component_weeks[0].sequence }} a Semana
                        {{
                            period.component_weeks[
                                period.component_weeks.length - 1
                            ].sequence
                        }}
                        <span class="text-muted-foreground"
                            >·
                            {{ period.component_weeks.length }} semana(s)</span
                        >
                    </p>
                    <p class="text-xs text-muted-foreground tabular-nums">
                        {{ formatShortDate(period.start_date) }} al
                        {{ formatShortDate(period.end_date) }}
                    </p>
                    <details
                        v-if="period.component_weeks?.length"
                        class="group mt-1"
                    >
                        <summary
                            class="inline-flex cursor-pointer list-none items-center gap-1 rounded-sm text-xs font-medium text-muted-foreground transition-colors hover:text-foreground [&::-webkit-details-marker]:hidden"
                        >
                            <ChevronRight
                                class="size-3.5 transition-transform duration-150 group-open:rotate-90"
                                aria-hidden="true"
                            />
                            Semanas incluidas
                        </summary>
                        <ul class="mt-1.5 space-y-1 pl-4.5 text-xs">
                            <li
                                v-for="w in period.component_weeks"
                                :key="w.id"
                                class="flex flex-wrap gap-x-2"
                            >
                                <span class="font-medium text-foreground"
                                    >Semana {{ w.sequence }}</span
                                >
                                <span class="text-muted-foreground tabular-nums"
                                    >{{ formatShortDate(w.start_date) }} al
                                    {{ formatShortDate(w.end_date) }}</span
                                >
                            </li>
                        </ul>
                    </details>
                </div>

                <!-- Disponibilidad de datos del mes -->
                <div class="min-w-0">
                    <template v-if="period.required_sources_count">
                        <p class="mb-1.5 text-xs font-medium text-foreground">
                            Archivos cargados
                        </p>
                        <PeriodProgress :period="period" />
                    </template>
                </div>

                <!-- Estado y eliminar (pide confirmación) -->
                <div class="flex items-center gap-2 md:justify-end">
                    <Badge :variant="getStatusVariant(period)">
                        {{ getStatusLabel(period) }}
                    </Badge>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="ml-auto text-danger hover:bg-danger-soft hover:text-danger md:ml-0"
                        :aria-label="`Eliminar el mes operativo ${period.label}`"
                        title="Las semanas no se borran: vuelven a quedar libres."
                        @click="$emit('destroy', period)"
                    >
                        <Trash2 class="size-3.5" aria-hidden="true" />
                        Eliminar
                    </Button>
                </div>
            </div>

            <!-- Pendientes de cierre: aviso compacto con acceso a Revisar gastos -->
            <div
                v-if="
                    !period.is_closed &&
                    period.can_close === false &&
                    period.close_issues_count
                "
                class="app-banner app-banner-warning mt-3 py-2.5 text-xs"
            >
                <Info aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <div
                        class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                    >
                        <p class="font-semibold">
                            {{ period.close_issues_count }}
                            pendiente(s) por revisar
                        </p>
                        <Link
                            v-if="canReviewExpenses"
                            :href="`/historico-general?periodo=${period.id}&paso=gastos`"
                            class="inline-flex items-center gap-1 rounded-sm font-semibold text-primary hover:underline"
                        >
                            Revisar gastos
                            <ChevronRight class="size-3.5" aria-hidden="true" />
                        </Link>
                    </div>
                    <ul
                        v-if="period.close_issues_preview?.length"
                        class="mt-1 list-disc pl-4 text-muted-foreground"
                    >
                        <li
                            v-for="issue in period.close_issues_preview"
                            :key="issue"
                        >
                            {{ issue }}
                        </li>
                    </ul>
                </div>
            </div>
        </li>
    </ul>
</template>
