<script setup lang="ts">
/**
 * IdentityReviewTab — pestaña «Identidades» de Colaboradores (14-dic-2026).
 *
 * Muestra lo que el sistema NO pudo juntar en el periodo, con las mismas
 * cifras que Rentabilidad individual:
 *  1. Ingresos sin nómina: alguien cobra/coloca/tiene cartera pero no tiene
 *     nómina (p. ej. ROBERTO MEZAZ RIOS en Lendus vs MEZAS en NOI). Con
 *     sugerencias y unión manual; al unir se elige el nombre correcto.
 *  2. Nómina sin ingresos: cobra nómina sin ingresos propios (normal en
 *     gerentes y coordinación; en gestores suele ser el caso 1 visto al revés).
 *  3. Uniones registradas, con «Deshacer».
 * La decisión vale para todos los periodos. Datos:
 * GET /asignaciones-empleado-sucursal/identidades/{periodo} (bajo demanda).
 */
import { usePage } from '@inertiajs/vue3';
import {
    CalendarRange,
    Plus,
    RefreshCw,
    Trash2,
    Undo2,
    Users,
    UserX,
} from 'lucide-vue-next';
import { computed, ref, toRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { money } from '@/lib/format';
import type { Branch, PeriodOption } from '@/types/asignaciones';
import IdentityCandidateCard from './IdentityCandidateCard.vue';
import type { IdentityPerson, IdentityVacancy, PersonOption } from './types';
import { useIdentityReview } from './useIdentityReview';
import VacancyDialog from './VacancyDialog.vue';

const props = defineProps<{
    periods: PeriodOption[];
    periodId: number | null;
    branches: Branch[];
}>();

const page = usePage<{ auth?: { permissions?: string[] } }>();
/** Puede unir/separar (sin lista de permisos se asume que sí; el servidor valida). */
const canEdit = computed(() => {
    const perms = page.props.auth?.permissions;

    return !Array.isArray(perms) || perms.includes('colaboradores.editar');
});

const {
    data,
    loading,
    sending,
    error,
    load,
    merge,
    separate,
    undo,
    markVacancy,
    addCoverages,
    removeCoverage,
    unmarkVacancy,
} = useIdentityReview(toRef(props, 'branches'));

/** Personas del periodo para el buscador: con nómina, sin nómina y solo Lendus. */
const people = computed<PersonOption[]>(() => [
    ...(data.value?.payroll_people ?? []).map((p) => ({
        ...p,
        kind: 'payroll' as const,
    })),
    ...(data.value?.income_without_payroll ?? []).map((p) => ({
        employee_id: p.employee_id,
        name: p.name,
        branch: p.branch,
        position: p.position,
        kind: p.without_record ? ('lendus' as const) : ('income' as const),
    })),
]);

/** Personal con nómina (cualquier periodo) para elegir quién cubrió una vacante. */
const staff = computed<PersonOption[]>(() =>
    (data.value?.staff ?? []).map((p) => ({ ...p, kind: 'payroll' as const })),
);

/** Diálogo «Fue vacante» / «Quién la cubrió». */
const dialog = ref<{
    open: boolean;
    mode: 'new' | 'coverage';
    name: string;
    branch: string | null;
    vacancyId: number | null;
}>({ open: false, mode: 'new', name: '', branch: null, vacancyId: null });

function openVacancy(item: IdentityPerson) {
    dialog.value = {
        open: true,
        mode: 'new',
        name: item.name,
        branch: item.branch,
        vacancyId: null,
    };
}

function openCoverage(v: IdentityVacancy) {
    dialog.value = {
        open: true,
        mode: 'coverage',
        name: v.name,
        branch: v.branch_name,
        vacancyId: v.id,
    };
}

async function saveVacancy(payload: {
    note: string;
    coverages: { employee_id: number; starts_on: string; ends_on: string }[];
}) {
    const ok =
        dialog.value.mode === 'new'
            ? await markVacancy(dialog.value.name, dialog.value.branch, payload)
            : await addCoverages(
                  dialog.value.vacancyId as number,
                  payload.coverages,
              );

    if (ok) {
        dialog.value.open = false;
    }
}

/** Fecha corta «20 oct 2026». */
const shortDate = (s: string) =>
    new Date(`${s}T00:00:00`).toLocaleDateString('es-MX', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });

