<script setup lang="ts">
/**
 * Vista de un periodo automático (bimestre, trimestre, semestre, año) en Histórico general.
 * Sustituye al stepper: muestra cabecera informativa, meses operativos componentes con su
 * estado de reporte, el estado de la consolidación (en cola, en proceso, error, cancelada),
 * enlaces de descarga Excel/PDF (GET /reportes-mensuales/{periodo}/radiografia.xlsx|pdf)
 * y el botón para consolidar.
 * Props: `period` (periodo derivado). Emits: `generate` (el padre encola la generación).
 */
import {
    Ban,
    CalendarDays,
    FileSpreadsheet,
    FileText,
    Info,
    Layers,
    LoaderCircle,
    Play,
    XCircle,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import StatusBadge from './StatusBadge.vue';

/** Props: periodo derivado con campos de componentes y del run de radiografía. */
const props = defineProps<{ period: any }>();
/** `generate`: solicitar la consolidación del periodo. */
const emit = defineEmits<{ (e: 'generate'): void }>();

/** El reporte consolidado ya existe. */
const isConsolidated = computed(() => !!props.period?.radiography_ready);
/** La consolidación está en cola o ejecutándose. */
const isRunning = computed(() =>
    ['queued', 'running'].includes(props.period?.radiography_run_status ?? ''),
);
/** La consolidación está en cola (aún no inicia). */
const isQueued = computed(
    () => props.period?.radiography_run_status === 'queued',
);
/** El último run de consolidación falló. */
const isFailed = computed(
    () => props.period?.radiography_run_status === 'failed',
);
/** El último run de consolidación fue cancelado. */
const isCancelled = computed(
    () => props.period?.radiography_run_status === 'cancelled',
);
/** Se puede consolidar: el backend lo permite y no hay un run activo. */
const canConsolidate = computed(
    () => !!props.period?.can_generate_automatic && !isRunning.value,
);
/** Esperando meses: no consolidado, no consolidable y sin run activo, fallido ni cancelado. */
const isWaiting = computed(
    () =>
        !isConsolidated.value &&
        !canConsolidate.value &&
        !isRunning.value &&
        !isFailed.value &&
        !isCancelled.value,
);

/** Estado general para StatusBadge: consolidated, ready_to_consolidate o waiting. */
const overallStatus = computed(() => {
    if (isConsolidated.value) {
        return 'consolidated';
    }

    if (canConsolidate.value || isRunning.value) {
        return 'ready_to_consolidate';
    }

    return 'waiting';
});

/** Etiqueta en español de `overallStatus`. */
const overallStatusLabel = computed(
    () =>
        ({
            consolidated: 'Consolidado',
            ready_to_consolidate: 'Listo para consolidar',
            waiting: 'Esperando meses',
        })[overallStatus.value],
);

/** Nombre en español de cada tipo de periodo derivado. */
const typeLabels: Record<string, string> = {
    bimonthly: 'Bimestre',
    quarterly: 'Trimestre',
    semiannual: 'Semestre',
    annual: 'Año',
};
/** Nombre del tipo del periodo actual («Periodo compuesto» si es desconocido). */
const typeLabel = computed(
    () => typeLabels[props.period?.type ?? ''] ?? 'Periodo compuesto',
);

/** Número de meses operativos que componen cada tipo de periodo. */
const requiredCounts: Record<string, number> = {
    bimonthly: 2,
    quarterly: 3,
    semiannual: 6,
    annual: 12,
};
/** Meses requeridos por el periodo actual (0 si el tipo es desconocido). */
const requiredCount = computed(
    () => requiredCounts[props.period?.type ?? ''] ?? 0,
);

/** URL de descarga del Excel consolidado. */
const excelUrl = computed(
    () => `/reportes-mensuales/${props.period?.id}/radiografia.xlsx`,
);
/** URL de descarga del PDF consolidado. */
const pdfUrl = computed(
    () => `/reportes-mensuales/${props.period?.id}/radiografia.pdf`,
);

/** Mensaje público del run de consolidación. */
const runLog = computed(() => props.period?.radiography_run_log ?? null);
/** Error del último run de consolidación (si lo hay). */
const runError = computed(() => props.period?.radiography_run_error ?? null);
</script>

<template>
    <div class="space-y-6">
        <!-- ── Cabecera informativa + meses componentes ── -->
        <section class="app-section overflow-hidden">
            <div
                class="flex flex-col gap-3 p-5 sm:flex-row sm:items-start sm:justify-between sm:gap-6"
            >
                <div class="flex min-w-0 items-start gap-3">
                    <span
                        class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-info-soft text-info"
                        aria-hidden="true"
                    >
                        <Layers class="size-5" />
                    </span>
                    <div class="min-w-0">
                        <div
                            class="flex items-center gap-1.5 text-xs text-muted-foreground"
                        >
                            {{ typeLabel }} automático
                            <Tooltip>
                                <TooltipTrigger as-child>
                                    <button
                                        type="button"
                                        class="rounded-sm text-muted-foreground transition-colors hover:text-foreground"
                                        aria-label="Qué es un periodo automático"
                                    >
                                        <Info
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </TooltipTrigger>
                                <TooltipContent class="max-w-72">
                                    Bimestres, trimestres, semestres y años se
                                    generan automáticamente a partir de meses
                                    operativos. No aceptan carga directa de
                                    archivos.
                                </TooltipContent>
                            </Tooltip>
                        </div>
                        <h2
                            class="mt-0.5 text-sm font-semibold text-foreground"
                        >
                            {{ period.label }}
                        </h2>
                        <p
                            v-if="period.start_date"
                            class="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground tabular-nums"
                        >
                            <CalendarDays
                                class="size-3.5 shrink-0"
                                aria-hidden="true"
                            />
                            {{ period.start_date }} → {{ period.end_date }}
                        </p>
                    </div>
                </div>
                <StatusBadge
                    class="shrink-0"
                    :status="overallStatus"
                    :label="overallStatusLabel"
                />
            </div>

            <!-- Meses operativos componentes -->
            <div
                class="flex flex-col gap-1 border-t border-border px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
            >
                <div class="min-w-0">
                    <h3 class="app-section-title">
                        Meses operativos componentes
                    </h3>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Se requieren {{ requiredCount }} reporte(s) mensual(es)
                        generados para consolidar este
                        {{ typeLabel.toLowerCase() }}.
                        <Tooltip>
                            <TooltipTrigger as-child>
                                <button
                                    type="button"
                                    class="ml-0.5 inline-flex rounded-sm align-middle text-muted-foreground transition-colors hover:text-foreground"
                                    aria-label="De dónde salen los datos"
                                >
                                    <Info class="size-3" aria-hidden="true" />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent class="max-w-64">
                                Las fuentes se cargan en los meses operativos.
                                Este periodo usa los datos ya procesados de sus
                                componentes.
                            </TooltipContent>
                        </Tooltip>
                    </p>
                </div>
                <span
                    class="shrink-0 text-xs text-muted-foreground tabular-nums"
                >
                    {{
                        (period.automatic_components ?? []).filter(
                            (c: any) => c.has_report,
                        ).length
                    }}/{{ period.automatic_components?.length ?? 0 }} listos
                </span>
            </div>

            <!-- Sin componentes configurados -->
            <div
                v-if="!period.automatic_components?.length"
                class="border-t border-border p-5"
            >
                <div class="app-banner app-banner-warning">
                    <Info aria-hidden="true" />
                    <div>
                        <p class="font-medium">
                            Sin meses operativos configurados
                        </p>
                        <p class="text-muted-foreground">
                            Configura los meses que componen este periodo en la
                            sección de Periodos.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Meses componentes: una tarjeta por mes, color = estado -->
            <ul
                v-else
                class="app-stagger grid gap-2.5 border-t border-border p-4 min-[520px]:grid-cols-2 sm:p-5 lg:grid-cols-3"
            >
                <li
                    v-for="comp in period.automatic_components"
                    :key="comp.id"
                    class="flex min-w-0 items-center gap-3 rounded-xl border border-border bg-card p-3"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg"
                        :class="
                            comp.has_report
                                ? 'bg-success-soft text-success'
                                : comp.report_status === 'database_updated'
                                  ? 'bg-info-soft text-info'
                                  : 'bg-muted text-muted-foreground'
                        "
                        aria-hidden="true"
                    >
                        <CalendarDays class="size-[18px]" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p
                            class="truncate text-sm font-medium text-foreground"
                            :title="comp.label"
                        >
                            {{ comp.label }}
                        </p>
                        <StatusBadge
                            class="mt-0.5"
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
                    </div>
                </li>
            </ul>

            <!-- Faltan meses -->
            <div
                v-if="period.missing_component_months?.length"
                class="border-t border-border p-5"
            >
                <div class="app-banner app-banner-warning">
                    <Info aria-hidden="true" />
                    <div>
                        <p class="font-medium">
                            No se puede generar este
                            {{ typeLabel.toLowerCase() }} todavía.
                        </p>
                        <p class="text-muted-foreground">
                            Primero debes generar los reportes mensuales de:
                            <strong class="font-medium text-foreground">{{
                                period.missing_component_months.join(', ')
                            }}</strong
                            >.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Todos listos -->
            <div
                v-else-if="
                    period.automatic_components?.length && !isConsolidated
                "
                class="border-t border-border p-5"
            >
                <div class="app-banner app-banner-info">
                    <Info aria-hidden="true" />
                    <div>
                        <p class="font-medium">
                            Todos los meses componentes tienen reporte generado.
                        </p>
                        <p class="text-muted-foreground">
                            Listo para consolidarse con los datos de sus meses.
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- ── Generación / Estado ── -->
        <section class="app-section">
            <div
                class="flex items-center gap-1.5 border-b border-border px-5 py-3.5"
            >
                <h3 class="app-section-title">
                    <template v-if="isConsolidated"
                        >Reporte consolidado</template
                    >
                    <template v-else>Generar reporte consolidado</template>
                </h3>
                <Tooltip>
                    <TooltipTrigger as-child>
                        <button
                            type="button"
                            class="rounded-sm text-muted-foreground transition-colors hover:text-foreground"
                            aria-label="Cómo se genera el consolidado"
                        >
                            <Info class="size-3.5" aria-hidden="true" />
                        </button>
                    </TooltipTrigger>
                    <TooltipContent class="max-w-72">
                        <template v-if="!canConsolidate && !isConsolidated"
                            >Primero genera los reportes de todos los meses que
                            componen este periodo.</template
                        >
                        <template v-else
                            >El reporte consolidado agrega los resultados de
                            todos los meses operativos. No requiere subir
                            archivos nuevos.</template
                        >
                    </TooltipContent>
                </Tooltip>
            </div>

            <div class="space-y-4 p-5">
                <!-- Estado de generación activa -->
                <div
                    v-if="isRunning"
                    class="app-banner app-banner-info"
                    role="status"
                >
                    <LoaderCircle class="animate-spin" aria-hidden="true" />
                    <div class="min-w-0">
                        <p class="font-medium">
                            {{
                                isQueued
                                    ? 'En cola — esperando worker'
                                    : 'Generando consolidado…'
                            }}
                        </p>
                        <p
                            v-if="runLog"
                            class="truncate text-xs text-muted-foreground"
                            :title="runLog"
                        >
                            {{ runLog }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Puedes cerrar esta ventana. Recibirás un correo
                            cuando el reporte esté listo.
                        </p>
                    </div>
                </div>

                <!-- Error — solo si el periodo NO quedó consolidado. Un run puede marcar 'failed'
                     en un paso posterior (ej. resolver de gastos) mientras el consolidado en sí ya
                     se generó correctamente (isConsolidated=true); en ese caso no es un error real
                     para el usuario, el Excel/PDF de abajo ya está disponible y correcto. -->
                <div
                    v-if="isFailed && runError && !isConsolidated"
                    class="app-banner app-banner-danger"
                    role="alert"
                >
                    <XCircle aria-hidden="true" />
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">La generación falló</p>
                        <p
                            class="mt-1.5 rounded-md bg-card px-3 py-2 font-mono text-xs leading-5 break-all text-muted-foreground"
                        >
                            {{ runError }}
                        </p>
                    </div>
                </div>

                <!-- Cancelado -->
                <div
                    v-if="isCancelled"
                    class="app-banner border-border bg-muted text-foreground"
                >
                    <Ban class="text-muted-foreground" aria-hidden="true" />
                    <div>
                        <p class="font-medium">Generación cancelada</p>
                        <p class="text-xs text-muted-foreground">
                            Puedes reiniciarla cuando estés listo.
                        </p>
                    </div>
                </div>

                <!-- Descarga (cuando está consolidado) + botón principal -->
                <div
                    class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center"
                >
                    <template v-if="isConsolidated">
                        <Button as="a" :href="excelUrl">
                            <FileSpreadsheet aria-hidden="true" />Descargar
                            Excel
                        </Button>
                        <Button as="a" :href="pdfUrl" variant="outline">
                            <FileText aria-hidden="true" />Descargar PDF
                        </Button>
                    </template>

                    <Button
                        v-if="!isRunning"
                        :variant="isConsolidated ? 'outline' : 'default'"
                        :class="isConsolidated ? 'sm:ml-auto' : 'sm:min-w-56'"
                        :disabled="
                            !canConsolidate &&
                            !isFailed &&
                            !isCancelled &&
                            !isConsolidated
                        "
                        @click="emit('generate')"
                    >
                        <Play aria-hidden="true" />
                        <span v-if="isConsolidated">Regenerar consolidado</span>
                        <span v-else-if="isFailed || isCancelled"
                            >Reintentar generación</span
                        >
                        <span v-else-if="canConsolidate"
                            >Generar consolidado</span
                        >
                        <span v-else>Esperando reportes mensuales</span>
                    </Button>
                </div>

                <p
                    v-if="isWaiting && !period.automatic_components?.length"
                    class="app-help"
                >
                    Configura los meses operativos en la sección de Periodos
                    para habilitar la consolidación.
                </p>
                <p v-else-if="isWaiting" class="app-help">
                    Genera los reportes mensuales faltantes para habilitar este
                    botón.
                </p>
            </div>
        </section>
    </div>
</template>
