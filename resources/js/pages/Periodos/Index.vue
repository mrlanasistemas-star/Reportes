<script setup lang="ts">
/**
 * Pantalla «Periodos» (ruta `/periodos`).
 *
 * Administra el ciclo de periodos del sistema:
 * 1. Generar semanas base de un mes (POST `/periodos`).
 * 2. Agruparlas en un mes operativo (POST `/periodos` con `week_ids`).
 * 3. Consultar: línea de tiempo de meses operativos (avance de archivos, pendientes de
 *    cierre como chips, renombrar y eliminar), periodos agrupados automáticos en fichas
 *    (cerrar/reabrir) y semanas calendario por mes (sección colapsada por defecto).
 *
 * Diseño (30-nov-2026): sin encabezado grande (el título va en el breadcrumb). Arriba una
 * barra con búsqueda y las dos acciones de alta, que abren su formulario en un panel en
 * línea (no en un Dialog: las confirmaciones SweetAlert y los errores de validación se
 * quedan visibles y sin choques de capas).
 *
 * Siguiente mes (30-nov-2026): el botón principal «Crear siguiente mes (P01 2027)» abre un
 * flujo guiado (NextOperativeMonthPanel) que calcula el periodo que sigue al último mes
 * operativo —después de P13 viene P01 del año siguiente—, genera las semanas que falten con
 * «Generar semanas», preselecciona las 4 semanas seguidas y confirma con «Crear mes
 * operativo» (mismos endpoints y campos). Las dos altas manuales siguen para casos especiales.
 * Los avisos del backend (flash success/error) se muestran aquí: antes un rechazo del
 * servidor (p. ej. «ya existe P11 con archivos») no se veía en esta pantalla.
 *
 * Props: `periods` (todos los periodos) y `availableWeeks` (semanas libres para meses operativos).
 * La lógica de formularios y acciones vive en `usePeriodosIndex`; aquí solo hay formato y agrupación visual.
 */
import { Head, usePage } from '@inertiajs/vue3';

import {
    CalendarPlus,
    ChevronDown,
    CircleHelp,
    FolderOpen,
    Info,
    Plus,
    Search,
    Sparkles,
    X,
} from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import {
    errorDialog,
    toastNotice,
    warningDialog,
} from '@/components/feedback/ConfirmDialog';
import SelectField from '@/components/forms/SelectField.vue';
import InputError from '@/components/InputError.vue';
import AutoPeriodsList from '@/components/periodos/AutoPeriodsList.vue';
import CalendarWeeksList from '@/components/periodos/CalendarWeeksList.vue';
import {
    overlappingFreeWeeks,
    planNextOperativeMonth,
} from '@/components/periodos/nextOperativeMonth';
import type { NextOperativeMonthPlan } from '@/components/periodos/nextOperativeMonth';
import NextOperativeMonthPanel from '@/components/periodos/NextOperativeMonthPanel.vue';
import OperativeMonthsList from '@/components/periodos/OperativeMonthsList.vue';
import {
    formatCompactRange,
    formatDayMonth,
    getOperativeCode,
    getShortName,
    monthNames,
} from '@/components/periodos/periodFormat';
import type {
    AvailableWeek,
    PeriodRow,
} from '@/components/periodos/periodFormat';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { usePeriodosIndex } from '@/composables/usePeriodosIndex';
import { index as periodosIndex } from '@/routes/periodos';

// Acceso a «Revisar gastos» (Carga de archivos) — solo UX; el backend vuelve a validar.
/** `true` si el usuario tiene el módulo «carga» (muestra el enlace a Revisar gastos). */
const canReviewExpenses = computed(() =>
    ((usePage().props as any).auth?.modules ?? []).includes('carga'),
);

/** Props: periodos existentes y semanas base disponibles (ambas listas vacías por defecto). */
const props = withDefaults(
    defineProps<{
        periods: PeriodRow[];
        availableWeeks?: AvailableWeek[];
    }>(),
    {
        periods: () => [],
        availableWeeks: () => [],
    },
);

// Mismo patrón que resources/js/pages/settings/Profile.vue (evita el error de tipos
// del overload de h() al envolver AppLayout manualmente con breadcrumbs).
defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Periodos',
                href: periodosIndex(),
            },
        ],
    },
});

/** Estado y acciones de la pantalla (ver `usePeriodosIndex`). */
const {
    filters,
    form,
    monthlyForm,
    filteredPeriods,
    createLabel,
    submitCreate,
    submitConfigureMonth,
    togglePeriod,
    destroyMonthly,
    renamePeriod,
} = usePeriodosIndex(props);

// El alta manual solo permite semanas base; los demás tipos se generan solos.
form.type = 'weekly';

// Opciones del mes base (mismos value/label que las <option> originales). El tipo de
// periodo ya no se muestra: solo existía «Semanal (base)» y `form.type` sigue en 'weekly'.
const monthSelectOptions = monthNames
    .map((label, value) => ({ value: String(value), label }))
    .filter((option) => option.value !== '0');

