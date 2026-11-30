<script setup lang="ts">
/**
 * Pantalla: DASHBOARD / Resumen ejecutivo (/dashboard).
 *
 * Para qué sirve: muestra los KPI financieros de la radiografía del periodo
 * (EBITDA, margen, OPEX, colocación, recuperación, cartera, mora,
 * colaboradores), la tendencia mensual EBITDA vs OPEX y las gráficas de
 * categoría EBITDA, mora por antigüedad y colocación vs recuperación, para
 * todas las sucursales o una sola, con exportación a PDF/Excel.
 *
 * Origen de los datos: `App\Http\Controllers\DashboardController@index`
 * renderiza `Dashboard` de forma DIFERIDA: solo envía periodos con
 * radiografía, sucursales del alcance del usuario, alcance y periodo inicial
 * (`deferred=true`); los KPI y gráficas se piden al montar. Si no hay ningún
 * periodo generado llega `hasData=false`.
 *
 * Rutas que usa:
 * - GET /dashboard-data?period_id&branch_id   KPI + gráficas (DashboardController@data)
 * - GET /dashboard-trend?branch_id            tendencia mensual (DashboardController@trend)
 * - /dashboard/exportar.pdf y /dashboard/exportar.xlsx   exportación (permiso reportes.exportar)
 * - Accesos rápidos: /historico-general, /periodos, /asignaciones-empleado-sucursal, /reportes-mensuales
 */
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarRange,
    ChevronRight,
    FileSpreadsheet,
    FolderOpen,
    LoaderCircle,
    RefreshCw,
    Users,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import DashboardChartPanel from '@/components/dashboard/DashboardChartPanel.vue';
import DashboardExportActions from '@/components/dashboard/DashboardExportActions.vue';
import DashboardSummary from '@/components/dashboard/DashboardSummary.vue';
import SelectField from '@/components/forms/SelectField.vue';
import { Button } from '@/components/ui/button';
import { chartColors } from '@/lib/chart-theme';
import { moneyCompact } from '@/lib/format';
import { dashboard } from '@/routes';

// Migas de pan del layout.
defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
    },
});

/** KPI del periodo/alcance tal como los devuelve /dashboard-data. */
type Kpis = {
    period_label: string;
    period_id: number;
    ebitda: number;
    margen_ebitda: number;
    opex: number;
    colocacion: number;
    recuperacion: number;
    cartera: number;
    mora_pct: number;
    colaboradores: number;
};

/** Datos de las gráficas: buckets de mora, categorías EBITDA y filas por sucursal. */
type ChartsData = {
    moraBuckets: { label: string; valor: number }[];
    categorias: { nombre: string; ebitda: number; categoria: string }[];
    categoriaLabels: string[];
    categoriaCounts: number[];
    categoriaColors: string[];
    sucursalRows: {
        sucursal: string;
        colocacion: number;
        recuperacion: number;
    }[];
};

/** Punto de la tendencia mensual; `available=false` = sin radiografía ese mes (valores null). */
type TrendPoint = {
    label: string;
    period_id?: number;
    ebitda: number | null;
    opex: number | null;
    available?: boolean;
};

/** Alcance efectivo de los datos: general (consolidado) o una sucursal. */
type ScopeInfo = {
    type: 'general' | 'branch';
    branch_id: number | null;
    branch_name: string | null;
    available: boolean;
};

/**
 * Props de DashboardController@index.
 * - hasData: existe al menos un periodo con radiografía generada.
 * - periods / branches: catálogos de los filtros (sucursales ya limitadas al alcance).
 * - kpis / charts / scope / scopeUnavailable: datos iniciales (vacíos en modo diferido).
 * - initialPeriodId: periodo a cargar al montar (el más reciente).
 * - deferred: los datos se piden a /dashboard-data al montarse.
 */
