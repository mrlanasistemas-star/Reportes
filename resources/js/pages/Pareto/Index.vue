<script setup lang="ts">
/**
 * Pantalla: ANÁLISIS DE PARETO (/analisis-pareto).
 *
 * Qué sucursales (nivel empresa) y qué gestores de una sucursal (nivel
 * sucursal) concentran el 80 % del indicador elegido en un periodo mensual:
 * EBITDA, recuperación, colocación, clientes (créditos en cartera) u OPEX.
 *
 * - Barra: periodo, sucursal (o «Todas»), regreso a sucursales y descarga.
 * - Pestañas de indicador con indicador deslizante.
 * - Franja de KPIs: total, grupo del 80 %, acumulado real y resto.
 * - Diagrama de Pareto (clic en una barra = desglose por gestor) y tabla.
 * - Pareto de pérdidas / valores negativos solo si existen; conciliación al pie.
 *
 * El estado vive en la URL (?periodo=&indicador=&sucursal=): se puede compartir
 * y sobrevive a F5. Con solo «Ver su sucursal» y una sola sucursal, abre
 * directamente el desglose de su sucursal.
 *
 * Origen: ParetoController@index (catálogos) + GET /analisis-pareto/datos.
 */
import { Head } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowLeft,
    CalendarX2,
    CircleHelp,
    Lock,
    SearchX,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import ParetoChart from '@/components/pareto/ParetoChart.vue';
import ParetoExportMenu from '@/components/pareto/ParetoExportMenu.vue';
import ParetoTable from '@/components/pareto/ParetoTable.vue';
import PeriodPicker from '@/components/rentabilidad/PeriodPicker.vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { paretoQueryString, useParetoData } from '@/composables/useParetoData';
import { useTabIndicator } from '@/composables/useTabIndicator';
import { formatParetoValue, formatShare } from '@/lib/pareto';
import type { HardDataPeriod } from '@/types/hardData';
import type {
    ParetoIndicator,
    ParetoIndicatorKey,
    ParetoScope,
} from '@/types/pareto';

const props = defineProps<{
    periods: HardDataPeriod[];
    indicators: ParetoIndicator[];
    initialPeriodId: number | null;
    scope: ParetoScope;
}>();

const ALL = '__todas__';
const DESCRIPTIVE_NOTE =
    'Los porcentajes de concentración son descriptivos: no son una evaluación de desempeño, una meta comercial ni un esquema de comisiones.';

const periodId = ref<number | null>(props.initialPeriodId);
const indicator = ref<ParetoIndicatorKey>('ebitda');
const branch = ref<string | null>(null);

const { data, loading, refreshing, error, load } = useParetoData();

const noBranch = computed(
    () => !props.scope.general && props.scope.branches.length === 0,
);
const currentPeriod = computed(
    () => props.periods.find((p) => p.id === periodId.value) ?? null,
);
const isBranchLevel = computed(() => branch.value !== null);
const pageTitle = computed(() =>
    branch.value ? `Sucursal ${branch.value}` : 'Análisis de Pareto',
);

// ── Estado en la URL ───────────────────────────────────────────────────────
const isBrowser = typeof window !== 'undefined';

function readUrl(): void {
    if (!isBrowser) {
        return;
    }

    const q = new URLSearchParams(window.location.search);
    const pid = Number(q.get('periodo'));
    const ind = q.get('indicador') as ParetoIndicatorKey | null;

    if (pid && props.periods.some((p) => p.id === pid)) {
        periodId.value = pid;
    }

    if (ind && props.indicators.some((i) => i.key === ind)) {
        indicator.value = ind;
    }

    branch.value = q.get('sucursal') || null;

    // Solo su sucursal y una sola: el desglose por gestor es la vista útil.
    if (
        !branch.value &&
        props.scope.mode === 'branch' &&
        props.scope.branches.length === 1
    ) {
        branch.value = props.scope.branches[0];
    }
}

const query = computed(() =>
    periodId.value
        ? {
              periodId: periodId.value,
              indicator: indicator.value,
              branch: branch.value,
          }
        : null,
);

function writeUrl(): void {
    if (!isBrowser || !query.value) {
        return;
    }

    const url = `${window.location.pathname}?${paretoQueryString(query.value)}`;
    window.history.replaceState(window.history.state, '', url);
}

