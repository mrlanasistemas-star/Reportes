<script setup lang="ts">
/**
 * Pantalla: listado de "Reportes mensuales" ya generados
 * (ruta GET /reportes-mensuales, nombre `reportes-mensuales.index`).
 *
 * Para qué sirve: mostrar en tarjetas cada radiografía generada (simple o comparativa,
 * general / por sucursal / por gestor) con su periodo, rango de fechas, estado y acciones
 * Ver / Excel / PDF; permite buscar y filtrar por estado del lado del cliente.
 *
 * Origen de los props: `MonthlyReportController::index()` (Inertia::render
 * 'ReportesMensuales/Index'). La lista combina los PeriodRadiographyRun visibles para el
 * usuario y, como respaldo, los PeriodSummary "legacy" sin run simple/general. `visibility`
 * viene de ReportVisibilityService::describe() (qué reportes puede ver: todos / propios / ninguno).
 *
 * Rutas: esta pantalla no hace peticiones propias; solo enlaza a las URLs que entrega el
 * backend por reporte (preview_url, excel_url, pdf_url): para simple/general apuntan a
 * reportes-mensuales.preview y export-radiography(-pdf); para los demás runs, a
 * reportes-mensuales.run-ver, run-excel y run-pdf.
 */
import { Head, Link } from '@inertiajs/vue3';
import {
    CalendarRange,
    Eye,
    FileBarChart2,
    FileSpreadsheet,
    FileText,
    GitCompareArrows,
    Search,
    Building2,
    UserRound,
    ShieldCheck,
} from 'lucide-vue-next';
import { computed, reactive, ref } from 'vue';

import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import SearchableSelect from '@/components/forms/SearchableSelect.vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFormatters } from '@/composables/useFormatters';
import AppLayout from '@/layouts/AppLayout.vue';

/** Reporte generado tal como lo arma MonthlyReportController::index() (una tarjeta por elemento). */
type GeneratedReport = {
    id: number | string;
    name: string;
    period_id: number;
    period: string;
    period_code: string;
    period_type?: string | null;
    period_start?: string | null;
    period_end?: string | null;
    comparison_period?: string | null;
    comparison_period_start?: string | null;
    comparison_period_end?: string | null;
    type: string;
    scope: string;
    scope_detail?: string | null;
    generated_at: string;
    generated_by?: number | null;
    status: string;
    excel_url: string;
    pdf_url: string;
    preview_url: string;
};

/** 27-oct-2026 — qué reportes ve este usuario: por autor (su rol) y por sucursal (su usuario). */
type ReportVisibility = {
    mode: 'all' | 'own' | 'none';
    general_scope: boolean;
    branches_label: string;
    text: string;
};

/**
 * Props de MonthlyReportController::index().
 * - message: subtítulo del encabezado.
 * - generatedReports: reportes visibles para el usuario, ya ordenados del más reciente al más antiguo.
 * - visibility: descripción del alcance de consulta del usuario (null si no aplica).
 */
const props = withDefaults(
    defineProps<{
        message: string;
        generatedReports?: GeneratedReport[];
        visibility?: ReportVisibility | null;
    }>(),
    {
        generatedReports: () => [],
        visibility: null,
    },
);

defineOptions({
    layout: AppLayout,
});

/** Etiqueta en español de cada estado de reporte (también define los botones de filtro por estado). */
const STATUS_LABELS: Record<string, string> = {
    generated: 'Generado',
    processing: 'Procesando',
    pending: 'Pendiente',
    failed: 'Error',
    cancelled: 'Cancelado',
    expired: 'Expirado',
    invalidated: 'Desactualizado',
};
/** Variante del Badge por estado (tokens semánticos del sistema). */
const STATUS_VARIANT: Record<string, BadgeVariants['variant']> = {
    generated: 'success',
    processing: 'info',
    pending: 'warning',
    failed: 'danger',
    cancelled: 'muted',
    expired: 'muted',
    invalidated: 'warning',
};
/**
 * Helpers de estado (insensibles a mayúsculas) con respaldo para estados desconocidos.
 * @param s Estado crudo del reporte.
 */
const statusLabel = (s: string) => STATUS_LABELS[s?.toLowerCase()] ?? s;
const statusVariant = (s: string) =>
    STATUS_VARIANT[s?.toLowerCase()] ?? 'muted';

