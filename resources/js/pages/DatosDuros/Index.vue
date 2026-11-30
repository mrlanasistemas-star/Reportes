<script setup lang="ts">
/**
 * Pantalla: RENTABILIDAD INDIVIDUAL (/rentabilidad-individual).
 *
 * Resumen de las cifras finales por colaborador (colocación, recuperación,
 * cartera, mora, nómina, OPEX y EBITDA) por periodo, sin abrir la radiografía
 * completa. Se busca escribiendo (sucursal, ruta, nombre o una letra) y se
 * filtra con chips; todo filtra en el navegador al instante.
 *
 * Origen: HardDataController@index (periodos) + GET /rentabilidad-individual/periodos/{id}
 * (filas, mismas fuentes que el Excel de colaboradores) + GET
 * /rentabilidad-individual/colaboradores/{id}/historial (evolución en la ficha).
 *
 * Alcance: lo decide el backend (permiso del rol en Roles y permisos +
 * sucursales del usuario). Un gerente de sucursal solo recibe filas de su
 * sucursal en todos los periodos; aquí solo se refleja (candado, sin filtro de
 * sucursal y sin exportar si su rol no lo permite).
 *
 * Orquestador puro: la lógica vive en useHardDataset / useHardDataFilters y la
 * UI en components/datos-duros/.
 */
import { Head } from '@inertiajs/vue3';
import {
    AlertCircle,
    Building2,
    CalendarX2,
    Clock,
    Lock,
    RefreshCw,
    SearchX,
    UserX,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CollaboratorCard from '@/components/datos-duros/CollaboratorCard.vue';
import CollaboratorSheet from '@/components/datos-duros/CollaboratorSheet.vue';
import CollaboratorTable from '@/components/datos-duros/CollaboratorTable.vue';
import ExportButtons from '@/components/datos-duros/ExportButtons.vue';
import FacetBar from '@/components/datos-duros/FacetBar.vue';
import PeriodRail from '@/components/datos-duros/PeriodRail.vue';
import ResultsToolbar from '@/components/datos-duros/ResultsToolbar.vue';
import SmartSearch from '@/components/datos-duros/SmartSearch.vue';
import TotalsStrip from '@/components/datos-duros/TotalsStrip.vue';
import { Skeleton } from '@/components/ui/skeleton';
import type { HardDataSuggestion } from '@/composables/useHardDataFilters';
import { useHardDataFilters } from '@/composables/useHardDataFilters';
import { useHardDataset } from '@/composables/useHardDataset';
import type {
    HardDataFlag,
    HardDataPeriod,
    HardDataRow,
    HardDataSortKey,
} from '@/types/hardData';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Rentabilidad individual',
                href: '/rentabilidad-individual',
            },
        ],
    },
});

const props = defineProps<{
    periods: HardDataPeriod[];
    initialPeriodId: number | null;
}>();

const { dataset, loading, revalidating, error, load } = useHardDataset();
const rows = computed<HardDataRow[]>(() => dataset.value?.rows ?? []);
const f = useHardDataFilters(rows);

const periodId = ref<number | null>(props.initialPeriodId);
const currentPeriod = computed(
    () => props.periods.find((p) => p.id === periodId.value) ?? null,
);

const VIEW_KEY = 'rentabilidad:vista';
const isBrowser = typeof window !== 'undefined';
const view = ref<'cards' | 'table'>(
    (isBrowser && (localStorage.getItem(VIEW_KEY) as 'cards' | 'table')) ||
        'cards',
);
watch(view, (v) => isBrowser && localStorage.setItem(VIEW_KEY, v));

// ── Estado en la URL (compartible y sobrevive a F5) ──────────────────────────
const SORT_KEYS: HardDataSortKey[] = [
    'name',
    'placement',
    'recovery',
    'portfolio',
    'mora_pct',
    'ebitda',
    'payroll',
];
const FLAG_KEYS: HardDataFlag[] = [
    'mora_alta',
    'ebitda_negativo',
    'sin_colocacion',
    'baja',
];