const props = defineProps<{
    hasData: boolean;
    periods?: { id: number; label: string }[];
    branches?: { id: number; name: string }[];
    kpis?: Kpis | null;
    charts?: ChartsData | null;
    scope?: ScopeInfo;
    scopeUnavailable?: boolean;
    // Carga diferida: la página abre sin cifras y las pide a /dashboard-data al montarse.
    initialPeriodId?: number;
    deferred?: boolean;
}>();

// Alcance del usuario (Fase 6.4, otro módulo) y permisos de acción — solo UX: la
// autorización real vive en el backend (DataScopeService / permission:*).
const page = usePage();
/** Datos de autenticación compartidos por Inertia (permisos y alcance de datos). */
const auth = computed(
    () =>
        (
            page.props as {
                auth?: {
                    permissions?: string[];
                    dataScope?: { general?: boolean } | null;
                };
            }
        ).auth,
);
/** Muestra los botones de exportar si tiene `reportes.exportar` (o si no llegó la lista de permisos). */
const canExport = computed(() => {
    const perms = auth.value?.permissions;

    return !Array.isArray(perms) || perms.includes('reportes.exportar');
});
/** El usuario tiene alcance general (puede ver el consolidado de todas las sucursales). */
const isGeneralUser = computed(() => auth.value?.dataScope?.general !== false);

// Copias locales de los datos: se reemplazan con cada respuesta de /dashboard-data.
const kpis = ref<Kpis | null | undefined>(props.kpis);
const charts = ref<ChartsData | null | undefined>(props.charts);
const scope = ref<ScopeInfo | undefined>(props.scope);
/** La sucursal elegida no tiene radiografía en el periodo. */
const scopeUnavailable = ref(props.scopeUnavailable ?? false);
/** Periodo elegido: el de los KPI recibidos, el inicial o el primero del catálogo. */
const selectedPeriodId = ref<string | number>(
    props.kpis?.period_id ??
        props.initialPeriodId ??
        props.periods?.[0]?.id ??
        '',
);
// '' = Todas las sucursales. Un usuario restringido llega con su sucursal ya resuelta por el backend.
const selectedBranchId = ref<string | number>(props.scope?.branch_id ?? '');

/** Cargando KPI/gráficas (arranca en true en modo diferido). */
const loading = ref(!!props.deferred && props.hasData);
/** Mensaje de error de la última carga de datos (null = sin error). */
const loadError = ref<string | null>(null);

// Estado de la tendencia mensual (se carga aparte de los KPI).
const trend = ref<TrendPoint[]>([]);
const trendScopeLabel = ref<string>('');
const trendLoading = ref(true);
const trendError = ref(false);

/** Sucursal elegida como número, o null para todas. */
const branchIdOrNull = () =>
    selectedBranchId.value ? Number(selectedBranchId.value) : null;
/** Nombre legible del alcance elegido ("Todas las sucursales" o el nombre de la sucursal). */
const scopeLabel = computed(() => {
    const id = branchIdOrNull();

    if (!id) {
        return 'Todas las sucursales';
    }

    return (
        props.branches?.find((b) => b.id === id)?.name ??
        scope.value?.branch_name ??
        'Sucursal'
    );
});

// ── Datos del periodo/sucursal ─────────────────────────────────────────────────
// Fase 7.4/8.5: ya NO se bloquea la pantalla completa al cambiar un filtro — solo
// las tarjetas/gráficas muestran su estado de carga. Cambiar rápido entre periodos o
// sucursales nunca pinta una respuesta vieja: cada petición aborta la anterior y,
// además, su número de secuencia debe seguir siendo el vigente al llegar.
let dataController: AbortController | null = null;
let dataSeq = 0;

/**
 * Pide a /dashboard-data los KPI y gráficas del periodo y sucursal. Aborta la
 * petición anterior y descarta respuestas fuera de secuencia. Si la respuesta trae
 * `hasData=false` limpia KPI y gráficas (no conserva las del periodo anterior);
 * los errores se muestran en español.
 */
