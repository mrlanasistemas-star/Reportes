<script setup lang="ts">
/**
 * Etapa «Cargar registros» del flujo Histórico general. Muestra el estado del job que
 * carga las fuentes del periodo a la BD (en cola, en proceso con avance/fuente/archivo/filas,
 * fallido, cancelado, atascado u huérfano), las estadísticas posteriores (personas, registros,
 * sucursales, ubicaciones pendientes, incidencias) y las sucursales consideradas.
 * Hace su propio polling cada 3 s a GET /historico-general/{periodo}/actualizacion-bd/progreso
 * mientras el run está en cola/ejecución, más un contador de segundos local.
 * Props: `period`, `canUpdate`. Emits: `update`, `cancel`, `clear-stuck`, `refresh`,
 * `process-now`, `requeue` (las peticiones las hace la página).
 */
import {
    AlertTriangle,
    Ban,
    CheckCircle,
    Clock,
    DatabaseZap,
    FileSpreadsheet,
    LoaderCircle,
    RefreshCw,
    ShieldCheck,
    TriangleAlert,
    XCircle,
} from 'lucide-vue-next';
import { computed, ref, watch, onMounted, onUnmounted } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import SectionHeader from './SectionHeader.vue';
import StatusBadge from './StatusBadge.vue';

/** Props: periodo con campos database_update_* y si ya puede iniciarse la carga. */
const props = defineProps<{ period: any; canUpdate: boolean }>();
/**
 * Emits: `update` iniciar carga; `cancel` cancelar; `clear-stuck` limpiar estado atascado;
 * `refresh` recargar props de la página; `process-now` ejecutar sin worker; `requeue` reencolar job.
 */
const emit = defineEmits<{
    (e: 'update'): void;
    (e: 'cancel'): void;
    (e: 'clear-stuck'): void;
    (e: 'refresh'): void;
    (e: 'process-now'): void;
    (e: 'requeue'): void;
}>();

// Estado en vivo: se inicializa con las props de Inertia y lo actualiza el polling propio
const liveStatus = ref<string | null>(null);
const liveLog = ref<string | null>(null);
const liveError = ref<string | null>(null);
const liveQueuedAt = ref<string | null>(null);
const liveStartedAt = ref<string | null>(null);
const liveFinishedAt = ref<string | null>(null);
const liveElapsed = ref<number | null>(null);
const liveStuck = ref(false);
const liveMeta = ref<any>(null);
const liveOrphaned = ref(false);
const liveCanProcessNow = ref(false);

/** Copia el estado del run desde las props del periodo al estado en vivo. */
const syncFromProps = () => {
    liveStatus.value = props.period?.database_update_run_status ?? null;
    liveLog.value = props.period?.database_update_run_log ?? null;
    liveError.value = props.period?.database_update_run_error ?? null;
    liveQueuedAt.value = props.period?.database_update_run_queued_at ?? null;
    liveStartedAt.value = props.period?.database_update_run_started_at ?? null;
    liveFinishedAt.value =
        props.period?.database_update_run_finished_at ?? null;
    liveElapsed.value =
        typeof props.period?.database_update_elapsed_seconds === 'number'
            ? props.period.database_update_elapsed_seconds
            : null;
    liveStuck.value = !!props.period?.database_update_stuck_warning;
    liveMeta.value = props.period?.database_update_run_metadata ?? null;
    liveOrphaned.value = !!props.period?.database_update_job_orphaned;
    liveCanProcessNow.value = !!props.period?.database_update_can_process_now;
};

/** Re-sincroniza el estado en vivo cuando cambia el estatus del run en las props. */
watch(() => props.period?.database_update_run_status, syncFromProps, {
    immediate: true,
});

// Polling propio contra el endpoint JSON, independiente de la recarga de Inertia
/** Intervalo del polling de progreso (null = inactivo). */
let pollTimer: ReturnType<typeof setInterval> | null = null;