function readUrl(): void {
    if (!isBrowser) {
        return;
    }

    const q = new URLSearchParams(window.location.search);
    const pid = Number(q.get('periodo'));

    if (pid && props.periods.some((p) => p.id === pid)) {
        periodId.value = pid;
    }

    f.query.value = q.get('q') ?? '';
    f.branches.value = new Set((q.get('suc') ?? '').split('|').filter(Boolean));
    f.categories.value = new Set(
        (q.get('cat') ?? '').split('|').filter(Boolean),
    );
    f.positions.value = new Set(
        (q.get('puesto') ?? '').split('|').filter(Boolean),
    );
    f.flags.value = new Set(
        (q.get('alerta') ?? '')
            .split('|')
            .filter((x): x is HardDataFlag =>
                FLAG_KEYS.includes(x as HardDataFlag),
            ),
    );

    const orden = q.get('orden');

    if (orden) {
        const [key, dir] = orden.split(':');

        if (SORT_KEYS.includes(key as HardDataSortKey)) {
            f.sortKey.value = key as HardDataSortKey;
            f.sortDir.value = dir === 'asc' ? 'asc' : 'desc';
        }
    }
}

let urlTimer: ReturnType<typeof setTimeout> | null = null;

function writeUrl(): void {
    if (urlTimer) {
        clearTimeout(urlTimer);
    }

    urlTimer = setTimeout(() => {
        const q = new URLSearchParams();

        if (periodId.value) {
            q.set('periodo', String(periodId.value));
        }

        if (f.query.value.trim()) {
            q.set('q', f.query.value.trim());
        }

        if (f.branches.value.size) {
            q.set('suc', [...f.branches.value].join('|'));
        }

        if (f.categories.value.size) {
            q.set('cat', [...f.categories.value].join('|'));
        }

        if (f.positions.value.size) {
            q.set('puesto', [...f.positions.value].join('|'));
        }

        if (f.flags.value.size) {
            q.set('alerta', [...f.flags.value].join('|'));
        }

        if (f.sortKey.value !== 'ebitda' || f.sortDir.value !== 'desc') {
            q.set('orden', `${f.sortKey.value}:${f.sortDir.value}`);
        }

        const qs = q.toString();
        // Inertia guarda su estado en history.state: se conserva al reemplazar la URL.
        window.history.replaceState(
            window.history.state,
            '',
            `${window.location.pathname}${qs ? `?${qs}` : ''}`,
        );
    }, 250);
}

readUrl();
watch(
    [
        periodId,
        f.query,
        f.branches,
        f.categories,
        f.positions,
        f.flags,
        f.sortKey,
        f.sortDir,
    ],
    writeUrl,
);

// ── Carga por periodo ─────────────────────────────────────────────────────────
watch(
    periodId,
    (id) => {
        if (id) {
            load(id);
        }
    },
    { immediate: true },
);

// ── Paginación progresiva (auto al hacer scroll) ─────────────────────────────
const PAGE = 48;
const limit = ref(PAGE);
const visible = computed(() => f.filtered.value.slice(0, limit.value));
watch([f.filtered], () => (limit.value = PAGE));

const sentinel = ref<HTMLElement | null>(null);
let observer: IntersectionObserver | null = null;

onMounted(() => {
    observer = new IntersectionObserver(
        (entries) => {
            if (
                entries.some((e) => e.isIntersecting) &&
                limit.value < f.filtered.value.length
            ) {
                limit.value += PAGE;
            }
        },
        { rootMargin: '600px' },
    );
    watch(
        sentinel,
        (el, old) => {
            if (old) {
                observer?.unobserve(old);
            }

            if (el) {
                observer?.observe(el);
            }
        },
        { immediate: true },
    );
});

onBeforeUnmount(() => {
    observer?.disconnect();

    if (urlTimer) {
        clearTimeout(urlTimer);
    }
});

