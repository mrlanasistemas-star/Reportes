<script setup lang="ts">
/**
 * Selector de periodo del flujo Histórico general (paso ①). Tarjetas de periodo con
 * nombre, rango, estatus (color + ícono) y barra de fuentes cargadas; pestañas Meses /
 * Automáticos, búsqueda y «Ver todos». Excluye las semanas base.
 * Props: `periods` (de ReportUploadController::index()) y `modelValue` (id seleccionado).
 * Emits: `update:modelValue` con el id elegido (v-model). No llama rutas.
 */
import {
    CalendarDays,
    ChevronDown,
    Layers,
    Search,
    TriangleAlert,
} from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import StatusBadge from './StatusBadge.vue';

/** Props: catálogo de periodos y id seleccionado (v-model). */
const props = defineProps<{ periods: any[]; modelValue: number | null }>();
/** `update:modelValue`: el usuario eligió otro periodo. */
const emit = defineEmits<{
    (event: 'update:modelValue', value: number): void;
}>();
/** Texto de búsqueda (por nombre, código o tipo). */
const query = ref('');

/** Periodo actualmente seleccionado o null. */
const selected = computed(
    () =>
        props.periods.find((period) => period.id === props.modelValue) ?? null,
);
/** Periodos elegibles: todos menos las semanas base (los archivos se suben al mes operativo). */
const nonWeeklyPeriods = computed(() =>
    props.periods.filter((p) => p.type !== 'weekly'),
);

/**
 * Nombre en español del tipo de periodo.
 * @param type Tipo (weekly, monthly, bimonthly, quarterly, semiannual, annual).
 * @returns Etiqueta legible; «Periodo» si es desconocido.
 */
const typeLabel = (type?: string) =>
    (
        ({
            weekly: 'Semana base',
            monthly: 'Mes operativo',
            bimonthly: 'Bimestre automático',
            quarterly: 'Trimestre automático',
            semiannual: 'Semestre automático',
            annual: 'Anual automático',
        }) as Record<string, string>
    )[type ?? ''] ?? 'Periodo';

/** Pestaña activa: meses operativos o periodos automáticos (abre en la del elegido). */
const tab = ref<'monthly' | 'derived'>(
    selected.value?.is_derived ? 'derived' : 'monthly',
);
/** «Ver todos» desplegado (si no, solo la primera fila de tarjetas). */
const expanded = ref(false);
/** Tarjetas visibles con la lista plegada (en móvil se desplazan en una fila). */
const COLLAPSED_COUNT = 4;

/** Fila de tarjetas (en móvil se desplaza): al montar deja visible el periodo elegido. */
const listRef = ref<HTMLElement | null>(null);
onMounted(() => {
    const list = listRef.value;
    const item = list?.querySelector<HTMLElement>('[aria-selected="true"]');

    if (list && item && list.scrollWidth > list.clientWidth) {
        list.scrollLeft = item.offsetLeft - 12;
    }
});

/** Pestañas del selector. */
const TABS = [
    {
        key: 'monthly' as const,
        label: 'Meses',
        icon: CalendarDays,
        help: 'Meses operativos: aquí se suben archivos y se generan reportes.',
    },
    {
        key: 'derived' as const,
        label: 'Automáticos',
        icon: Layers,
        help: 'Bimestre, trimestre, etc.: solo generan reportes con los meses que los componen.',
    },
];

/** Periodos de cada pestaña. */
const monthlyPeriods = computed(() =>
    nonWeeklyPeriods.value.filter((p) => !p.is_derived),
);
const derivedPeriods = computed(() =>
    nonWeeklyPeriods.value.filter((p) => p.is_derived),
);
const tabCount = (key: 'monthly' | 'derived') =>
    key === 'derived'
        ? derivedPeriods.value.length
        : monthlyPeriods.value.length;

/** Cambia de pestaña y vuelve a plegar la lista. */
const selectTab = (key: 'monthly' | 'derived') => {
    tab.value = key;
    expanded.value = false;
};