/**
 * Opciones del mes operativo: calendario MR LANA de 13 periodos (P01–P13) por año.
 * El número coincide con el mes que más abarca (P04 = abril … P12 = diciembre) y P13
 * (7-dic → 3-ene) no tiene mes propio. Los periodos que ya existen en el año elegido se
 * muestran ocupados con su nombre: elegirlos de nuevo reasignaría sus semanas.
 */
const operativePeriodOptions = computed(() => {
    const year = Number(monthlyForm.year);
    const taken = new Map<number, string>();

    for (const p of props.periods) {
        if (p.type === 'monthly' && Number(p.year) === year && p.month) {
            taken.set(Number(p.month), p.label);
        }
    }

    return Array.from({ length: 13 }, (_, i) => {
        const n = i + 1;
        const code = `P${String(n).padStart(2, '0')}`;
        const hint = n <= 12 ? monthNames[n] : 'dic–ene';
        const existing = taken.get(n);

        return {
            value: String(n),
            label: existing
                ? `${code} · ya existe (${getShortName(existing)})`
                : `${code} · ${hint}`,
            disabled: Boolean(existing),
        };
    });
});

/**
 * Indica si una semana empieza en un mes y termina en otro.
 *
 * @param week Semana con fechas ISO.
 * @returns `true` si cruza el cambio de mes.
 */
function weekCrossesMonth(week: {
    start_date?: string;
    end_date?: string;
}): boolean {
    if (!week.start_date || !week.end_date) {
        return false;
    }

    return week.start_date.substring(5, 7) !== week.end_date.substring(5, 7);
}

/**
 * Indica si la semana inicia en un mes anterior al mes seleccionado (semana sobrante).
 *
 * @param week          Semana con fecha de inicio ISO.
 * @param selectedMonth Mes operativo elegido (1–12).
 * @returns `true` si viene de un mes anterior.
 */
function weekFromPreviousMonth(
    week: { start_date?: string },
    selectedMonth: number,
): boolean {
    if (!week.start_date) {
        return false;
    }

    return parseInt(week.start_date.substring(5, 7)) < selectedMonth;
}

/** Siguiente mes operativo lógico (P13 → P01 del año siguiente) y qué falta para crearlo. */
const nextPlan = computed(() =>
    planNextOperativeMonth(props.periods, props.availableWeeks ?? []),
);

/**
 * Semanas libres que se cruzan por fechas con otro mes operativo (p. ej. la semana
 * parcial del 1 de enero, que ya está dentro de la última semana de P13).
 */
const overlapping = computed(() =>
    overlappingFreeWeeks(props.periods, props.availableWeeks ?? []),
);

/**
 * Semanas libres para el alta manual: las del año elegido y, además, las de diciembre
 * del año anterior (un P01 puede empezar a fines de diciembre: antes no aparecían).
 * Ordenadas por fecha. Vacío hasta elegir año y periodo.
 */
const manualWeeks = computed(() => {
    const year = Number(monthlyForm.year);

    if (!year || !Number(monthlyForm.month)) {
        return [];
    }

    return [...(props.availableWeeks ?? [])]
        .filter(
            (w) => w.year === year || (w.year === year - 1 && w.month === 12),
        )
        .sort((a, b) => (a.start_date ?? '').localeCompare(b.start_date ?? ''));
});

/** Semanas libres que sí se pueden elegir (sin las que se cruzan con otro mes). */
const usableFreeWeeks = computed(
    () =>
        (props.availableWeeks ?? []).filter((w) => !overlapping.value.has(w.id))
            .length,
);

/** Semanas marcadas en el formulario mensual, ordenadas por fecha de inicio. */
const selectedWeeksDetail = computed(() => {
    const ids = new Set(monthlyForm.week_ids);

    return manualWeeks.value
        .filter((w) => ids.has(w.id))
        .sort((a, b) => (a.start_date ?? '').localeCompare(b.start_date ?? ''));
});

/** Resumen de la selección (primera/última semana, rango y cantidad) o `null` si no hay selección. */
const selectedWeeksSummary = computed(() => {
    const weeks = selectedWeeksDetail.value;

    if (!weeks.length) {
        return null;
    }

    const first = weeks[0];
    const last = weeks[weeks.length - 1];

    return {
        firstSequence: first.sequence,
        lastSequence: last.sequence,
        startDate: first.start_date,
        endDate: last.end_date,
        count: weeks.length,
    };
});

/** `true` si entre las semanas marcadas hay un salto (el inicio de una no es el día siguiente al fin de la anterior). */
const hasNonConsecutiveWeeks = computed(() => {
    const weeks = selectedWeeksDetail.value;

    if (weeks.length < 2) {
        return false;
    }

    for (let i = 1; i < weeks.length; i++) {
        const prevEnd = weeks[i - 1].end_date;
        const currStart = weeks[i].start_date;

        if (!prevEnd || !currStart) {
            continue;
        }

        // Todo en UTC (parseo, suma y formato): mezclar medianoche local con
        // toISOString() (UTC) corre la fecha un día según la zona horaria.
        const expected = new Date(`${String(prevEnd).slice(0, 10)}T00:00:00Z`);
        expected.setUTCDate(expected.getUTCDate() + 1);
        const expectedStr = expected.toISOString().split('T')[0];

        if (expectedStr !== String(currStart).slice(0, 10)) {
            return true;
        }
    }

    return false;
});