/** Detiene el polling de progreso. */
const clearPoll = () => {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
};

/**
 * Consulta GET /historico-general/{periodo}/actualizacion-bd/progreso y actualiza el estado en vivo.
 * Al llegar a un estado terminal detiene el polling y emite `refresh`. Los errores se ignoran
 * (se reintenta en el siguiente ciclo).
 */
const pollProgress = async () => {
    if (!props.period?.id) {
        return;
    }

    try {
        const res = await fetch(
            `/historico-general/${props.period.id}/actualizacion-bd/progreso`,
            {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
            },
        );

        if (!res.ok) {
            return;
        }

        const data = await res.json();
        liveStatus.value = data.status;
        liveLog.value = data.log;
        liveError.value = data.error_message;
        liveQueuedAt.value = data.queued_at;
        liveStartedAt.value = data.started_at;
        liveFinishedAt.value = data.finished_at;
        liveElapsed.value =
            typeof data.elapsed_seconds === 'number'
                ? data.elapsed_seconds
                : null;
        liveStuck.value = !!data.stuck_warning;
        liveMeta.value = data.metadata ?? null;
        liveOrphaned.value = !!data.orphaned;
        liveCanProcessNow.value = !!data.can_process_now;

        // Detener el polling al llegar a un estado terminal
        if (!['queued', 'running'].includes(data.status ?? '')) {
            clearPoll();
            emit('refresh');
        }
    } catch {
        // silencioso: el siguiente ciclo reintenta
    }
};

/** Arranca el polling cada 3 s mientras el estatus sea queued/running; lo detiene en otro caso. */
watch(
    () => liveStatus.value,
    (status) => {
        clearPoll();

        if (status === 'queued' || status === 'running') {
            pollTimer = setInterval(pollProgress, 3000);
        }
    },
    { immediate: true },
);

// Contador de tiempo transcurrido: suma 1 cada segundo mientras está en cola/ejecución
/** Segundos transcurridos mostrados (null = desconocido). */
const liveSeconds = ref<number | null>(null);
/** Intervalo del contador de segundos. */
let ticker: ReturnType<typeof setInterval> | null = null;

/** Detiene el contador de segundos. */
const clearTicker = () => {
    if (ticker) {
        clearInterval(ticker);
        ticker = null;
    }
};

/** Reinicia el contador con el tiempo reportado por el servidor y lo hace avanzar mientras el run esté activo. */
watch(
    () => [liveElapsed.value, liveStatus.value] as const,
    ([secs, status]) => {
        clearTicker();
        liveSeconds.value = typeof secs === 'number' ? secs : null;

        if (status === 'queued' || status === 'running') {
            ticker = setInterval(() => {
                if (liveSeconds.value !== null) {
                    liveSeconds.value++;
                }
            }, 1000);
        }
    },
    { immediate: true },
);

/** Al montar, toma el estado de las props; al desmontar, limpia polling y contador. */
onMounted(syncFromProps);

onUnmounted(() => {
    clearTicker();
    clearPoll();
});

/** Alias de lectura del estado en vivo (estatus, log, error, fechas, atascado, huérfano, procesar ahora). */
const dbRunStatus = computed(() => liveStatus.value);
const dbRunLog = computed(() => liveLog.value);
const dbRunError = computed(() => liveError.value);
const dbRunQueued = computed(() => liveQueuedAt.value);
const dbRunStarted = computed(() => liveStartedAt.value);
const dbRunFinished = computed(() => liveFinishedAt.value);
const stuckWarning = computed(() => liveStuck.value);
const jobOrphaned = computed(() => liveOrphaned.value);
const canProcessNow = computed(() => liveCanProcessNow.value);

