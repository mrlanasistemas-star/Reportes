<script setup lang="ts">
/**
 * Pantalla: RENTABILIDAD INDIVIDUAL (/rentabilidad-individual).
 *
 * Cifras finales por colaborador (EBITDA, margen, colocación, recuperación,
 * cartera, mora, nómina y OPEX) por periodo, sin abrir la radiografía.
 *
 * Dos vistas:
 *   - GLOBAL (alcance general, sin sucursal elegida): resumen, tabla por
 *     sucursal y la lista de todos los colaboradores.
 *   - SUCURSAL (gerente de sucursal, o al elegir una en la tabla): resumen de
 *     esa sucursal y su lista de colaboradores. Con alcance general se vuelve a
 *     «Todas las sucursales» con un clic.
 *
 * Una sola barra superior fija: periodo, búsqueda, filtros, orden, vista y
 * descarga. Todo filtra en el navegador al instante.
 *
 * Origen: HardDataController@index (periodos) + GET
 * /rentabilidad-individual/periodos/{id} (filas ya recortadas al alcance del
 * usuario por ProfitabilityScope) + /colaboradores/{id}/historial (ficha).
 */
import { Head } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowLeft,
    CalendarX2,
    Lock,
    SearchX,
    X,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CollaboratorCard from '@/components/datos-duros/CollaboratorCard.vue';
import CollaboratorSheet from '@/components/datos-duros/CollaboratorSheet.vue';
import CollaboratorTable from '@/components/datos-duros/CollaboratorTable.vue';
import ExportButtons from '@/components/datos-duros/ExportButtons.vue';
import SmartSearch from '@/components/datos-duros/SmartSearch.vue';
import BranchStrip from '@/components/rentabilidad/BranchStrip.vue';
import FilterPopover from '@/components/rentabilidad/FilterPopover.vue';
import PeriodPicker from '@/components/rentabilidad/PeriodPicker.vue';
import SummaryBand from '@/components/rentabilidad/SummaryBand.vue';
import ToolbarMenus from '@/components/rentabilidad/ToolbarMenus.vue';
import { Skeleton } from '@/components/ui/skeleton';
import type { HardDataSuggestion } from '@/composables/useHardDataFilters';
import {
    FLAG_LABELS,
    useHardDataFilters,
} from '@/composables/useHardDataFilters';
import { useHardDataset } from '@/composables/useHardDataset';
import { useStuckBar } from '@/composables/useStuckBar';
import { num } from '@/lib/format';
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

const { dataset, loading, revalidating, error, load, prefetch } =
    useHardDataset();
const rows = computed<HardDataRow[]>(() => dataset.value?.rows ?? []);
const f = useHardDataFilters(
    rows,
    computed(() => dataset.value?.categories),
);

const periodId = ref<number | null>(props.initialPeriodId);
const currentPeriod = computed(
    () => props.periods.find((p) => p.id === periodId.value) ?? null,
);

// ── Barra superior fija al hacer scroll ─────────────────────────────────────
const barHost = ref<HTMLElement | null>(null);
const bar = ref<HTMLElement | null>(null);
const { stuck, box: barBox } = useStuckBar(barHost, bar);

// ── Vista lista / tarjetas (lista por defecto en escritorio) ─────────────────
// v2: las tarjetas pasan a ser la vista predeterminada (30-nov-2026).
const VIEW_KEY = 'rentabilidad:vista:v2';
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
    'seniority',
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

    const [key, dir] = (q.get('orden') ?? '').split(':');

    if (SORT_KEYS.includes(key as HardDataSortKey)) {
        f.sortKey.value = key as HardDataSortKey;
        f.sortDir.value = dir === 'asc' ? 'asc' : 'desc';
    }
}

let urlTimer: ReturnType<typeof setTimeout> | null = null;