/** Hay búsqueda activa (muestra todas las coincidencias). */
const searching = computed(() => query.value.trim() !== '');

/** Periodos de la pestaña que coinciden con la búsqueda (hasta 24 con búsqueda). */
const matchingPeriods = computed(() => {
    const term = query.value.trim().toLowerCase();
    const base =
        tab.value === 'derived' ? derivedPeriods.value : monthlyPeriods.value;

    if (!term) {
        return base;
    }

    return base
        .filter((period) =>
            [period.label, period.code, typeLabel(period.type)]
                .join(' ')
                .toLowerCase()
                .includes(term),
        )
        .slice(0, 24);
});

/**
 * Tarjetas visibles: todas al buscar o con «Ver todos»; si no, la primera fila,
 * asegurando que el periodo elegido siempre esté a la vista.
 */
const visiblePeriods = computed(() => {
    const list = matchingPeriods.value;

    if (searching.value || expanded.value || list.length <= COLLAPSED_COUNT) {
        return list;
    }

    const head = list.slice(0, COLLAPSED_COUNT);
    const chosen = selected.value;

    if (chosen && !head.some((p) => p.id === chosen.id)) {
        const inList = list.find((p) => p.id === chosen.id);

        if (inList) {
            return [inList, ...head.slice(0, COLLAPSED_COUNT - 1)];
        }
    }

    return head;
});

/** Periodos que quedan ocultos con la lista plegada. */
const hiddenCount = computed(() =>
    searching.value
        ? 0
        : Math.max(0, matchingPeriods.value.length - COLLAPSED_COUNT),
);

const MONTHS = [
    'ene',
    'feb',
    'mar',
    'abr',
    'may',
    'jun',
    'jul',
    'ago',
    'sep',
    'oct',
    'nov',
    'dic',
];

/**
 * Fecha ISO (AAAA-MM-DD) en formato corto: «27 abr 2026».
 * @param iso Fecha del periodo.
 * @returns Fecha legible o el texto original si no es ISO.
 */
const shortDate = (iso?: string | null) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso ?? '');

    if (!match) {
        return iso ?? '';
    }

    return `${Number(match[3])} ${MONTHS[Number(match[2]) - 1]} ${match[1]}`;
};

/**
 * Nombre del periodo sin el rango entre paréntesis («Junio 2026»).
 * @param period Periodo.
 */
const periodName = (period: any): string =>
    String(period.label ?? '').replace(/\s*\(.*\)\s*$/, '') || period.code;

/**
 * Rango del periodo: el que trae la etiqueta entre paréntesis o, si no, las fechas.
 * @param period Periodo.
 */
const periodRange = (period: any): string =>
    /\(([^)]*)\)\s*$/.exec(String(period.label ?? ''))?.[1] ??
    `${shortDate(period.start_date)} – ${shortDate(period.end_date)}`;

/**
 * Avance de fuentes cargadas (0–1) para la barra de la tarjeta.
 * @param period Periodo.
 */
const sourcesRatio = (period: any): number => {
    const required = Number(period.required_sources_count ?? 0);

    if (required <= 0) {
        return 0;
    }

    return Math.min(1, Number(period.uploaded_sources_count ?? 0) / required);
};

/**
 * Estado de un periodo derivado: consolidado, listo para consolidar o esperando meses.
 * @param period Periodo derivado.
 * @returns Código de estado para StatusBadge.
 */
const automaticStatus = (period: any): string => {
    if (period.radiography_ready) {
        return 'consolidated';
    }

    if (period.can_generate_automatic) {
        return 'ready_to_consolidate';
    }

    return 'waiting';
};

/**
 * Código de estatus resumido de un periodo para StatusBadge (error, bloqueado por fuentes
 * faltantes, fuentes sin procesar, o completo; los derivados usan automaticStatus()).
 * @param period Periodo a evaluar.
 * @returns Código de estado.
 */