onMounted(() => {
    readUrl();
    watch(
        query,
        (q) => {
            if (q && !noBranch.value) {
                writeUrl();
                load(q);
            }
        },
        { immediate: true },
    );
});

function retry(): void {
    if (query.value) {
        load(query.value, true);
    }
}

// ── Indicador (pestañas) ───────────────────────────────────────────────────
const tabsRef = ref<HTMLElement | null>(null);
const { indicatorStyle, indicatorReady } = useTabIndicator(
    tabsRef,
    () => indicator.value,
);

function onTabKeydown(e: KeyboardEvent): void {
    const keys = props.indicators.map((i) => i.key);
    const i = keys.indexOf(indicator.value);
    let next = -1;

    if (e.key === 'ArrowRight') {
        next = (i + 1) % keys.length;
    } else if (e.key === 'ArrowLeft') {
        next = (i - 1 + keys.length) % keys.length;
    } else if (e.key === 'Home') {
        next = 0;
    } else if (e.key === 'End') {
        next = keys.length - 1;
    }

    if (next >= 0) {
        e.preventDefault();
        indicator.value = keys[next];
        tabsRef.value
            ?.querySelector<HTMLElement>(`[data-tab="${keys[next]}"]`)
            ?.focus();
    }
}

// ── Sucursal ───────────────────────────────────────────────────────────────
const branchOptions = computed(() => {
    const fromData = data.value?.branches ?? [];

    return fromData.length
        ? fromData
        : props.scope.branches.map((b) => ({ key: b, label: b }));
});
const branchModel = computed<string>({
    get: () => branch.value ?? ALL,
    set: (v) => {
        branch.value = v === ALL ? null : v;
    },
});

function openBranch(key: string): void {
    branch.value = key;

    if (isBrowser) {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
}

// ── Datos mostrados ────────────────────────────────────────────────────────
const shown = computed(() => data.value);
const pareto = computed(() =>
    shown.value?.available ? shown.value.pareto : null,
);
const unit = computed(() => shown.value?.indicator.unit ?? 'money');
const fmt = (v: number) => formatParetoValue(unit.value, v);
const noun = computed(() =>
    shown.value?.level === 'sucursal'
        ? 'de los colaboradores'
        : 'de las sucursales',
);
const firstLoad = computed(() => loading.value && !shown.value);

// Carga: tras unos segundos avisamos que la primera vez tarda (reconstruye la
// radiografía) y luego queda en caché. Evita la sensación de «colgado».
const slowLoad = ref(false);
let slowTimer: ReturnType<typeof setTimeout> | null = null;
watch(firstLoad, (busy) => {
    if (slowTimer) {
        clearTimeout(slowTimer);
        slowTimer = null;
    }

    if (busy) {
        slowLoad.value = false;
        slowTimer = setTimeout(() => {
            slowLoad.value = true;
        }, 4000);
    } else {
        slowLoad.value = false;
    }
});
const loadingHint = computed(() =>
    slowLoad.value
        ? 'La primera vez de cada periodo tarda un poco (se calcula la radiografía completa); después queda en caché y abre al instante.'
        : 'Leyendo las cifras oficiales del periodo…',
);
onUnmounted(() => {
    if (slowTimer) {
        clearTimeout(slowTimer);
    }
});

const stale = computed(
    () =>
        !!shown.value &&
        (shown.value.indicator.key !== indicator.value ||
            (shown.value.branch?.key ?? null) !== branch.value ||
            shown.value.period.id !== periodId.value),
);
const hasLosses = computed(() => (pareto.value?.losses.length ?? 0) > 0);

const lossesCut = computed(() => {
    let cut: number | null = null;

    for (const l of pareto.value?.losses ?? []) {
        if (!l.in_group) {
            break;
        }

        cut = l.position;
    }

    return cut;
});

function dateTime(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    const d = new Date(iso);

    return Number.isNaN(d.getTime())
        ? iso
        : d.toLocaleString('es-MX', {
              dateStyle: 'medium',
              timeStyle: 'short',
          });
}

// ── Descargas ──────────────────────────────────────────────────────────────
const chartRef = ref<InstanceType<typeof ParetoChart> | null>(null);
const excelUrl = computed(() =>
    query.value && shown.value?.available && !stale.value
        ? `/analisis-pareto/exportar?${paretoQueryString(query.value)}`
        : null,
);
const fileName = computed(() =>
    [
        'pareto',
        indicator.value,
        branch.value ?? 'sucursales',
        currentPeriod.value?.name ?? '',
    ]
        .join('-')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/(^-|-$)/g, ''),
);