/** Cuántos reportes hay por estado (contador de cada botón de filtro). */
const statusCounts = computed(() => {
    const counts: Record<string, number> = {};

    for (const r of props.generatedReports) {
        const k = r.status?.toLowerCase();
        counts[k] = (counts[k] ?? 0) + 1;
    }

    return counts;
});

/** Botones de filtro: «Todos» y solo los estados presentes en la lista. */
const statusFilters = computed(() => [
    { key: '', label: 'Todos', count: props.generatedReports.length },
    ...Object.entries(STATUS_LABELS)
        .filter(([key]) => statusCounts.value[key])
        .map(([key, label]) => ({
            key,
            label,
            count: statusCounts.value[key],
        })),
]);

/** true si hay búsqueda o estado aplicados. */
const hasFilters = computed(
    () => searchQuery.value.trim() !== '' || filterStatus.value !== '',
);

/** Quita búsqueda y estado. */
function clearFilters() {
    searchQuery.value = '';
    filterStatus.value = '';
}
/** Etiquetas e iconos del alcance del reporte (general / sucursal / gestor). */
const SCOPE_LABELS: Record<string, string> = {
    general: 'General',
    branch: 'Por sucursal',
    employee: 'Por gestor',
};
const SCOPE_ICON: Record<string, typeof Building2> = {
    branch: Building2,
    employee: UserRound,
};
/**
 * Etiqueta legible del alcance.
 * @param s Alcance crudo ('general' | 'branch' | 'employee').
 */
const scopeLabel = (s: string) => SCOPE_LABELS[s?.toLowerCase()] ?? s;
/** Icono del alcance; insensible a mayúsculas igual que scopeLabel. */
const scopeIcon = (s: string) => SCOPE_ICON[s?.toLowerCase()] ?? FileText;

/**
 * Estados en los que el archivo del reporte no existe o ya no es válido: no se
 * ofrecen las descargas Excel/PDF (solo "Ver", que muestra el estado real).
 */
const NON_DOWNLOADABLE = new Set([
    'failed',
    'processing',
    'pending',
    'cancelled',
    'invalidated',
]);
const canDownload = (s: string) => !NON_DOWNLOADABLE.has(s?.toLowerCase());

/** Tipo de periodo → etiqueta en español. */
const PERIOD_TYPE_LABELS: Record<string, string> = {
    monthly: 'Mensual',
    weekly: 'Semanal',
    bimonthly: 'Bimestral',
    quarterly: 'Trimestral',
    yearly: 'Anual',
};
/**
 * Etiqueta del tipo de periodo (o el valor crudo si no está mapeado; null si no hay tipo).
 * @param t Tipo de periodo.
 */
const periodTypeLabel = (t?: string | null) =>
    t ? (PERIOD_TYPE_LABELS[t] ?? t) : null;

/** Texto de búsqueda y estado seleccionado ('' = todos). */
const searchQuery = ref('');
const filterStatus = ref('');

/** Reportes que coinciden con la búsqueda (nombre, periodo o tipo) y con el estado elegido. */
const filteredReports = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    const s = filterStatus.value.toLowerCase();

    return props.generatedReports.filter((r) => {
        const matchSearch =
            !q ||
            r.name?.toLowerCase().includes(q) ||
            r.period?.toLowerCase().includes(q) ||
            r.type?.toLowerCase().includes(q);
        const matchStatus = !s || r.status?.toLowerCase() === s;

        return matchSearch && matchStatus;
    });
});

/**
 * Tarjeta del listado: un reporte suelto o un GRUPO de reportes por gestor (23-nov-2026).
 * Los reportes «Por gestor» del mismo periodo, comparación, tipo y estado se juntan en una
 * sola tarjeta con un selector de gestor: el detalle por persona se consulta adentro, sin
 * llenar la lista con una tarjeta por cada gestor.
 */
type CardItem =
    | { kind: 'single'; key: string; report: GeneratedReport }
    | { kind: 'group'; key: string; reports: GeneratedReport[] };

