<script setup lang="ts">
/**
 * DateRangeCalendar — selector de rango propio (no el calendario genérico):
 * un clic marca el inicio, otro el fin, y el tramo se resalta. Arriba, atajos
 * por periodo de la empresa (P09, P10…) que llenan el rango con sus fechas.
 * Teclado: los días son botones (Tab/Enter) y ‹ › cambian de mes.
 *
 * v-model: { start, end } en formato YYYY-MM-DD.
 */
import { CalendarRange, ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import type { DateRange } from './types';

const props = defineProps<{
    /** Periodos de la empresa para los atajos (más reciente primero). */
    periods?: {
        id: number;
        label: string;
        start_date?: string | null;
        end_date?: string | null;
    }[];
}>();

const range = defineModel<DateRange>({ required: true });

const MONTHS = [
    'enero',
    'febrero',
    'marzo',
    'abril',
    'mayo',
    'junio',
    'julio',
    'agosto',
    'septiembre',
    'octubre',
    'noviembre',
    'diciembre',
];
const DAYS = ['L', 'M', 'M', 'J', 'V', 'S', 'D'];

const iso = (d: Date) =>
    `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const parse = (s: string) => {
    const [y, m, d] = s.split('-').map(Number);

    return new Date(y, m - 1, d);
};
const pretty = (s: string | null) => {
    if (!s) {
        return '—';
    }

    const d = parse(s);

    return `${d.getDate()} ${MONTHS[d.getMonth()].slice(0, 3)} ${d.getFullYear()}`;
};

/** Mes que se ve (primer día). */
const view = ref(
    (() => {
        const base = range.value.start ? parse(range.value.start) : new Date();

        return new Date(base.getFullYear(), base.getMonth(), 1);
    })(),
);
watch(
    () => range.value.start,
    (s) => {
        if (s) {
            const d = parse(s);
            view.value = new Date(d.getFullYear(), d.getMonth(), 1);
        }
    },
);

const title = computed(
    () => `${MONTHS[view.value.getMonth()]} ${view.value.getFullYear()}`,
);

/** Celdas del mes (semana inicia en lunes); null = hueco. */
const cells = computed(() => {
    const first = view.value;
    const offset = (first.getDay() + 6) % 7;
    const days = new Date(
        first.getFullYear(),
        first.getMonth() + 1,
        0,
    ).getDate();
    const out: (string | null)[] = Array(offset).fill(null);

    for (let d = 1; d <= days; d++) {
        out.push(iso(new Date(first.getFullYear(), first.getMonth(), d)));
    }

    return out;
});

const today = iso(new Date());
/** Día bajo el cursor mientras falta elegir el fin (vista previa del tramo). */
const hover = ref<string | null>(null);

function move(delta: number) {
    view.value = new Date(
        view.value.getFullYear(),
        view.value.getMonth() + delta,
        1,
    );
}

/** Primer clic = inicio; segundo = fin (si es antes del inicio, se invierte). */
function pickDay(day: string) {
    const { start, end } = range.value;

    if (!start || end) {
        range.value = { start: day, end: null };
    } else if (day < start) {
        range.value = { start: day, end: start };
    } else {
        range.value = { start, end: day };
    }
}

function state(day: string) {
    const { start, end } = range.value;
    const last =
        end ??
        (start && hover.value && hover.value > start ? hover.value : null);

    return {
        edge: day === start || day === end,
        inside: !!start && !!last && day > start && day < last,
        preview: !end && !!last && day > (start ?? '') && day <= last,
    };
}

const shortcuts = computed(() =>
    (props.periods ?? []).filter((p) => p.start_date && p.end_date).slice(0, 8),
);

function usePeriod(p: {
    start_date?: string | null;
    end_date?: string | null;
}) {
    range.value = { start: p.start_date ?? null, end: p.end_date ?? null };
}

/** El atajo coincide con el rango elegido. */
const isPeriod = (p: {
    start_date?: string | null;
    end_date?: string | null;
}) => p.start_date === range.value.start && p.end_date === range.value.end;

const days = computed(() => {
    if (!range.value.start || !range.value.end) {
        return null;
    }

    return (
        Math.round(
            (parse(range.value.end).getTime() -
                parse(range.value.start).getTime()) /
                86_400_000,
        ) + 1
    );
});
</script>

<template>
    <div class="space-y-3 rounded-xl border border-border bg-background p-3">
        <!-- Resumen del rango -->
        <div class="flex items-center gap-2 text-sm">
            <CalendarRange class="size-4 text-primary" aria-hidden="true" />
            <span
                class="rounded-md bg-muted px-2 py-0.5 font-medium tabular-nums"
                >{{ pretty(range.start) }}</span
            >
            <span class="text-muted-foreground">a</span>
            <span
                class="rounded-md bg-muted px-2 py-0.5 font-medium tabular-nums"
                >{{ pretty(range.end) }}</span
            >
            <span v-if="days" class="ml-auto text-xs text-muted-foreground"
                >{{ days }} días</span
            >
            <span v-else-if="range.start" class="ml-auto text-xs text-primary"
                >Elige el día final</span
            >
        </div>

        <!-- Atajos por periodo -->
        <div
            v-if="shortcuts.length"
            class="flex flex-wrap gap-1.5"
            aria-label="Llenar con un periodo"
        >
            <button
                v-for="p in shortcuts"
                :key="p.id"
                type="button"
                :class="[
                    'rounded-full border px-2.5 py-1 text-xs transition',
                    isPeriod(p)
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-border text-muted-foreground hover:border-primary/50 hover:text-foreground',
                ]"
                @click="usePeriod(p)"
            >
                {{ p.label.split(' (')[0] }}
            </button>
        </div>

        <!-- Mes -->
        <div class="flex items-center justify-between">
            <button
                type="button"
                class="rounded-md p-1.5 hover:bg-muted"
                aria-label="Mes anterior"
                @click="move(-1)"
            >
                <ChevronLeft class="size-4" aria-hidden="true" />
            </button>
            <span class="text-sm font-semibold capitalize" aria-live="polite">{{
                title
            }}</span>
            <button
                type="button"
                class="rounded-md p-1.5 hover:bg-muted"
                aria-label="Mes siguiente"
                @click="move(1)"
            >
                <ChevronRight class="size-4" aria-hidden="true" />
            </button>
        </div>

        <div
            class="grid grid-cols-7 gap-y-1 text-center"
            @mouseleave="hover = null"
        >
            <span
                v-for="(d, i) in DAYS"
                :key="i"
                class="pb-1 text-[11px] font-medium text-muted-foreground"
                >{{ d }}</span
            >
            <template v-for="(day, i) in cells" :key="i">
                <span v-if="!day" />
                <button
                    v-else
                    type="button"
                    :aria-label="pretty(day)"
                    :aria-pressed="state(day).edge"
                    :class="[
                        'relative h-9 text-sm tabular-nums transition',
                        state(day).inside || state(day).preview
                            ? 'bg-primary/12'
                            : '',
                        day === range.start && (range.end || hover)
                            ? 'rounded-l-full bg-primary/12'
                            : '',
                        day === range.end ? 'rounded-r-full bg-primary/12' : '',
                    ]"
                    @click="pickDay(day)"
                    @mouseenter="hover = day"
                >
                    <span
                        :class="[
                            'mx-auto flex size-9 items-center justify-center rounded-full',
                            state(day).edge
                                ? 'bg-primary font-semibold text-primary-foreground shadow-sm'
                                : 'hover:bg-muted',
                            day === today && !state(day).edge
                                ? 'ring-1 ring-primary/40'
                                : '',
                        ]"
                        >{{ Number(day.slice(8)) }}</span
                    >
                </button>
            </template>
        </div>
    </div>
</template>
