<script setup lang="ts">
/**
 * Pantalla: Estado de Resultados (ruta GET /estado-resultados, módulo `estado_resultados`).
 *
 * Para qué sirve: muestra el Estado de Resultados mensual (Ingresos − OPEX = EBITDA →
 * EBIT → EBT → Utilidad) de un periodo y alcance (consolidado o sucursal), y guía el
 * cierre: carga de fuentes, conciliación banco vs. ERP, revisión/clasificación de
 * movimientos, ajustes contables, gastos financieros, validaciones, comparativas,
 * catálogo de conceptos, aprobación/versiones y exportación a Excel/PDF.
 *
 * Organización (dic-2026): esta página sólo orquesta. Arriba, la barra de comandos
 * (periodo, alcance, UNA acción principal y menú «Más»); luego la franja «Estado del
 * cierre» (ReportStatusBar: estado, qué falta y siguiente paso); después la navegación
 * de dos niveles (ErSectionNav + useErSections: Resultado, Movimientos, Cierre del mes y
 * Configuración) y el panel de la sección activa (components/estado-resultados/secciones).
 * El estado compartido llega a los paneles por provide/inject (erPageContext).
 *
 * De dónde vienen los datos:
 * - Props: EstadoResultadosController::index (periodos mensuales, periodo/alcance
 *   iniciales, aviso de periodo inexistente, slots de carga, tratamientos, estados de
 *   ajuste, permisos `can`, estados del reporte, reglas de carga, tolerancia y alcance
 *   por sucursal del usuario).
 * - Dataset: lo pide useErDataset vía AJAX a GET /estado-resultados/{periodo}/dataset.
 *
 * Rutas a las que llama (a través de los composables de estado-resultados):
 * /{periodo}/dataset, /procesar, /tareas, /cargas, /cargas/noi-corporativo,
 * /cargas/{slot}/archivo/{part}, /cargas/intentos, /clasificar, /aceptar-sugerencias,
 * /ajustes, /ajustes/historial, /historial-clasificacion, /exportar/{excel|pdf},
 * /versiones, /aprobar, /nueva-version, /comparativas, /gastos-financieros,
 * /control-movimientos y el catálogo de conceptos (ver routes/web.php).
 */
import { Head, usePage } from '@inertiajs/vue3';
import { AlertTriangle, History, Inbox, Landmark, Lock } from 'lucide-vue-next';
import { computed, onMounted, provide, ref, watch } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import ClassifyDialog from '@/components/estado-resultados/ClassifyDialog.vue';
import { draftFromMovement } from '@/components/estado-resultados/conceptCatalog';
import type { RuleDraft } from '@/components/estado-resultados/conceptCatalog';
import ConsideredDialog from '@/components/estado-resultados/ConsideredDialog.vue';
import ErCommandBar from '@/components/estado-resultados/ErCommandBar.vue';
import ErLoadingScreen from '@/components/estado-resultados/ErLoadingScreen.vue';
import ErRefreshIndicator from '@/components/estado-resultados/ErRefreshIndicator.vue';
import ErSectionNav from '@/components/estado-resultados/ErSectionNav.vue';
import MovementDetailSheet from '@/components/estado-resultados/MovementDetailSheet.vue';
import { resolveFilter } from '@/components/estado-resultados/movementFilters';
import ReportStatusBar from '@/components/estado-resultados/ReportStatusBar.vue';
import CloseSection from '@/components/estado-resultados/secciones/CloseSection.vue';
import ConfigSection from '@/components/estado-resultados/secciones/ConfigSection.vue';
import MovementsSection from '@/components/estado-resultados/secciones/MovementsSection.vue';
import ResultSection from '@/components/estado-resultados/secciones/ResultSection.vue';
import { TONE_CLS } from '@/components/estado-resultados/types';
import type {
    Movement,
    Permissions,
    TreatmentMeta,
    UploadRules,
} from '@/components/estado-resultados/types';
import VersionHistorySheet from '@/components/estado-resultados/VersionHistorySheet.vue';
import { Button } from '@/components/ui/button';
import { TooltipProvider } from '@/components/ui/tooltip';
import { ER_PAGE } from '@/composables/estado-resultados/erPageContext';
import type { ClearableTable } from '@/composables/estado-resultados/erPageContext';
import { swal } from '@/composables/estado-resultados/erSwal';
import { useCloseRoute } from '@/composables/estado-resultados/useCloseRoute';
import { useErActions } from '@/composables/estado-resultados/useErActions';
import type { ClassifyPayload } from '@/composables/estado-resultados/useErActions';
import {
    tabRequest,
    useErComparatives,
} from '@/composables/estado-resultados/useErComparatives';
import { useErDataset } from '@/composables/estado-resultados/useErDataset';
import { useErGovernance } from '@/composables/estado-resultados/useErGovernance';
import { useErNavigation } from '@/composables/estado-resultados/useErNavigation';
import { useErSections } from '@/composables/estado-resultados/useErSections';
import { useToast } from '@/composables/useToast';