/** Tiempo transcurrido formateado («N seg» o «M min SS seg»). */
const elapsedFormatted = computed(() => {
    if (liveSeconds.value === null) {
        return null;
    }

    const s = liveSeconds.value;
    const mins = Math.floor(s / 60);
    const secs = s % 60;

    if (mins === 0) {
        return `${secs} seg`;
    }

    return `${mins} min ${String(secs).padStart(2, '0')} seg`;
});
/** El run está en cola. */
const isQueued = computed(() => dbRunStatus.value === 'queued');
/** El run está en cola o ejecutándose. */
const isRunning = computed(() =>
    ['queued', 'running'].includes(dbRunStatus.value ?? ''),
);
/** El run falló. */
const isFailed = computed(() => dbRunStatus.value === 'failed');
/** El run fue cancelado. */
const isCancelled = computed(() => dbRunStatus.value === 'cancelled');
/** Los registros del periodo ya están cargados en BD. */
const dbDone = computed(() => !!props.period?.database_updated);

/** Metadatos del run (avance, paso, fuente, archivo, filas, estadísticas). */
const runMeta = computed(() => liveMeta.value);
const progress = computed(() => runMeta.value?.progress_percent ?? null);
const currentStep = computed(() => runMeta.value?.current_step ?? null);
const currentSource = computed(() => runMeta.value?.current_source ?? null);
const currentFile = computed(() => runMeta.value?.current_file ?? null);
const processedRows = computed(
    () =>
        runMeta.value?.processed_rows ??
        runMeta.value?.cobranza_rows_read ??
        null,
);
const totalRows = computed(
    () =>
        runMeta.value?.total_rows ?? runMeta.value?.cobranza_total_rows ?? null,
);
/** Estadísticas posteriores a la carga (si existen). */
const stats = computed(() => runMeta.value?.stats ?? null);

// "Personas detectadas" acepta tanto el campo nuevo como el legacy
/** Estadísticas individuales con respaldo a nombres de campo anteriores; undefined = no reportado. */
const personsDetected = computed(
    () =>
        stats.value?.persons_detected ??
        stats.value?.employees_detected ??
        undefined,
);
const recordsLoaded = computed(() => stats.value?.records_loaded ?? undefined);
const recordsExcluded = computed(
    () => stats.value?.records_excluded ?? undefined,
);
const branchesIncluded = computed(
    () => stats.value?.branches_included ?? undefined,
);
const branchesExcluded = computed(
    () => stats.value?.branches_excluded ?? undefined,
);
const pendingLocations = computed(
    () => stats.value?.pending_locations ?? undefined,
);
const criticalIncidents = computed(
    () =>
        stats.value?.critical_incidents ??
        stats.value?.incidents_created ??
        undefined,
);
const warnings = computed(() => stats.value?.warnings ?? undefined);

/** Fuentes obligatorias para cargar registros y si faltan en el periodo. */
const requiredSources = computed(() =>
    [
        { code: 'noi_nomina', name: 'NOI Nómina' },
        { code: 'lendus_ingresos_cobranza', name: 'Lendus Ingresos Cobranza' },
    ].map((src) => ({
        ...src,
        missing: Boolean(
            props.period?.missing_database_sources?.includes(src.code),
        ),
    })),
);

// Las 12 sucursales operativas — fuente de verdad fija
/** Sucursales mostradas como incluidas en el reporte general (lista fija informativa). */
const INCLUDED_BRANCHES = [
    'ATLACOMULCO',
    'ATLIXCO',
    'CORDOBA',
    'CUERNAVACA',
    'HUAMANTLA',
    'IXTLAHUACA',
    'MIACATLAN',
    'ORIZABA',
    'SAN LUIS POTOSI',
    'TENANGO DEL VALLE',
    'TLAXCALA',
    'TULA',
];
/** Sucursales mostradas como excluidas con su motivo (lista fija informativa). */
const EXCLUDED_BRANCHES = [
    { name: 'SAN JUAN DEL RÍO', reason: 'Sucursal cerrada' },
    { name: 'CORPORATIVO', reason: 'No operativo' },
];

