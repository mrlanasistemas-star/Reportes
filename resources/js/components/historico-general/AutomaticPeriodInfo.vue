<script setup lang="ts">
/**
 * Aviso para periodos automáticos (bimestre, trimestre, semestre, año): explica que no
 * reciben archivos, muestra el estado de consolidación, los meses componentes con su
 * estado de reporte, los meses faltantes o los motivos de bloqueo. Solo lectura, sin emits.
 */
import { Info, LockKeyhole } from 'lucide-vue-next';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import StatusBadge from './StatusBadge.vue';

/** Props: `period` periodo derivado (radiography_ready, can_generate_automatic, automatic_components, component_labels, missing_component_months, blocking_reasons). */
defineProps<{ period: any }>();
</script>

<template>
    <section class="app-section overflow-hidden">
        <div
            class="flex flex-col gap-3 p-5 sm:flex-row sm:items-start sm:justify-between sm:gap-6"
        >
            <div class="min-w-0">
                <div
                    class="flex items-center gap-1.5 text-xs text-muted-foreground"
                >
                    Periodo automático
                    <Tooltip>
                        <TooltipTrigger as-child>
                            <button
                                type="button"
                                class="rounded-sm text-muted-foreground transition-colors hover:text-foreground"
                                aria-label="Qué es un periodo automático"
                            >
                                <Info class="size-3.5" aria-hidden="true" />
                            </button>
                        </TooltipTrigger>
                        <TooltipContent class="max-w-72">
                            Bimestres, trimestres, semestres y años se generan
                            automáticamente a partir de meses operativos. No
                            aceptan carga directa de archivos.
                        </TooltipContent>
                    </Tooltip>
                </div>
                <h3 class="app-section-title mt-0.5">
                    Este periodo no requiere carga directa de archivos
                </h3>
                <p
                    class="mt-1 max-w-3xl text-[13px] leading-relaxed text-muted-foreground"
                >
                    Se construye con la información procesada de sus meses
                    operativos. Primero carga y genera los reportes de los meses
                    que lo componen; después podrás consultar el reporte
                    consolidado de este periodo.
                </p>
            </div>
            <StatusBadge
                class="shrink-0"
                :status="
                    period.radiography_ready
                        ? 'consolidated'
                        : period.can_generate_automatic
                          ? 'ready_to_consolidate'
                          : 'waiting'
                "
                :label="
                    period.radiography_ready
                        ? 'Consolidado'
                        : period.can_generate_automatic
                          ? 'Listo para consolidar'
                          : 'Esperando meses'
                "
            />
        </div>

        <!-- Meses componentes -->
        <ul
            v-if="period.automatic_components?.length"
            class="divide-y divide-border border-t border-border"
        >
            <li
                v-for="comp in period.automatic_components"
                :key="comp.id"
                class="flex items-center justify-between gap-3 px-5 py-3"
            >
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-foreground">
                        {{ comp.label }}
                    </p>
                    <p class="text-xs text-muted-foreground">Mes operativo</p>
                </div>
                <StatusBadge
                    :status="
                        comp.has_report
                            ? 'generated'
                            : comp.report_status === 'database_updated'
                              ? 'ready'
                              : 'pending'
                    "
                    :label="
                        comp.has_report
                            ? 'Reporte generado'
                            : comp.report_status === 'database_updated'
                              ? 'BD cargada'
                              : 'Sin reporte'
                    "
                />
            </li>
        </ul>

        <!-- Fallback: sin datos de componentes -->
        <ul
            v-else-if="period.component_labels?.length"
            class="divide-y divide-border border-t border-border"
        >
            <li
                v-for="label in period.component_labels"
                :key="label"
                class="px-5 py-3"
            >
                <p class="text-sm font-medium text-foreground">{{ label }}</p>
                <p class="text-xs text-muted-foreground">Mes componente</p>
            </li>
        </ul>

        <!-- Meses faltantes o motivos de bloqueo -->
        <div
            v-if="period.missing_component_months?.length"
            class="border-t border-border p-5"
        >
            <div class="app-banner app-banner-warning">
                <LockKeyhole aria-hidden="true" />
                <div>
                    <p class="font-medium">Faltan reportes mensuales</p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        <li
                            v-for="m in period.missing_component_months"
                            :key="m"
                        >
                            {{ m }}
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div
            v-else-if="period.blocking_reasons?.length"
            class="border-t border-border p-5"
        >
            <div class="app-banner app-banner-warning">
                <LockKeyhole aria-hidden="true" />
                <div>
                    <p class="font-medium">Motivos de bloqueo</p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        <li
                            v-for="reason in period.blocking_reasons"
                            :key="reason"
                        >
                            {{ reason }}
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>
</template>