const displayItems = computed<CardItem[]>(() => {
    const items: CardItem[] = [];
    const groups = new Map<string, GeneratedReport[]>();

    for (const r of filteredReports.value) {
        if (r.scope?.toLowerCase() !== 'employee') {
            items.push({ kind: 'single', key: `r-${r.id}`, report: r });
            continue;
        }

        const key = `g-${r.period_id}-${r.comparison_period ?? ''}-${r.type}-${r.status}`;

        if (!groups.has(key)) {
            groups.set(key, []);
            items.push({ kind: 'group', key, reports: groups.get(key)! });
        }

        groups.get(key)!.push(r);
    }

    // Un grupo de un solo gestor se muestra como tarjeta normal.
    return items.map((it) =>
        it.kind === 'group' && it.reports.length === 1
            ? {
                  kind: 'single',
                  key: `r-${it.reports[0].id}`,
                  report: it.reports[0],
              }
            : it,
    );
});

/** Gestor elegido en cada grupo (clave del grupo → id del reporte). */
const selectedInGroup = reactive<Record<string, string>>({});

/** Reporte que muestra la tarjeta: el suelto o el gestor elegido del grupo (el primero por defecto). */
function cardReport(item: CardItem): GeneratedReport {
    if (item.kind === 'single') {
        return item.report;
    }

    const chosen = item.reports.find(
        (r) => String(r.id) === selectedInGroup[item.key],
    );

    return chosen ?? item.reports[0];
}

/** Opciones del selector de gestor de un grupo, en orden alfabético. */
function groupOptions(item: CardItem) {
    if (item.kind !== 'group') {
        return [];
    }

    return [...item.reports]
        .sort((a, b) =>
            (a.scope_detail ?? '').localeCompare(b.scope_detail ?? '', 'es'),
        )
        .map((r) => ({ value: String(r.id), label: r.scope_detail ?? '—' }));
}

/** Título de la tarjeta: en un grupo, el nombre del reporte sin el gestor más cuántos son. */
function cardTitle(item: CardItem): string {
    const r = cardReport(item);

    if (item.kind === 'single') {
        return r.name;
    }

    const base = r.scope_detail
        ? r.name.replace(` — ${r.scope_detail}`, '')
        : r.name;

    return `${base} — Por gestor (${item.reports.length} gestores)`;
}

// Rango de fechas legible por tarjeta — "de qué mes/semanas es" (pedido explícito:
// más info, nunca solo el nombre del periodo). Nunca inventa nada — solo formatea
// lo que ya viene del backend (periods.start_date/end_date reales).
// Fechas 'YYYY-MM-DD' → dd/MM/yyyy sin pasar por UTC (useFormatters arma la fecha local).
const { date: formatDate } = useFormatters();

/**
 * Rango de fechas legible "dd/MM/yyyy → dd/MM/yyyy" (o una sola fecha si falta una).
 * @param startDate Fecha inicial (se usan los primeros 10 caracteres).
 * @param endDate Fecha final.
 * @returns Texto formateado o null si no hay ninguna fecha.
 */
function dateRange(
    startDate?: string | null,
    endDate?: string | null,
): string | null {
    if (!startDate && !endDate) {
        return null;
    }

    if (startDate && endDate) {
        return `${formatDate(startDate.slice(0, 10))} → ${formatDate(endDate.slice(0, 10))}`;
    }

    return formatDate((startDate || endDate || '').slice(0, 10));
}
</script>