/** Mismo encabezado para PNG y PDF: así la descarga es idéntica en los dos. */
function chartHeader(): { title: string; lines: string[] } | null {
    const d = shown.value;

    if (!d) {
        return null;
    }

    return {
        title: `Análisis de Pareto · ${d.indicator.label}${d.branch ? ` · Sucursal ${d.branch.label}` : ''}`,
        lines: [
            `Periodo: ${d.period.name}${d.period.range ? ` (${d.period.range})` : ''} · Universo: ${d.universe?.label ?? '—'} · Unidad: ${d.indicator.unit_label}`,
            pareto.value?.reading ?? '',
            `Alcance: ${d.scope.label} · Generado: ${dateTime(d.generated_at)}`,
        ].filter(Boolean),
    };
}

async function makePng(): Promise<string | null> {
    const header = chartHeader();

    return chartRef.value && header ? chartRef.value.toPng(header) : null;
}

async function makePdf(): Promise<Blob | null> {
    const header = chartHeader();

    return chartRef.value && header ? chartRef.value.toPdf(header) : null;
}
</script>

<template>
    <Head title="Análisis de Pareto" />

    <TooltipProvider :delay-duration="150">
        <div class="space-y-5 px-4 py-5 sm:px-6 lg:px-8">
            <AppPageHeader
                :title="pageTitle"
                description="Qué sucursales y qué gestores concentran el 80 % del indicador en el periodo."
            >
                <template v-if="shown && !noBranch" #meta>
                    <span v-if="shown.period.range">{{
                        shown.period.range
                    }}</span>
                    <span>Unidad: {{ shown.indicator.unit_label }}</span>
                    <span v-if="shown.calculated_at"
                        >Cifras del {{ dateTime(shown.calculated_at) }}</span
                    >
                    <span>Generado {{ dateTime(shown.generated_at) }}</span>
                    <span
                        v-if="!scope.general"
                        class="inline-flex items-center gap-1"
                    >
                        <Lock class="size-3" aria-hidden="true" />{{
                            scope.label
                        }}
                    </span>
                    <span
                        v-if="refreshing"
                        class="inline-flex items-center gap-1.5"
                    >
                        <span
                            class="app-live-dot text-success"
                            aria-hidden="true"
                        />Calculando
                    </span>
                </template>
            </AppPageHeader>

            <!-- Sin periodos -->
            <AppEmptyState
                v-if="!periods.length"
                title="Aún no hay periodos con radiografía"
                message="El análisis aparece en cuanto se genera la radiografía de un periodo mensual en Reportes mensuales."
            >
                <template #icon><CalendarX2 /></template>
            </AppEmptyState>

            <!-- Usuario sin sucursal asignada -->
            <AppEmptyState
                v-else-if="noBranch"
                title="Aún no tienes una sucursal asignada"
                :message="
                    scope.message ??
                    'Pide a un administrador que te asigne tu sucursal en Usuarios.'
                "
            >
                <template #icon><Lock /></template>
            </AppEmptyState>

            <template v-else>
                <AppToolbar sticky label="Filtros del Análisis de Pareto">
                    <Button
                        v-if="isBranchLevel"
                        variant="outline"
                        class="h-10"
                        @click="branch = null"
                    >
                        <ArrowLeft class="size-4" aria-hidden="true" />
                        <span class="hidden sm:inline">Sucursales</span>
                        <span class="sr-only sm:hidden"
                            >Volver a sucursales</span
                        >
                    </Button>
                    <PeriodPicker
                        v-model="periodId"
                        :periods="periods"
                        :loading="refreshing"
                    />
                    <Select v-model="branchModel">
                        <SelectTrigger
                            class="h-10 w-full min-w-0 sm:w-56"
                            aria-label="Sucursal"
                        >
                            <SelectValue placeholder="Todas las sucursales" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem :value="ALL">{{
                                scope.general
                                    ? 'Todas las sucursales'
                                    : 'Mis sucursales'
                            }}</SelectItem>
                            <SelectItem
                                v-for="b in branchOptions"
                                :key="b.key"
                                :value="b.key"
                                >{{ b.label }}</SelectItem
                            >
                        </SelectContent>
                    </Select>

                    <template v-if="scope.can_export" #actions>
                        <ParetoExportMenu
                            :excel-url="excelUrl"
                            :disabled="firstLoad || !shown?.available"
                            :png-disabled="!pareto || pareto.no_base || stale"
                            :file-name="fileName"
                            :make-png="makePng"
                            :make-pdf="makePdf"
                        />
                    </template>
                </AppToolbar>

                <!-- Indicador -->
                <nav
                    ref="tabsRef"
                    class="scrollbar-none relative -mt-1 flex gap-1 overflow-x-auto border-b border-border"
                    aria-label="Indicador"
                    role="tablist"
                >
                    <button
                        v-for="ind in indicators"
                        :key="ind.key"
                        type="button"
                        role="tab"
                        :aria-selected="indicator === ind.key"
                        :data-tab="ind.key"
                        :tabindex="indicator === ind.key ? 0 : -1"
                        class="-mb-px inline-flex h-10 shrink-0 items-center rounded-t-md px-3 text-sm font-medium whitespace-nowrap transition-colors duration-150 hover:text-foreground"
                        :class="[
                            indicator === ind.key
                                ? 'text-foreground'
                                : 'text-muted-foreground',
                            isBranchLevel && !ind.levels.includes('sucursal')
                                ? 'opacity-60'
                                : '',
                        ]"
                        :title="
                            isBranchLevel && !ind.levels.includes('sucursal')
                                ? 'Solo disponible en la vista de sucursales'
                                : ind.unit_label
                        "
                        @keydown="onTabKeydown"
                        @click="indicator = ind.key"
                    >
                        {{ ind.label }}
                    </button>
                    <span
                        class="app-tab-indicator"
                        :style="indicatorStyle"
                        :data-ready="indicatorReady"
                        aria-hidden="true"
                    />
                </nav>

                <!-- Error -->
                <div
                    v-if="error"
                    class="app-banner-danger flex flex-wrap items-center gap-3"
                    role="alert"
                >
                    <AlertCircle class="size-4 shrink-0" aria-hidden="true" />
                    <span class="min-w-0 flex-1"
                        >{{ error
                        }}<template v-if="shown">
                            Se muestran los últimos datos calculados.</template
                        ></span
                    >
                    <Button variant="outline" size="sm" @click="retry"
                        >Reintentar</Button
                    >
                </div>

                <!-- Carga inicial -->
                <template v-if="firstLoad">
                    <div
                        class="app-banner-info flex items-center gap-3"
                        role="status"
                        aria-live="polite"
                    >
                        <span
                            class="app-spinner size-5 shrink-0 text-primary"
                            aria-hidden="true"
                        />
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-foreground">
                                Calculando el Análisis de Pareto…
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ loadingHint }}
                            </p>
                        </div>
                    </div>
                    <AppKpiStrip :columns="4">
                        <AppKpi
                            label="Total"
                            loading
                            emphasis
                            class="col-span-2 md:col-span-1"
                        />
                        <AppKpi label="Grupo del 80 %" loading />
                        <AppKpi label="Acumulado real" loading />
                        <AppKpi
                            label="Resto"
                            loading
                            class="col-span-2 md:col-span-1"
                        />
                    </AppKpiStrip>
                    <AppSectionCard title="Diagrama de Pareto">
                        <Skeleton class="h-[300px] w-full rounded-lg" />
                    </AppSectionCard>
                    <AppSectionCard title="Detalle" :padded="false">
                        <div class="divide-y divide-border">
                            <div
                                v-for="i in 6"
                                :key="i"
                                class="flex items-center gap-4 px-4 py-3"
                            >
                                <Skeleton class="h-4 w-6" />
                                <Skeleton class="h-4 flex-1" />
                                <Skeleton class="h-4 w-24" />
                                <Skeleton class="h-4 w-16" />
                            </div>
                        </div>
                    </AppSectionCard>
                </template>

                <!-- Indicador no disponible en este nivel / periodo sin radiografía -->
                <AppEmptyState
                    v-else-if="shown && !shown.available"
                    :title="
                        shown.level === 'sucursal'
                            ? `${shown.indicator.label} no está disponible por gestor`
                            : 'Este periodo no tiene radiografía vigente'
                    "
                    :message="shown.message ?? ''"
                >
                    <template #icon><SearchX /></template>
                    <Button
                        v-if="shown.level === 'sucursal'"
                        variant="outline"
                        @click="branch = null"
                    >
                        <ArrowLeft class="size-4" aria-hidden="true" /> Ver por
                        sucursales
                    </Button>
                </AppEmptyState>

                <div
                    v-else-if="shown && pareto"
                    :class="[
                        'space-y-5 transition-opacity duration-300',
                        stale ? 'pointer-events-none opacity-60' : '',
                    ]"
                    :aria-busy="stale"
                >
                    <!-- Resumen ejecutivo -->
                    <AppKpiStrip :columns="4">
                        <AppKpi
                            emphasis
                            class="col-span-2 md:col-span-1"
                            :label="
                                pareto.losses.length
                                    ? `${shown.indicator.label} positivo`
                                    : shown.indicator.label
                            "
                            :value="fmt(pareto.total)"
                            :meta="shown.universe?.label ?? null"
                        />
                        <AppKpi
                            label="Grupo del 80 %"
                            :value="
                                pareto.no_base
                                    ? '—'
                                    : `${pareto.group.count} de ${pareto.items.length}`
                            "
                            :meta="
                                pareto.no_base
                                    ? null
                                    : `${formatShare(pareto.group.categories_pct)} ${noun}`
                            "
                        />
                        <AppKpi
                            label="Acumulado real del grupo"
                            :value="
                                pareto.no_base
                                    ? '—'
                                    : formatShare(pareto.group.value_pct)
                            "
                            :meta="
                                pareto.no_base ? null : fmt(pareto.group.value)
                            "
                        />
                        <AppKpi
                            label="Resto"
                            class="col-span-2 md:col-span-1"
                            :value="
                                pareto.no_base ? '—' : String(pareto.rest.count)
                            "
                            :meta="
                                pareto.no_base
                                    ? null
                                    : `${formatShare(pareto.rest.value_pct)} · ${fmt(pareto.rest.value)}`
                            "
                        />
                    </AppKpiStrip>

                    <!-- Lectura automática -->
                    <p
                        class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-foreground"
                    >
                        <span>{{ pareto.reading }}.</span>
                        <span
                            v-if="shown.note"
                            class="text-xs text-muted-foreground"
                            >{{ shown.note }}</span
                        >
                        <Tooltip>
                            <TooltipTrigger as-child>
                                <button
                                    type="button"
                                    class="rounded-full text-muted-foreground transition-colors hover:text-foreground"
                                    aria-label="Cómo leer la concentración"
                                >
                                    <CircleHelp class="size-3.5" />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent class="max-w-xs">
                                {{ DESCRIPTIVE_NOTE }}
                            </TooltipContent>
                        </Tooltip>
                    </p>

                    <!-- Sin base -->
                    <AppEmptyState
                        v-if="pareto.no_base"
                        title="Sin base para calcular la concentración"
                        :message="`El total positivo de ${shown.indicator.label.toLowerCase()} es cero en este universo; no hay porcentajes que mostrar.`"
                    />

                    <template v-else>
                        <AppSectionCard title="Diagrama de Pareto">
                            <ParetoChart
                                ref="chartRef"
                                :key="`${shown.period.id}-${shown.indicator.key}-${shown.branch?.key ?? 'todas'}`"
                                :pareto="pareto"
                                :unit="unit"
                                :series-name="shown.indicator.label"
                                :threshold="shown.threshold"
                                :clickable="shown.drillable"
                                :hint="
                                    shown.drillable
                                        ? 'Clic en una barra para ver sus gestores'
                                        : null
                                "
                                :height="320"
                                @select="openBranch"
                            />
                        </AppSectionCard>

                        <AppSectionCard title="Detalle" :padded="false">
                            <ParetoTable
                                :items="pareto.items"
                                :cut-position="pareto.cut_position"
                                :unit="unit"
                                :name-header="
                                    shown.level === 'sucursal'
                                        ? 'Colaborador'
                                        : 'Sucursal'
                                "
                                :details="shown.details"
                                :clickable="shown.drillable"
                                @select="openBranch"
                            />
                            <template #footer>
                                <dl
                                    class="flex flex-wrap gap-x-6 gap-y-2 text-xs text-muted-foreground"
                                >
                                    <div>
                                        <dt class="inline">Σ positivos</dt>
                                        <dd
                                            class="ml-1.5 inline font-medium text-foreground tabular-nums"
                                        >
                                            {{
                                                fmt(
                                                    pareto.reconciliation
                                                        .positive,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="inline">Σ negativos</dt>
                                        <dd
                                            class="ml-1.5 inline font-medium tabular-nums"
                                            :class="
                                                pareto.reconciliation.negative <
                                                0
                                                    ? 'text-danger'
                                                    : 'text-foreground'
                                            "
                                        >
                                            {{
                                                fmt(
                                                    pareto.reconciliation
                                                        .negative,
                                                )
                                            }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="inline">Neto</dt>
                                        <dd
                                            class="ml-1.5 inline font-medium text-foreground tabular-nums"
                                        >
                                            {{ fmt(pareto.reconciliation.net) }}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="inline">En cero</dt>
                                        <dd
                                            class="ml-1.5 inline font-medium text-foreground tabular-nums"
                                        >
                                            {{
                                                pareto.reconciliation.zero_count
                                            }}
                                        </dd>
                                    </div>
                                    <div
                                        v-if="shown.unassigned"
                                        class="inline-flex items-center gap-1"
                                    >
                                        <dt class="inline">
                                            {{ shown.unassigned.label
                                            }}<template
                                                v-if="shown.unassigned.count"
                                            >
                                                ({{
                                                    shown.unassigned.count
                                                }}
                                                registros)</template
                                            >
                                        </dt>
                                        <dd
                                            class="ml-1 inline font-medium tabular-nums"
                                            :class="
                                                shown.unassigned.value < 0
                                                    ? 'text-danger'
                                                    : 'text-foreground'
                                            "
                                        >
                                            {{ fmt(shown.unassigned.value) }}
                                        </dd>
                                        <Tooltip>
                                            <TooltipTrigger as-child>
                                                <button
                                                    type="button"
                                                    class="rounded-full transition-colors hover:text-foreground"
                                                    :aria-label="`Qué es ${shown.unassigned.label}`"
                                                >
                                                    <CircleHelp
                                                        class="size-3.5"
                                                    />
                                                </button>
                                            </TooltipTrigger>
                                            <TooltipContent class="max-w-xs">
                                                {{ shown.unassigned.note }}
                                            </TooltipContent>
                                        </Tooltip>
                                    </div>
                                    <div v-if="shown.official_total !== null">
                                        <dt class="inline">
                                            {{
                                                shown.level === 'sucursal'
                                                    ? 'Cifra oficial de la sucursal'
                                                    : 'Total oficial del reporte'
                                            }}
                                        </dt>
                                        <dd
                                            class="ml-1.5 inline font-medium text-foreground tabular-nums"
                                        >
                                            {{ fmt(shown.official_total) }}
                                        </dd>
                                    </div>
                                </dl>
                            </template>
                        </AppSectionCard>
                    </template>

                    <!-- Pareto de pérdidas / valores negativos -->
                    <AppSectionCard
                        v-if="hasLosses"
                        :title="shown.indicator.negative_label"
                        subtitle="Mayor valor negativo primero; participación sobre el total negativo."
                        :padded="false"
                    >
                        <ParetoTable
                            :items="pareto.losses"
                            :cut-position="lossesCut"
                            :unit="unit"
                            :name-header="
                                shown.level === 'sucursal'
                                    ? 'Colaborador'
                                    : 'Sucursal'
                            "
                            :details="shown.details"
                            share-header="% del total negativo"
                            tone="loss"
                        />
                    </AppSectionCard>
                </div>
            </template>
        </div>
    </TooltipProvider>
</template>