// ── Ficha ────────────────────────────────────────────────────────────────────
const selected = ref<HardDataRow | null>(null);
const sheetOpen = ref(false);

function openRow(row: HardDataRow): void {
    selected.value = row;
    sheetOpen.value = true;
}

// Al cambiar de periodo con la ficha abierta, se muestra la misma persona en el nuevo periodo.
watch(rows, (list) => {
    if (selected.value) {
        const same = list.find((r) => r.id === selected.value!.id);

        if (same) {
            selected.value = same;
        } else {
            sheetOpen.value = false;
        }
    }
});

function onPick(s: HardDataSuggestion): void {
    if (s.kind === 'person') {
        openRow(s.row);

        return;
    }

    f.query.value = s.kind === 'route' ? s.value : '';

    if (s.kind === 'branch') {
        f.toggleBranch(s.value);
    } else if (s.kind === 'category') {
        f.toggleCategory(s.value);
    } else if (s.kind === 'position') {
        f.togglePosition(s.value);
    }
}

const calculatedAt = computed(() => {
    const iso = dataset.value?.calculated_at;

    if (!iso) {
        return null;
    }

    return new Intl.DateTimeFormat('es-MX', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(iso));
});

// Exporta exactamente lo que se ve (mismo orden). Sin filtros ni orden especial = «todos».
const exportIds = computed(() =>
    f.filtered.value.length === rows.value.length &&
    f.sortKey.value === 'ebitda' &&
    f.sortDir.value === 'desc'
        ? []
        : f.filtered.value.map((r) => r.id),
);

// Estado de la conexión con MR LANA PEOPLE (puesto, sucursal y bajas).
const peopleBadge = computed(() => {
    const p = dataset.value?.people;

    if (!p) {
        return null;
    }

    if (!p.configured) {
        return {
            label: 'Sin conexión con People',
            tone: 'bg-muted text-muted-foreground',
            live: false,
            title: 'Falta configurar el token de People: puesto, sucursal y bajas salen de Reportería.',
        };
    }

    if (!p.connected) {
        return {
            label: 'People no responde',
            tone: 'bg-danger-soft text-danger',
            live: false,
            title: 'No se pudo leer People: puesto, sucursal y bajas salen de Reportería.',
        };
    }

    return {
        label: p.stale ? 'People (última copia)' : 'Conectado con People',
        tone: p.stale
            ? 'bg-warning-soft text-warning'
            : 'bg-success-soft text-success',
        live: !p.stale,
        title: `${p.matched} colaboradores con puesto y sucursal de People${p.unmatched ? `; ${p.unmatched} no se encontraron en People y conservan los datos de Reportería` : ''}.`,
    };
});

const firstLoad = computed(() => loading.value && !dataset.value);
// Cambio de periodo sin caché: se atenúan los datos anteriores mientras llegan los nuevos.
const switching = computed(() => loading.value && !!dataset.value);
const shownPeriodKey = computed(() => dataset.value?.period?.id ?? 0);
const notAvailable = computed(() => dataset.value?.status === 'not_available');

// Ejemplos del buscador con lo que este usuario sí ve (nunca una sucursal ajena).
const searchExamples = computed(() => {
    const list = rows.value;
    const firstRoute = list.find((r) => r.routes.length)?.routes[0];
    const firstName = list[0]?.name.split(' ')[0];
    const branch = singleBranch.value ? null : f.branchFacets.value[0]?.name;

    return [branch, firstRoute, 'junior', firstName]
        .filter((x): x is string => !!x)
        .map((x) => x.toLowerCase());
});
const searchPlaceholder = computed(() =>
    singleBranch.value
        ? 'Escribe una ruta, un nombre o solo una letra…'
        : 'Escribe una sucursal, una ruta, un nombre o solo una letra…',
);

