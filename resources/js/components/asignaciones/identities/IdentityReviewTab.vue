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
import { RefreshCw, Undo2, Users } from 'lucide-vue-next';
import { computed, ref, toRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { money } from '@/lib/format';
import type { Branch, PeriodOption } from '@/types/asignaciones';
import IdentityCandidateCard from './IdentityCandidateCard.vue';
import { useIdentityReview } from './useIdentityReview';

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

const { data, loading, sending, error, load, merge, separate, undo } =
    useIdentityReview(toRef(props, 'branches'));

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

        <div class="flex flex-wrap items-end gap-2">
            <div>
                <label
                    for="identity-period"
                    class="mb-1 block text-xs font-medium text-muted-foreground"
                    >Periodo a revisar</label
                >
                <select
                    id="identity-period"
                    v-model.number="period"
                    class="app-select"
                >
                    <option v-for="p in periods" :key="p.id" :value="p.id">
                        {{ p.label }}
                    </option>
                </select>
            </div>
            <Button
                variant="outline"
                size="sm"
                :disabled="loading"
                @click="load(period)"
            >
                <RefreshCw aria-hidden="true" />
                Actualizar
            </Button>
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
                            :payroll-people="data.payroll_people"
                            :can-edit="canEdit"
                            :sending="sending"
                            @merge="(t) => merge(item, t)"
                            @separate="(t) => separate(item, t)"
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
    </div>
</template>