/** Layout de la app con la miga de pan del módulo. */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Estado de Resultados', href: '/estado-resultados' },
        ],
    },
});

/** Props de Inertia entregados por EstadoResultadosController::index. */
const props = defineProps<{
    /** Periodos mensuales (sin TEST-*), del más reciente al más antiguo. */
    periods: Array<{
        id: number;
        code: string;
        label: string;
        start: string;
        end: string;
    }>;
    /** Periodo con que abre la pantalla (`?periodo=` válido o el más reciente). */
    initialPeriodId: number;
    /** Aviso si el periodo del enlace ya no existe (se abrió el más reciente). */
    periodNotice?: string | null;
    /** Alcance inicial (consolidado o sucursal). */
    initialScope: string;
    /** Ranuras de carga de fuentes (EstadoResultadosUploadService::SLOTS). */
    slots: Array<{ key: string; label: string }>;
    /** Catálogo de tratamientos de movimientos (clave, etiqueta, tono, asignable). */
    treatments: TreatmentMeta[];
    /** Estados posibles de un ajuste contable. */
    adjustmentStates: string[];
    /** Permisos del usuario en el módulo (cargar, procesar, clasificar, ajustes, aprobar…). */
    can: Permissions;
    /** Días de tolerancia del cruce banco vs. ERP. */
    toleranceDays: number;
    /** Catálogo de estados del reporte. */
    reportStatuses?: Array<{ key: string; label: string }>;
    /** Tamaño máximo y extensiones permitidas para cargas. */
    uploadRules?: UploadRules;
    /** Alcance de datos por sucursal del usuario (general = puede ver el consolidado). */
    branchScope?: {
        mode: string;
        general: boolean;
        label: string;
        allowed_names?: string[] | null;
    } | null;
}>();

/**
 * Versión a consultar tomada de `?version=` en la URL (entero > 0), o null para
 * la vigente. En SSR no hay `window` y se usa null.
 */
const initialVersion = (() => {
    if (typeof window === 'undefined') {
        return null;
    }

    const v = Number(
        new URLSearchParams(window.location.search).get('version'),
    );

    return Number.isInteger(v) && v > 0 ? v : null;
})();

// ── Estado (refs y computeds antes de cualquier watch) ───────────────────
/** Dataset del periodo/alcance/versión mostrados (fuente única de cifras de la pantalla). */
const data = useErDataset({
    periodId: props.initialPeriodId,
    scope: props.initialScope,
    version: initialVersion,
});
const { periodId, scope, scopes, dataset, loading, loadError, version } = data;
/** Gobierno del reporte: versión consultada, historial, aprobación y bloqueo de solo lectura. */
const gov = useErGovernance({
    url: data.url,
    dataset,
    viewVersion: data.viewVersion,
    periodId,
    loadDataset: data.loadDataset,
    can: props.can,
});
const report = gov.report;
const lockReason = gov.lockReason;
/** Versión congelada (aprobada o sustituida): sus cifras ya no son preliminares ni tienen pendientes. */
const isSnapshot = computed(() => report.value?.source === 'snapshot');
/**
 * Motivos de "preliminar" según el backend (o la ruta de cierre si no llega).
 * Una versión congelada nunca es preliminar. Usa `route`, declarado más abajo:
 * es válido porque el computed se evalúa de forma perezosa.
 */