const status = (period: any): string => {
    if (period.is_derived) {
        return automaticStatus(period);
    }

    if (period.failed_count > 0) {
        return 'error';
    }

    if (period.missing_sources_count > 0) {
        return 'blocked';
    }

    if ((period.unprocessed_radiography_sources?.length ?? 0) > 0) {
        return 'running';
    }

    return 'completed';
};

/**
 * Texto del estatus resumido de un periodo (mismas reglas que status()).
 * @param period Periodo a evaluar.
 * @returns Etiqueta en español.
 */
const statusLabel = (period: any): string => {
    if (period.is_derived) {
        return (
            (
                {
                    consolidated: 'Consolidado',
                    ready_to_consolidate: 'Listo para consolidar',
                    waiting: 'Esperando meses',
                } as Record<string, string>
            )[automaticStatus(period)] ?? 'Automático'
        );
    }

    if (period.failed_count > 0) {
        return 'Con error';
    }

    if (period.missing_sources_count > 0) {
        return 'Incompleto';
    }

    // Fase 8.6: fuentes cargadas que aún no se leen — no es "procesando".
    if ((period.unprocessed_radiography_sources?.length ?? 0) > 0) {
        return 'Sin procesar';
    }

    return 'Completo';
};

/** Tono semántico por código de estatus (barra e ícono de la tarjeta). */
const TONE: Record<string, 'success' | 'warning' | 'danger' | 'info'> = {
    completed: 'success',
    consolidated: 'success',
    error: 'danger',
    blocked: 'warning',
    waiting: 'warning',
    running: 'info',
    ready_to_consolidate: 'info',
};
const tone = (period: any) => TONE[status(period)] ?? 'info';

/** Color de la barra de fuentes por tono. */
const BAR: Record<string, string> = {
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-danger',
    info: 'bg-info',
};
/** Color del ícono de la tarjeta por tono. */
const TILE: Record<string, string> = {
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    danger: 'bg-danger-soft text-danger',
    info: 'bg-info-soft text-info',
};
</script>

