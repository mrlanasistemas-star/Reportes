<script setup lang="ts">
/**
 * OkrWizardSummary — paso de resumen previo al guardado en el asistente
 * (OkrAssignDialog): objetivo general, meta de sucursal y metas por gestor,
 * todo con el formato de su unidad (Base $638,576.00 → Meta $838,576.00).
 *
 * Props:
 * - kpis: catálogo de KPI.
 * - title: objetivo general.
 * - branchName / responsibleName: sucursal y responsable elegidos.
 * - durationWeeks / startDate / endDate: plazo del OKR.
 * - branchRows: KR de la sucursal.
 * - gestores: planes individuales por gestor.
 */
import {
    ArrowRight,
    Building2,
    CalendarDays,
    Info,
    ListChecks,
    UserCheck,
    Users2,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { formatByUnit, formatFriendlyDate } from '@/lib/okrFormat';
import { initialsOf, isAutomatic, kpiIconFor, round2 } from './okrWizard';
import type { GestorPlan, KrRow } from './okrWizard';

const props = defineProps<{
    kpis: any[];
    title: string;
    branchName: string | null;
    responsibleName: string;
    durationWeeks: number;
    startDate: string;
    endDate: string | null;
    branchRows: KrRow[];
    gestores: GestorPlan[];
}>();

/**
 * Busca un KPI del catálogo por id.
 * @param id id del KPI.
 */
function kpiOf(id: number | null) {
    return props.kpis.find((k) => k.id === id) ?? null;
}

/**
 * Texto de la línea base del KR ("se congela al activar" si es automática y aún no hay valor).
 * @param kr fila de KR.
 */
function baselineText(kr: KrRow): string {
    const kpi = kpiOf(kr.kpi_id);

    if (kr.baseline_value === '') {
        return isAutomatic(kpi) ? 'se congela al activar' : '—';
    }

    return formatByUnit(kr.baseline_value, kpi?.unit);
}

/**
 * Incremento meta − base con signo (en pp para porcentajes).
 * @param kr fila de KR.
 * @returns el texto o null si falta base o meta.
 */
function incrementText(kr: KrRow): string | null {
    if (kr.baseline_value === '' || kr.target_value === '') {
        return null;
    }

    const kpi = kpiOf(kr.kpi_id);
    const n = round2(Number(kr.target_value) - Number(kr.baseline_value));
    const sign = n > 0 ? '+' : '';

    return kpi?.unit === 'percentage'
        ? `${sign}${n.toFixed(2)} pp`
        : `${sign}${formatByUnit(n, kpi?.unit)}`;
}

// Σ metas individuales vs meta de sucursal por KPI distribuible — solo
// informativo: puede haber gestores sin meta individual que también aportan.
/** Por KPI acumulable de la sucursal: meta de sucursal y suma de metas individuales (solo si suma > 0). */
const distribution = computed(() =>
    props.branchRows
        .filter(
            (kr) =>
                kpiOf(kr.kpi_id) &&
                kpiOf(kr.kpi_id).type !== 'percentage' &&
                kr.target_value !== '',
        )
        .map((kr) => {
            const sum = round2(
                props.gestores.reduce(
                    (acc, g) =>
                        acc +
                        g.key_results
                            .filter(
                                (gkr) =>
                                    gkr.kpi_id === kr.kpi_id &&
                                    gkr.target_value !== '',
                            )
                            .reduce(
                                (s, gkr) => s + Number(gkr.target_value),
                                0,
                            ),
                    0,
                ),
            );

            return {
                kpi: kpiOf(kr.kpi_id),
                branchTarget: Number(kr.target_value),
                sum,
            };
        })
        .filter((d) => d.sum > 0),
);
</script>

<template>
    <div class="space-y-4">
        <!-- Objetivo general y datos de la asignación -->
        <div class="overflow-hidden rounded-xl border border-border">
            <div class="bg-selected px-4 py-3.5">
                <p class="text-xs text-muted-foreground">
                    Objetivo general — {{ branchName }}
                </p>
                <p
                    class="mt-0.5 text-[15px] leading-snug font-semibold text-balance text-foreground"
                >
                    {{ title }}
                </p>
                <p
                    class="mt-1 flex items-center gap-1.5 text-xs text-muted-foreground tabular-nums"
                >
                    <CalendarDays class="size-3.5" aria-hidden="true" />
                    {{ formatFriendlyDate(startDate) }} →
                    {{ endDate ? formatFriendlyDate(endDate) : '—' }}
                </p>
            </div>
            <dl
                class="grid grid-cols-2 gap-px border-t border-border bg-border sm:grid-cols-4"
            >
                <div
                    v-for="item in [
                        {
                            icon: Building2,
                            label: 'Sucursal',
                            value: branchName,
                        },
                        {
                            icon: UserCheck,
                            label: 'Responsable',
                            value: responsibleName,
                        },
                        {
                            icon: CalendarDays,
                            label: 'Plazo',
                            value: `${durationWeeks} semanas`,
                        },
                        {
                            icon: Users2,
                            label: 'OKR individuales',
                            value: String(gestores.length),
                        },
                    ]"
                    :key="item.label"
                    class="min-w-0 bg-card px-4 py-3"
                >
                    <dt
                        class="flex items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        <component
                            :is="item.icon"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        {{ item.label }}
                    </dt>
                    <dd
                        class="mt-0.5 truncate text-sm font-medium text-foreground tabular-nums"
                        :title="item.value ?? ''"
                    >
                        {{ item.value ?? '—' }}
                    </dd>
                </div>
            </dl>
        </div>

        <!-- Meta de sucursal -->
        <section class="space-y-2.5">
            <p
                class="flex items-center gap-1.5 text-sm font-semibold text-foreground"
            >
                <ListChecks
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                Meta de sucursal
            </p>
            <div
                v-for="kr in branchRows"
                :key="kr.client_key"
                class="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card p-3 text-xs"
            >
                <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-full"
                    :class="kpiIconFor(kpiOf(kr.kpi_id)).class"
                    ><component
                        :is="kpiIconFor(kpiOf(kr.kpi_id)).icon"
                        class="size-4"
                /></span>
                <div class="min-w-0 flex-1">
                    <p class="font-semibold text-foreground">
                        {{ kr.description }}
                        <span class="font-normal text-muted-foreground"
                            >— {{ kpiOf(kr.kpi_id)?.name }}</span
                        >
                    </p>
                    <p
                        class="mt-0.5 flex flex-wrap items-center gap-1.5 text-muted-foreground tabular-nums"
                    >
                        Base
                        <strong class="text-foreground">{{
                            baselineText(kr)
                        }}</strong>
                        <ArrowRight class="size-3" />
                        Meta
                        <strong class="text-primary">{{
                            formatByUnit(
                                kr.target_value,
                                kpiOf(kr.kpi_id)?.unit,
                            )
                        }}</strong>
                        <span
                            v-if="incrementText(kr)"
                            class="rounded-sm border border-success-border bg-success-soft px-1.5 py-0.5 text-xs font-medium text-success"
                            >{{ incrementText(kr) }}</span
                        >
                    </p>
                </div>
                <span class="text-sm font-semibold text-foreground tabular-nums"
                    >{{ kr.weight }}%</span
                >
            </div>
        </section>

        <!-- Metas por gestor -->
        <section v-if="gestores.length" class="space-y-3">
            <p
                class="flex items-center gap-1.5 text-sm font-semibold text-foreground"
            >
                <Users2
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                Metas por gestor ({{ gestores.length }})
            </p>
            <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                <div
                    v-for="g in gestores"
                    :key="g.client_key"
                    class="rounded-lg border border-border bg-card p-3"
                >
                    <div class="mb-2 flex items-center gap-2.5">
                        <span
                            class="flex size-9 shrink-0 items-center justify-center rounded-full bg-muted text-[11px] font-semibold text-muted-foreground ring-1 ring-border"
                            >{{ initialsOf(g.employee_name) }}</span
                        >
                        <div class="min-w-0">
                            <p
                                class="truncate text-xs font-semibold text-foreground"
                            >
                                {{ g.employee_name }}
                            </p>
                            <p
                                class="truncate text-[11px] text-muted-foreground"
                            >
                                {{ g.title }}
                            </p>
                        </div>
                    </div>
                    <div
                        v-for="kr in g.key_results"
                        :key="kr.client_key"
                        class="mt-1.5 rounded-lg bg-muted/30 px-2.5 py-2 text-[11px]"
                    >
                        <p class="font-semibold text-foreground">
                            {{ kpiOf(kr.kpi_id)?.name }}
                            <span class="font-normal text-muted-foreground"
                                >· {{ kr.weight }}%</span
                            >
                        </p>
                        <p
                            class="flex flex-wrap items-center gap-1.5 text-muted-foreground tabular-nums"
                        >
                            Base
                            <strong class="text-foreground">{{
                                baselineText(kr)
                            }}</strong>
                            <span
                                class="rounded-sm border border-info-border bg-info-soft px-1 text-[11px] font-medium text-info"
                                >MANUAL DEL GESTOR</span
                            >
                            <ArrowRight class="size-3" />
                            Meta
                            <strong class="text-primary">{{
                                formatByUnit(
                                    kr.target_value,
                                    kpiOf(kr.kpi_id)?.unit,
                                )
                            }}</strong>
                            <span v-if="incrementText(kr)" class="text-success"
                                >({{ incrementText(kr) }})</span
                            >
                        </p>
                    </div>
                </div>
            </div>

            <div
                v-for="d in distribution"
                :key="d.kpi.id"
                class="flex items-start gap-2 rounded-lg border px-3 py-2 text-xs"
                :class="
                    Math.abs(d.branchTarget - d.sum) > 0.01
                        ? 'border-warning-border bg-warning-soft text-warning'
                        : 'border-success-border bg-success-soft text-success'
                "
            >
                <Info class="mt-0.5 size-3.5 shrink-0" />
                <span>
                    <strong>{{ d.kpi.name }}:</strong> Σ metas individuales
                    {{ formatByUnit(d.sum, d.kpi.unit) }} vs meta de sucursal
                    {{ formatByUnit(d.branchTarget, d.kpi.unit) }}.
                    <template v-if="Math.abs(d.branchTarget - d.sum) > 0.01"
                        >No necesitan coincidir: los gestores sin meta
                        individual también aportan a la sucursal.</template
                    >
                    <template v-else>Coinciden.</template>
                </span>
            </div>
        </section>

        <p class="app-banner app-banner-info">
            <Info class="size-4 shrink-0" /> Todo se guardará en BORRADOR. La
            línea base de la sucursal (Reportería) y las capturadas de cada
            gestor se congelan al activar (puedes activar la sucursal y sus
            individuales en un solo paso).
        </p>
    </div>
</template>