const preliminaryReasons = computed<string[]>(() =>
    isSnapshot.value
        ? []
        : report.value
          ? report.value.preliminary
              ? report.value.preliminary_reasons
              : []
          : route.blockers.value,
);
/** Sin estados de cuenta ni movimientos del banco: no hay nada que revisar ni validar todavía. */
const noBankData = computed(() => {
    const d = dataset.value;

    return (
        !!d &&
        d.conciliation.movimientos_en_periodo === 0 &&
        d.conciliation.pendientes.count === 0 &&
        d.sources.cuentas.every((c) => !c.upload)
    );
});
/** Panel lateral del historial de versiones abierto. */
const historyOpen = ref(false);
/** Versión aprobada con el modelo anterior (sin meta.model): se avisa y se muestra tal cual. */
const legacyModel = computed(
    () => !!dataset.value && !dataset.value.meta.model,
);

// Variación de las tarjetas: comparativa contra el periodo anterior (consulta ligera aparte).
/** Prefijo de la app (props compartidos de Inertia) para armar URLs. */
const base = ref((usePage().props as { base?: string }).base ?? '');
/** Comparativa ligera (sólo «anterior», sin gráficas) para la variación de las tarjetas KPI. */
const kpiComp = useErComparatives(base);
/**
 * Revisión de los datos mostrados: huella del dataset + estado y versión del reporte.
 * Entra en la clave de caché de comparativas y gastos financieros para invalidarlas.
 */
const compRev = computed(() => {
    const m = dataset.value?.meta;

    return m
        ? `${m.dataset_hash}:${m.report?.status ?? ''}:${m.report?.version_id ?? ''}`
        : null;
});
/** Qué se está cargando, para la pantalla de carga y el indicador de actualización. */
const loadingContext = computed(() => {
    const p = props.periods.find((x) => x.id === periodId.value);
    const s = scopes.value.find((x) => x.key === scope.value);

    return [p?.label, s?.label].filter(Boolean).join(' · ') || null;
});
const toast = useToast();
/** Al montar, avisa si el periodo del enlace ya no existía y se abrió otro. */
onMounted(() => {
    if (props.periodNotice) {
        toast.info(props.periodNotice);
    }
});
/** Par actual vs. periodo anterior para las tarjetas KPI (null mientras carga). */
const kpiPair = computed(() => kpiComp.data.value?.modes.anterior ?? null);
/** Ruta de cierre: pasos y bloqueos derivados del dataset. */
const route = useCloseRoute(dataset);
/** Navegación entre pestañas (sincronizada con la URL). */
const nav = useErNavigation();
// «Ver qué falta» desde el estado del reporte (ReportStatusPill) sin pasar por la barra de comandos.
provide('er:goFuentes', () => nav.go('fuentes'));
/** Acciones de escritura (cargar, procesar, clasificar, ajustes, exportar). */
const actions = useErActions({
    url: data.url,
    scope,
    scopeQuery: data.scopeQuery,
    loadDataset: data.loadDataset,
    can: props.can,
    toleranceDays: props.toleranceDays,
    blockers: () => preliminaryReasons.value,
    lockReason: () => lockReason.value,
    uploadRules: props.uploadRules ?? null,
});