/**
 * Título del mes de un periodo («Mes Año»); si no hay mes usa la fecha de inicio.
 *
 * @param period Periodo con mes, año y fecha de inicio.
 * @returns Título del mes.
 */
function getMonthTitle(period: {
    month: number | null;
    year: number;
    start_date?: string | null;
}) {
    if (period.month && monthNames[period.month]) {
        return `${monthNames[period.month]} ${period.year}`;
    }

    if (period.start_date) {
        const parsed = new Date(`${period.start_date}T00:00:00`);

        if (!Number.isNaN(parsed.getTime())) {
            return new Intl.DateTimeFormat('es-MX', {
                month: 'long',
                year: 'numeric',
            }).format(parsed);
        }
    }

    return `Periodo ${period.year}`;
}

/**
 * Nombre visible del grupo según el tipo de periodo agregado.
 *
 * @param period Periodo con `type`.
 * @returns «Bimestres», «Trimestres», «Semestres», «Anual» o «Periodo».
 */
function getFriendlyType(period: { type?: string | null }) {
    switch (period.type) {
        case 'bimonthly':
            return 'Bimestres';
        case 'quarterly':
            return 'Trimestres';
        case 'semiannual':
            return 'Semestres';
        case 'annual':
            return 'Anual';
        default:
            return 'Periodo';
    }
}

/** Semanas base del listado filtrado. */
const weeklyPeriods = computed(() =>
    filteredPeriods.value.filter((period) => period.type === 'weekly'),
);

/** Meses operativos del listado filtrado. */
const monthlyPeriods = computed(() =>
    filteredPeriods.value.filter((period) => period.type === 'monthly'),
);

/** Periodos agregados automáticos (ni semanales ni mensuales) del listado filtrado. */
const nonWeeklyPeriods = computed(() =>
    filteredPeriods.value.filter(
        (period) => period.type !== 'weekly' && period.type !== 'monthly',
    ),
);

/**
 * Semanas agrupadas por mes calendario, con conteos de abiertas/cerradas/bloqueadas y
 * ordenadas por secuencia (y fecha de inicio como desempate).
 */
const groupedWeeklyPeriods = computed(() => {
    const groups = weeklyPeriods.value.reduce<
        Array<{
            key: string;
            title: string;
            periods: typeof weeklyPeriods.value;
            openCount: number;
            closedCount: number;
            blockedCount: number;
        }>
    >((acc, period) => {
        const title = getMonthTitle(period);
        const key = `${period.year}-${period.month ?? 0}-${title}`;

        let group = acc.find((item) => item.key === key);

        if (!group) {
            group = {
                key,
                title,
                periods: [],
                openCount: 0,
                closedCount: 0,
                blockedCount: 0,
            };
            acc.push(group);
        }

        group.periods.push(period);

        if (period.is_closed) {
            group.closedCount += 1;
        } else {
            group.openCount += 1;
        }

        if (!period.is_closed && period.can_close === false) {
            group.blockedCount += 1;
        }

        return acc;
    }, []);

    return groups.map((group) => ({
        ...group,
        periods: [...group.periods].sort((a, b) => {
            const aSequence = a.sequence ?? 0;
            const bSequence = b.sequence ?? 0;

            if (aSequence !== bSequence) {
                return aSequence - bSequence;
            }

            return (a.start_date ?? '').localeCompare(b.start_date ?? '');
        }),
    }));
});

/**
 * Periodos automáticos agrupados por tipo (bimestre → trimestre → semestre → anual),
 * cada grupo ordenado por año descendente y secuencia ascendente.
 */
const groupedOtherPeriods = computed(() => {
    const orderMap: Record<string, number> = {
        bimonthly: 1,
        quarterly: 2,
        semiannual: 3,
        annual: 4,
    };

    const groups = nonWeeklyPeriods.value.reduce<
        Array<{
            key: string;
            type: string;
            title: string;
            periods: typeof nonWeeklyPeriods.value;
        }>
    >((acc, period) => {
        const type = period.type ?? 'other';
        let group = acc.find((item) => item.type === type);

        if (!group) {
            group = {
                key: type,
                type,
                title: getFriendlyType(period),
                periods: [],
            };
            acc.push(group);
        }

        group.periods.push(period);

        return acc;
    }, []);

    return groups
        .map((group) => ({
            ...group,
            periods: [...group.periods].sort((a, b) => {
                if (a.year !== b.year) {
                    return b.year - a.year;
                }

                const aSequence = a.sequence ?? 0;
                const bSequence = b.sequence ?? 0;

                return aSequence - bSequence;
            }),
        }))
        .sort((a, b) => (orderMap[a.type] ?? 99) - (orderMap[b.type] ?? 99));
});
/** Pasos del ciclo, para la ayuda «?» de la barra. */
const helpSteps = [
    'Genera las semanas del mes.',
    'Agrúpalas en un mes operativo (P01–P13).',
    'Carga sus archivos en «Carga de archivos».',
];

