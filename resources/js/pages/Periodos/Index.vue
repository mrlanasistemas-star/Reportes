<script setup lang="ts">
/**
 * Pantalla «Periodos» (ruta `/periodos`).
 *
 * Administra el ciclo de periodos del sistema:
 * 1. Generar semanas base de un mes (POST `/periodos`).
 * 2. Agruparlas en un mes operativo (POST `/periodos` con `week_ids`).
 * 3. Consultar el listado: meses operativos (con avance de archivos, pendientes de cierre,
 *    renombrar y eliminar), periodos agrupados automáticos (bimestre, trimestre, semestre,
 *    anual; con cerrar/reabrir) y semanas base agrupadas por mes (colapsables).
 *
 * Props: `periods` (todos los periodos) y `availableWeeks` (semanas libres para meses operativos).
 * La lógica de formularios y acciones vive en `usePeriodosIndex`; aquí solo hay formato y agrupación visual.
 */
import { Head, usePage } from '@inertiajs/vue3';

import { FolderOpen, Info, Plus, Search } from 'lucide-vue-next';
import { computed } from 'vue';

import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import SelectField from '@/components/forms/SelectField.vue';
import InputError from '@/components/InputError.vue';
import AutoPeriodsList from '@/components/periodos/AutoPeriodsList.vue';
import CalendarWeeksList from '@/components/periodos/CalendarWeeksList.vue';
import OperativeMonthsList from '@/components/periodos/OperativeMonthsList.vue';
import {
    formatShortDate,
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
    filteredWeeksForMonth,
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

// Opciones para los SelectField (antes <select> nativo) — mismos value/label que
// las <option> que reemplazan, ningún cambio de comportamiento.
const periodTypeOptions = [{ value: 'weekly', label: 'Semanal (base)' }];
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
                ? `${code} · ya existe (${existing})`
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

/** Semanas marcadas en el formulario mensual, ordenadas por fecha de inicio. */
const selectedWeeksDetail = computed(() => {
    const ids = new Set(monthlyForm.week_ids);

    return filteredWeeksForMonth.value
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
</script>

<template>
    <Head title="Periodos" />

    <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            data-tour="periodos-header"
            title="Periodos"
            subtitle="Ciclo: 1. Generar semanas → 2. Agruparlas en un mes operativo → 3. Cargar los archivos de ese mes en «Carga de archivos». Bimestres, trimestres y demás se arman solos."
        />

        <!-- Formularios: Paso 1 (generar semanas) y Paso 2 (mes operativo) -->
        <div class="grid gap-6 xl:grid-cols-2 xl:items-start">
            <!-- Paso 1: generar semanas del mes -->
            <AppSectionCard
                data-tour="periodos-generate"
                title="Paso 1 · Generar semanas del mes"
                subtitle="Selecciona el año y mes base. Los periodos agregados se recalculan automáticamente."
            >
                <form class="space-y-4" @submit.prevent="submitCreate">
                    <div class="app-banner app-banner-info py-2.5 text-xs">
                        <Info aria-hidden="true" />
                        <p>
                            <span class="font-semibold"
                                >Generación automática activada.</span
                            >
                            Solo se generan semanas manualmente. Bimestres,
                            trimestres, semestres y anual se crean o actualizan
                            solos con base en las semanas existentes.
                        </p>
                    </div>

                    <div
                        class="grid gap-4 sm:grid-cols-[minmax(0,1.1fr)_minmax(0,0.8fr)_minmax(0,1.1fr)]"
                    >
                        <div class="space-y-1.5">
                            <Label
                                for="periodos-type"
                                class="text-[13px] font-medium"
                                >Tipo de periodo</Label
                            >
                            <SelectField
                                id="periodos-type"
                                v-model="form.type"
                                :options="periodTypeOptions"
                            />
                            <InputError :message="form.errors.type" />
                        </div>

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
                            <InputError :message="form.errors.year" />
                        </div>

                        <div class="space-y-1.5">
                            <Label
                                for="periodos-month"
                                class="text-[13px] font-medium"
                                >Mes base</Label
                            >
                            <SelectField
                                id="periodos-month"
                                v-model="form.month"
                                :options="monthSelectOptions"
                                placeholder="Selecciona un mes"
                            />
                            <InputError :message="form.errors.month" />
                        </div>
                    </div>

                    <div
                        class="flex flex-col gap-3 border-t border-border pt-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <p class="text-sm text-muted-foreground">
                                Se generará:
                                <span class="font-semibold text-foreground">
                                    {{ createLabel || 'Selecciona año y mes' }}
                                </span>
                            </p>
                            <p class="app-help">
                                Se crean semanas base para ese mes. Los
                                bimestres/trimestres/etc. se recalculan
                                automáticamente.
                            </p>
                        </div>
                        <Button
                            type="submit"
                            class="shrink-0"
                            :disabled="form.processing"
                        >
                            <Plus aria-hidden="true" />
                            {{
                                form.processing
                                    ? 'Generando…'
                                    : 'Generar semanas y sincronizar'
                            }}
                        </Button>
                    </div>
                </form>
            </AppSectionCard>

            <!-- Paso 2: configurar mes operativo -->
            <AppSectionCard
                data-tour="periodos-monthly"
                title="Paso 2 · Configurar mes operativo"
                subtitle="Selecciona el año, mes y las semanas que formarán el periodo mensual operativo."
            >
                <form class="space-y-4" @submit.prevent="submitConfigureMonth">
                    <div class="app-banner app-banner-info py-2.5 text-xs">
                        <Info aria-hidden="true" />
                        <p>
                            Se muestran
                            <strong
                                >todas las semanas disponibles no
                                asignadas</strong
                            >
                            del año seleccionado — incluyendo semanas sobrantes
                            de meses anteriores y semanas que cruzan el cambio
                            de mes. Selecciona 3, 4 o 5 semanas consecutivas
                            según el rango operativo real. Las semanas no
                            seleccionadas quedan disponibles para el siguiente
                            mes.
                        </p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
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
                            <InputError :message="monthlyForm.errors.year" />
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
                            <p class="app-help">
                                13 periodos de 4 semanas por año. Los que ya
                                existen aparecen ocupados.
                            </p>
                            <InputError :message="monthlyForm.errors.month" />
                        </div>
                    </div>

                    <fieldset
                        v-if="monthlyForm.year && monthlyForm.month"
                        class="space-y-3"
                    >
                        <legend class="text-[13px] font-medium text-foreground">
                            Semanas disponibles para este mes operativo
                        </legend>
                        <p class="app-help">
                            Selecciona las semanas que formarán este mes
                            operativo. Pueden incluir semanas que inician en un
                            mes calendario anterior o terminan en el siguiente.
                        </p>

                        <ul
                            v-if="filteredWeeksForMonth.length"
                            class="max-h-80 divide-y divide-border overflow-y-auto rounded-lg border border-border"
                        >
                            <li
                                v-for="week in filteredWeeksForMonth"
                                :key="week.id"
                            >
                                <label
                                    class="flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2.5 transition-colors duration-150"
                                    :class="
                                        monthlyForm.week_ids.includes(week.id)
                                            ? 'bg-selected'
                                            : 'hover:bg-hover'
                                    "
                                >
                                    <input
                                        v-model="monthlyForm.week_ids"
                                        type="checkbox"
                                        :value="week.id"
                                        class="size-4 shrink-0 rounded-sm accent-primary"
                                    />
                                    <span
                                        class="text-sm font-medium text-foreground"
                                    >
                                        Semana {{ week.sequence }}
                                    </span>
                                    <Badge
                                        v-if="weekCrossesMonth(week)"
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
                                        Del mes anterior
                                    </Badge>
                                    <span
                                        class="ml-auto text-xs text-muted-foreground tabular-nums"
                                    >
                                        {{ formatShortDate(week.start_date) }}
                                        al
                                        {{ formatShortDate(week.end_date) }}
                                    </span>
                                </label>
                            </li>
                        </ul>

                        <div
                            v-else
                            class="app-banner app-banner-warning py-2.5 text-xs"
                        >
                            <Info aria-hidden="true" />
                            <p>
                                No hay semanas disponibles para el año
                                {{ monthlyForm.year }}. Todas las semanas ya
                                fueron asignadas a meses operativos, o aún no se
                                han generado semanas para ese año.
                            </p>
                        </div>

                        <!-- Advertencia de semanas no consecutivas -->
                        <div
                            v-if="hasNonConsecutiveWeeks"
                            class="app-banner app-banner-danger py-2.5 text-xs"
                            role="alert"
                        >
                            <Info aria-hidden="true" />
                            <p>
                                <span class="font-semibold"
                                    >Las semanas seleccionadas no son
                                    consecutivas.</span
                                >
                                Un mes operativo debe formarse con semanas
                                seguidas sin saltos entre ellas.
                            </p>
                        </div>

                        <!-- Resumen de selección -->
                        <div
                            v-if="selectedWeeksSummary"
                            class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 rounded-lg bg-muted px-3 py-2.5 text-sm"
                        >
                            <span class="text-xs text-muted-foreground"
                                >Resumen del mes operativo:</span
                            >
                            <span class="font-semibold text-foreground">
                                Semana {{ selectedWeeksSummary.firstSequence }}
                                <template
                                    v-if="
                                        selectedWeeksSummary.firstSequence !==
                                        selectedWeeksSummary.lastSequence
                                    "
                                >
                                    a Semana
                                    {{ selectedWeeksSummary.lastSequence }}
                                </template>
                            </span>
                            <span
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{
                                    formatShortDate(
                                        selectedWeeksSummary.startDate,
                                    )
                                }}
                                al
                                {{
                                    formatShortDate(
                                        selectedWeeksSummary.endDate,
                                    )
                                }}
                                · {{ selectedWeeksSummary.count }} semana(s)
                            </span>
                        </div>
                        <p
                            v-else-if="
                                filteredWeeksForMonth.length &&
                                monthlyForm.week_ids.length === 0
                            "
                            class="app-help"
                        >
                            Selecciona las semanas que formarán el rango
                            operativo.
                        </p>

                        <InputError :message="monthlyForm.errors.week_ids" />
                    </fieldset>

                    <div
                        class="flex flex-col items-stretch gap-1.5 border-t border-border pt-4 sm:items-end"
                    >
                        <Button
                            type="submit"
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
                        <p
                            v-if="
                                monthlyForm.week_ids.length === 0 &&
                                !monthlyForm.processing
                            "
                            class="app-help"
                        >
                            Se habilita al elegir año, mes y al menos una
                            semana.
                        </p>
                    </div>
                </form>
            </AppSectionCard>
        </div>

        <!-- Listado de periodos: búsqueda, meses operativos, agrupados automáticos y semanas base -->
        <AppSectionCard
            data-tour="periodos-list"
            title="Listado de periodos"
            subtitle="Las semanas se agrupan por mes y los demás periodos aparecen como agrupaciones automáticas."
            :padded="false"
        >
            <template #actions>
                <div class="relative w-full sm:w-72">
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
            </template>

            <div v-if="filteredPeriods.length" class="divide-y divide-border">
                <!-- Periodos mensuales operativos -->
                <section v-if="monthlyPeriods.length">
                    <div class="border-b border-border bg-muted/50 px-5 py-3">
                        <h3 class="text-sm font-semibold text-foreground">
                            Periodos mensuales operativos
                        </h3>
                        <p class="text-xs text-muted-foreground">
                            Agrupan semanas base y habilitan reportes mensuales,
                            bimestrales, etc. Al eliminar uno, las semanas no se
                            borran: vuelven a quedar libres.
                        </p>
                    </div>
                    <OperativeMonthsList
                        :periods="monthlyPeriods"
                        :can-review-expenses="canReviewExpenses"
                        @rename="renamePeriod"
                        @destroy="destroyMonthly"
                    />
                </section>

                <!-- Periodos agrupados automáticos (bimestre, trimestre, semestre, anual) -->
                <section v-if="groupedOtherPeriods.length">
                    <div class="border-b border-border bg-muted/50 px-5 py-3">
                        <h3 class="text-sm font-semibold text-foreground">
                            Periodos agrupados automáticos
                        </h3>
                        <p class="text-xs text-muted-foreground">
                            Se generan solos cuando ya existen suficientes
                            semanas para formar cada bloque. Se pide
                            confirmación antes de cambiar el estado.
                        </p>
                    </div>
                    <AutoPeriodsList
                        :groups="groupedOtherPeriods"
                        @toggle="togglePeriod"
                    />
                </section>

                <!-- Semanas base agrupadas por mes (colapsables) -->
                <section v-if="groupedWeeklyPeriods.length">
                    <div class="border-b border-border bg-muted/50 px-5 py-3">
                        <h3 class="text-sm font-semibold text-foreground">
                            Semanas calendario por mes
                        </h3>
                        <p class="text-xs text-muted-foreground">
                            Se muestran las semanas base generadas por
                            calendario. Sirven para armar los meses operativos,
                            pero no son reportes mensuales por sí mismas.
                        </p>
                    </div>
                    <CalendarWeeksList :groups="groupedWeeklyPeriods" />
                </section>
            </div>

            <AppEmptyState
                v-else
                bare
                title="No hay periodos"
                message="No se encontraron periodos con los filtros actuales."
            >
                <template #icon>
                    <FolderOpen />
                </template>
            </AppEmptyState>
        </AppSectionCard>
    </div>
</template>