/** Permisos efectivos: en una versión de solo lectura nadie modifica nada. */
const canWrite = computed(() => ({
    cargar: props.can.cargar && !lockReason.value,
    clasificar: props.can.clasificar && !lockReason.value,
    ajustes: props.can.ajustes && !lockReason.value,
}));
/** Nota para la tabla de movimientos con cuántos movimientos de nómina/DG se ocultaron por permisos. */
const hiddenNote = computed(() => {
    const r = dataset.value?.meta.redactions;

    if (!r || (!r.nomina && !r.dg)) {
        return null;
    }

    const n = r.hidden_movements.nomina + r.hidden_movements.dg;

    return n
        ? `${n} movimiento(s) de ${[r.nomina ? 'nómina' : null, r.dg ? 'DG' : null].filter(Boolean).join(' y ')} ocultos por permisos`
        : null;
});
/** Índice de movimientos del dataset por huella (fingerprint). */
const movementByFp = computed(
    () =>
        new Map(
            (dataset.value?.movements ?? []).map((m) => [m.fingerprint, m]),
        ),
);
/** Busca un movimiento por huella (null si no está en este alcance o está oculto). */
const lookup = (fp: string) => movementByFp.value.get(fp) ?? null;

/** Tabla de movimientos montada (la registra MovementsSection; sirve para limpiar su selección). */
const table = ref<ClearableTable | null>(null);
/** Hoja de detalle de movimiento abierta y su movimiento. */
const detailOpen = ref(false);
const detailMovement = ref<Movement | null>(null);
/** Diálogo de clasificación abierto y los movimientos a clasificar. */
const classifyOpen = ref(false);
const classifyItems = ref<Movement[]>([]);
/** Destino ya elegido al abrir «Clasificar» (mover en el Cuadre). */
const classifyInitial = ref<string | null>(null);
/** Diálogo «Ya considerado» abierto y sus movimientos. */
const considerOpen = ref(false);
const considerItems = ref<Movement[]>([]);
/** Alta de regla del catálogo precargada desde el detalle de un movimiento. */
const catalogPrefill = ref<Partial<RuleDraft> | null>(null);

/**
 * Clases de color (Tailwind) del tono de un tratamiento.
 * @param t Clave del tratamiento.
 * @returns Clases de TONE_CLS; «muted» si no se conoce.
 */
const toneOf = (t: string) => {
    const meta = props.treatments.find((x) => x.key === t);

    return TONE_CLS[meta?.tone ?? 'muted'] ?? TONE_CLS.muted;
};

/** Título (en minúsculas) de una sección del estado de resultados; si no es sección, la clave. */
const sectionTitle = (key: string) => {
    const b = dataset.value?.statement.find((x) => x.key === key);

    return b?.type === 'section' ? b.title.toLowerCase() : key;
};
/** Traduce una clave de filtro de movimientos a su definición (etiqueta + predicado). */
const resolve = (key: string) =>
    resolveFilter(key, { treatments: props.treatments, sectionTitle });

/** Secciones (Resultado, Movimientos, Cierre del mes, Configuración) y sus pestañas con pendientes. */
const sec = useErSections({
    dataset,
    isSnapshot,
    steps: route.steps,
    tab: nav.tab,
});
/** La ruta de cierre pide procesar la conciliación (acción principal de la barra). */
const needsProcess = computed(
    () => !!route.steps.value.find((s) => s.key === 'procesar' && !s.done),
);

/** Al recalcular, el detalle abierto se refresca con la versión nueva del movimiento. */
watch(version, () => {
    const fp = detailMovement.value?.fingerprint;

    if (fp) {
        detailMovement.value =
            dataset.value?.movements.find((m) => m.fingerprint === fp) ?? null;
    }
});
/**
 * Las tarjetas comparan contra el periodo anterior (sólo cifras en vivo del periodo vigente).
 * La revisión (huella + estado del reporte) entra en la clave de caché: tras clasificar,
 * ajustar, procesar o aprobar, tarjetas y comparativas se recalculan solas.
 */
watch(
    () =>
        [
            dataset.value?.meta.period.id,
            dataset.value?.meta.scope.key,
            compRev.value,
        ] as const,
    async ([pid, sc, rev]) => {
        if (pid && sc) {
            await kpiComp.load({
                periodId: pid,
                scope: sc,
                modes: ['anterior'],
                charts: false,
                rev,
            });
            // Precarga la pestaña Comparativas en segundo plano (misma clave que usa el panel).
            setTimeout(() => kpiComp.prefetch(tabRequest(pid, sc, rev)), 800);
        }
    },
);
/** Al cambiar de periodo se limpian selección de tabla, paso fijado y filtro de movimientos. */
watch(periodId, () => {
    table.value?.clearSelection();
    nav.selectedStep.value = null;
    nav.movementFilter.value = null;
});