async function loadPeriod(periodId: number, branchId: number | null) {
    dataController?.abort();
    const ctrl = new AbortController();
    dataController = ctrl;
    const seq = ++dataSeq;
    loading.value = true;
    loadError.value = null;

    try {
        const params = new URLSearchParams({ period_id: String(periodId) });

        if (branchId) {
            params.set('branch_id', String(branchId));
        }

        const resp = await fetch(`/dashboard-data?${params.toString()}`, {
            signal: ctrl.signal,
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        if (!resp.ok) {
            const body = await resp.json().catch(() => null);

            throw new Error(
                body?.message || `El servidor respondió ${resp.status}.`,
            );
        }

        const json = await resp.json();

        if (seq !== dataSeq) {
            return;
        }

        if (json.hasData) {
            kpis.value = json.kpis ?? null;
            charts.value = json.charts ?? null;
            scope.value = json.scope;
            scopeUnavailable.value = !!json.scopeUnavailable;
        } else {
            // Periodo sin radiografía: se limpian las cifras para no dejar a la vista
            // KPI y gráficas del periodo anterior como si fueran del elegido.
            kpis.value = null;
            charts.value = null;
            scope.value = json.scope ?? scope.value;
            scopeUnavailable.value = !!json.scopeUnavailable;
        }
    } catch (e: unknown) {
        if (
            (e as { name?: string })?.name === 'AbortError' ||
            seq !== dataSeq
        ) {
            return;
        }

        // fetch() sin respuesta (red caída/servidor inaccesible) lanza TypeError con un
        // texto del navegador en inglés: se reemplaza por un mensaje que diga qué hacer.
        loadError.value =
            e instanceof TypeError
                ? 'Sin conexión con el servidor. Revisa tu red e intenta de nuevo.'
                : (e as Error)?.message ||
                  'No se pudo actualizar el Dashboard.';
    } finally {
        if (seq === dataSeq) {
            loading.value = false;
        }
    }
}

// ── Tendencia (Fase 7.1: sigue el alcance elegido) ────────────────────────────
// Se pide aparte (nunca bloquea KPI/gráficas) y SOLO cuando cambia la sucursal: es
// la misma para cualquier periodo. Memo local por alcance para que volver a una
// sucursal ya vista sea instantáneo; la frescura la garantiza la caché del backend
// (por versión del resumen de cada periodo).
const trendMemo = new Map<string, { trend: TrendPoint[]; label: string }>();
let trendController: AbortController | null = null;
let trendSeq = 0;

/**
 * Carga la tendencia EBITDA/OPEX del alcance actual desde /dashboard-trend.
 * Usa el memo local salvo con `force` (botón Reintentar); aborta la petición
 * previa y descarta respuestas fuera de secuencia.
 */
async function loadTrend(force = false) {
    const branchId = branchIdOrNull();
    const key = branchId ? `b${branchId}` : 'general';
    const memo = trendMemo.get(key);

    trendController?.abort();

    if (memo && !force) {
        trend.value = memo.trend;
        trendScopeLabel.value = memo.label;
        trendLoading.value = false;
        trendError.value = false;

        return;
    }

    const ctrl = new AbortController();
    trendController = ctrl;
    const seq = ++trendSeq;
    trendLoading.value = true;
    trendError.value = false;

    try {
        const params = new URLSearchParams();

        if (branchId) {
            params.set('branch_id', String(branchId));
        }

        const qs = params.toString();
        const resp = await fetch(`/dashboard-trend${qs ? `?${qs}` : ''}`, {
            signal: ctrl.signal,
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        if (!resp.ok) {
            throw new Error(`HTTP ${resp.status}`);
        }

        const json = await resp.json();

        if (seq !== trendSeq) {
            return;
        }

        const entry = {
            trend: (json.trend ?? []) as TrendPoint[],
            label: json.scope?.label ?? scopeLabel.value,
        };
        trendMemo.set(key, entry);
        trend.value = entry.trend;
        trendScopeLabel.value = entry.label;
    } catch (e: unknown) {
        if (
            (e as { name?: string })?.name === 'AbortError' ||
            seq !== trendSeq
        ) {
            return;
        }

        trendError.value = true;
    } finally {
        if (seq === trendSeq) {
            trendLoading.value = false;
        }
    }
}

/** Al montar: si hay datos, carga el periodo inicial (modo diferido) y la tendencia. */
onMounted(() => {
    if (!props.hasData) {
        trendLoading.value = false;

        return;
    }

    if (props.deferred && selectedPeriodId.value) {
        loadPeriod(Number(selectedPeriodId.value), branchIdOrNull());
    }

    loadTrend();
});

// Al salir de la pantalla se cancelan las peticiones en vuelo.
onBeforeUnmount(() => {
    dataController?.abort();
    trendController?.abort();
});

/** Recarga KPI/gráficas del periodo y sucursal elegidos (también es el "Reintentar"). */
function reload() {
    if (!selectedPeriodId.value) {
        return;
    }

    loadPeriod(Number(selectedPeriodId.value), branchIdOrNull());
}

/** Cambio de periodo: recarga KPI/gráficas (la tendencia no depende del periodo). */
watch(selectedPeriodId, reload);
/** Cambio de sucursal: recarga KPI/gráficas y la tendencia del nuevo alcance. */
watch(selectedBranchId, () => {
    reload();
    loadTrend();
});

/** Opciones del selector de periodo. */
const periodOptions = computed(() =>
    (props.periods ?? []).map((p) => ({ value: p.id, label: p.label })),
);
/** Opciones del selector de sucursal. */
const branchOptions = computed(() => {
    const list = (props.branches ?? []).map((b) => ({
        value: b.id,
        label: b.name,
    }));

    // "Todas las sucursales" solo para alcance general (un restringido no puede ver el consolidado).
    return isGeneralUser.value
        ? [{ value: '', label: 'Todas las sucursales' }, ...list]
        : list;
});
/** Etiqueta del periodo elegido (o la de los KPI cargados). */
const selectedPeriodLabel = computed(
    () =>
        props.periods?.find((p) => p.id === Number(selectedPeriodId.value))
            ?.label ??
        kpis.value?.period_label ??
        '',
);

/** Exportar (Fase 7.2/7.3): URLs de PDF y Excel del MISMO periodo y alcance que se ven aquí (null sin KPI). */
const exportUrls = computed(() => {
    const periodId = kpis.value?.period_id;

    if (!periodId) {
        return null;
    }

    const params = new URLSearchParams({ period_id: String(periodId) });
    const branchId = branchIdOrNull();

    if (branchId) {
        params.set('branch_id', String(branchId));
    }

    return {
        pdf: `/dashboard/exportar.pdf?${params}`,
        excel: `/dashboard/exportar.xlsx?${params}`,
    };
});

/** Formato moneda sin decimales con el signo antes del símbolo (-$21,249), igual que el PDF y Excel — nunca "$-21,249". */
const money = (v: number) =>
    (Number(v) < 0 ? '-' : '') +
    '$' +
    Math.abs(Number(v || 0)).toLocaleString('es-MX', {
        maximumFractionDigits: 0,
    });
/** Formato porcentaje con 2 decimales (es-MX). */
const pct = (v: number) =>
    `${Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}%`;

/** Se está viendo una sola sucursal (una fila en el desglose y sucursal elegida). */
const isBranchScope = computed(
    () => (charts.value?.sucursalRows?.length ?? 0) === 1 && !!branchIdOrNull(),
);
/** Meses de la tendencia sin radiografía (se mencionan en el subtítulo). */
const missingTrendPoints = computed(() =>
    trend.value.filter((t) => t.available === false).map((t) => t.label),
);

/** Opciones ApexCharts de la tendencia EBITDA vs OPEX (OPEX punteado: no depende solo del color). */
const trendOptions = computed(() => ({
    chart: {
        type: 'line',
        toolbar: { show: false },
        zoom: { enabled: false },
    },
    colors: [chartColors.teal, chartColors.red],
    stroke: { curve: 'smooth', width: [2.5, 2], dashArray: [0, 5] },
    dataLabels: { enabled: false },
    markers: { size: 3.5, strokeWidth: 2, hover: { size: 5 } },
    grid: {
        xaxis: { lines: { show: false } },
        padding: { left: 8, right: 24 },
    },
    xaxis: {
        categories: trend.value.map((t) => t.label),
        labels: { style: { fontSize: '11px' } },
        axisTicks: { show: false },
    },
    yaxis: {
        labels: { formatter: (v: number) => moneyCompact(v) },
        tickAmount: 4,
    },
    tooltip: {
        shared: true,
        intersect: false,
        y: {
            formatter: (v: number | null) =>
                v === null || v === undefined ? 'Sin radiografía' : money(v),
        },
    },
    legend: { position: 'top', horizontalAlign: 'left', fontSize: '12px' },
}));
/** Series EBITDA y OPEX. null (sucursal sin radiografía ese mes) se deja como hueco en la línea — nunca un 0 inventado. */
const trendSeries = computed(() => [
    { name: 'EBITDA', data: trend.value.map((t) => t.ebitda) },
    { name: 'OPEX', data: trend.value.map((t) => t.opex) },
]);
/** Subtítulo de la tendencia: alcance y meses sin radiografía. */
const trendSubtitle = computed(() => {
    const missing = missingTrendPoints.value.length
        ? ` · sin radiografía en ${missingTrendPoints.value.join(', ')}`
        : '';

    return `Tendencia mensual · ${trendScopeLabel.value || scopeLabel.value}${missing}`;
});

/** Opciones de la dona "Categoría EBITDA por sucursal" (colores de categoría del backend). */
const categoriaOptions = computed(() => ({
    chart: { type: 'donut', toolbar: { show: false } },
    labels: charts.value?.categoriaLabels ?? [],
    colors: charts.value?.categoriaColors ?? [],
    legend: { position: 'bottom', fontSize: '12px' },
    dataLabels: { enabled: false },
    stroke: { width: 2 },
    plotOptions: {
        pie: {
            donut: {
                size: '70%',
                labels: {
                    show: true,
                    value: { fontSize: '22px', fontWeight: 600 },
                    total: {
                        show: true,
                        label: 'Sucursales',
                        fontSize: '12px',
                        formatter: (w: {
                            globals: { seriesTotals: number[] };
                        }) =>
                            String(
                                w.globals.seriesTotals.reduce(
                                    (a, b) => a + b,
                                    0,
                                ),
                            ),
                    },
                },
            },
        },
    },
    tooltip: { y: { formatter: (v: number) => `${v} sucursal(es)` } },
}));
/** Número de sucursales por categoría EBITDA. */
const categoriaSeries = computed(() => charts.value?.categoriaCounts ?? []);
/** Con una sola sucursal, su categoría EBITDA (se muestra como cifra en lugar de la dona). */
const branchCategory = computed(() =>
    isBranchScope.value ? (charts.value?.categorias?.[0] ?? null) : null,
);

/** Opciones de la gráfica de barras de cartera vencida por antigüedad. */
const moraOptions = computed(() => ({
    chart: { type: 'bar', toolbar: { show: false } },
    colors: [chartColors.red],
    plotOptions: {
        bar: {
            borderRadius: 4,
            borderRadiusApplication: 'end',
            columnWidth: '48%',
        },
    },
    dataLabels: { enabled: false },
    grid: { xaxis: { lines: { show: false } } },
    xaxis: {
        categories: (charts.value?.moraBuckets ?? []).map((b) => b.label),
        labels: {
            style: { fontSize: '11px' },
            rotate: -40,
            hideOverlappingLabels: false,
        },
        axisTicks: { show: false },
    },
    yaxis: {
        labels: { formatter: (v: number) => moneyCompact(v) },
        tickAmount: 4,
    },
    tooltip: { y: { formatter: (v: number) => money(v) } },
}));
/** Serie de cartera vencida por bucket. */
const moraSeries = computed(() => [
    {
        name: 'Cartera vencida',
        data: (charts.value?.moraBuckets ?? []).map((b) => b.valor),
    },
]);

/**
 * Opciones de colocación vs recuperación: barras horizontales agrupadas para que
 * los nombres de sucursal se lean completos (sin etiquetas giradas).
 */
const sucursalOptions = computed(() => ({
    chart: { type: 'bar', toolbar: { show: false } },
    colors: [chartColors.teal, chartColors.tealLight],
    plotOptions: {
        bar: {
            horizontal: true,
            borderRadius: 3,
            borderRadiusApplication: 'end',
            barHeight: isBranchScope.value ? '46%' : '68%',
        },
    },
    dataLabels: { enabled: false },
    grid: {
        xaxis: { lines: { show: true } },
        yaxis: { lines: { show: false } },
    },
    xaxis: {
        categories: (charts.value?.sucursalRows ?? []).map((r) => r.sucursal),
        labels: {
            formatter: (v: string | number) => moneyCompact(Number(v)),
            style: { fontSize: '11px' },
        },
        tickAmount: 4,
        axisTicks: { show: false },
    },
    yaxis: { labels: { style: { fontSize: '11px' }, maxWidth: 140 } },
    tooltip: {
        shared: true,
        intersect: false,
        y: { formatter: (v: number) => money(v) },
    },
    legend: { position: 'top', horizontalAlign: 'left', fontSize: '12px' },
}));
/** Series de colocación y recuperación por sucursal. */
const sucursalSeries = computed(() => [
    {
        name: 'Colocación',
        data: (charts.value?.sucursalRows ?? []).map((r) => r.colocacion),
    },
    {
        name: 'Recuperación',
        data: (charts.value?.sucursalRows ?? []).map((r) => r.recuperacion),
    },
]);
/** Alto de colocación vs recuperación: crece con el número de sucursales. */
const sucursalHeight = computed(() =>
    Math.max(200, (charts.value?.sucursalRows?.length ?? 0) * 38 + 70),
);

/** Accesos rápidos al pie de la pantalla. */
const quickLinks = [
    {
        label: 'Carga de archivos',
        href: '/historico-general',
        icon: FolderOpen,
    },
    { label: 'Periodos', href: '/periodos', icon: CalendarRange },
    {
        label: 'Colaboradores',
        href: '/asignaciones-empleado-sucursal',
        icon: Users,
    },
    {
        label: 'Reportes mensuales',
        href: '/reportes-mensuales',
        icon: FileSpreadsheet,
    },
];

/**
 * Clave de remontaje de gráficas: VueApexCharts no siempre reaplica funciones
 * (formatter) al actualizar en sitio; remontar al cambiar periodo/alcance es lo fiable.
 */
const chartKey = computed(
    () => `${kpis.value?.period_id ?? 'x'}-${scope.value?.branch_id ?? 'g'}`,
);
</script>

<template>
    <Head title="Dashboard" />
    <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Resumen ejecutivo"
            subtitle="Rentabilidad, operación y cartera de la radiografía del periodo."
        >
            <template #meta>
                <span class="font-medium text-foreground">{{
                    selectedPeriodLabel || 'Sin datos'
                }}</span>
                <template v-if="hasData">
                    <span aria-hidden="true">·</span>
                    <span>{{ scopeLabel }}</span>
                </template>
                <span
                    v-if="loading"
                    class="inline-flex items-center gap-1.5"
                    role="status"
                >
                    <LoaderCircle
                        class="size-3.5 animate-spin"
                        aria-hidden="true"
                    />
                    Actualizando…
                </span>
            </template>
        </AppPageHeader>

        <!-- Filtros (periodo, sucursal) y exportación -->
        <AppToolbar
            v-if="hasData"
            sticky
            label="Periodo, sucursal y exportación"
        >
            <div
                v-if="periods?.length"
                data-tour="dashboard-period"
                class="w-full sm:w-72"
            >
                <SelectField
                    v-model="selectedPeriodId"
                    aria-label="Periodo"
                    :options="periodOptions"
                    placeholder="Selecciona un periodo"
                />
            </div>
            <div
                v-if="branches?.length"
                data-tour="dashboard-branch"
                class="w-full sm:w-56"
            >
                <SelectField
                    v-model="selectedBranchId"
                    aria-label="Sucursal"
                    :options="branchOptions"
                    placeholder="Todas las sucursales"
                />
            </div>
            <div
                v-if="exportUrls && canExport"
                data-tour="dashboard-export"
                class="sm:ml-auto"
            >
                <DashboardExportActions
                    :pdf-url="exportUrls.pdf"
                    :excel-url="exportUrls.excel"
                    :scope-label="`${selectedPeriodLabel} · ${scopeLabel}`"
                    :disabled="loading"
                />
            </div>
        </AppToolbar>

        <!-- Error de carga con botón Reintentar -->
        <div
            v-if="loadError"
            class="app-banner app-banner-danger items-center"
            role="alert"
        >
            <AlertTriangle aria-hidden="true" />
            <p class="min-w-0 flex-1">
                <strong class="font-semibold"
                    >No se pudo actualizar el Dashboard.</strong
                >
                {{ loadError }}
            </p>
            <Button variant="outline" size="sm" @click="reload">
                <RefreshCw aria-hidden="true" /> Reintentar
            </Button>
        </div>

        <!-- Sin ninguna radiografía generada todavía -->
        <AppEmptyState
            v-if="!hasData"
            title="Todavía no hay ninguna radiografía generada."
            message="Carga los archivos del periodo para generar su radiografía y ver aquí sus indicadores."
        >
            <Button as-child>
                <Link href="/historico-general">
                    Ir a Carga de archivos
                    <ChevronRight aria-hidden="true" />
                </Link>
            </Button>
        </AppEmptyState>

        <!-- Sucursal sin radiografía en este periodo — nunca una pantalla vacía sin explicar por qué. -->
        <div
            v-else-if="scopeUnavailable && !loading"
            class="app-banner app-banner-warning flex-col sm:flex-row sm:items-center"
            role="status"
        >
            <AlertTriangle class="hidden sm:block" aria-hidden="true" />
            <div class="min-w-0 flex-1">
                <p class="font-semibold">
                    Sin datos de radiografía para
                    {{ scope?.branch_name ?? 'esta sucursal' }} en
                    {{ selectedPeriodLabel || 'este periodo' }}.
                </p>
                <p class="text-muted-foreground">
                    Elige otra sucursal o revisa que la radiografía de este
                    periodo ya haya sido generada.
                </p>
            </div>
            <Button
                v-if="isGeneralUser"
                variant="outline"
                size="sm"
                @click="selectedBranchId = ''"
            >
                Ver todas las sucursales
            </Button>
        </div>

        <!-- Periodo elegido sin radiografía generada (la respuesta llegó con hasData=false). -->
        <AppEmptyState
            v-else-if="!kpis && !loading && !loadError"
            :title="`Sin radiografía generada para ${selectedPeriodLabel || 'este periodo'}.`"
            message="Elige otro periodo o genera su radiografía desde Carga de archivos."
        />

        <template v-else>
            <DashboardSummary
                :kpis="kpis"
                :loading="loading"
                :money="money"
                :pct="pct"
            />

            <!-- Gráficas: todas siguen el alcance elegido (sucursal o consolidado) -->
            <div
                :class="[
                    'grid gap-6 transition-opacity duration-200 lg:grid-cols-5',
                    loading && kpis && 'pointer-events-none opacity-60',
                ]"
                :aria-busy="loading"
            >
                <DashboardChartPanel
                    :key="`trend-${trendScopeLabel}-${trend.length}`"
                    class="lg:col-span-5"
                    title="EBITDA vs OPEX"
                    :subtitle="trendSubtitle"
                    type="line"
                    :height="280"
                    :series="trendSeries"
                    :options="trendOptions"
                    :loading="trendLoading"
                    :empty-message="
                        trendError
                            ? 'La tendencia no se pudo cargar. Usa «Reintentar».'
                            : undefined
                    "
                >
                    <template v-if="trendError && !trendLoading" #actions>
                        <span
                            class="text-xs font-medium text-danger"
                            role="alert"
                            >No se pudo cargar la tendencia.</span
                        >
                        <Button
                            variant="outline"
                            size="sm"
                            @click="loadTrend(true)"
                        >
                            <RefreshCw aria-hidden="true" /> Reintentar
                        </Button>
                    </template>
                </DashboardChartPanel>

                <template v-if="charts">
                    <AppSectionCard
                        v-if="branchCategory"
                        class="lg:col-span-2"
                        title="Categoría EBITDA de la sucursal"
                        :subtitle="`${branchCategory.nombre} · según su EBITDA del periodo`"
                    >
                        <div class="flex min-h-[200px] flex-col justify-center">
                            <p class="flex items-center gap-2.5">
                                <span
                                    class="size-3 shrink-0 rounded-sm"
                                    :style="{
                                        backgroundColor:
                                            charts.categoriaColors?.[0],
                                    }"
                                    aria-hidden="true"
                                />
                                <span
                                    class="text-[1.75rem] leading-tight font-semibold tracking-[-0.015em] text-foreground"
                                    >{{ branchCategory.categoria }}</span
                                >
                            </p>
                            <p
                                class="mt-1.5 text-sm text-muted-foreground tabular-nums"
                            >
                                EBITDA
                                <span class="font-medium text-foreground">{{
                                    money(branchCategory.ebitda)
                                }}</span>
                            </p>
                        </div>
                    </AppSectionCard>
                    <DashboardChartPanel
                        v-else
                        :key="`categoria-${chartKey}`"
                        class="lg:col-span-2"
                        title="Categoría EBITDA por sucursal"
                        subtitle="Sucursales según su desempeño"
                        type="donut"
                        :height="280"
                        :series="categoriaSeries"
                        :options="categoriaOptions"
                    />
                    <DashboardChartPanel
                        :key="`mora-${chartKey}`"
                        class="lg:col-span-3"
                        title="Cartera vencida por antigüedad"
                        :subtitle="`Mora por bucket · ${scopeLabel}`"
                        :height="280"
                        :series="moraSeries"
                        :options="moraOptions"
                    />
                    <DashboardChartPanel
                        :key="`sucursal-${chartKey}`"
                        class="lg:col-span-5"
                        title="Colocación vs. recuperación"
                        :subtitle="isBranchScope ? scopeLabel : 'Por sucursal'"
                        :height="sucursalHeight"
                        :series="sucursalSeries"
                        :options="sucursalOptions"
                    />
                </template>
                <template v-else-if="loading">
                    <DashboardChartPanel
                        class="lg:col-span-2"
                        title="Categoría EBITDA por sucursal"
                        :height="280"
                        :series="[]"
                        :options="{}"
                        loading
                    />
                    <DashboardChartPanel
                        class="lg:col-span-3"
                        title="Cartera vencida por antigüedad"
                        :height="280"
                        :series="[]"
                        :options="{}"
                        loading
                    />
                </template>
                <AppSectionCard v-else-if="!loadError" class="lg:col-span-5">
                    <AppEmptyState
                        bare
                        title="Sin desglose por sucursal"
                        message="Este alcance no tiene desglose por sucursal en la radiografía del periodo."
                    />
                </AppSectionCard>
            </div>
        </template>

        <!-- Accesos rápidos -->
        <nav aria-label="Accesos rápidos" class="flex flex-wrap gap-2">
            <Button
                v-for="link in quickLinks"
                :key="link.href"
                variant="outline"
                as-child
            >
                <Link :href="link.href">
                    <component
                        :is="link.icon"
                        class="text-muted-foreground"
                        aria-hidden="true"
                    />
                    {{ link.label }}
                </Link>
            </Button>
        </nav>
    </div>
</template>