function writeUrl(): void {
    if (urlTimer) {
        clearTimeout(urlTimer);
    }

    urlTimer = setTimeout(() => {
        const q = new URLSearchParams();
        const set = (k: string, v: Set<string>) =>
            v.size && q.set(k, [...v].join('|'));

        if (periodId.value) {
            q.set('periodo', String(periodId.value));
        }

        if (f.query.value.trim()) {
            q.set('q', f.query.value.trim());
        }

        set('suc', f.branches.value);
        set('cat', f.categories.value);
        set('puesto', f.positions.value);
        set('alerta', f.flags.value as Set<string>);

        if (f.sortKey.value !== 'ebitda' || f.sortDir.value !== 'desc') {
            q.set('orden', `${f.sortKey.value}:${f.sortDir.value}`);
        }

        const qs = q.toString();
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

// ── Carga por periodo + precarga del anterior ────────────────────────────────
const previousId = computed(() => {
    const p = currentPeriod.value;

    if (!p) {
        return null;
    }

    const same = props.periods.filter((x) => x.type === p.type);
    const i = same.findIndex((x) => x.id === p.id);

    return same[i + 1]?.id ?? null; // la lista viene del más reciente al más antiguo
});

watch(
    periodId,
    async (id) => {
        if (!id) {
            return;
        }

        await load(id);

        if (previousId.value && !error.value) {
            prefetch(previousId.value);
        }
    },
    { immediate: true },
);

// ── Alcance (lo decide el backend) y vista global / sucursal ─────────────────
const scope = computed(() => dataset.value?.scope ?? null);
const scopeBranches = computed(() => scope.value?.branches ?? []);
const isGeneral = computed(() => scope.value?.general ?? true);
const lockedBranch = computed(() =>
    !isGeneral.value && scopeBranches.value.length === 1
        ? scopeBranches.value[0]
        : null,
);
const noBranch = computed(
    () =>
        !!scope.value &&
        !scope.value.general &&
        scopeBranches.value.length === 0,
);
const canExport = computed(() => scope.value?.can_export ?? true);

/** Sucursal que se está viendo (la única del gerente, o la elegida en la tabla). */
const focusBranch = computed(
    () =>
        lockedBranch.value ??
        (f.branches.value.size === 1 ? [...f.branches.value][0] : null),
);
/** Franja de sucursales: solo con alcance general y más de una sucursal. */
const showBranchStrip = computed(
    () => isGeneral.value && f.branchSummary.value.length > 1,
);
const stripSelected = computed(() =>
    f.branches.value.size === 1 ? [...f.branches.value][0] : null,
);
const branchTotals = computed(() => ({
    ebitda: f.branchSummary.value.reduce((a, b) => a + b.ebitda, 0),
    count: f.branchSummary.value.reduce((a, b) => a + b.count, 0),
}));

function selectBranch(name: string | null): void {
    f.branches.value = name ? new Set([name]) : new Set();
}

// ── Ficha en ventana flotante: ‹ › recorre la lista visible ─────────────────
const selectedIndex = computed(() =>
    selected.value
        ? f.filtered.value.findIndex((r) => r.id === selected.value!.id)
        : -1,
);

function stepRow(dir: -1 | 1): void {
    const next = f.filtered.value[selectedIndex.value + dir];

    if (next) {
        selected.value = next;
    }
}

// ── Paginación progresiva ─────────────────────────────────────────────────────
const PAGE = 60;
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
        selectBranch(s.value);
    } else if (s.kind === 'category') {
        f.toggleCategory(s.value);
    } else if (s.kind === 'position') {
        f.togglePosition(s.value);
    }
}

function onSort(key: HardDataSortKey, dir: 'asc' | 'desc'): void {
    f.sortKey.value = key;
    f.sortDir.value = dir;
}

// ── Etiquetas de filtros activos (se quitan con un clic) ─────────────────────
const activeChips = computed(() => {
    const out: { key: string; label: string; remove: () => void }[] = [];

    if (f.query.value.trim()) {
        out.push({
            key: 'q',
            label: `«${f.query.value.trim()}»`,
            remove: () => (f.query.value = ''),
        });
    }

    if (f.branches.value.size > 1) {
        for (const b of f.branches.value) {
            out.push({
                key: `b-${b}`,
                label: b,
                remove: () => f.toggleBranch(b),
            });
        }
    }

    for (const c of f.categories.value) {
        out.push({
            key: `c-${c}`,
            label: f.categoryLabel(c),
            remove: () => f.toggleCategory(c),
        });
    }

    for (const p of f.positions.value) {
        out.push({
            key: `p-${p}`,
            label: p,
            remove: () => f.togglePosition(p),
        });
    }

    for (const fl of f.flags.value) {
        out.push({
            key: `f-${fl}`,
            label: FLAG_LABELS[fl],
            remove: () => f.toggleFlag(fl),
        });
    }

    return out;
});
/** Filtros dentro del botón «Filtros» (la sucursal elegida en la tabla no cuenta: se ve arriba). */
const popoverCount = computed(
    () =>
        f.categories.value.size +
        f.positions.value.size +
        f.flags.value.size +
        (f.branches.value.size > 1 ? f.branches.value.size : 0),
);

function clearFilters(): void {
    const keep =
        f.branches.value.size === 1
            ? new Set(f.branches.value)
            : new Set<string>();
    f.clearAll();
    f.branches.value = keep;
}

// ── Metadatos discretos ──────────────────────────────────────────────────────
const calculatedAt = computed(() => {
    const iso = dataset.value?.calculated_at;

    return iso
        ? new Intl.DateTimeFormat('es-MX', {
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
          }).format(new Date(iso))
        : null;
});

const peopleNote = computed(() => {
    const p = dataset.value?.people;

    if (!p || !p.configured) {
        return null;
    }

    if (!p.connected) {
        return {
            text: 'People no responde: puesto y bajas salen de Reportería',
            warn: true,
        };
    }

    return {
        text: p.stale
            ? 'Puestos de People (última copia)'
            : 'Puestos al día con People',
        warn: p.stale,
    };
});

/** Exporta exactamente lo que se ve. Sin filtros ni orden especial = todos. */
const exportIds = computed(() =>
    f.filtered.value.length === rows.value.length &&
    f.sortKey.value === 'ebitda' &&
    f.sortDir.value === 'desc'
        ? []
        : f.filtered.value.map((r) => r.id),
);

const firstLoad = computed(() => loading.value && !dataset.value);
const switching = computed(() => loading.value && !!dataset.value);
const shownPeriodKey = computed(() => dataset.value?.period?.id ?? 0);
const notAvailable = computed(() => dataset.value?.status === 'not_available');
/** El periodo cargó pero nadie trabajó en él todavía (p. ej. sin nómina cargada). */
const emptyPeriod = computed(
    () =>
        !!dataset.value &&
        !loading.value &&
        !notAvailable.value &&
        rows.value.length === 0,
);
const previousPeriod = computed(
    () => props.periods.find((p) => p.id === previousId.value) ?? null,
);

const searchPlaceholder = computed(() =>
    lockedBranch.value || focusBranch.value
        ? 'Buscar por ruta o nombre…'
        : 'Buscar sucursal, ruta o nombre…',
);
</script>

<template>
    <Head title="Rentabilidad individual" />

    <div
        class="mx-auto flex w-full max-w-screen-2xl flex-col px-4 pb-24 sm:px-6 lg:pb-10"
    >
        <!-- Barra de herramientas: se queda fija arriba al bajar -->
        <div
            v-if="periods.length && !noBranch"
            ref="barHost"
            class="-mx-4 sm:-mx-6"
            :style="stuck ? { height: `${barBox.height}px` } : undefined"
        >
            <div
                ref="bar"
                :class="[
                    'z-40 border-b border-border bg-background/95 px-4 py-3 backdrop-blur-md transition-shadow duration-200 sm:px-6',
                    stuck
                        ? 'fixed top-0 shadow-[0_1px_0_0_var(--border),0_8px_24px_-12px_rgb(0_0_0/0.18)]'
                        : 'relative',
                ]"
                :style="
                    stuck
                        ? {
                              left: `${barBox.left}px`,
                              width: `${barBox.width}px`,
                          }
                        : undefined
                "
            >
                <div class="flex flex-wrap items-center gap-2">
                    <PeriodPicker
                        v-model="periodId"
                        :periods="periods"
                        :loading="loading || revalidating"
                    />
                    <SmartSearch
                        v-model="f.query.value"
                        class="order-last w-full min-w-0 sm:order-none sm:w-auto sm:flex-1"
                        :suggestions="f.suggestions.value"
                        :tokens="f.tokens.value"
                        :result-count="f.filtered.value.length"
                        :placeholder="searchPlaceholder"
                        @pick="onPick"
                    />
                    <FilterPopover
                        :show-branches="isGeneral"
                        :branch-facets="f.branchFacets.value"
                        :category-facets="f.categoryFacets.value"
                        :position-facets="f.positionFacets.value"
                        :flag-facets="f.flagFacets.value"
                        :branches="f.branches.value"
                        :categories="f.categories.value"
                        :positions="f.positions.value"
                        :flags="f.flags.value"
                        :active-count="popoverCount"
                        @toggle-branch="f.toggleBranch"
                        @toggle-category="f.toggleCategory"
                        @toggle-position="f.togglePosition"
                        @toggle-flag="f.toggleFlag"
                        @clear="clearFilters"
                    />
                    <ToolbarMenus
                        v-model:view="view"
                        :sort-key="f.sortKey.value"
                        :sort-dir="f.sortDir.value"
                        :period-id="periodId"
                        :ids="exportIds"
                        :can-export="canExport"
                        :export-disabled="firstLoad || !f.filtered.value.length"
                        @sort="onSort"
                    />
                </div>
            </div>
        </div>

        <!-- Sin periodos -->
        <section
            v-if="!periods.length"
            class="mt-6 flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-16 text-center"
        >
            <CalendarX2
                class="size-9 text-muted-foreground"
                aria-hidden="true"
            />
            <h2 class="mt-3 text-base font-semibold text-foreground">
                Aún no hay periodos con radiografía
            </h2>
            <p class="mt-1 max-w-md text-sm text-muted-foreground">
                Las cifras de cada colaborador aparecen en cuanto se genera la
                radiografía de un periodo en Reportes mensuales.
            </p>
        </section>

        <!-- Usuario sin sucursal asignada -->
        <section
            v-else-if="noBranch"
            class="mt-6 flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-16 text-center"
        >
            <Lock class="size-9 text-muted-foreground" aria-hidden="true" />
            <h2 class="mt-3 text-base font-semibold text-foreground">
                Aún no tienes una sucursal asignada
            </h2>
            <p class="mt-1 max-w-md text-sm text-muted-foreground">
                {{
                    scope?.message ??
                    'Pide a un administrador que te asigne tu sucursal en Usuarios.'
                }}
            </p>
        </section>

        <template v-else>
            <!-- Contexto: qué se está viendo -->
            <div
                class="flex flex-wrap items-end justify-between gap-x-6 gap-y-1 pt-4 pb-3"
            >
                <div class="min-w-0">
                    <Transition
                        mode="out-in"
                        enter-active-class="transition duration-200 ease-out"
                        enter-from-class="opacity-0 translate-y-1"
                        leave-active-class="transition duration-100 ease-in"
                        leave-to-class="opacity-0"
                    >
                        <div :key="focusBranch ?? 'todas'">
                            <h2
                                class="flex items-center gap-2 text-lg font-semibold tracking-tight text-foreground"
                            >
                                <Lock
                                    v-if="lockedBranch"
                                    class="size-4 text-muted-foreground"
                                    aria-label="Solo tu sucursal"
                                />
                                {{
                                    focusBranch
                                        ? `Sucursal ${focusBranch}`
                                        : isGeneral
                                          ? 'Todas las sucursales'
                                          : scope?.label
                                }}
                            </h2>
                        </div>
                    </Transition>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        <template v-if="firstLoad"
                            >Cargando {{ currentPeriod?.name }}…</template
                        >
                        <template v-else>
                            {{ num(f.filtered.value.length) }} colaborador{{
                                f.filtered.value.length === 1 ? '' : 'es'
                            }}<template
                                v-if="showBranchStrip && !stripSelected"
                            >
                                en
                                {{ f.branchSummary.value.length }}
                                sucursales</template
                            >, {{ currentPeriod?.name }}
                        </template>
                    </p>
                </div>
                <p
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground"
                >
                    <span v-if="calculatedAt"
                        >Calculado el {{ calculatedAt }}</span
                    >
                    <span
                        v-if="peopleNote"
                        :class="peopleNote.warn ? 'text-warning' : ''"
                        >{{ peopleNote.text }}</span
                    >
                    <span
                        v-if="revalidating"
                        class="inline-flex items-center gap-1"
                    >
                        <span
                            class="size-1.5 animate-pulse rounded-full bg-current"
                            aria-hidden="true"
                        />
                        Actualizando
                    </span>
                </p>
            </div>

            <!-- Filtros activos -->
            <TransitionGroup
                v-if="activeChips.length"
                tag="div"
                class="-mt-1 mb-4 flex flex-wrap items-center gap-1.5"
                enter-active-class="transition duration-150 ease-out"
                enter-from-class="opacity-0 scale-95"
                leave-active-class="transition duration-100 ease-in absolute"
                leave-to-class="opacity-0 scale-95"
            >
                <button
                    v-for="c in activeChips"
                    :key="c.key"
                    type="button"
                    class="inline-flex items-center gap-1 rounded-md border border-border bg-card py-1 pr-1.5 pl-2.5 text-xs font-medium text-foreground transition-colors hover:border-foreground/30"
                    :title="`Quitar ${c.label}`"
                    @click="c.remove"
                >
                    {{ c.label }} <X class="size-3.5 text-muted-foreground" />
                </button>
                <button
                    key="__clear"
                    type="button"
                    class="px-1.5 text-xs font-medium text-muted-foreground hover:text-foreground"
                    @click="clearFilters"
                >
                    Quitar todo
                </button>
            </TransitionGroup>

            <!-- Error -->
            <div
                v-if="error"
                class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-danger-border bg-danger-soft px-4 py-3 text-sm text-danger"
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
                    class="rounded-md bg-danger px-3 py-1 text-xs font-semibold text-white hover:opacity-90"
                    @click="periodId && load(periodId)"
                >
                    Reintentar
                </button>
            </div>

            <!-- Periodo sin radiografía vigente -->
            <section
                v-if="notAvailable"
                class="flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-14 text-center"
            >
                <CalendarX2
                    class="size-9 text-muted-foreground"
                    aria-hidden="true"
                />
                <h2 class="mt-3 text-base font-semibold text-foreground">
                    Este periodo no tiene radiografía vigente
                </h2>
                <p class="mt-1 max-w-md text-sm text-muted-foreground">
                    {{ dataset?.message }}
                </p>
            </section>

            <!-- Periodo sin colaboradores con nómina -->
            <section
                v-else-if="emptyPeriod"
                class="flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-14 text-center"
            >
                <CalendarX2
                    class="size-9 text-muted-foreground"
                    aria-hidden="true"
                />
                <h2 class="mt-3 text-base font-semibold text-foreground">
                    {{ currentPeriod?.name }} todavía no tiene cifras por
                    colaborador
                </h2>
                <p class="mt-1 max-w-md text-sm text-muted-foreground">
                    Aparecen cuando el periodo tiene nómina e ingresos
                    cargados<template v-if="dataset?.hidden">
                        ({{ dataset.hidden }} colaboradores aún sin nómina
                        pagada)</template
                    >.
                </p>
                <button
                    v-if="previousPeriod"
                    type="button"
                    class="mt-4 inline-flex items-center gap-1.5 rounded-lg bg-foreground px-4 py-2 text-sm font-medium text-background transition hover:opacity-90 active:scale-[0.98]"
                    @click="periodId = previousPeriod.id"
                >
                    <ArrowLeft class="size-4" /> Ver {{ previousPeriod.name }}
                </button>
            </section>

            <div
                v-else
                :class="[
                    'flex flex-col gap-4 transition-opacity duration-300',
                    switching ? 'pointer-events-none opacity-50' : '',
                ]"
                :aria-busy="switching"
            >
                <!-- Vista global: elegir sucursal en una sola fila -->
                <BranchStrip
                    v-if="showBranchStrip && !firstLoad"
                    :key="`b-${shownPeriodKey}`"
                    :branches="f.branchSummary.value"
                    :selected="stripSelected"
                    :total-ebitda="branchTotals.ebitda"
                    :total-count="branchTotals.count"
                    @select="selectBranch"
                />

                <SummaryBand :totals="f.totals.value" :loading="firstLoad" />

                <!-- Colaboradores -->
                <section aria-labelledby="rt-col">
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h3
                            id="rt-col"
                            class="text-sm font-semibold text-foreground"
                        >
                            Colaboradores
                        </h3>
                        <p
                            v-if="dataset?.hidden"
                            class="text-xs text-muted-foreground"
                            :title="'Sin nómina pagada en el periodo, o sin ingresos y sin estar activos en People. No suman en los totales.'"
                        >
                            {{ dataset.hidden }} sin nómina en el periodo no se
                            muestran
                        </p>
                    </div>

                    <div
                        v-if="firstLoad"
                        class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
                    >
                        <div
                            v-for="i in 8"
                            :key="i"
                            class="rounded-xl border border-border bg-card p-4"
                        >
                            <div class="flex items-center gap-3">
                                <Skeleton class="size-10 rounded-full" />
                                <div class="flex-1 space-y-2">
                                    <Skeleton class="h-4 w-3/4" />
                                    <Skeleton class="h-3 w-1/2" />
                                </div>
                            </div>
                            <Skeleton class="mt-4 h-7 w-28" />
                            <Skeleton class="mt-3 h-1.5 w-full rounded-full" />
                            <div class="mt-3 grid grid-cols-2 gap-1.5">
                                <Skeleton
                                    v-for="j in 4"
                                    :key="j"
                                    class="h-11 rounded-lg"
                                />
                            </div>
                        </div>
                    </div>

                    <div
                        v-else-if="!f.filtered.value.length"
                        class="flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-12 text-center"
                    >
                        <SearchX
                            class="size-9 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <p class="mt-3 text-base font-semibold text-foreground">
                            Nadie coincide con esa búsqueda
                        </p>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Escribe menos letras o quita algún filtro.
                        </p>
                        <button
                            v-if="activeChips.length"
                            type="button"
                            class="mt-4 rounded-lg bg-foreground px-4 py-2 text-sm font-medium text-background transition hover:opacity-90 active:scale-[0.98]"
                            @click="clearFilters"
                        >
                            Quitar filtros
                        </button>
                    </div>

                    <template v-else>
                        <CollaboratorTable
                            v-if="view === 'table'"
                            :key="`t-${shownPeriodKey}`"
                            :rows="visible"
                            :tokens="f.tokens.value"
                            :sort-key="f.sortKey.value"
                            :sort-dir="f.sortDir.value"
                            :show-branch="!focusBranch"
                            @open="openRow"
                            @sort="f.setSort"
                        />
                        <TransitionGroup
                            v-else
                            :key="`c-${shownPeriodKey}`"
                            tag="div"
                            class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4"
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
                        <div ref="sentinel" class="h-1" aria-hidden="true" />
                        <p
                            v-if="limit < f.filtered.value.length"
                            class="py-2 text-center text-xs text-muted-foreground"
                        >
                            Cargando más colaboradores…
                        </p>
                    </template>
                </section>
            </div>
        </template>
    </div>

    <CollaboratorSheet
        v-model:open="sheetOpen"
        :row="selected"
        :period="currentPeriod"
        :position="selectedIndex + 1"
        :total="f.filtered.value.length"
        @step="stepRow"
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