// ── Interacciones ────────────────────────────────────────────────────────
/** Abre la hoja de detalle de un movimiento. */
function openDetail(m: Movement): void {
    detailMovement.value = m;
    detailOpen.value = true;
}

/**
 * Abre el diálogo de clasificación con los movimientos de esas huellas (cierra el
 * detalle). Si ninguna huella está en el dataset, no abre nada.
 */
function openClassify(
    fingerprints: string[],
    initial: string | null = null,
): void {
    const set = new Set(fingerprints);
    classifyItems.value = (dataset.value?.movements ?? []).filter((m) =>
        set.has(m.fingerprint),
    );
    classifyInitial.value = initial;
    detailOpen.value = false;

    if (classifyItems.value.length) {
        classifyOpen.value = true;
    }
}

/** Envía la clasificación del diálogo; si se guardó, lo cierra y limpia la selección. */
async function submitClassify(payload: {
    treatment: string;
    notes: string;
}): Promise<void> {
    const ok = await actions.classify(
        classifyItems.value.map((m) => m.fingerprint),
        payload,
    );

    if (ok) {
        classifyOpen.value = false;
        table.value?.clearSelection();
    }
}

/** Abre «Ya considerado» (total o parcial) con los movimientos de esas huellas. */
function openConsider(fingerprints: string[]): void {
    const set = new Set(fingerprints);
    considerItems.value = (dataset.value?.movements ?? []).filter((m) =>
        set.has(m.fingerprint),
    );
    detailOpen.value = false;

    if (considerItems.value.length) {
        considerOpen.value = true;
    }
}

/** Guarda «Ya considerado» (mismo /clasificar, con motivo y reparto). */
async function submitConsider(payload: ClassifyPayload): Promise<void> {
    if (
        await actions.classify(
            considerItems.value.map((m) => m.fingerprint),
            payload,
        )
    ) {
        considerOpen.value = false;
        table.value?.clearSelection();
    }
}

/** Deshace la clasificación manual de un movimiento (pide el motivo para la bitácora). */
async function revertMovement(fp: string): Promise<void> {
    const r = await swal.fire({
        icon: 'question',
        title: '¿Deshacer la clasificación manual?',
        text: 'Vuelve a la regla automática y quita un «Ya considerado» parcial. Queda en la bitácora.',
        input: 'text',
        inputValue: 'Se deshace la clasificación manual.',
        inputValidator: (v: string) =>
            v.trim().length >= 3 ? null : 'Escribe el motivo.',
        showCancelButton: true,
        confirmButtonText: 'Deshacer',
        cancelButtonText: 'Cancelar',
    });

    if (r.isConfirmed) {
        await actions.revert([fp], String(r.value).trim());
    }
}

/** Precarga una regla del catálogo a partir de un movimiento y abre la pestaña Catálogo. */
function createRuleFrom(m: Movement): void {
    detailOpen.value = false;
    catalogPrefill.value = draftFromMovement(
        m,
        props.treatments.filter((t) => t.assignable).map((t) => t.key),
    );
    nav.go('catalogo');
}

/** «Este y todos los que vengan» (desde Clasificar): cierra y abre la regla precargada en el catálogo. */
function ruleFromClassify(draft: Partial<RuleDraft>): void {
    classifyOpen.value = false;
    detailOpen.value = false;
    openCatalogWith(draft);
}

/** Abre el alta del catálogo con una regla precargada (desde «Clasificar grupo»). */
function openCatalogWith(draft: Partial<RuleDraft>): void {
    catalogPrefill.value = draft;
    nav.go('catalogo');
}

/**
 * Acepta las sugerencias de esos movimientos; si se aplicaron, limpia la selección.
 * @param ask false sólo desde la cola guiada / detalle (acción explícita de un movimiento).
 */