// ── Alcance por sucursal (lo decide el backend) ──────────────────────────────
const scope = computed(() => dataset.value?.scope ?? null);
const scopeBranches = computed(() => scope.value?.branches ?? []);
/** Limitado a una sola sucursal: no se muestra el filtro de sucursal. */
const singleBranch = computed(
    () =>
        !!scope.value &&
        !scope.value.general &&
        scopeBranches.value.length === 1,
);
/** Sin sucursal asignada (gerente sin sucursal): no hay nada que mostrar. */
const noBranch = computed(
    () =>
        !!scope.value &&
        !scope.value.general &&
        scopeBranches.value.length === 0,
);
const canExport = computed(() => scope.value?.can_export ?? true);
const scopeChip = computed(() => {
    const s = scope.value;

    if (!s) {
        return null;
    }

    if (s.general) {
        return {
            label: 'Todas las sucursales',
            locked: false,
            title: 'Tu rol puede consultar todas las sucursales.',
        };
    }

    return {
        label:
            scopeBranches.value.length === 1
                ? `Sucursal ${scopeBranches.value[0]}`
                : s.label,
        locked: true,
        title: 'Tu rol solo consulta tu sucursal, en todos los periodos.',
    };
});
</script>

<template>
    <Head title="Rentabilidad individual" />

    <div
        class="mx-auto flex w-full max-w-screen-2xl flex-col gap-5 p-4 pb-24 sm:p-6 lg:pb-10"
    >
        <!-- Encabezado -->
        <header class="app-enter flex flex-col gap-5">
            <div
                class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3"
            >
                <div class="min-w-0">
                    <h1
                        class="text-[1.75rem] leading-tight font-bold tracking-tight text-foreground sm:text-[2rem]"
                    >
                        Rentabilidad individual
                    </h1>
                </div>

                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span
                        v-if="scopeChip"
                        :class="[
                            'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 font-medium',
                            scopeChip.locked
                                ? 'border-primary/30 bg-primary/5 text-primary'
                                : 'border-border text-muted-foreground',
                        ]"
                        :title="scopeChip.title"
                    >
                        <component
                            :is="scopeChip.locked ? Lock : Building2"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        {{ scopeChip.label }}
                    </span>
                    <span
                        v-if="calculatedAt"
                        class="inline-flex items-center gap-1.5 rounded-full border border-border px-3 py-1.5 font-medium text-muted-foreground"
                    >
                        <Clock class="size-3.5" aria-hidden="true" /> Calculado
                        el {{ calculatedAt }}
                    </span>
                    <span
                        v-if="peopleBadge"
                        :class="[
                            'inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 font-medium',
                            peopleBadge.tone,
                        ]"
                        :title="peopleBadge.title"
                    >
                        <span class="relative flex size-2">
                            <span
                                v-if="peopleBadge.live"
                                class="absolute inline-flex size-full animate-ping rounded-full bg-current opacity-60 motion-reduce:hidden"
                            />
                            <span
                                class="relative inline-flex size-2 rounded-full bg-current"
                            />
                        </span>
                        {{ peopleBadge.label }}
                    </span>
                    <span
                        v-if="revalidating"
                        class="inline-flex items-center gap-1.5 rounded-full px-2 py-1.5 font-medium text-muted-foreground"
                    >
                        <RefreshCw
                            class="size-3.5 animate-spin"
                            aria-hidden="true"
                        />
                        Actualizando
                    </span>
                </div>
            </div>

            <PeriodRail
                v-if="periods.length"
                v-model="periodId"
                :periods="periods"
                :loading="loading || revalidating"
            />
        </header>

        <!-- Sin periodos -->
        <section
            v-if="!periods.length"
            class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-border bg-card px-6 py-16 text-center"
        >
            <CalendarX2
                class="size-10 text-muted-foreground"
                aria-hidden="true"
            />
            <h2 class="mt-3 text-lg font-semibold text-foreground">
                Aún no hay periodos con radiografía
            </h2>
            <p class="mt-1 max-w-md text-sm text-muted-foreground">
                Aquí aparecen las cifras de cada colaborador en cuanto se genera
                la radiografía de un periodo en Reportes mensuales.
            </p>
        </section>

        <template v-else>
            <!-- Error -->
            <div
                v-if="error"
                class="flex flex-wrap items-center gap-3 rounded-2xl border border-danger-border bg-danger-soft px-4 py-3 text-sm text-danger"
                role="alert"
            >
                <AlertCircle class="size-4 shrink-0" aria-hidden="true" />
                <span class="flex-1"
                    >{{ error
                    }}<template v-if="dataset">
                        Se muestran los últimos datos cargados.</template
                    ></span
                >
                <button
                    type="button"
                    class="rounded-full bg-danger px-3 py-1 text-xs font-bold text-white transition hover:opacity-90"
                    @click="periodId && load(periodId)"
                >
                    Reintentar
                </button>
            </div>

            <!-- Usuario sin sucursal asignada -->
            <section
                v-if="noBranch"
                class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-border bg-card px-6 py-14 text-center"
            >
                <Lock class="size-9 text-muted-foreground" aria-hidden="true" />
                <h2 class="mt-3 text-lg font-semibold text-foreground">
                    Aún no tienes una sucursal asignada
                </h2>
                <p class="mt-1 max-w-md text-sm text-muted-foreground">
                    {{
                        scope?.message ??
                        'Pide a un administrador que te asigne tu sucursal en Usuarios.'
                    }}
                </p>
            </section>

            <!-- Periodo sin radiografía vigente -->
            <section
                v-else-if="notAvailable"
                class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-border bg-card px-6 py-14 text-center"
            >
                <CalendarX2
                    class="size-10 text-muted-foreground"
                    aria-hidden="true"
                />
                <h2 class="mt-3 text-lg font-semibold text-foreground">
                    Este periodo no tiene radiografía vigente
                </h2>
                <p class="mt-1 max-w-md text-sm text-muted-foreground">
                    {{ dataset?.message }}
                </p>
            </section>

            <template v-else>
                <!-- Buscador + filtros -->
                <section
                    class="relative z-20 space-y-4 rounded-2xl border border-border bg-card p-4 sm:p-5"
                >
                    <SmartSearch
                        v-model="f.query.value"
                        :suggestions="f.suggestions.value"
                        :tokens="f.tokens.value"
                        :result-count="f.filtered.value.length"
                        :examples="searchExamples"
                        :placeholder="searchPlaceholder"
                        @pick="onPick"
                    />
                    <FacetBar
                        v-if="!firstLoad"
                        :branch-facets="f.branchFacets.value"
                        :category-facets="f.categoryFacets.value"
                        :position-facets="f.positionFacets.value"
                        :positions="f.positions.value"
                        :flag-facets="f.flagFacets.value"
                        :branches="f.branches.value"
                        :categories="f.categories.value"
                        :flags="f.flags.value"
                        :active-count="f.activeCount.value"
                        :hide-branches="singleBranch"
                        @toggle-branch="f.toggleBranch"
                        @toggle-category="f.toggleCategory"
                        @toggle-position="f.togglePosition"
                        @toggle-flag="f.toggleFlag"
                        @clear="f.clearAll"
                    />
                    <div v-else class="flex flex-wrap gap-2">
                        <Skeleton
                            v-for="i in 9"
                            :key="i"
                            class="h-7 w-24 rounded-full"
                        />
                    </div>
                </section>

                <p
                    v-if="!firstLoad && dataset?.hidden"
                    class="-mt-1 flex items-center gap-2 px-1 text-xs text-muted-foreground"
                >
                    <UserX class="size-3.5 shrink-0" aria-hidden="true" />
                    No se muestran {{ dataset.hidden }} colaborador{{
                        dataset.hidden === 1 ? '' : 'es'
                    }}
                    sin nómina pagada en este periodo, o sin ingresos y sin
                    estar activos en People (bajas y vacantes); tampoco suman en
                    los totales.
                </p>

                <div
                    :class="[
                        'flex flex-col gap-5 transition-[opacity,filter] duration-300',
                        switching
                            ? 'pointer-events-none opacity-50 blur-[1px] saturate-50'
                            : '',
                    ]"
                    :aria-busy="switching"
                >
                    <TotalsStrip
                        :totals="f.totals.value"
                        :loading="firstLoad"
                    />

                    <ResultsToolbar
                        v-model:view="view"
                        :count="f.filtered.value.length"
                        :total="rows.length"
                        :sort-key="f.sortKey.value"
                        :sort-dir="f.sortDir.value"
                        @sort="f.setSort"
                    >
                        <template #actions>
                            <ExportButtons
                                v-if="canExport"
                                :period-id="periodId"
                                :ids="exportIds"
                                :disabled="
                                    firstLoad || !f.filtered.value.length
                                "
                            />
                        </template>
                    </ResultsToolbar>

                    <!-- Esqueleto de primera carga -->
                    <div
                        v-if="firstLoad"
                        class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
                    >
                        <div
                            v-for="i in 8"
                            :key="i"
                            class="rounded-2xl border border-border bg-card p-4"
                        >
                            <div class="flex items-center gap-3">
                                <Skeleton class="size-11 rounded-2xl" />
                                <div class="flex-1 space-y-2">
                                    <Skeleton class="h-4 w-3/4" /><Skeleton
                                        class="h-3 w-1/2"
                                    />
                                </div>
                            </div>
                            <Skeleton class="mt-4 h-14 w-full rounded-xl" />
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                <Skeleton v-for="j in 4" :key="j" class="h-8" />
                            </div>
                        </div>
                    </div>

                    <!-- Sin resultados -->
                    <section
                        v-else-if="!f.filtered.value.length"
                        class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-border bg-card px-6 py-14 text-center"
                    >
                        <SearchX
                            class="size-10 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <h2 class="mt-3 text-lg font-semibold text-foreground">
                            Nadie coincide con esa búsqueda
                        </h2>
                        <p class="mt-1 max-w-md text-sm text-muted-foreground">
                            Escribe menos letras o quita algún filtro.
                        </p>
                        <button
                            v-if="f.activeCount.value"
                            type="button"
                            class="mt-4 rounded-full bg-foreground px-4 py-2 text-sm font-semibold text-background transition hover:opacity-90 active:scale-95"
                            @click="f.clearAll"
                        >
                            Limpiar filtros
                        </button>
                    </section>

                    <template v-else>
                        <TransitionGroup
                            v-if="view === 'cards'"
                            :key="`cards-${shownPeriodKey}`"
                            tag="div"
                            class="dd-grid grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
                            enter-active-class="transition duration-300 ease-out"
                            enter-from-class="opacity-0 scale-[0.98]"
                            leave-active-class="hidden"
                            move-class="transition-transform duration-300 ease-out"
                        >
                            <CollaboratorCard
                                v-for="(row, i) in visible"
                                :key="row.id"
                                :rank="i + 1"
                                :row="row"
                                :tokens="f.tokens.value"
                                @open="openRow"
                            />
                        </TransitionGroup>
                        <CollaboratorTable
                            v-else
                            :key="`table-${shownPeriodKey}`"
                            class="app-enter"
                            :rows="visible"
                            :tokens="f.tokens.value"
                            :sort-key="f.sortKey.value"
                            :sort-dir="f.sortDir.value"
                            @open="openRow"
                            @sort="f.setSort"
                        />
                        <div ref="sentinel" class="h-1" aria-hidden="true" />
                        <p
                            v-if="limit < f.filtered.value.length"
                            class="text-center text-xs text-muted-foreground"
                        >
                            Cargando más colaboradores…
                        </p>
                    </template>
                </div>
            </template>
        </template>
    </div>

    <CollaboratorSheet
        v-model:open="sheetOpen"
        :row="selected"
        :period="currentPeriod"
    >
        <template #actions>
            <ExportButtons
                v-if="selected && canExport"
                :period-id="periodId"
                :employee-id="selected.id"
            />
        </template>
    </CollaboratorSheet>
</template>