/** Panel de alta abierto bajo la barra: siguiente mes (guiado), generar semanas, mes manual o ninguno. */
const activePanel = ref<'next' | 'weeks' | 'month' | null>(null);

/**
 * Abre el panel pedido o lo cierra si ya estaba abierto. «Generar semanas» llega con el
 * mes que hace falta para el siguiente periodo (si no hay nada escrito).
 *
 * @param panel Panel a alternar.
 */
function togglePanel(panel: 'next' | 'weeks' | 'month') {
    activePanel.value = activePanel.value === panel ? null : panel;

    if (activePanel.value === 'weeks') {
        prefillWeeksForm();
    }
}

/** Sugiere en «Generar semanas» el mes calendario que falta (o el año del alta manual). */
function prefillWeeksForm() {
    if (form.year && form.month) {
        return;
    }

    const missing = nextPlan.value.monthsToGenerate[0];
    const manualYear = Number(monthlyForm.year);

    if (missing && (!manualYear || manualYear === missing.year)) {
        form.year = missing.year;
        form.month = String(missing.month);
    } else if (manualYear) {
        form.year = manualYear;
    }
}

/** Abre «Generar semanas» desde el aviso «No hay semanas libres». */
function openWeeksPanel() {
    activePanel.value = 'weeks';
    prefillWeeksForm();
}

/**
 * Pasa del flujo guiado al alta manual con el año y el periodo ya elegidos (y las
 * semanas preseleccionadas si ya estaban listas).
 */
function openManualFromNext() {
    if (nextPlan.value.status !== 'no-base') {
        useSuggestedPeriod();
    }

    activePanel.value = 'month';
}

/** En el alta manual: usa el siguiente periodo sugerido (año + número + semanas si están listas). */
function useSuggestedPeriod() {
    monthlyForm.clearErrors();
    monthlyForm.year = nextPlan.value.year;
    monthlyForm.month = String(nextPlan.value.month);
    monthlyForm.week_ids = [...nextPlan.value.weekIds];
}

/** Muestra la sugerencia en el alta manual si el usuario no está ya en ese periodo. */
const showSuggestion = computed(
    () =>
        nextPlan.value.status !== 'no-base' &&
        (Number(monthlyForm.year) !== nextPlan.value.year ||
            Number(monthlyForm.month) !== nextPlan.value.month),
);

/**
 * Último paso del flujo guiado: llena el formulario del mes operativo y usa la misma
 * acción «Crear mes operativo» (confirmación SweetAlert + POST `/periodos`).
 *
 * @param plan Plan listo (`status: 'ready'`).
 */
function createNextMonth(plan: NextOperativeMonthPlan) {
    if (plan.status !== 'ready') {
        return;
    }

    useSuggestedPeriod();
    void submitConfigureMonth();
}

/** Mensajes que comparte el backend en cada respuesta (HandleInertiaRequests). */
type Flash = {
    success?: string | null;
    warning?: string | null;
    error?: string | null;
};

const page = usePage();

// Muestra el resultado de las acciones: antes un rechazo del servidor (p. ej. «ya existe
// P11 con archivos cargados») no aparecía en esta pantalla y parecía que no pasaba nada.
watch(
    () => (page.props as { flash?: Flash }).flash,
    (flash) => {
        if (flash?.error) {
            void errorDialog({
                title: 'No se pudo completar',
                text: flash.error,
            });
        } else if (flash?.warning) {
            void warningDialog({ title: 'Atención', text: flash.warning });
        } else if (flash?.success) {
            void toastNotice('success', flash.success, {
                timer: 3500,
                // Sin velo: el aviso no debe oscurecer la pantalla.
                backdrop: false,
            });
        }
    },
    { deep: true },
);

// Al guardar con éxito, el panel se cierra solo (el formulario ya se limpió en el composable).
watch(
    () => form.recentlySuccessful || monthlyForm.recentlySuccessful,
    (ok) => {
        if (ok) {
            activePanel.value = null;
        }
    },
);

/** Semanas calendario visibles: colapsadas por defecto, abiertas al buscar. */
const weeksOpen = ref(false);
const showWeeks = computed(
    () => weeksOpen.value || filters.value.query.trim() !== '',
);

/** Meses operativos de todo el sistema (sin filtro de búsqueda) para los contadores. */
const allMonthly = computed(() =>
    props.periods.filter((p) => p.type === 'monthly'),
);

/** Meses operativos abiertos con pendientes que impiden cerrarlos. */
const reviewCount = computed(
    () =>
        allMonthly.value.filter((p) => !p.is_closed && p.can_close === false)
            .length,
);