async function accept(fingerprints: string[], ask: boolean): Promise<void> {
    if (await actions.acceptSuggestions(fingerprints, ask)) {
        table.value?.clearSelection();
    }
}

/** Abre el detalle de un movimiento por huella (desde Validación); si no está visible, lo explica. */
function openByFingerprint(fp: string): void {
    const m = lookup(fp);

    if (m) {
        openDetail(m);
    } else {
        // Oculto por permisos o fuera del alcance: se explica, no se falla en silencio.
        actions.showError(
            new Error(
                'Ese movimiento no está disponible en esta vista (puede estar fuera del alcance elegido o restringido por permisos).',
            ),
            'No se puede abrir el movimiento',
        );
    }
}

/** Abre el historial de versiones y lo carga del servidor. */
async function openHistory(): Promise<void> {
    historyOpen.value = true;
    await gov.loadHistory();
}

/** Elige una versión en el historial (null = vigente) y cierra el panel. */
function onVersionPick(v: number | null): void {
    historyOpen.value = false;
    gov.viewVersion(v);
}

/** URL de la bitácora de intentos de carga (sólo para quien puede cargar). */
const attemptsUrl = computed(() =>
    props.can.cargar ? data.url('/cargas/intentos') : null,
);

/** URL del historial de clasificación de un movimiento. */
const historyUrl = (fp: string) =>
    data.url(`/historial-clasificacion?fingerprint=${encodeURIComponent(fp)}`);

// Estado compartido con los paneles de cada sección (components/estado-resultados/secciones).
provide(ER_PAGE, {
    data,
    nav,
    actions,
    can: props.can,
    treatments: props.treatments,
    uploadRules: props.uploadRules,
    periods: props.periods,
    base,
    lockReason,
    canWrite,
    compRev,
    kpiPair,
    kpiLoading: kpiComp.loading,
    hiddenNote,
    attemptsUrl,
    catalogPrefill,
    table,
    toneOf,
    resolve,
    openDetail,
    openClassify,
    openConsider,
    accept,
    openByFingerprint,
    createRuleFrom,
    openCatalogWith,
});
</script>