<template>
    <section class="app-section overflow-hidden">
        <!-- Barra: pestañas Meses / Automáticos + búsqueda -->
        <div
            class="flex flex-col gap-2.5 border-b border-border px-3 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:px-4"
        >
            <div
                class="flex gap-1 rounded-lg bg-muted p-1 sm:w-fit"
                role="tablist"
                aria-label="Tipo de periodo"
            >
                <Button
                    v-for="t in TABS"
                    :key="t.key"
                    type="button"
                    role="tab"
                    variant="ghost"
                    size="sm"
                    :aria-selected="tab === t.key"
                    :title="t.help"
                    class="flex-1 sm:flex-none"
                    :class="
                        tab === t.key
                            ? 'bg-card text-foreground shadow-soft-xs hover:bg-card'
                            : 'text-muted-foreground'
                    "
                    @click="selectTab(t.key)"
                >
                    <component :is="t.icon" aria-hidden="true" />
                    {{ t.label }}
                    <span class="text-xs text-muted-foreground tabular-nums">{{
                        tabCount(t.key)
                    }}</span>
                </Button>
            </div>
            <label class="relative block w-full sm:w-64">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    v-model="query"
                    type="search"
                    class="pl-9"
                    aria-label="Buscar periodo"
                    placeholder="Buscar periodo…"
                />
            </label>
        </div>

        <!-- Tarjetas de periodo -->
        <div
            v-if="visiblePeriods.length"
            ref="listRef"
            class="app-stagger scrollbar-none relative flex snap-x snap-mandatory scroll-px-3 gap-2.5 overflow-x-auto p-3 min-[520px]:grid min-[520px]:grid-cols-2 min-[520px]:overflow-visible sm:p-4 lg:grid-cols-4"
            role="listbox"
            aria-label="Periodos"
        >
            <button
                v-for="period in visiblePeriods"
                :key="period.id"
                type="button"
                role="option"
                :aria-selected="modelValue === period.id"
                class="app-card-interactive flex w-[78%] min-w-0 shrink-0 snap-start flex-col gap-3 rounded-xl border p-3.5 text-left outline-none focus-visible:ring-2 focus-visible:ring-ring min-[520px]:w-auto"
                :class="
                    modelValue === period.id
                        ? 'border-primary bg-selected ring-4 ring-primary/10'
                        : 'border-border bg-card hover:border-foreground/20'
                "
                @click="emit('update:modelValue', period.id)"
            >
                <div class="flex items-center gap-2.5">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg"
                        :class="
                            modelValue === period.id
                                ? 'bg-primary text-primary-foreground'
                                : TILE[tone(period)]
                        "
                        aria-hidden="true"
                    >
                        <Layers v-if="period.is_derived" class="size-[18px]" />
                        <CalendarDays v-else class="size-[18px]" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p
                            class="truncate text-sm font-semibold text-foreground"
                            :title="period.label"
                        >
                            {{ periodName(period) }}
                        </p>
                        <p
                            class="truncate text-xs text-muted-foreground tabular-nums"
                            :title="`${period.code} · ${typeLabel(period.type)} · ${period.start_date} → ${period.end_date}`"
                        >
                            {{ periodRange(period) }}
                        </p>
                    </div>
                </div>

                <!-- Estatus + fuentes cargadas -->
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between gap-2">
                        <StatusBadge
                            :status="status(period)"
                            :label="statusLabel(period)"
                        />
                        <span
                            class="text-xs text-muted-foreground tabular-nums"
                            :title="`${period.uploaded_sources_count} de ${period.required_sources_count} fuentes cargadas`"
                            ><span class="font-semibold text-foreground">{{
                                period.uploaded_sources_count
                            }}</span
                            >/{{ period.required_sources_count }} fuentes</span
                        >
                    </div>
                    <div
                        class="h-1.5 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        :aria-valuenow="period.uploaded_sources_count"
                        aria-valuemin="0"
                        :aria-valuemax="period.required_sources_count"
                        :aria-label="`Fuentes cargadas de ${periodName(period)}`"
                    >
                        <span
                            class="period-bar block h-full origin-left rounded-full"
                            :class="BAR[tone(period)]"
                            :style="{
                                transform: `scaleX(${sourcesRatio(period)})`,
                            }"
                        />
                    </div>
                </div>

                <span
                    v-if="(period.pending_critical_incidents_count ?? 0) > 0"
                    class="app-pill app-pill-danger w-fit"
                >
                    <TriangleAlert class="size-3" aria-hidden="true" />
                    {{ period.pending_critical_incidents_count }}
                    {{
                        period.pending_critical_incidents_count === 1
                            ? 'incidencia crítica'
                            : 'incidencias críticas'
                    }}
                </span>
            </button>
        </div>
        <p v-else class="px-5 py-8 text-center text-sm text-muted-foreground">
            {{
                searching
                    ? `Ningún periodo coincide con «${query}».`
                    : 'No hay periodos de este tipo.'
            }}
        </p>

        <!-- Ver todos / ver menos -->
        <div
            v-if="hiddenCount > 0"
            class="flex justify-center border-t border-border px-3 py-1.5"
        >
            <Button
                type="button"
                variant="ghost"
                size="sm"
                class="text-muted-foreground"
                :aria-expanded="expanded"
                @click="expanded = !expanded"
            >
                {{ expanded ? 'Ver menos' : `Ver todos (${hiddenCount} más)` }}
                <ChevronDown
                    class="period-chevron"
                    :class="expanded ? 'rotate-180' : ''"
                    aria-hidden="true"
                />
            </Button>
        </div>
    </section>
</template>

<style scoped>
/* La barra de fuentes se llena desde la izquierda al aparecer y al cambiar. */
.period-bar {
    transition: transform var(--duration-slow) var(--ease-out);
    animation: period-bar-in 520ms var(--ease-out) 140ms backwards;
}
@keyframes period-bar-in {
    from {
        transform: scaleX(0);
    }
}
.period-chevron {
    transition: transform var(--duration-fast) var(--ease-out);
}
</style>