<template>
    <Head title="Reportes por periodo" />

    <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <div data-tour="reportes-header">
            <AppPageHeader title="Reportes mensuales" :subtitle="message">
                <template v-if="generatedReports.length" #meta>
                    <span aria-live="polite" class="tabular-nums">
                        {{ filteredReports.length }} de
                        {{ generatedReports.length }} disponibles
                    </span>
                </template>
            </AppPageHeader>
        </div>

        <!-- Alcance de consulta: por autor (rol) + por sucursal (usuario) -->
        <div
            v-if="visibility"
            class="app-banner"
            :class="
                visibility.mode === 'none'
                    ? 'app-banner-warning'
                    : 'app-banner-info'
            "
            role="note"
        >
            <ShieldCheck aria-hidden="true" />
            <p>
                {{ visibility.text }}
                <template v-if="visibility.mode === 'own'">
                    Para ver los de otros usuarios, un administrador debe
                    habilitar «Ver reportes de todos» en Roles y
                    permisos.</template
                >
                <template v-else-if="visibility.mode === 'none'">
                    Un administrador puede habilitar «Ver reportes propios» o
                    «Ver reportes de todos» en Roles y permisos.</template
                >
            </p>
        </div>

        <!-- Filtros: búsqueda + estado -->
        <AppToolbar
            v-if="generatedReports.length"
            sticky
            label="Filtrar reportes"
            data-tour="reportes-filters"
        >
            <div class="relative w-full min-w-0 sm:w-auto sm:flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    v-model="searchQuery"
                    type="search"
                    placeholder="Buscar por nombre, periodo o tipo…"
                    aria-label="Buscar reportes"
                    class="pl-9"
                />
            </div>
            <div
                class="scrollbar-none flex w-full gap-0.5 overflow-x-auto sm:w-auto"
                role="group"
                aria-label="Filtrar por estado"
            >
                <Button
                    v-for="f in statusFilters"
                    :key="f.key || 'all'"
                    type="button"
                    variant="ghost"
                    size="sm"
                    :aria-pressed="filterStatus === f.key"
                    class="shrink-0 gap-1.5"
                    :class="
                        filterStatus === f.key
                            ? 'bg-selected text-foreground hover:bg-selected'
                            : 'text-muted-foreground'
                    "
                    @click="filterStatus = f.key"
                >
                    {{ f.label }}
                    <span class="text-xs text-muted-foreground tabular-nums">{{
                        f.count
                    }}</span>
                </Button>
            </div>
        </AppToolbar>

        <!-- Lista: una fila por reporte (o por grupo de gestores) -->
        <AppSectionCard
            v-if="filteredReports.length"
            title="Reportes generados"
            subtitle="Del más reciente al más antiguo."
            :padded="false"
        >
            <div
                class="hidden h-10 items-center gap-6 border-b bg-muted/50 px-5 text-xs font-medium text-muted-foreground lg:grid lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1.2fr)_10rem_15rem]"
                aria-hidden="true"
            >
                <span>Reporte</span>
                <span>Periodo</span>
                <span>Estado</span>
                <span class="text-right">Acciones</span>
            </div>
            <ul class="app-stagger divide-y divide-border">
                <template v-for="item in displayItems" :key="item.key">
                    <li
                        v-for="report in [cardReport(item)]"
                        :key="`${item.key}-${report.id}`"
                        class="grid gap-3 px-4 py-4 transition-colors duration-150 hover:bg-hover sm:px-5 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1.2fr)_10rem_15rem] lg:items-center lg:gap-6"
                    >
                        <!-- Reporte: nombre + tipo y alcance -->
                        <div class="min-w-0">
                            <div class="flex items-start justify-between gap-3">
                                <h3
                                    class="text-sm leading-snug font-medium text-foreground"
                                    :title="cardTitle(item)"
                                >
                                    {{ cardTitle(item) }}
                                </h3>
                                <Badge
                                    :variant="statusVariant(report.status)"
                                    class="lg:hidden"
                                >
                                    {{ statusLabel(report.status) }}
                                </Badge>
                            </div>
                            <p
                                class="mt-1 flex items-start gap-1.5 text-xs text-muted-foreground"
                            >
                                <component
                                    :is="scopeIcon(report.scope)"
                                    class="mt-px size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0">
                                    {{ report.type }} ·
                                    {{ scopeLabel(report.scope) }}
                                    <template v-if="report.scope_detail"
                                        >— {{ report.scope_detail }}</template
                                    >
                                </span>
                            </p>
                            <!-- Grupo por gestor: elige el gestor; Ver/Excel/PDF usan su reporte. -->
                            <div
                                v-if="item.kind === 'group'"
                                class="mt-2.5 max-w-xs"
                            >
                                <SearchableSelect
                                    :id="`gestor-${item.key}`"
                                    label="Gestor"
                                    :model-value="String(report.id)"
                                    :options="groupOptions(item)"
                                    label-key="label"
                                    value-key="value"
                                    placeholder="Elige un gestor"
                                    search-placeholder="Buscar gestor…"
                                    @update:model-value="
                                        (v: unknown) =>
                                            (selectedInGroup[item.key] =
                                                String(v))
                                    "
                                />
                            </div>
                        </div>

                        <!-- Periodo, rango de fechas y periodo comparado -->
                        <div class="min-w-0 space-y-1.5 text-[13px]">
                            <p class="flex items-start gap-1.5">
                                <CalendarRange
                                    class="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0">
                                    <span class="text-foreground">{{
                                        report.period
                                    }}</span>
                                    <span
                                        v-if="
                                            dateRange(
                                                report.period_start,
                                                report.period_end,
                                            )
                                        "
                                        class="block text-xs text-muted-foreground tabular-nums"
                                        >{{
                                            dateRange(
                                                report.period_start,
                                                report.period_end,
                                            )
                                        }}</span
                                    >
                                </span>
                            </p>
                            <p
                                v-if="report.comparison_period"
                                class="flex items-start gap-1.5"
                            >
                                <GitCompareArrows
                                    class="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0">
                                    <span class="mr-1 text-muted-foreground"
                                        >vs</span
                                    >
                                    <span class="text-foreground">{{
                                        report.comparison_period
                                    }}</span>
                                    <span
                                        v-if="
                                            dateRange(
                                                report.comparison_period_start,
                                                report.comparison_period_end,
                                            )
                                        "
                                        class="block text-xs text-muted-foreground tabular-nums"
                                        >{{
                                            dateRange(
                                                report.comparison_period_start,
                                                report.comparison_period_end,
                                            )
                                        }}</span
                                    >
                                </span>
                            </p>
                        </div>

                        <!-- Estado, tipo de periodo y fecha de generación -->
                        <div
                            class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground lg:block lg:space-y-1"
                        >
                            <Badge
                                :variant="statusVariant(report.status)"
                                class="hidden lg:inline-flex"
                            >
                                {{ statusLabel(report.status) }}
                            </Badge>
                            <p v-if="report.period_type">
                                {{ periodTypeLabel(report.period_type) }}
                            </p>
                            <span
                                v-if="report.period_type"
                                class="lg:hidden"
                                aria-hidden="true"
                                >·</span
                            >
                            <p class="tabular-nums">
                                Generado {{ report.generated_at ?? '—' }}
                            </p>
                        </div>

                        <!-- Acciones: Ver / Excel / PDF -->
                        <div
                            class="flex flex-wrap items-center gap-1.5 lg:justify-end"
                        >
                            <!-- Link de Inertia: muestra la pantalla de carga mientras se arma la vista. -->
                            <Button as-child variant="outline" size="sm">
                                <Link
                                    :href="report.preview_url"
                                    :aria-label="`Ver ${report.name}`"
                                >
                                    <Eye aria-hidden="true" /> Ver
                                </Link>
                            </Button>
                            <template v-if="canDownload(report.status)">
                                <Button as-child variant="ghost" size="sm">
                                    <a
                                        :href="report.excel_url"
                                        :aria-label="`Descargar Excel de ${report.name}`"
                                    >
                                        <FileSpreadsheet
                                            class="text-success"
                                            aria-hidden="true"
                                        />
                                        Excel
                                    </a>
                                </Button>
                                <Button as-child variant="ghost" size="sm">
                                    <a
                                        :href="report.pdf_url"
                                        :aria-label="`Descargar PDF de ${report.name}`"
                                    >
                                        <FileText
                                            class="text-danger"
                                            aria-hidden="true"
                                        />
                                        PDF
                                    </a>
                                </Button>
                            </template>
                            <span
                                v-else
                                class="text-xs text-muted-foreground lg:max-w-36 lg:text-right"
                                >Descargas no disponibles:
                                {{
                                    statusLabel(report.status).toLowerCase()
                                }}.</span
                            >
                        </div>
                    </li>
                </template>
            </ul>
        </AppSectionCard>

        <!-- Estados vacíos: sin reportes visibles / sin coincidencias con los filtros -->
        <AppEmptyState
            v-if="!generatedReports.length"
            :title="
                visibility?.mode === 'none'
                    ? 'Tu rol no tiene permiso para ver reportes.'
                    : visibility?.mode === 'own'
                      ? 'Aún no has generado reportes.'
                      : 'Aún no hay reportes generados.'
            "
            :message="
                visibility?.mode !== 'none'
                    ? 'Se generan desde «Carga de archivos», en la etapa «Generar reporte» del periodo.'
                    : ''
            "
        >
            <template #icon><FileBarChart2 /></template>
        </AppEmptyState>
        <AppEmptyState
            v-else-if="!filteredReports.length"
            title="Sin coincidencias"
            message="No hay reportes que coincidan con los filtros aplicados."
        >
            <template #icon><Search /></template>
            <Button
                v-if="hasFilters"
                variant="outline"
                size="sm"
                @click="clearFilters"
            >
                Limpiar filtros
            </Button>
        </AppEmptyState>
    </div>
</template>