/** Periodo de esta pestaña (inicia en el de la página). */
const period = ref<number | null>(props.periodId);
watch(
    () => props.periodId,
    (v) => (period.value = v),
);
watch(period, (v) => load(v), { immediate: true });

/** Periodo anterior al elegido (para cuando el elegido aún no tiene reporte). */
const previousPeriod = computed(() => {
    const idx = props.periods.findIndex((p) => p.id === period.value);

    return idx >= 0 ? (props.periods[idx + 1] ?? null) : null;
});

/** Mostrar la lista completa de nómina sin ingresos. */
const showAllPayroll = ref(false);
/** Primero los gestores (en ellos casi siempre es un nombre distinto). */
const payrollWithoutIncome = computed(() => {
    const list = [...(data.value?.payroll_without_income ?? [])].sort(
        (a, b) =>
            Number(/GESTOR/i.test(b.position ?? '')) -
            Number(/GESTOR/i.test(a.position ?? '')),
    );

    return showAllPayroll.value ? list : list.slice(0, 12);
});
</script>

<template>
    <div class="space-y-5">
        <div
            class="app-banner app-banner-info flex-col sm:flex-row sm:items-center"
            role="note"
        >
            <Users aria-hidden="true" />
            <p class="min-w-0 flex-1">
                Aquí ves a quienes el sistema no pudo juntar porque su nombre
                viene escrito distinto en Lendus y en la nómina. Tú decides si
                son la misma persona (y cuál es el nombre correcto) o personas
                distintas. La decisión vale para
                <strong>todos los periodos</strong>
                y se puede deshacer.
            </p>
        </div>

        <div class="space-y-1.5">
            <p class="text-xs font-medium text-muted-foreground">
                Periodo a revisar
            </p>
            <div class="flex items-center gap-2">
                <div
                    class="flex min-w-0 flex-1 gap-1.5 overflow-x-auto pb-1"
                    role="radiogroup"
                    aria-label="Periodo a revisar"
                >
                    <button
                        v-for="p in periods"
                        :key="p.id"
                        type="button"
                        role="radio"
                        :aria-checked="p.id === period"
                        :class="[
                            'shrink-0 rounded-full border px-3 py-1.5 text-xs whitespace-nowrap transition',
                            p.id === period
                                ? 'border-primary bg-primary font-semibold text-primary-foreground shadow-sm'
                                : 'border-border text-muted-foreground hover:border-primary/50 hover:text-foreground',
                        ]"
                        :title="p.label"
                        @click="period = p.id"
                    >
                        {{ p.label.split(' (')[0] }}
                    </button>
                </div>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="loading"
                    aria-label="Actualizar"
                    @click="load(period)"
                >
                    <RefreshCw
                        :class="loading ? 'animate-spin' : ''"
                        aria-hidden="true"
                    />
                </Button>
            </div>
        </div>

        <div
            v-if="loading && !data"
            class="flex items-center gap-2 text-sm text-muted-foreground"
            role="status"
        >
            <Spinner /> Revisando el periodo, puede tardar unos segundos…
        </div>

        <div
            v-else-if="error"
            class="app-banner app-banner-warning"
            role="alert"
        >
            <p>{{ error }}</p>
        </div>

        <template v-else-if="data">
            <div
                v-if="!data.available"
                class="app-banner app-banner-warning flex-col sm:flex-row sm:items-center"
                role="status"
            >
                <p class="min-w-0 flex-1">{{ data.message }}</p>
                <Button
                    v-if="previousPeriod"
                    size="sm"
                    variant="outline"
                    @click="period = previousPeriod.id"
                >
                    Ver {{ previousPeriod.label }}
                </Button>
            </div>

            <template v-else>
                <section class="space-y-3" aria-labelledby="identity-income">
                    <div>
                        <h2
                            id="identity-income"
                            class="text-base font-semibold"
                        >
                            Ingresos sin nómina
                            <span class="text-muted-foreground tabular-nums"
                                >({{
                                    data.income_without_payroll.length
                                }})</span
                            >
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Tienen colocación, recuperación o cartera pero no
                            nómina en {{ data.period.label }}, así que no salen
                            en Rentabilidad individual.
                        </p>
                    </div>
                    <p
                        v-if="!data.income_without_payroll.length"
                        class="text-sm text-muted-foreground"
                    >
                        Todo cuadra: nadie tiene ingresos sin nómina en este
                        periodo.
                    </p>
                    <div class="grid gap-3 lg:grid-cols-2">
                        <IdentityCandidateCard
                            v-for="item in data.income_without_payroll"
                            :key="item.employee_id ?? item.name"
                            :item="item"
                            :people="people"
                            :can-edit="canEdit"
                            :sending="sending"
                            @merge="(t) => merge(item, t)"
                            @separate="(t) => separate(item, t)"
                            @vacancy="openVacancy(item)"
                        />
                    </div>
                </section>

                <section class="space-y-3" aria-labelledby="identity-payroll">
                    <div>
                        <h2
                            id="identity-payroll"
                            class="text-base font-semibold"
                        >
                            Nómina sin ingresos
                            <span class="text-muted-foreground tabular-nums"
                                >({{
                                    data.payroll_without_income.length
                                }})</span
                            >
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Cobran nómina pero no tienen ingresos propios. Es
                            normal en gerentes y coordinación; en un gestor casi
                            siempre significa que su cobranza llega con otro
                            nombre (búscalo arriba).
                        </p>
                    </div>
                    <ul
                        class="divide-y divide-border rounded-lg border border-border bg-card"
                    >
                        <li
                            v-for="p in payrollWithoutIncome"
                            :key="p.employee_id ?? p.name"
                            class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm"
                        >
                            <span class="min-w-0">
                                <span class="font-medium">{{ p.name }}</span>
                                <span class="text-muted-foreground">
                                    · {{ p.position || 'Sin puesto' }} ·
                                    {{ p.branch || 'Sin sucursal' }}</span
                                >
                            </span>
                            <span class="text-muted-foreground tabular-nums"
                                >Nómina {{ money(p.payroll) }} · OPEX
                                {{ money(p.opex) }}</span
                            >
                        </li>
                    </ul>
                    <Button
                        v-if="data.payroll_without_income.length > 12"
                        variant="ghost"
                        size="sm"
                        @click="showAllPayroll = !showAllPayroll"
                    >
                        {{
                            showAllPayroll
                                ? 'Ver menos'
                                : `Ver los ${data.payroll_without_income.length}`
                        }}
                    </Button>
                </section>
            </template>

            <section
                v-if="data.vacancies.length"
                class="space-y-3"
                aria-labelledby="identity-vacancies"
            >
                <div>
                    <h2 id="identity-vacancies" class="text-base font-semibold">
                        Vacantes
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        Usuarios que cubrían una ruta sin gestor. Sin cobertura
                        se ven como «Vacante»; en las fechas cubiertas, sus
                        datos cuentan para quien la cubrió.
                    </p>
                </div>
                <div class="grid gap-3 lg:grid-cols-2">
                    <article
                        v-for="v in data.vacancies"
                        :key="v.id"
                        class="space-y-3 rounded-xl border border-dashed border-muted-foreground/40 bg-card p-4"
                    >
                        <header class="flex items-start justify-between gap-2">
                            <div class="flex min-w-0 items-start gap-2">
                                <UserX
                                    class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <div class="min-w-0">
                                    <h3 class="font-semibold">{{ v.name }}</h3>
                                    <p class="text-xs text-muted-foreground">
                                        {{ v.branch_name || 'Sin sucursal' }}
                                        <template v-if="v.note">
                                            · {{ v.note }}</template
                                        >
                                    </p>
                                </div>
                            </div>
                            <Button
                                v-if="canEdit"
                                size="sm"
                                variant="ghost"
                                :disabled="sending"
                                @click="unmarkVacancy(v.id, v.name)"
                            >
                                <Undo2 aria-hidden="true" />
                                No es vacante
                            </Button>
                        </header>

                        <ul v-if="v.coverages.length" class="space-y-2">
                            <li
                                v-for="c in v.coverages"
                                :key="c.id"
                                class="flex items-start justify-between gap-2 rounded-lg bg-muted/40 p-3 text-sm"
                            >
                                <div class="min-w-0">
                                    <p class="font-medium">
                                        Cubrió: {{ c.employee_name }}
                                    </p>
                                    <p
                                        class="flex items-center gap-1 text-xs text-muted-foreground"
                                    >
                                        <CalendarRange
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        {{ shortDate(c.starts_on) }} –
                                        {{ shortDate(c.ends_on) }}
                                    </p>
                                    <p
                                        v-if="c.periods.length"
                                        class="mt-1 flex flex-wrap gap-1"
                                    >
                                        <span
                                            v-for="pl in c.periods"
                                            :key="pl"
                                            class="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium text-primary"
                                            >{{ pl.split(' (')[0] }}</span
                                        >
                                    </p>
                                </div>
                                <button
                                    v-if="canEdit"
                                    type="button"
                                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-danger"
                                    :aria-label="`Quitar cobertura de ${c.employee_name}`"
                                    :disabled="sending"
                                    @click="
                                        removeCoverage(c.id, c.employee_name)
                                    "
                                >
                                    <Trash2 class="size-4" aria-hidden="true" />
                                </button>
                            </li>
                        </ul>
                        <p v-else class="text-xs text-muted-foreground">
                            Nadie la cubrió: sus cifras se ven como «Vacante».
                        </p>

                        <Button
                            v-if="canEdit"
                            size="sm"
                            variant="outline"
                            :disabled="sending"
                            @click="openCoverage(v)"
                        >
                            <Plus aria-hidden="true" />
                            Alguien la cubrió
                        </Button>
                    </article>
                </div>
            </section>

            <section
                v-if="data.merges.length"
                class="space-y-3"
                aria-labelledby="identity-merges"
            >
                <h2 id="identity-merges" class="text-base font-semibold">
                    Uniones registradas
                </h2>
                <ul
                    class="divide-y divide-border rounded-lg border border-border bg-card"
                >
                    <li
                        v-for="m in data.merges"
                        :key="m.id"
                        class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm"
                    >
                        <span class="min-w-0">
                            <span class="font-medium">{{ m.alias_name }}</span>
                            →
                            <span class="font-medium">{{
                                m.employee_name
                            }}</span>
                            <span class="block text-xs text-muted-foreground">
                                {{ m.source_label
                                }}<template v-if="m.user_name">
                                    · {{ m.user_name }}</template
                                >
                            </span>
                        </span>
                        <Button
                            v-if="canEdit"
                            size="sm"
                            variant="outline"
                            :disabled="sending"
                            @click="
                                undo(
                                    m.id,
                                    `${m.alias_name} y ${m.employee_name}`,
                                )
                            "
                        >
                            <Undo2 aria-hidden="true" />
                            Deshacer
                        </Button>
                    </li>
                </ul>
            </section>
        </template>
        <VacancyDialog
            v-model:open="dialog.open"
            :mode="dialog.mode"
            :name="dialog.name"
            :branch="dialog.branch"
            :staff="staff"
            :periods="periods"
            :saving="sending"
            @save="saveVacancy"
        />
    </div>
</template>