/** Periodos agrupados automáticos (bimestres, trimestres…) de todo el sistema. */
const autoCount = computed(
    () =>
        props.periods.filter((p) => p.type !== 'weekly' && p.type !== 'monthly')
            .length,
);

/** Nombre de mes operativo (visible y del sistema) → código P, para los chips de agrupados. */
const codeByLabel = computed(() => {
    const map: Record<string, string> = {};

    for (const p of allMonthly.value) {
        const code = getOperativeCode(p.month);

        if (!code) {
            continue;
        }

        map[p.label] = code;

        if (p.system_label) {
            map[p.system_label] = code;
        }
    }

    return map;
});

/** Semana base → código del mes operativo que la contiene (para el calendario de semanas). */
const assignedCode = computed(() => {
    const map: Record<number, string> = {};

    for (const p of allMonthly.value) {
        const code = getOperativeCode(p.month) || p.label;

        for (const w of p.component_weeks ?? []) {
            map[w.id] = code;
        }
    }

    return map;
});
</script>

<template>
    <Head title="Periodos" />

    <div class="app-stagger space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <!-- Barra: búsqueda, ayuda y las dos altas (abren su panel debajo) -->
        <div class="space-y-3">
            <AppToolbar label="Buscar y crear periodos">
                <div class="flex w-full items-center gap-1 sm:w-auto">
                    <div class="relative min-w-0 flex-1 sm:w-72 sm:flex-none">
                        <Search
                            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <Input
                            v-model="filters.query"
                            type="search"
                            class="pl-9"
                            aria-label="Buscar periodo"
                            placeholder="Buscar periodo…"
                        />
                    </div>

                    <Popover>
                        <PopoverTrigger as-child>
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="text-muted-foreground"
                                aria-label="¿Cómo funcionan los periodos?"
                            >
                                <CircleHelp aria-hidden="true" />
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent
                            align="start"
                            class="w-80 max-w-[calc(100vw-2rem)] text-sm"
                        >
                            <p class="font-semibold text-foreground">
                                Cómo funcionan
                            </p>
                            <ol class="mt-2 space-y-1.5">
                                <li
                                    v-for="(step, i) in helpSteps"
                                    :key="step"
                                    class="flex gap-2"
                                >
                                    <span
                                        class="grid size-5 shrink-0 place-items-center rounded-sm bg-selected text-xs font-semibold text-primary tabular-nums"
                                        >{{ i + 1 }}</span
                                    >
                                    <span class="text-foreground">{{
                                        step
                                    }}</span>
                                </li>
                            </ol>
                            <p class="mt-3 text-xs text-muted-foreground">
                                Bimestres, trimestres y semestres se arman
                                solos. Eliminar un mes no borra sus semanas:
                                vuelven a quedar libres.
                            </p>
                        </PopoverContent>
                    </Popover>
                </div>

                <div
                    class="grid w-full grid-cols-2 gap-2 sm:ml-auto sm:flex sm:w-auto"
                >
                    <Button
                        v-if="nextPlan.status !== 'no-base'"
                        data-test="next-month-open"
                        class="col-span-2 sm:order-last"
                        :aria-expanded="activePanel === 'next'"
                        aria-controls="periodos-panel"
                        @click="togglePanel('next')"
                    >
                        <Sparkles aria-hidden="true" />
                        Crear siguiente mes ({{ nextPlan.title }})
                    </Button>
                    <Button
                        data-tour="periodos-generate"
                        class="min-w-0"
                        :variant="activePanel === 'weeks' ? 'soft' : 'outline'"
                        :aria-expanded="activePanel === 'weeks'"
                        aria-controls="periodos-panel"
                        @click="togglePanel('weeks')"
                    >
                        <CalendarPlus aria-hidden="true" />
                        <span class="sm:hidden">Semanas</span>
                        <span class="hidden sm:inline">Generar semanas</span>
                    </Button>
                    <Button
                        data-tour="periodos-monthly"
                        class="min-w-0"
                        :variant="
                            activePanel === 'month'
                                ? 'soft'
                                : nextPlan.status === 'no-base'
                                  ? 'default'
                                  : 'outline'
                        "
                        :aria-expanded="activePanel === 'month'"
                        aria-controls="periodos-panel"
                        @click="togglePanel('month')"
                    >
                        <Plus aria-hidden="true" />
                        <span class="sm:hidden">Mes a mano</span>
                        <span class="hidden sm:inline"
                            >Crear mes operativo</span
                        >
                    </Button>
                </div>
            </AppToolbar>

            <!-- Panel de alta (en línea, no modal) -->
            <Transition
                mode="out-in"
                enter-active-class="transition-[opacity,transform] duration-200 ease-out motion-reduce:transition-none"
                enter-from-class="opacity-0 -translate-y-1.5 scale-[0.99]"
                leave-active-class="transition-[opacity,transform] duration-150 ease-out motion-reduce:transition-none"
                leave-to-class="opacity-0 -translate-y-1"
            >
                <!-- Siguiente mes (flujo guiado) -->
                <NextOperativeMonthPanel
                    v-if="activePanel === 'next'"
                    key="next"
                    :plan="nextPlan"
                    :creating="monthlyForm.processing"
                    @create="createNextMonth"
                    @manual="openManualFromNext"
                    @close="activePanel = null"
                />

                <!-- Generar semanas del mes -->
                <section
                    v-else-if="activePanel === 'weeks'"
                    id="periodos-panel"
                    key="weeks"
                    class="origin-top rounded-xl border border-border bg-card p-4 shadow-soft-xs sm:p-5"
                    aria-labelledby="periodos-panel-weeks"
                >
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div>
                            <h2
                                id="periodos-panel-weeks"
                                class="app-section-title"
                            >
                                Generar semanas
                            </h2>
                            <p class="text-xs text-muted-foreground">
                                Bimestres, trimestres y semestres se recalculan
                                solos.
                            </p>
                        </div>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="-mt-1 -mr-1 size-7 text-muted-foreground"
                            aria-label="Cerrar panel"
                            @click="activePanel = null"
                        >
                            <X aria-hidden="true" />
                        </Button>
                    </div>

                    <form
                        class="grid gap-4 sm:grid-cols-[8rem_minmax(0,14rem)_auto] sm:justify-start"
                        @submit.prevent="submitCreate"
                    >
                        <div class="space-y-1.5">
                            <Label
                                for="periodos-year"
                                class="text-[13px] font-medium"
                                >Año</Label
                            >
                            <Input
                                id="periodos-year"
                                v-model="form.year"
                                type="number"
                                min="2020"
                                max="2100"
                                placeholder="2026"
                            />
                        </div>

                        <div class="space-y-1.5">
                            <Label
                                for="periodos-month"
                                class="text-[13px] font-medium"
                                >Mes</Label
                            >
                            <SelectField
                                id="periodos-month"
                                v-model="form.month"
                                :options="monthSelectOptions"
                                placeholder="Selecciona un mes"
                            />
                        </div>

                        <div class="space-y-1.5">
                            <!-- Alinea el botón con los campos (misma altura que sus etiquetas) -->
                            <Label
                                class="invisible hidden text-[13px] font-medium sm:block"
                                aria-hidden="true"
                                >&nbsp;</Label
                            >
                            <Button
                                type="submit"
                                :disabled="form.processing"
                                class="w-full sm:w-auto"
                            >
                                <CalendarPlus aria-hidden="true" />
                                {{
                                    form.processing
                                        ? 'Generando…'
                                        : 'Generar semanas'
                                }}
                            </Button>
                        </div>

                        <div
                            v-if="
                                createLabel ||
                                form.errors.type ||
                                form.errors.year ||
                                form.errors.month
                            "
                            class="space-y-1 sm:col-span-3"
                        >
                            <InputError :message="form.errors.type" />
                            <InputError :message="form.errors.year" />
                            <InputError :message="form.errors.month" />
                            <p
                                v-if="createLabel"
                                class="text-xs text-muted-foreground"
                            >
                                Se crearán:
                                <span class="font-medium text-foreground">{{
                                    createLabel
                                }}</span>
                            </p>
                        </div>
                    </form>
                </section>

                <!-- Crear mes operativo -->
                <section
                    v-else-if="activePanel === 'month'"
                    id="periodos-panel"
                    key="month"
                    class="origin-top rounded-xl border border-border bg-card p-4 shadow-soft-xs sm:p-5"
                    aria-labelledby="periodos-panel-month"
                >
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div>
                            <h2
                                id="periodos-panel-month"
                                class="app-section-title"
                            >
                                Crear mes operativo
                            </h2>
                            <p class="text-xs text-muted-foreground">
                                Elige el periodo y sus 3 a 5 semanas seguidas.
                            </p>
                        </div>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="-mt-1 -mr-1 size-7 text-muted-foreground"
                            aria-label="Cerrar panel"
                            @click="activePanel = null"
                        >
                            <X aria-hidden="true" />
                        </Button>
                    </div>

                    <form
                        class="space-y-4"
                        @submit.prevent="submitConfigureMonth"
                    >
                        <div
                            class="grid gap-4 sm:grid-cols-[8rem_minmax(0,18rem)]"
                        >
                            <div class="space-y-1.5">
                                <Label
                                    for="periodos-monthly-year"
                                    class="text-[13px] font-medium"
                                    >Año</Label
                                >
                                <Input
                                    id="periodos-monthly-year"
                                    v-model="monthlyForm.year"
                                    type="number"
                                    min="2020"
                                    max="2100"
                                    placeholder="2026"
                                />
                                <InputError
                                    :message="monthlyForm.errors.year"
                                />
                            </div>

                            <div class="space-y-1.5">
                                <Label
                                    for="periodos-monthly-month"
                                    class="text-[13px] font-medium"
                                    >Periodo operativo</Label
                                >
                                <SelectField
                                    id="periodos-monthly-month"
                                    v-model="monthlyForm.month"
                                    :options="operativePeriodOptions"
                                    placeholder="Selecciona P01 a P13"
                                />
                                <InputError
                                    :message="monthlyForm.errors.month"
                                />
                            </div>
                        </div>

                        <!-- Sugerencia: el siguiente periodo lógico (P13 → P01 del año siguiente) -->
                        <p
                            v-if="showSuggestion"
                            class="-mt-1 flex flex-wrap items-center gap-x-1.5 text-xs text-muted-foreground"
                        >
                            <Sparkles
                                class="size-3.5 text-primary"
                                aria-hidden="true"
                            />
                            El siguiente es
                            <span class="font-medium text-foreground">{{
                                nextPlan.title
                            }}</span>
                            <template v-if="nextPlan.previous?.month === 13"
                                >(después de P13 sigue P01 del año
                                nuevo).</template
                            >
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                class="h-auto p-0 text-xs"
                                data-test="use-suggested"
                                @click="useSuggestedPeriod"
                            >
                                Usar {{ nextPlan.title }}
                            </Button>
                        </p>

                        <fieldset
                            v-if="monthlyForm.year && monthlyForm.month"
                            class="space-y-2.5"
                        >
                            <legend
                                class="mb-2 text-[13px] font-medium text-foreground"
                            >
                                Semanas libres de {{ monthlyForm.year }}
                            </legend>

                            <ul
                                v-if="manualWeeks.length"
                                class="app-stagger grid max-h-72 gap-1.5 overflow-y-auto p-0.5 sm:grid-cols-2 lg:grid-cols-3"
                            >
                                <li v-for="week in manualWeeks" :key="week.id">
                                    <label
                                        class="flex items-center gap-2.5 rounded-lg border px-3 py-2 transition-colors duration-150 has-focus-visible:ring-[3px] has-focus-visible:ring-ring/25"
                                        :class="
                                            overlapping.has(week.id)
                                                ? 'cursor-not-allowed border-dashed border-border opacity-60'
                                                : monthlyForm.week_ids.includes(
                                                        week.id,
                                                    )
                                                  ? 'cursor-pointer border-primary/40 bg-selected'
                                                  : 'cursor-pointer border-border hover:bg-hover'
                                        "
                                        :title="
                                            overlapping.has(week.id)
                                                ? `Estos días ya están en ${overlapping.get(week.id)}`
                                                : undefined
                                        "
                                    >
                                        <input
                                            v-model="monthlyForm.week_ids"
                                            type="checkbox"
                                            :value="week.id"
                                            :disabled="
                                                overlapping.has(week.id) &&
                                                !monthlyForm.week_ids.includes(
                                                    week.id,
                                                )
                                            "
                                            class="size-4 shrink-0 rounded-sm accent-primary focus-visible:outline-none"
                                        />
                                        <span class="min-w-0 flex-1">
                                            <span
                                                class="block text-sm font-medium text-foreground"
                                                >Semana
                                                {{ week.sequence }}</span
                                            >
                                            <span
                                                class="block text-xs text-muted-foreground tabular-nums"
                                            >
                                                {{
                                                    formatDayMonth(
                                                        week.start_date,
                                                    )
                                                }}
                                                –
                                                {{
                                                    formatDayMonth(
                                                        week.end_date,
                                                    )
                                                }}
                                            </span>
                                        </span>
                                        <Badge
                                            v-if="overlapping.has(week.id)"
                                            variant="muted"
                                        >
                                            Ya en
                                            {{ overlapping.get(week.id) }}
                                        </Badge>
                                        <Badge
                                            v-else-if="weekCrossesMonth(week)"
                                            variant="info"
                                        >
                                            Cruza mes
                                        </Badge>
                                        <Badge
                                            v-else-if="
                                                weekFromPreviousMonth(
                                                    week,
                                                    Number(monthlyForm.month),
                                                )
                                            "
                                            variant="warning"
                                        >
                                            Mes anterior
                                        </Badge>
                                    </label>
                                </li>
                            </ul>

                            <div
                                v-else
                                class="app-banner app-banner-warning py-2.5 text-xs"
                            >
                                <Info aria-hidden="true" />
                                <p class="flex-1">
                                    No hay semanas libres en
                                    {{ monthlyForm.year }}.
                                    <Button
                                        type="button"
                                        variant="link"
                                        size="sm"
                                        class="h-auto p-0 text-xs"
                                        @click="openWeeksPanel"
                                    >
                                        Generar semanas
                                    </Button>
                                </p>
                            </div>

                            <div
                                v-if="hasNonConsecutiveWeeks"
                                class="app-banner app-banner-danger py-2.5 text-xs"
                                role="alert"
                            >
                                <Info aria-hidden="true" />
                                <p>
                                    Las semanas no son consecutivas: un mes
                                    operativo no puede tener saltos.
                                </p>
                            </div>

                            <InputError
                                :message="monthlyForm.errors.week_ids"
                            />
                        </fieldset>

                        <div
                            class="flex flex-col gap-3 border-t border-border pt-4 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <p
                                class="min-w-0 text-xs text-muted-foreground tabular-nums"
                                aria-live="polite"
                            >
                                <template v-if="selectedWeeksSummary">
                                    <span class="font-semibold text-foreground">
                                        S{{ selectedWeeksSummary.firstSequence
                                        }}<template
                                            v-if="
                                                selectedWeeksSummary.firstSequence !==
                                                selectedWeeksSummary.lastSequence
                                            "
                                            >–S{{
                                                selectedWeeksSummary.lastSequence
                                            }}</template
                                        >
                                    </span>
                                    ·
                                    {{
                                        formatCompactRange(
                                            selectedWeeksSummary.startDate,
                                            selectedWeeksSummary.endDate,
                                        )
                                    }}
                                    · {{ selectedWeeksSummary.count }}
                                    {{
                                        selectedWeeksSummary.count === 1
                                            ? 'semana'
                                            : 'semanas'
                                    }}
                                </template>
                                <template v-else>
                                    Elige año, periodo y al menos una semana.
                                </template>
                            </p>
                            <Button
                                type="submit"
                                class="shrink-0"
                                :disabled="
                                    monthlyForm.processing ||
                                    monthlyForm.week_ids.length === 0
                                "
                            >
                                <Plus aria-hidden="true" />
                                {{
                                    monthlyForm.processing
                                        ? 'Creando…'
                                        : 'Crear mes operativo'
                                }}
                            </Button>
                        </div>
                    </form>
                </section>
            </Transition>
        </div>

        <!-- Resumen -->
        <AppKpiStrip :columns="4">
            <AppKpi label="Meses operativos" :value="allMonthly.length" />
            <AppKpi
                label="Por revisar"
                :value="reviewCount"
                :tone="reviewCount ? 'warning' : 'default'"
                :meta="reviewCount ? 'con gastos pendientes' : 'todo en orden'"
            />
            <AppKpi label="Agrupados automáticos" :value="autoCount" />
            <AppKpi
                label="Semanas libres"
                :value="usableFreeWeeks"
                :meta="
                    overlapping.size
                        ? `+${overlapping.size} ya en otro mes`
                        : 'listas para un mes'
                "
            />
        </AppKpiStrip>

        <template v-if="filteredPeriods.length">
            <!-- Meses operativos: línea de tiempo -->
            <AppSectionCard
                v-if="monthlyPeriods.length"
                data-tour="periodos-list"
                title="Meses operativos"
                :padded="false"
            >
                <OperativeMonthsList
                    :periods="monthlyPeriods"
                    :can-review-expenses="canReviewExpenses"
                    @rename="renamePeriod"
                    @destroy="destroyMonthly"
                />
            </AppSectionCard>

            <!-- Agrupados automáticos -->
            <AppSectionCard
                v-if="groupedOtherPeriods.length"
                title="Agrupados automáticos"
                :padded="false"
            >
                <AutoPeriodsList
                    :groups="groupedOtherPeriods"
                    :code-by-label="codeByLabel"
                    @toggle="togglePeriod"
                />
            </AppSectionCard>

            <!-- Semanas calendario (colapsada por defecto) -->
            <AppSectionCard
                v-if="groupedWeeklyPeriods.length"
                title="Semanas calendario"
                :subtitle="`${weeklyPeriods.length} semanas en ${groupedWeeklyPeriods.length} meses`"
                :padded="false"
            >
                <template #actions>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="text-muted-foreground"
                        data-test="weeks-toggle"
                        :aria-expanded="showWeeks"
                        aria-controls="periodos-semanas"
                        @click="weeksOpen = !showWeeks"
                    >
                        {{ showWeeks ? 'Ocultar' : 'Mostrar' }}
                        <ChevronDown
                            class="transition-transform duration-200 ease-out"
                            :class="showWeeks ? 'rotate-180' : ''"
                            aria-hidden="true"
                        />
                    </Button>
                </template>
                <Transition
                    enter-active-class="transition-[opacity,transform] duration-200 ease-out motion-reduce:transition-none"
                    enter-from-class="opacity-0 -translate-y-1"
                    leave-active-class="transition-opacity duration-100 ease-out"
                    leave-to-class="opacity-0"
                >
                    <CalendarWeeksList
                        v-if="showWeeks"
                        id="periodos-semanas"
                        :groups="groupedWeeklyPeriods"
                        :assigned-code="assignedCode"
                    />
                </Transition>
            </AppSectionCard>
        </template>

        <AppSectionCard v-else :padded="false">
            <AppEmptyState
                bare
                title="Sin resultados"
                message="Ningún periodo coincide con la búsqueda. Prueba con otro nombre, año o código."
            >
                <template #icon>
                    <FolderOpen />
                </template>
            </AppEmptyState>
        </AppSectionCard>
    </div>
</template>