type StatTone = 'default' | 'success' | 'warning' | 'danger';

/** Celdas de la franja de estadísticas (solo las que el run reporta). */
const statCells = computed(() => {
    const cells: { label: string; value: string | number; tone: StatTone }[] =
        [];
    const add = (
        label: string,
        value: unknown,
        format: (v: any) => string | number = (v) => v,
        tone: StatTone = 'default',
    ) => {
        if (value !== undefined) {
            cells.push({ label, value: format(value), tone });
        }
    };
    const thousands = (v: any) => Number(v).toLocaleString('es-MX');

    add('Personas detectadas', personsDetected.value);
    add('Registros cargados', recordsLoaded.value, thousands);
    add('Registros excluidos', recordsExcluded.value, thousands);
    add('Sucursales incluidas', branchesIncluded.value);
    add('Sucursales excluidas', branchesExcluded.value);
    add('Incidencias críticas', criticalIncidents.value, undefined, 'warning');
    add('Advertencias', warnings.value, undefined, 'warning');

    if (pendingLocations.value !== undefined && pendingLocations.value > 0) {
        add(
            'Ubicaciones pendientes',
            pendingLocations.value,
            undefined,
            'danger',
        );
    }

    return cells;
});

/**
 * Celdas vacías para completar la última fila de la franja (2 columnas en
 * móvil, 4 desde md) y que no quede un hueco del color del borde.
 */
const statFillers = computed(() => {
    const n = statCells.value.length;
    const mobile = (2 - (n % 2)) % 2;
    const desktop = (4 - (n % 4)) % 4;

    return Array.from({ length: Math.max(mobile, desktop) }, (_, i) => {
        const showMobile = i < mobile;
        const showDesktop = i < desktop;

        if (showMobile && showDesktop) {
            return 'block';
        }

        return showDesktop ? 'hidden md:block' : 'block md:hidden';
    });
});

/** Tono (clase de banner), etiqueta e ícono del recuadro de estado según la situación de la carga. */
const statusConfig = computed(() => {
    if (dbDone.value) {
        return {
            color: 'app-banner-success',
            text: 'text-muted-foreground',
            label: 'Registros cargados',
            icon: CheckCircle,
            iconClass: 'text-success',
        };
    }

    if (isQueued.value) {
        return {
            color: 'app-banner-info',
            text: 'text-muted-foreground',
            label: 'En cola…',
            icon: LoaderCircle,
            iconClass: 'text-info animate-spin',
        };
    }

    if (isRunning.value) {
        return {
            color: 'app-banner-info',
            text: 'text-muted-foreground',
            label: 'Cargando…',
            icon: LoaderCircle,
            iconClass: 'text-info animate-spin',
        };
    }

    if (isFailed.value) {
        return {
            color: 'app-banner-danger',
            text: 'text-muted-foreground',
            label: 'Falló',
            icon: XCircle,
            iconClass: 'text-danger',
        };
    }

    if (isCancelled.value) {
        return {
            color: 'border-border bg-muted text-foreground',
            text: 'text-muted-foreground',
            label: 'Carga cancelada',
            icon: Ban,
            iconClass: 'text-muted-foreground',
        };
    }

    if (props.canUpdate) {
        return {
            color: 'border-border bg-muted text-foreground',
            text: 'text-muted-foreground',
            label: 'Lista para cargar',
            icon: ShieldCheck,
            iconClass: 'text-muted-foreground',
        };
    }

    return {
        color: 'app-banner-warning',
        text: 'text-muted-foreground',
        label: 'Faltan fuentes',
        icon: TriangleAlert,
        iconClass: 'text-warning',
    };
});
</script>