<template>
    <Head title="Estado de Resultados" />
    <TooltipProvider :delay-duration="150">
        <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
            <!-- Encabezado de la página -->
            <AppPageHeader
                title="Estado de Resultados"
                subtitle="Cuánto ingresó, cuánto costó operar y cuánto quedó en el mes. Haz clic en cualquier cifra para ver de dónde sale."
            />

            <!-- Barra de comandos: periodo, alcance, UNA acción principal y menú «Más» -->
            <ErCommandBar
                v-if="periods.length"
                v-model:period-id="periodId"
                v-model:scope="scope"
                :periods="periods"
                :scopes="scopes"
                :dataset="dataset"
                :loading="loading"
                :processing="actions.processing.value"
                :can="can"
                :complete="!preliminaryReasons.length"
                :snapshot="isSnapshot"
                :blockers="preliminaryReasons"
                :lock-reason="lockReason"
                :needs-process="needsProcess"
                :approving="gov.approving.value"
                :reopening="gov.reopening.value"
                @process="actions.process()"
                @export="actions.exportFile"
                @approve="gov.approve"
                @reopen="gov.openNewVersion"
                @history="openHistory"
            />

            <!-- Sin periodos mensuales: estado vacío; si hay, el contenido del reporte -->
            <AppEmptyState
                v-if="!periods.length"
                title="Todavía no hay periodos mensuales"
                message="Crea el periodo del mes en el módulo Periodos; después podrás generar aquí su Estado de Resultados."
            >
                <template #icon>
                    <Landmark class="size-6" />
                </template>
            </AppEmptyState>

            <template v-else>
                <!-- Error al recargar con un dataset ya mostrado: se conserva lo último y se ofrece reintentar -->
                <div
                    v-if="loadError && dataset"
                    role="alert"
                    class="app-banner app-banner-danger"
                >
                    <AlertTriangle />
                    <div>
                        <p class="font-semibold">
                            {{
                                data.reloadFailed.value
                                    ? 'No se pudo actualizar: te mostramos lo último que se cargó'
                                    : 'No se pudo calcular el Estado de Resultados'
                            }}
                        </p>
                        <p class="mt-0.5 text-muted-foreground">
                            {{ loadError }}
                        </p>
                        <Button
                            size="sm"
                            variant="outline"
                            class="mt-3"
                            @click="data.loadDataset()"
                        >
                            Intentar de nuevo
                        </Button>
                    </div>
                </div>

                <!-- Pantalla de carga (o de error) mientras no hay dataset que mostrar -->
                <ErLoadingScreen
                    v-if="!dataset && (loading || loadError)"
                    :key="`${periodId}|${scope}`"
                    :context="loadingContext"
                    :since="data.loadingSince.value"
                    :error="loading ? null : loadError"
                    cancellable
                    @retry="data.loadDataset()"
                    @cancel="data.abort()"
                />

                <!-- Contenido del reporte (se re-monta al cambiar periodo o alcance) -->
                <Transition name="er-fade" mode="out-in">
                    <div
                        v-if="dataset"
                        :key="dataset.meta.period.id + dataset.meta.scope.key"
                        class="space-y-6 transition-opacity"
                        :class="loading ? 'pointer-events-none opacity-60' : ''"
                        :aria-busy="loading"
                    >
                        <!-- Indicador de actualización y notas informativas (modelo anterior, acceso por sucursal, datos ocultos) -->
                        <ErRefreshIndicator
                            :active="loading || !!data.autoRefreshing.value"
                            :label="
                                data.autoRefreshing.value
                                    ? 'la clasificación con las reglas nuevas'
                                    : loadingContext
                            "
                        />
                        <p
                            v-if="legacyModel"
                            class="app-banner app-banner-info"
                            role="note"
                        >
                            <History />
                            <span
                                ><b>Versión con modelo anterior.</b> Se aprobó
                                antes del modelo de un solo EBITDA: se muestra
                                tal como se aprobó y algunas cifras (OPEX total,
                                márgenes) pueden no estar disponibles.</span
                            >
                        </p>
                        <p
                            v-if="branchScope && !branchScope.general"
                            class="app-banner bg-muted/50 [&>svg]:text-muted-foreground"
                            role="note"
                        >
                            <Lock />
                            <span
                                >Tu acceso está limitado a
                                <b>{{ branchScope.label }}</b
                                >: no ves el consolidado ni los gastos
                                centralizados.</span
                            >
                        </p>
                        <p
                            v-if="dataset.meta.redactions?.message"
                            class="app-banner bg-muted/50 [&>svg]:text-muted-foreground"
                            role="note"
                        >
                            <Lock />
                            <span
                                >{{ dataset.meta.redactions.message }} Los
                                totales y los resultados sí incluyen esos
                                importes.</span
                            >
                        </p>

                        <!-- Estado del cierre: en qué va el mes, qué falta y el siguiente paso -->
                        <ReportStatusBar
                            :report="report"
                            :dataset="dataset"
                            :steps="route.steps.value"
                            :no-data="noBankData"
                            :show-route="!lockReason"
                            :show-missing="
                                !isSnapshot && nav.tab.value !== 'fuentes'
                            "
                            :can-approve="!!can.aprobar"
                            :viewing-historic="gov.viewingHistoric.value"
                            @back-to-current="gov.viewVersion(null)"
                            @go="(t, f) => nav.go(t, f)"
                        />

                        <!-- Navegación: secciones (nivel 1) y sus pestañas (nivel 2); ancla para los «ir a» -->
                        <span id="er-tabs-anchor" class="block scroll-mt-2" />
                        <ErSectionNav
                            v-model="nav.tab.value"
                            :sections="sec.sections.value"
                            :active-section="sec.activeSection.value"
                            @section="sec.selectSection"
                        />

                        <!-- Panel de la sección activa (cada sección pinta su pestaña) -->
                        <Transition name="er-fade" mode="out-in">
                            <ResultSection
                                v-if="sec.activeSection.value === 'resultado'"
                                key="resultado"
                                :dataset="dataset"
                                :tab="nav.tab.value"
                            />
                            <MovementsSection
                                v-else-if="
                                    sec.activeSection.value === 'movimientos'
                                "
                                key="movimientos"
                                :dataset="dataset"
                                :tab="nav.tab.value"
                            />
                            <CloseSection
                                v-else-if="sec.activeSection.value === 'cierre'"
                                key="cierre"
                                :dataset="dataset"
                                :tab="nav.tab.value"
                            />
                            <ConfigSection
                                v-else
                                key="configuracion"
                                :dataset="dataset"
                            />
                        </Transition>
                    </div>
                </Transition>

                <!-- Estado vacío: sin dataset, sin carga y sin error -->
                <AppEmptyState
                    v-if="!dataset && !loading && !loadError"
                    title="Elige un periodo para empezar"
                    message="Selecciona el mes en la barra de arriba para generar su Estado de Resultados."
                >
                    <template #icon>
                        <Inbox class="size-6" />
                    </template>
                </AppEmptyState>
            </template>
        </div>

        <!-- Hojas y diálogos globales: detalle de movimiento, clasificación e historial de versiones -->
        <MovementDetailSheet
            v-model:open="detailOpen"
            :movement="detailMovement"
            :history-url="historyUrl"
            :can-classify="can.clasificar"
            :lock-reason="lockReason"
            :lookup="lookup"
            :tone-of="toneOf"
            @classify="openClassify"
            @open-movement="openDetail"
            :can-create-rule="!!can.catalogo"
            @create-rule="createRuleFrom"
            @accept-suggestion="(fp) => accept([fp], false)"
            @consider="openConsider"
            @revert="revertMovement"
        />
        <ClassifyDialog
            v-model:open="classifyOpen"
            :items="classifyItems"
            :treatments="treatments"
            :saving="actions.classifying.value"
            :initial-treatment="classifyInitial"
            :can-catalog="!!can.catalogo"
            @submit="submitClassify"
            @make-rule="ruleFromClassify"
        />
        <ConsideredDialog
            v-model:open="considerOpen"
            :items="considerItems"
            :treatments="treatments"
            :saving="actions.classifying.value"
            @submit="submitConsider"
        />
        <VersionHistorySheet
            v-model:open="historyOpen"
            :history="gov.history.value"
            :loading="gov.historyLoading.value"
            :viewing="data.viewVersion.value"
            :report="report"
            @view="onVersionPick"
        />
    </TooltipProvider>
