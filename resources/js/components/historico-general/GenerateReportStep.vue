<script setup lang="ts">
/**
 * Etapa «Generar reporte» del flujo Histórico general. Resume la configuración elegida y
 * muestra el estado del run de generación (Excel/PDF) de la IDENTIDAD exacta configurada
 * (tipo, alcance, sucursal, gestor, comparable): listo, bloqueado (con motivos reales),
 * en proceso (avance, paso, tiempo), éxito (descargas), fallo o cancelado.
 * Consulta GET /historico-general/{periodo}/generar-reporte/progreso?report_type&scope&...
 * al montar y cada 3 s mientras está en cola/ejecución; si la consulta falla 2 veces seguidas
 * avisa (sin tocar el job) y permite reintentar la consulta.
 * Props: `period`, `reportConfig`, `canGenerate`, `isSubmitting`.
 * Emits: `generate`, `cancel`, `refresh`, `process-now` e `identity-state` (estado resuelto
 * por identidad, que la página reenvía a Vista previa y Descargas).
 */
import {
    AlertTriangle,
    Ban,
    CheckCircle,
    Clock,
    DatabaseZap,
    Download,
    FileCheck2,
    FileCog,
    FileSpreadsheet,
    FileText,
    Info,
    LoaderCircle,
    Play,
    RefreshCw,
    ShieldCheck,
    TriangleAlert,
    XCircle,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import SectionHeader from './SectionHeader.vue';

/** Props: periodo, configuración del reporte, si puede generar y si la solicitud de generación está en curso. */
const props = defineProps<{
    period: any;
    reportConfig: any;
    canGenerate: boolean;
    isSubmitting?: boolean;
}>();

/**
 * Emits: `generate` encolar generación; `cancel` cancelar; `refresh` recargar props de la página;
 * `process-now` ejecutar sin worker; `identity-state` estado del run de la identidad configurada.
 */
const emit = defineEmits<{
    (e: 'generate'): void;
    (e: 'cancel'): void;
    (e: 'refresh'): void;
    (e: 'process-now'): void;
    (
        e: 'identity-state',
        payload: {
            reportType: string;
            scope: string;
            branchId?: number | null;
            employeeId?: number | null;
            comparePeriodId?: number | null;
            status: string | null;
            canExport: boolean;
            excelUrl: string | null;
            pdfUrl: string | null;
            previewUrl: string | null;
            errorMessage: string | null;
            errorCode: string | null;
        },
    ): void;
}>();

// ── Estado en vivo: se sincroniza desde las props de Inertia y se refresca con el polling ─────
const liveStatus = ref<string | null>(null);
const liveLog = ref<string | null>(null);
const liveError = ref<string | null>(null);
const liveQueuedAt = ref<string | null>(null);
const liveStartedAt = ref<string | null>(null);
const liveFinishedAt = ref<string | null>(null);
const liveElapsed = ref<number | null>(null);
const liveStuck = ref(false);
const liveMeta = ref<any>(null);
const liveExcelUrl = ref<string | null>(null);
const livePdfUrl = ref<string | null>(null);
const livePreviewUrl = ref<string | null>(null);
const liveCanExport = ref(false);
const liveErrorCode = ref<string | null>(null);
const liveCanProcessNow = ref(false);

// ── Polling health — distinto de un error de generación: esto es "no pude
// consultar el estado", no "la generación falló". Ver sección "SI EL POLLING
// FALLA" — nunca debe dejar un spinner infinito sin explicación ni crear un job
// nuevo; solo informa y ofrece reintentar la CONSULTA (no la generación).
/** Fallos consecutivos de la consulta de progreso. */
const pollFailCount = ref(0);
/** Se muestra el aviso de «no se pudo consultar el estado» (tras 2 fallos seguidos). */
const pollError = ref(false);

// props.period.radiography_run_status (y hermanos) SIEMPRE describen la identidad
// SIMPLE/GENERAL del periodo (ver ReportUploadController::index()). Para cualquier
// otro alcance configurado en Etapa 4 (sucursal/gestor/comparativo), ese prop
// pertenece a UN RUN DISTINTO — aplicarlo aquí pisaría el estado real (ya resuelto
// por identidad completa vía pollProgress()/generationProgress()) con el de un run
// ajeno, incluso a mitad de una generación en curso. Ver Problema 2.
/** La configuración actual es la identidad simple/general (la única que describen las props period.radiography_*). */
const isSimpleGeneralConfig = computed(
    () =>
        (props.reportConfig?.report_type ?? 'simple') === 'simple' &&
        (props.reportConfig?.scope ?? 'general') === 'general',
);

/** Copia el estado del run desde las props del periodo, solo si la configuración es simple/general. */
const syncFromProps = () => {
    if (!isSimpleGeneralConfig.value) {
        return;
    }

    liveStatus.value = props.period?.radiography_run_status ?? null;
    liveLog.value = props.period?.radiography_run_log ?? null;
    liveError.value = props.period?.radiography_run_error ?? null;
    liveQueuedAt.value = props.period?.radiography_run_queued_at ?? null;
    liveStartedAt.value = props.period?.radiography_run_started_at ?? null;
    liveFinishedAt.value = props.period?.radiography_run_finished_at ?? null;
    liveElapsed.value = null;
    liveStuck.value = false;
    liveMeta.value = props.period?.radiography_run_metadata ?? null;
    // No resetear liveExcelUrl/livePdfUrl aquí: al terminar la generación, el padre
    // recarga la página (Inertia) y este watcher se dispara de nuevo — si limpiara
    // las URLs, el botón "Descargar" caería al fallback plano de abajo aunque el run
    // real fuera un comparativo/por sucursal, descargando el reporte equivocado.
    liveCanProcessNow.value = !!props.period?.radiography_can_process_now;
};

/** Re-sincroniza desde props cuando cambia el estatus del run simple/general. */
watch(() => props.period?.radiography_run_status, syncFromProps, {
    immediate: true,
});

// ── Polling propio, independiente de la recarga de Inertia ───────────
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
 * Consulta el progreso del run de la identidad configurada y actualiza el estado en vivo;
 * emite `identity-state` con el resultado y, en estado terminal, detiene el polling y emite
 * `refresh`. Un error HTTP o respuesta no JSON cuenta como fallo de consulta (no de generación).
 */
const pollProgress = async () => {
    if (!props.period?.id) {
        return;
    }

    try {
        // Identidad del reporte configurado en Etapa 4 — sin esto el backend resolvía
        // "el último run del periodo sin importar de qué reporte era", y un comparativo/
        // por-sucursal/por-gestor generado después podía pisar el estado que esta
        // tarjeta muestra. Ver ReportUploadController::generationProgress().
        const identityParams = new URLSearchParams({
            report_type: props.reportConfig?.report_type ?? 'simple',
            scope: props.reportConfig?.scope ?? 'general',
        });

        if (props.reportConfig?.branch_id) {
            identityParams.set(
                'branch_id',
                String(props.reportConfig.branch_id),
            );
        }

        if (props.reportConfig?.employee_id) {
            identityParams.set(
                'employee_id',
                String(props.reportConfig.employee_id),
            );
        }

        if (props.reportConfig?.compare_period_id) {
            identityParams.set(
                'compare_period_id',
                String(props.reportConfig.compare_period_id),
            );
        }

        const res = await fetch(
            `/historico-general/${props.period.id}/generar-reporte/progreso?${identityParams.toString()}`,
            {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
            },
        );

        // Un !res.ok (ej. 401/419 por sesión expirada durante una generación larga,
        // o un 5xx transitorio) o una respuesta que no es JSON (ej. redirect al login
        // devuelto como 200 con HTML) NO deben dejarse pasar en silencio: antes esto
        // simplemente "return"eaba y la tarjeta se quedaba congelada para siempre en
        // el último estado conocido (típicamente "en proceso"), aunque el job ya
        // hubiera terminado y el correo de éxito ya hubiera llegado — el usuario solo
        // lo notaba si hacía F5. Ahora se registra como fallo de POLLING (distinto de
        // un fallo de generación) y se sigue reintentando solo; el job en el backend
        // nunca se toca ni se relanza desde aquí.
        if (!res.ok) {
            throw new Error(`HTTP ${res.status}`);
        }

        const contentType = res.headers.get('content-type') ?? '';

        if (!contentType.includes('application/json')) {
            throw new Error('respuesta no-JSON (¿sesión expirada?)');
        }

        const data = await res.json();

        pollFailCount.value = 0;
        pollError.value = false;

        liveStatus.value = data.status;
        liveLog.value = data.log;
        liveError.value = data.error_message;
        liveErrorCode.value = data.error_code ?? null;
        liveQueuedAt.value = data.queued_at;
        liveStartedAt.value = data.started_at;
        liveFinishedAt.value = data.finished_at;
        liveElapsed.value =
            typeof data.elapsed_seconds === 'number'
                ? data.elapsed_seconds
                : null;
        liveStuck.value = !!data.stuck_warning;
        liveMeta.value = data.metadata ?? null;
        liveExcelUrl.value = data.excel_url ?? null;
        livePdfUrl.value = data.pdf_url ?? null;
        livePreviewUrl.value = data.preview_url ?? null;
        liveCanExport.value = !!data.can_export;
        liveCanProcessNow.value = !!data.can_process_now;

        // PROBLEMA 2/4/5 — el padre reenvía este estado (resuelto por identidad
        // exacta, ver ReportUploadController::generationProgress()) a ReportPreview.vue
        // y GeneratedReportActions.vue, para que Etapa 6/7 nunca usen los campos
        // period.* (que SIEMPRE describen la identidad simple/general — ver comentario
        // más abajo) cuando el alcance configurado es otro (sucursal/gestor/comparativo).
        emit('identity-state', {
            reportType: props.reportConfig?.report_type ?? 'simple',
            scope: props.reportConfig?.scope ?? 'general',
            branchId: props.reportConfig?.branch_id ?? null,
            employeeId: props.reportConfig?.employee_id ?? null,
            comparePeriodId: props.reportConfig?.compare_period_id ?? null,
            status: data.status ?? null,
            canExport: liveCanExport.value,
            excelUrl: liveExcelUrl.value,
            pdfUrl: livePdfUrl.value,
            previewUrl: livePreviewUrl.value,
            errorMessage: liveError.value,
            errorCode: liveErrorCode.value,
        });

        // Detener el polling en estado terminal; el padre recarga Inertia
        if (!['queued', 'running'].includes(data.status ?? '')) {
            clearPoll();
            emit('refresh');
        }
    } catch {
        // No tocar liveStatus/liveExcelUrl/etc. aquí: un fallo de RED no significa que
        // la generación haya fallado, y pisar el estado con algo distinto podría sacar
        // la tarjeta de "en proceso" sin motivo real. Solo se avisa tras 2 fallos
        // seguidos (~6-9 s) para no mostrar el aviso por un simple parpadeo de red.
        pollFailCount.value++;

        if (pollFailCount.value >= 2) {
            pollError.value = true;
        }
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

// ── Contador de tiempo transcurrido ───────────────────────────────────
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

/** Reinicia el contador con el tiempo del servidor y lo avanza cada segundo mientras el run esté activo. */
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

/** Al montar: sincroniza desde props y consulta siempre el estado real de la identidad activa. */
onMounted(() => {
    syncFromProps();
    // BUG REAL (2026-08-25, producción/VPS julio): props.period.* (radiography_ready,
    // radiography_run_status, etc.) SIEMPRE describen la identidad SIMPLE/GENERAL del
    // periodo (ver ReportUploadController::index() — $runsByPeriod se filtra a
    // report_type=simple/scope=general a propósito, para que la lista de periodos no
    // se contamine con runs de otro alcance). Si Etapa 4 configuró un alcance
    // DISTINTO (por sucursal/gestor), esos props pueden pertenecer a un run viejo y
    // completamente ajeno (ej. un GENERAL fallido de hace semanas) — antes, esta
    // tarjeta solo pedía el estado real (pollProgress(), que SÍ resuelve por
    // identidad completa vía generationProgress()) cuando radiography_ready(GENERAL)
    // era true, así que un GENERAL fallido/nunca-generado dejaba la tarjeta mostrando
    // ese run ajeno PARA SIEMPRE (el polling nunca arrancaba porque 'failed' no es
    // queued/running). Ahora siempre se pide el estado real de la identidad activa al
    // montar, sin importar qué diga el prop general.
    pollProgress();
});
/** Al desmontar: limpia contador y polling. */
onUnmounted(() => {
    clearTicker();
    clearPoll();
});

// ── Computed state ────────────────────────────────────────────────────
/** El run está en cola. */
const isQueued = computed(() => liveStatus.value === 'queued');
/** El run está en cola o ejecutándose. */
const isRunning = computed(() =>
    ['queued', 'running'].includes(liveStatus.value ?? ''),
);
/** El run falló. */
const isFailed = computed(() => liveStatus.value === 'failed');
/** El run fue cancelado. */
const isCancelled = computed(() => liveStatus.value === 'cancelled');
// isDone se basa en el liveStatus de la IDENTIDAD ACTIVA (resuelto por pollProgress()),
// nunca en props.period.radiography_ready — ese prop es siempre sobre el alcance
// simple/general, y para un alcance por sucursal/gestor podía quedar en false aunque
// ESE run sí hubiera terminado en success (mostraba "Bloqueado"/"Lista para generar"
// en vez de "Reporte generado" pese a que el Excel/PDF ya existían).
/** El run de la identidad activa terminó en éxito. */
const isDone = computed(() => liveStatus.value === 'success');
/** El periodo ya tenía una radiografía generada antes. */
const hasPreviousReport = computed(
    () => props.period?.has_previous_radiography,
);
/** Fecha de la radiografía anterior (o null). */
const previousReportAt = computed(
    () => props.period?.previous_radiography_at ?? null,
);

// Formato reloj "00:42" — el que pide la UX para "Tiempo transcurrido"/"Tiempo total".
/** Tiempo transcurrido en formato reloj MM:SS (null si se desconoce). */
const elapsedClock = computed(() => {
    if (liveSeconds.value === null) {
        return null;
    }

    const mins = Math.floor(liveSeconds.value / 60);
    const secs = liveSeconds.value % 60;

    return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
});

/** Metadatos del run (progress_percent, current_step…). */
const runMeta = computed(() => liveMeta.value);
/** Porcentaje de avance reportado (o null). */
const progress = computed(() => runMeta.value?.progress_percent ?? null);
/** Paso actual reportado por el job (o null). */
const currentStep = computed(() => runMeta.value?.current_step ?? null);

// Aviso suave a partir de 5 min corriendo (no en cola — eso ya tiene su propio umbral
// de 5 min vía liveStuck) — "tarda más de lo habitual" NUNCA marca failed ni bloquea,
// solo informa. Se apaga solo si liveStuck ya escaló a la alerta dura (30 min).
/** Lleva 5 min o más ejecutándose sin alerta de atasco: aviso informativo. */
const isRunningSlow = computed(
    () =>
        isRunning.value &&
        !isQueued.value &&
        !liveStuck.value &&
        liveSeconds.value !== null &&
        liveSeconds.value >= 300,
);

// Razones de bloqueo REALES para mostrar en UI — nunca incluye "en proceso" (eso es
// processing state, no un blocker de negocio; ver Problema 5). El backend ya manda
// blocking_reasons_display sin ese mensaje; este fallback cubre props viejos en caché.
/** Motivos de bloqueo reales a mostrar (excluye «en proceso»). */
const displayBlockingReasons = computed(() =>
    (
        props.period?.blocking_reasons_display ??
        props.period?.blocking_reasons ??
        []
    ).filter((r: string) => r !== 'La Radiografía está en proceso.'),
);

// ── Etiquetas del resumen de configuración ────────────────────────────
/** Nombre del tipo de reporte configurado. */
const reportTypeLabel = computed(() => {
    switch (props.reportConfig?.report_type) {
        case 'simple':
            return 'Radiografía simple';
        case 'month_vs_month':
            return 'Comparativo mes vs mes';
        case 'bimester_vs_bimester':
            return 'Comparativo bimestre vs bimestre';
        default:
            return 'Comparativo trimestre vs trimestre';
    }
});
/** Nombre del alcance configurado. */
const scopeLabel = computed(() => {
    switch (props.reportConfig?.scope) {
        case 'general':
            return 'General (todas las sucursales)';
        case 'branch':
            return 'Por sucursal';
        default:
            return 'Por empleado / gestor';
    }
});

// ── Configuración de la tarjeta de estado ─────────────────────────────
// IMPORTANTE: isFailed/isCancelled (derivados del run EN VIVO vía polling) se
// comprueban ANTES que isDone (derivado de radiography_ready, un prop de
// Inertia que puede tardar un ciclo en refrescarse). Nunca debe poder mostrarse
// la tarjeta verde "Reporte generado" al mismo tiempo que el bloque de error —
// ver el bug de julio: un run fallido dejaba radiography_ready=true porque el
// PeriodSummary ya se había marcado 'generated' antes del paso que reventó.
// Estados mutuamente excluyentes de Etapa 5 — READY / PROCESSING / SUCCESS / FAILED
// (más 'cancelled', que es su propio estado terminal). "Bloqueado" ya NUNCA se usa
// para describir un run en curso — solo para READY-con-blockers reales (faltan
// fuentes, incidencias, etc.), y esos blockers ya no incluyen "en proceso" (ver
// displayBlockingReasons).
/** Estado mutuamente excluyente de la etapa: processing, failed, cancelled, success, ready o blocked. */
const stage = computed(() => {
    if (isQueued.value) {
        return 'processing';
    }

    if (isRunning.value) {
        return 'processing';
    }

    if (isFailed.value) {
        return 'failed';
    }

    if (isCancelled.value) {
        return 'cancelled';
    }

    if (isDone.value) {
        return 'success';
    }

    if (props.canGenerate) {
        return 'ready';
    }

    return 'blocked';
});

/** Fondo del icono, color del subtítulo, etiqueta e ícono del estado según `stage`. */
const statusConfig = computed(() => {
    switch (stage.value) {
        case 'processing':
            return {
                tile: 'bg-selected text-primary',
                text: 'text-muted-foreground',
                label: 'Generando reporte',
                icon: LoaderCircle,
                iconClass: 'animate-spin',
            };
        case 'failed':
            return {
                tile: 'bg-danger-soft text-danger',
                text: 'text-danger',
                label: 'No se pudo generar',
                icon: XCircle,
                iconClass: '',
            };
        case 'cancelled':
            return {
                tile: 'bg-muted text-muted-foreground',
                text: 'text-muted-foreground',
                label: 'Generación cancelada',
                icon: Ban,
                iconClass: '',
            };
        case 'success':
            return {
                tile: 'bg-success-soft text-success',
                text: 'text-muted-foreground',
                label: 'Reporte generado',
                icon: CheckCircle,
                iconClass: '',
            };
        case 'ready':
            return {
                tile: 'bg-muted text-muted-foreground',
                text: 'text-muted-foreground',
                label: 'Listo para generar',
                icon: ShieldCheck,
                iconClass: '',
            };
        default:
            return {
                tile: 'bg-warning-soft text-warning',
                text: 'text-muted-foreground',
                label: 'Bloqueado',
                icon: TriangleAlert,
                iconClass: '',
            };
    }
});

/**
 * Etapas visibles del run (solo presentación, derivadas de `liveStatus`): en cola →
 * calculando y generando archivos → listo. Cada una: `done`, `current` o `todo`.
 */
const runPhases = computed(() => {
    const state = (done: boolean, current: boolean) =>
        done ? 'done' : current ? 'current' : 'todo';

    return [
        {
            key: 'queued',
            label: 'En cola',
            icon: Clock,
            state: state(!isQueued.value, isQueued.value),
        },
        {
            key: 'running',
            label: 'Generando',
            icon: FileCog,
            state: state(isDone.value, isRunning.value && !isQueued.value),
        },
        {
            key: 'done',
            label: 'Excel y PDF listos',
            icon: FileCheck2,
            state: state(isDone.value, false),
        },
    ];
});
</script>

<template>
    <section class="app-section">
        <div class="border-b border-border px-5 py-3.5">
            <SectionHeader
                step="generate"
                hint="Calcula métricas y genera Excel y PDF en segundo plano."
                title="Generar reporte"
                description="Calcula métricas, consolida la nómina y genera los archivos Excel y PDF. El proceso corre en segundo plano; recibirás un correo cuando termine."
            />
        </div>

        <!-- Configuración (izquierda) + estado y acciones (derecha) -->
        <div
            class="grid divide-y divide-border lg:grid-cols-[1fr_0.9fr] lg:divide-x lg:divide-y-0"
        >
            <!-- Configuración seleccionada -->
            <div class="space-y-4 p-5">
                <div class="flex items-start gap-3">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground"
                        aria-hidden="true"
                    >
                        <FileText class="size-[18px]" />
                    </span>
                    <div class="min-w-0">
                        <h3 class="text-sm font-semibold text-foreground">
                            Configuración del reporte
                        </h3>
                        <p class="text-xs text-muted-foreground">
                            Definida en «Configurar reporte»
                        </p>
                    </div>
                </div>

                <dl
                    class="divide-y divide-border rounded-lg border border-border text-sm"
                >
                    <div
                        class="flex items-center justify-between gap-3 px-4 py-2.5"
                    >
                        <dt class="text-muted-foreground">Tipo</dt>
                        <dd class="text-right font-medium text-foreground">
                            {{ reportTypeLabel }}
                        </dd>
                    </div>
                    <div
                        class="flex items-center justify-between gap-3 px-4 py-2.5"
                    >
                        <dt class="text-muted-foreground">Alcance</dt>
                        <dd class="text-right font-medium text-foreground">
                            {{ scopeLabel }}
                        </dd>
                    </div>
                </dl>

                <!-- Solo blockers de NEGOCIO reales (faltan fuentes, incidencias, etc.) —
                     nunca mientras el run activo está procesando: eso tiene su propia
                     tarjeta PROCESSING más abajo (ver Problema 1/5). -->
                <div
                    v-if="!isRunning && displayBlockingReasons.length"
                    class="app-banner app-banner-warning"
                >
                    <TriangleAlert aria-hidden="true" />
                    <div class="min-w-0">
                        <p class="font-medium">Bloqueado — razones:</p>
                        <ul
                            class="mt-1 list-disc space-y-0.5 pl-4 text-xs text-muted-foreground"
                        >
                            <li
                                v-for="reason in displayBlockingReasons"
                                :key="reason"
                            >
                                {{ reason }}
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Reporte anterior disponible aunque el flujo esté bloqueado -->
                <div
                    v-if="hasPreviousReport && !isDone"
                    class="app-banner app-banner-info"
                >
                    <Info aria-hidden="true" />
                    <div class="min-w-0">
                        <p class="font-medium">Reporte anterior disponible</p>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            Generado el {{ previousReportAt }}. Puedes
                            descargarlo mientras se completa la nueva
                            actualización.
                        </p>
                        <div class="mt-2.5 flex flex-wrap gap-2">
                            <Button
                                as="a"
                                variant="outline"
                                size="sm"
                                :href="`/reportes-mensuales/${period?.id}/radiografia.xlsx`"
                            >
                                <FileSpreadsheet aria-hidden="true" />Excel
                                anterior
                            </Button>
                            <Button
                                as="a"
                                variant="outline"
                                size="sm"
                                :href="`/reportes-mensuales/${period?.id}/radiografia.pdf`"
                            >
                                <FileText aria-hidden="true" />PDF anterior
                            </Button>
                            <Button
                                as="a"
                                variant="outline"
                                size="sm"
                                :href="`/reportes-mensuales/${period?.id}/preview`"
                            >
                                <Download aria-hidden="true" />Vista previa
                            </Button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Estado y acciones -->
            <div class="space-y-4 p-5">
                <!-- Estado -->
                <div aria-live="polite">
                    <div class="flex items-start gap-3">
                        <span
                            class="flex size-9 shrink-0 items-center justify-center rounded-lg"
                            :class="statusConfig.tile"
                            aria-hidden="true"
                        >
                            <component
                                :is="statusConfig.icon"
                                class="size-[18px]"
                                :class="statusConfig.iconClass"
                            />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-foreground">
                                {{ statusConfig.label }}
                            </p>
                            <!-- PROCESSING: mensaje fijo de espera, nunca "bloqueado" -->
                            <p
                                v-if="isRunning"
                                class="mt-0.5 text-xs leading-5"
                                :class="statusConfig.text"
                            >
                                Calculando la radiografía y generando Excel y
                                PDF.
                            </p>
                            <p
                                v-else-if="liveLog"
                                class="mt-0.5 truncate text-xs leading-5"
                                :class="statusConfig.text"
                                :title="liveLog"
                            >
                                {{ liveLog }}
                            </p>
                        </div>
                    </div>

                    <!-- Etapas del run: en cola → generando → listo (el conector se llena) -->
                    <ol
                        v-if="isRunning || isDone"
                        class="mt-5 flex items-start"
                        aria-label="Etapas de la generación"
                    >
                        <li
                            v-for="(phase, index) in runPhases"
                            :key="phase.key"
                            class="relative flex min-w-0 flex-1 flex-col items-center text-center"
                            :aria-current="
                                phase.state === 'current' ? 'step' : undefined
                            "
                        >
                            <span
                                v-if="index > 0"
                                class="absolute top-[15px] right-[calc(50%+20px)] h-0.5 w-[calc(100%-40px)] overflow-hidden rounded-full bg-muted"
                                aria-hidden="true"
                            >
                                <span
                                    class="phase-fill block h-full origin-left bg-success"
                                    :class="
                                        phase.state === 'todo'
                                            ? 'scale-x-0'
                                            : 'scale-x-100'
                                    "
                                />
                            </span>
                            <span
                                class="phase-dot flex size-8 items-center justify-center rounded-full border"
                                :class="
                                    phase.state === 'done'
                                        ? 'border-success bg-success text-card'
                                        : phase.state === 'current'
                                          ? 'border-info-border bg-info-soft text-info ring-4 ring-info/10'
                                          : 'border-border bg-muted text-muted-foreground'
                                "
                                aria-hidden="true"
                            >
                                <CheckCircle
                                    v-if="phase.state === 'done'"
                                    class="size-4"
                                />
                                <LoaderCircle
                                    v-else-if="phase.state === 'current'"
                                    class="size-4 animate-spin"
                                />
                                <component
                                    :is="phase.icon"
                                    v-else
                                    class="size-4"
                                />
                            </span>
                            <span
                                class="mt-1.5 w-full truncate px-1 text-xs"
                                :class="
                                    phase.state === 'todo'
                                        ? 'text-muted-foreground'
                                        : 'font-medium text-foreground'
                                "
                                >{{ phase.label }}</span
                            >
                        </li>
                    </ol>

                    <!-- Subtexto de espera + paso actual (PROCESSING) -->
                    <div v-if="isRunning" class="mt-3 space-y-1">
                        <p class="text-xs leading-5 text-muted-foreground">
                            Te enviaremos un correo cuando termine.
                        </p>
                        <p
                            v-if="currentStep && progress === null"
                            class="text-xs font-medium text-foreground"
                        >
                            Procesando: {{ currentStep }}
                        </p>
                    </div>

                    <!-- Barra de progreso -->
                    <div v-if="isRunning && progress !== null" class="mt-3">
                        <div
                            class="mb-1.5 flex items-center justify-between text-xs text-muted-foreground"
                        >
                            <span class="truncate pr-3">
                                <span
                                    v-if="currentStep"
                                    class="font-medium text-foreground"
                                    >{{ currentStep }}</span
                                >
                                <span v-else>Procesando…</span>
                            </span>
                            <span
                                class="shrink-0 font-medium text-foreground tabular-nums"
                                >{{ progress }}%</span
                            >
                        </div>
                        <div
                            class="h-1.5 w-full overflow-hidden rounded-full bg-muted"
                            role="progressbar"
                            :aria-valuenow="progress"
                            aria-valuemin="0"
                            aria-valuemax="100"
                            aria-label="Avance de la generación"
                        >
                            <div
                                class="phase-fill h-full origin-left rounded-full bg-primary"
                                :style="{
                                    transform: `scaleX(${(progress ?? 0) / 100})`,
                                }"
                            />
                        </div>
                    </div>

                    <!-- Timestamps y tiempo transcurrido -->
                    <div
                        v-if="
                            liveQueuedAt ||
                            liveStartedAt ||
                            liveFinishedAt ||
                            elapsedClock
                        "
                        class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground tabular-nums"
                    >
                        <span v-if="liveQueuedAt && !liveStartedAt"
                            >En cola:
                            <span class="font-medium text-foreground">{{
                                liveQueuedAt
                            }}</span></span
                        >
                        <span v-if="liveStartedAt"
                            >Inicio:
                            <span class="font-medium text-foreground">{{
                                liveStartedAt
                            }}</span></span
                        >
                        <span v-if="liveFinishedAt"
                            >Fin:
                            <span class="font-medium text-foreground">{{
                                liveFinishedAt
                            }}</span></span
                        >
                        <span
                            v-if="elapsedClock"
                            class="flex items-center gap-1"
                        >
                            <Clock class="size-3 shrink-0" aria-hidden="true" />
                            {{
                                isRunning
                                    ? 'Tiempo transcurrido'
                                    : 'Tiempo total'
                            }}:
                            <span class="font-medium text-foreground">{{
                                elapsedClock
                            }}</span>
                        </span>
                    </div>

                    <!-- Detalle del error -->
                    <div
                        v-if="isFailed && liveError"
                        class="mt-3 rounded-lg border border-danger-border bg-danger-soft p-3 font-mono text-xs leading-5 break-all whitespace-pre-line text-danger"
                    >
                        {{ liveError }}
                    </div>

                    <!-- Éxito: checklist Excel/PDF + descarga — nunca se adivina la URL: si
                         isDone pero aún no llegó la respuesta real del backend, el botón se
                         muestra deshabilitado en vez de apuntar a un archivo posiblemente
                         equivocado (p. ej. el simple cuando lo generado fue un comparativo). -->
                    <div
                        v-if="isDone"
                        class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs font-medium text-success"
                    >
                        <p class="flex items-center gap-1.5">
                            <CheckCircle
                                class="size-3.5"
                                aria-hidden="true"
                            />Excel listo
                        </p>
                        <p class="flex items-center gap-1.5">
                            <CheckCircle
                                class="size-3.5"
                                aria-hidden="true"
                            />PDF listo
                        </p>
                    </div>
                    <!-- Fix 18-sep-2026: liveExcelUrl/livePdfUrl ya vienen resueltos por el
                         backend contra el ÚLTIMO ÉXITO de esta identidad (ver
                         ReportUploadController::generationProgress() — "independiente de si
                         el intento más reciente... está processing/failed"). Antes este bloque
                         tenía "v-if=!isFailed" y escondía los botones cuando el intento MÁS
                         RECIENTE fallaba, aunque una versión anterior de la MISMA identidad
                         siguiera teniendo Excel/PDF válidos en disco — el usuario solo podía
                         descargarlos desde el módulo de Historial de reportes, nunca desde
                         aquí. -->
                    <p
                        v-if="isFailed && (liveExcelUrl || livePdfUrl)"
                        class="mt-3 text-xs font-medium text-muted-foreground"
                    >
                        El último intento falló, pero la versión anterior
                        generada sigue disponible:
                    </p>
                    <div
                        v-if="isDone || liveExcelUrl || livePdfUrl"
                        class="mt-3 flex flex-wrap gap-2"
                    >
                        <Button
                            v-if="liveExcelUrl"
                            as="a"
                            variant="outline"
                            size="sm"
                            :href="liveExcelUrl"
                        >
                            <FileSpreadsheet aria-hidden="true" />Descargar
                            Excel
                        </Button>
                        <Button
                            v-else-if="isDone"
                            variant="outline"
                            size="sm"
                            disabled
                        >
                            <LoaderCircle
                                class="animate-spin"
                                aria-hidden="true"
                            />Descargar Excel
                        </Button>
                        <Button
                            v-if="livePdfUrl"
                            as="a"
                            variant="outline"
                            size="sm"
                            :href="livePdfUrl"
                        >
                            <FileText aria-hidden="true" />Descargar PDF
                        </Button>
                        <Button
                            v-else-if="isDone"
                            variant="outline"
                            size="sm"
                            disabled
                        >
                            <LoaderCircle
                                class="animate-spin"
                                aria-hidden="true"
                            />Descargar PDF
                        </Button>
                    </div>
                </div>

                <!-- Aviso: la generación tarda más de lo habitual (>5 min corriendo) — nunca
                     marca failed ni bloquea, solo informa; distinto de la alerta dura de
                     "atascado" (30 min) que sí sugiere revisar el worker. -->
                <div v-if="isRunningSlow" class="app-banner app-banner-warning">
                    <Clock aria-hidden="true" />
                    <p class="text-xs leading-5">
                        El reporte está tardando más de lo habitual, pero
                        continúa procesándose.
                    </p>
                </div>

                <!-- Fallo de POLLING (no de generación) — el job puede seguir corriendo en
                     segundo plano; nunca se relanza otro job desde aquí. -->
                <div v-if="pollError" class="app-banner app-banner-warning">
                    <AlertTriangle aria-hidden="true" />
                    <div class="min-w-0 flex-1">
                        <p class="text-xs leading-5">
                            No se pudo actualizar el estado de generación. El
                            proceso puede seguir ejecutándose en segundo plano.
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            class="mt-2"
                            @click="pollProgress"
                        >
                            <RefreshCw aria-hidden="true" />Reintentar consulta
                            de estado
                        </Button>
                    </div>
                </div>

                <!-- Alerta de proceso atascado -->
                <div v-if="liveStuck" class="app-banner app-banner-warning">
                    <AlertTriangle aria-hidden="true" />
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">
                            El proceso lleva más tiempo del esperado
                        </p>
                        <p class="mt-1 text-xs leading-5 text-muted-foreground">
                            {{
                                isQueued
                                    ? 'Lleva más de 5 min en cola sin iniciar.'
                                    : 'Lleva más de 30 min ejecutando.'
                            }}
                            Verifica que el worker esté activo:
                        </p>
                        <code
                            class="mt-2 block rounded-md border border-border bg-card px-3 py-2 font-mono text-[11px] leading-5 break-all text-foreground"
                        >
                            php -d memory_limit=1024M artisan queue:work
                            database --queue=default --tries=1 --timeout=1800
                            --memory=1024 --sleep=3 -vvv
                        </code>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="emit('refresh')"
                            >
                                <RefreshCw aria-hidden="true" />Verificar estado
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
                        </div>
                    </div>
                </div>

                <!-- Aviso corriendo (sin stuck) -->
                <template v-if="isRunning && !liveStuck">
                    <!-- En cola sin worker -->
                    <div v-if="isQueued" class="app-banner app-banner-info">
                        <LoaderCircle class="animate-spin" aria-hidden="true" />
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">
                                Job en cola — esperando worker
                            </p>
                            <p
                                class="mt-1 text-xs leading-5 text-muted-foreground"
                            >
                                Inicia el worker para procesarla. Puedes cerrar
                                esta ventana; te llegará un correo.
                            </p>
                            <code
                                class="mt-2 block rounded-md border border-border bg-card px-3 py-2 font-mono text-[11px] leading-5 break-all text-foreground"
                                >php artisan queue:work --tries=1 --timeout=0
                                -vvv</code
                            >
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
                                    v-if="liveCanProcessNow"
                                    type="button"
                                    variant="soft"
                                    size="sm"
                                    @click="emit('process-now')"
                                >
                                    <DatabaseZap aria-hidden="true" />Procesar
                                    ahora (local)
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="text-danger hover:text-danger"
                                    @click="emit('cancel')"
                                >
                                    <Ban aria-hidden="true" />Cancelar
                                </Button>
                            </div>
                        </div>
                    </div>

                    <!-- Running normalmente -->
                    <div v-else class="app-banner app-banner-info">
                        <Info aria-hidden="true" />
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">
                                La generación corre en segundo plano.
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                Puedes cerrar esta ventana; te avisaremos por
                                correo.
                            </p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    @click="emit('refresh')"
                                >
                                    <RefreshCw aria-hidden="true" />Actualizar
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
                    :disabled="
                        (!canGenerate && !isFailed && !isCancelled) ||
                        isSubmitting
                    "
                    @click="emit('generate')"
                >
                    <LoaderCircle
                        v-if="isSubmitting"
                        class="animate-spin"
                        aria-hidden="true"
                    />
                    <Play v-else aria-hidden="true" />
                    <span v-if="isSubmitting">Enviando...</span>
                    <span v-else-if="isFailed">Reintentar generación</span>
                    <span v-else-if="isCancelled">Reiniciar generación</span>
                    <span v-else-if="isDone">Volver a generar</span>
                    <span v-else-if="hasPreviousReport">Regenerar reporte</span>
                    <span v-else>Generar reporte</span>
                </Button>
            </div>
        </div>
    </section>
</template>

<style scoped>
/* Conectores y barra de avance: se llenan con transform (nunca width). */
.phase-fill {
    transition: transform 600ms var(--ease-out);
}
.phase-dot {
    transition:
        background-color var(--duration-base) var(--ease-out),
        border-color var(--duration-base) var(--ease-out),
        color var(--duration-base) var(--ease-out),
        box-shadow var(--duration-base) var(--ease-out);
}
</style>