<template>
    <div class="space-y-4">
        <SectionHeader
            step="load"
            hint="Lee las fuentes y guarda los registros base, en segundo plano."
            title="Cargar registros"
            description="Lee las fuentes cargadas y guarda los registros base en las tablas de hechos. El proceso corre en segundo plano; recibirás un correo cuando termine."
        />

        <!-- Fila superior: fuentes + estado -->
        <div
            class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.9fr)]"
        >
            <!-- Fuentes requeridas -->
            <section class="app-section">
                <div class="border-b border-border px-5 py-3.5">
                    <h3 class="text-sm font-semibold text-foreground">
                        Fuentes requeridas
                    </h3>
                </div>
                <div class="space-y-4 p-5">
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div
                            v-for="src in requiredSources"
                            :key="src.code"
                            class="flex items-center gap-3 rounded-lg border px-3 py-2.5"
                            :class="
                                src.missing
                                    ? 'border-warning-border bg-warning-soft'
                                    : 'border-border bg-card'
                            "
                        >
                            <span
                                class="flex size-8 shrink-0 items-center justify-center rounded-lg"
                                :class="
                                    src.missing
                                        ? 'bg-card text-warning'
                                        : 'bg-success-soft text-success'
                                "
                                aria-hidden="true"
                            >
                                <FileSpreadsheet class="size-4" />
                            </span>
                            <div class="min-w-0 flex-1">
                                <p
                                    class="truncate text-[13px] font-medium text-foreground"
                                >
                                    {{ src.name }}
                                </p>
                                <StatusBadge
                                    class="mt-0.5"
                                    :status="
                                        src.missing ? 'blocked' : 'completed'
                                    "
                                    :label="src.missing ? 'Falta' : 'Lista'"
                                />
                            </div>
                        </div>
                    </div>
                    <!-- Aviso de cargas desactualizadas: archivos reemplazados después de la última carga exitosa -->
                    <div
                        v-if="period?.has_stale_uploads"
                        class="app-banner app-banner-warning"
                    >
                        <TriangleAlert aria-hidden="true" />
                        <div class="min-w-0">
                            <p class="font-medium">
                                Archivos reemplazados después de la última carga
                            </p>
                            <p class="mt-0.5 text-muted-foreground">
                                Los registros ya no corresponden a los archivos
                                actuales: vuelve a ejecutar
                                <strong class="font-medium text-foreground"
                                    >Cargar registros</strong
                                >.
                            </p>
                            <ul
                                v-if="period?.stale_upload_details?.length"
                                class="mt-2 list-disc space-y-0.5 pl-4 text-xs text-muted-foreground"
                            >
                                <li
                                    v-for="s in period.stale_upload_details"
                                    :key="s.code"
                                >
                                    <strong
                                        class="font-medium text-foreground"
                                        >{{ s.code }}</strong
                                    >
                                    — {{ s.filename }} (subido {{ s.uploaded }},
                                    última carga {{ s.last_run }})
                                </li>
                            </ul>
                        </div>
                    </div>
                    <ul
                        v-if="period?.blocking_reasons?.length"
                        class="list-disc space-y-1 pl-5 text-sm text-muted-foreground"
                    >
                        <li
                            v-for="reason in period.blocking_reasons"
                            :key="reason"
                        >
                            {{ reason }}
                        </li>
                    </ul>
                </div>
            </section>

            <!-- Estado y acciones -->
            <section class="app-section">
                <div class="border-b border-border px-5 py-3.5">
                    <h3 class="text-sm font-semibold text-foreground">
                        Estado de la carga
                    </h3>
                </div>
                <div class="space-y-4 p-5">
                    <!-- Recuadro de estado -->
                    <div
                        class="app-banner flex-col gap-0"
                        :class="statusConfig.color"
                        role="status"
                    >
                        <div class="flex w-full items-center gap-2.5">
                            <component
                                :is="statusConfig.icon"
                                class="size-4 shrink-0"
                                :class="statusConfig.iconClass"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-foreground">
                                    {{ statusConfig.label }}
                                </p>
                                <p
                                    v-if="dbRunLog"
                                    class="truncate text-xs leading-5"
                                    :class="statusConfig.text"
                                    :title="dbRunLog"
                                >
                                    {{ dbRunLog }}
                                </p>
                            </div>
                        </div>

                        <!-- Barra de progreso con detalle -->
                        <div
                            v-if="isRunning && progress !== null"
                            class="mt-3 w-full"
                        >
                            <div
                                class="mb-1.5 flex items-center justify-between gap-3 text-xs text-muted-foreground"
                            >
                                <span class="min-w-0 truncate">
                                    <span
                                        v-if="currentSource"
                                        class="font-medium text-foreground"
                                        >{{ currentSource }}</span
                                    >
                                    <span v-else-if="currentStep">{{
                                        currentStep
                                    }}</span>
                                    <span v-else>Procesando…</span>
                                </span>
                                <span
                                    class="shrink-0 font-semibold text-foreground tabular-nums"
                                    >{{ progress }}%</span
                                >
                            </div>
                            <div
                                class="h-1.5 w-full overflow-hidden rounded-full bg-card"
                                role="progressbar"
                                :aria-valuenow="progress"
                                aria-valuemin="0"
                                aria-valuemax="100"
                                aria-label="Avance de la carga"
                            >
                                <div
                                    class="h-full rounded-full bg-primary transition-[width] duration-700 ease-out"
                                    :style="{ width: `${progress}%` }"
                                />
                            </div>
                            <!-- Detalle de filas si está disponible -->
                            <p
                                v-if="
                                    processedRows !== null && totalRows !== null
                                "
                                class="mt-1.5 truncate text-xs text-muted-foreground tabular-nums"
                            >
                                {{
                                    Number(processedRows).toLocaleString(
                                        'es-MX',
                                    )
                                }}
                                /
                                {{ Number(totalRows).toLocaleString('es-MX') }}
                                filas
                                <span v-if="currentFile" class="ml-1"
                                    >— {{ currentFile }}</span
                                >
                            </p>
                        </div>

                        <div
                            v-if="
                                dbRunQueued ||
                                dbRunStarted ||
                                dbRunFinished ||
                                elapsedFormatted
                            "
                            class="mt-2.5 flex w-full flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground tabular-nums"
                        >
                            <span v-if="dbRunQueued && !dbRunStarted"
                                >En cola:
                                <strong class="font-medium text-foreground">{{
                                    dbRunQueued
                                }}</strong></span
                            >
                            <span v-if="dbRunStarted"
                                >Inicio:
                                <strong class="font-medium text-foreground">{{
                                    dbRunStarted
                                }}</strong></span
                            >
                            <span v-if="dbRunFinished"
                                >Fin:
                                <strong class="font-medium text-foreground">{{
                                    dbRunFinished
                                }}</strong></span
                            >
                            <span
                                v-if="elapsedFormatted"
                                class="flex items-center gap-1"
                            >
                                <Clock
                                    class="size-3 shrink-0"
                                    aria-hidden="true"
                                />Transcurrido:
                                <strong class="font-medium text-foreground">{{
                                    elapsedFormatted
                                }}</strong>
                            </span>
                        </div>
                        <p
                            v-if="isFailed && dbRunError"
                            class="mt-2.5 w-full rounded-md bg-card px-3 py-2 font-mono text-xs leading-5 break-all text-muted-foreground"
                        >
                            {{ dbRunError }}
                        </p>
                    </div>

                    <!-- Alerta de proceso atascado -->
                    <div
                        v-if="stuckWarning"
                        class="app-banner app-banner-warning"
                        role="alert"
                    >
                        <AlertTriangle aria-hidden="true" />
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">
                                El proceso lleva más tiempo del esperado
                            </p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                {{
                                    isQueued
                                        ? 'Lleva más de 5 min en cola sin iniciar.'
                                        : 'Lleva más de 30 min ejecutando.'
                                }}
                                Verifica que el worker esté activo:
                            </p>
                            <code
                                class="mt-2 block rounded-md bg-card px-3 py-2 font-mono text-[11px] leading-5 break-all text-foreground"
                            >
                                php -d memory_limit=1024M artisan queue:work
                                database --queue=default --tries=1
                                --timeout=1800 --memory=1024 --sleep=3 -vvv
                            </code>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    @click="emit('refresh')"
                                >
                                    <RefreshCw aria-hidden="true" />Verificar
                                    estado
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="text-danger hover:text-danger"
                                    @click="emit('cancel')"
                                >
                                    <Ban aria-hidden="true" />Cancelar proceso
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    @click="emit('clear-stuck')"
                                >
                                    <RefreshCw aria-hidden="true" />Limpiar
                                    estado atascado
                                </Button>
                            </div>
                        </div>
                    </div>

                    <!-- Aviso corriendo (sin stuck) -->
                    <template v-if="isRunning && !stuckWarning">
                        <!-- Run en cola sin job → worker inactivo o run huérfano -->
                        <div
                            v-if="isQueued && jobOrphaned"
                            class="app-banner app-banner-warning"
                        >
                            <AlertTriangle aria-hidden="true" />
                            <div class="min-w-0 flex-1">
                                <p class="font-medium">
                                    Run en cola sin job activo
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    No hay ningún job encolado para procesarlo
                                    (se eliminó o nunca se encoló).
                                </p>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="emit('requeue')"
                                    >
                                        <RefreshCw
                                            aria-hidden="true"
                                        />Reencolar job
                                    </Button>
                                    <Button
                                        v-if="canProcessNow"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="emit('process-now')"
                                    >
                                        <DatabaseZap
                                            aria-hidden="true"
                                        />Procesar ahora (local)
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        class="text-danger hover:bg-danger-soft hover:text-danger"
                                        @click="emit('cancel')"
                                    >
                                        <Ban aria-hidden="true" />Cancelar
                                    </Button>
                                </div>
                            </div>
                        </div>

                        <!-- Run en cola con job → worker apagado -->
                        <div
                            v-else-if="isQueued && !jobOrphaned"
                            class="app-banner app-banner-info"
                        >
                            <LoaderCircle
                                class="animate-spin"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1">
                                <p class="font-medium">
                                    Job en cola — worker inactivo
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    Inicia el worker para procesarlo. Puedes
                                    cerrar esta ventana; te llegará un correo.
                                </p>
                                <code
                                    class="mt-2 block rounded-md bg-card px-3 py-2 font-mono text-[11px] leading-5 break-all text-foreground"
                                    >php artisan queue:work --tries=1
                                    --timeout=0 -vvv</code
                                >
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="emit('refresh')"
                                    >
                                        <RefreshCw
                                            aria-hidden="true"
                                        />Verificar estado
                                    </Button>
                                    <Button
                                        v-if="canProcessNow"
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="emit('process-now')"
                                    >
                                        <DatabaseZap
                                            aria-hidden="true"
                                        />Procesar ahora (local)
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        class="text-danger hover:bg-danger-soft hover:text-danger"
                                        @click="emit('cancel')"
                                    >
                                        <Ban aria-hidden="true" />Cancelar
                                    </Button>
                                </div>
                            </div>
                        </div>

                        <!-- Running normalmente -->
                        <div v-else class="app-banner app-banner-info">
                            <LoaderCircle
                                class="animate-spin"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1">
                                <p class="font-medium">
                                    La carga corre en segundo plano.
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    Puedes cerrar esta ventana. Te avisaremos
                                    por correo cuando termine.
                                </p>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        @click="emit('refresh')"
                                    >
                                        <RefreshCw
                                            aria-hidden="true"
                                        />Actualizar estado
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        class="text-danger hover:bg-danger-soft hover:text-danger"
                                        @click="emit('cancel')"
                                    >
                                        <Ban aria-hidden="true" />Cancelar
                                        proceso
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </template>

                    <!-- Botón acción principal -->
                    <Button
                        v-if="!isRunning"
                        type="button"
                        size="lg"
                        class="w-full"
                        :variant="isFailed ? 'destructive' : 'default'"
                        :disabled="!canUpdate && !isFailed && !isCancelled"
                        @click="emit('update')"
                    >
                        <ShieldCheck aria-hidden="true" />
                        <span v-if="isFailed"
                            >Reintentar carga de registros</span
                        >
                        <span v-else-if="isCancelled"
                            >Reiniciar carga de registros</span
                        >
                        <span v-else-if="dbDone"
                            >Volver a cargar desde archivos actuales</span
                        >
                        <span v-else>Cargar registros</span>
                    </Button>
                </div>
            </section>
        </div>

        <!-- Estadísticas posteriores al procesamiento -->
        <AppKpiStrip v-if="stats && statCells.length" :columns="4">
            <AppKpi
                v-for="cell in statCells"
                :key="cell.label"
                :label="cell.label"
                :value="cell.value"
                :tone="cell.tone"
            />
            <div
                v-for="(visibility, i) in statFillers"
                :key="`filler-${i}`"
                class="bg-card"
                :class="visibility"
                aria-hidden="true"
            />
        </AppKpiStrip>

        <!-- Sucursales tomadas en cuenta para el reporte general -->
        <section class="app-section">
            <div
                class="flex flex-wrap items-center justify-between gap-2 border-b border-border px-5 py-3.5"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Sucursales del reporte general
                </h3>
                <div class="flex flex-wrap gap-1.5 tabular-nums">
                    <span class="app-pill app-pill-success"
                        ><span class="font-semibold">{{
                            INCLUDED_BRANCHES.length
                        }}</span>
                        incluidas</span
                    >
                    <span class="app-pill app-pill-muted"
                        ><span class="font-semibold">{{
                            EXCLUDED_BRANCHES.length
                        }}</span>
                        excluidas</span
                    >
                    <span
                        v-if="
                            pendingLocations !== undefined &&
                            pendingLocations > 0
                        "
                        class="app-pill app-pill-danger"
                        ><span class="font-semibold">{{
                            pendingLocations
                        }}</span>
                        pendientes</span
                    >
                </div>
            </div>

            <div class="divide-y divide-border">
                <!-- Incluidas -->
                <div class="px-5 py-4">
                    <p class="mb-2 text-xs font-medium text-muted-foreground">
                        Incluidas
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        <Badge
                            v-for="branch in INCLUDED_BRANCHES"
                            :key="branch"
                            variant="outline"
                        >
                            {{ branch }}
                        </Badge>
                    </div>
                </div>

                <!-- Excluidas -->
                <div class="px-5 py-4">
                    <p class="mb-2 text-xs font-medium text-muted-foreground">
                        Excluidas
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        <Badge
                            v-for="item in EXCLUDED_BRANCHES"
                            :key="item.name"
                            variant="muted"
                        >
                            {{ item.name }}
                            <span class="font-normal">— {{ item.reason }}</span>
                        </Badge>
                    </div>
                </div>

                <!-- Pendientes: solo si hay -->
                <div
                    v-if="
                        pendingLocations !== undefined && pendingLocations > 0
                    "
                    class="px-5 py-4"
                >
                    <div class="app-banner app-banner-danger">
                        <TriangleAlert aria-hidden="true" />
                        <div>
                            <p class="font-medium">
                                Ubicaciones pendientes
                                <span class="tabular-nums"
                                    >({{ pendingLocations }})</span
                                >
                            </p>
                            <p class="text-muted-foreground">
                                Ubicaciones no reconocidas: revisa las
                                incidencias críticas antes de continuar.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>