</template>

<style>
/* Sólo lo que Tailwind no cubre: transiciones de Vue y la animación de entrada de la cascada. */
.er-fade-enter-active,
.er-fade-leave-active {
    transition:
        opacity 180ms var(--ease-out, ease),
        transform 180ms var(--ease-out, ease);
}
.er-fade-enter-from,
.er-fade-leave-to {
    opacity: 0;
    transform: translateY(4px);
}
.er-slide-enter-active,
.er-slide-leave-active {
    transition:
        opacity 200ms var(--ease-out, ease),
        transform 200ms var(--ease-out, ease);
}
.er-slide-enter-from {
    opacity: 0;
    transform: translateX(16px);
}
.er-slide-leave-to {
    opacity: 0;
    transform: translateX(-16px);
}
@keyframes er-grow {
    from {
        transform: scaleY(0);
    }
    to {
        transform: scaleY(1);
    }
}
.er-grow {
    transform-origin: bottom;
    animation: er-grow 620ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
}
.er-grow.er-grow-down {
    transform-origin: top;
}
@media (prefers-reduced-motion: reduce) {
    .er-grow,
    .er-fade-enter-active,
    .er-fade-leave-active,
    .er-slide-enter-active,
    .er-slide-leave-active {
        animation: none;
        transition: none;
    }
}
</style>
