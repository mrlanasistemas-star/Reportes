<script setup lang="ts">
/**
 * Etapa «Vista previa» del flujo Histórico general: encabezado del reporte, franja de
 * métricas (globales del periodo o filtradas por sucursal/gestor), mini-tabla de empleados
 * y enlace a la vista previa completa (/reportes-mensuales/{periodo}/preview).
 * Para alcance sucursal/gestor consulta GET /reportes-mensuales/{periodo}/filtrado-datos.
 * Props: `period`, `preview` (datos de vista previa de Inertia), `config` (reportConfig),
 * `identityState` (estado por identidad exacta). Sin emits.
 */
import { ExternalLink } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import EmptyState from './EmptyState.vue';
import SectionHeader from './SectionHeader.vue';

/** Props: periodo, vista previa global, configuración del reporte y estado por identidad (opcional). */
const props = defineProps<{
    period: any;
    preview: any | null;
    config: any;
    identityState?: any;
}>();

// PROBLEMA 2/4/5 (auditoría 27-ago-2026): la disponibilidad de Vista previa
// (period.radiography_ready) ya es correcta para cualquier alcance — depende solo de
// PeriodSummary, no del run (ver ReportUploadController::resolveWorkflowState()). El
// enlace "Ver reporte completo" para un alcance por sucursal/gestor sí puede diferir
// del que este componente arma a mano (identityState.previewUrl, resuelto por
// identidad exacta) — se prefiere cuando coincide con la configuración actual.
/** El `identityState` corresponde exactamente a la configuración actual. */
const identityMatches = computed(() => {
    const s = props.identityState;

    if (!s) {
        return false;
    }

    return (
        s.reportType === (props.config?.report_type ?? 'simple') &&
        s.scope === (props.config?.scope ?? 'general') &&
        (s.branchId ?? null) === (props.config?.branch_id ?? null) &&
        (s.employeeId ?? null) === (props.config?.employee_id ?? null) &&
        (s.comparePeriodId ?? null) ===
            (props.config?.compare_period_id ?? null)
    );
});

/**
 * Formatea un número como moneda MXN.
 * @param v Importe.
 * @returns Texto con formato es-MX.
 */
const money = (v: number) =>
    new Intl.NumberFormat('es-MX', {
        style: 'currency',
        currency: 'MXN',
    }).format(Number(v || 0));

// ── Datos filtrados ──────────────────────────────────────────────────────────
/** Respuesta de filtrado-datos (label + data) para alcance sucursal/gestor; null en general. */
const filteredData = ref<any>(null);
/** Hay una consulta de datos filtrados en curso. */
const filteredLoading = ref(false);

/**
 * Cuando cambian alcance, sucursal, gestor, periodo o disponibilidad del reporte, consulta
 * GET /reportes-mensuales/{periodo}/filtrado-datos si el alcance es sucursal/gestor y el
 * reporte está listo; en otro caso limpia `filteredData`. Se ejecuta al montar (immediate).
 */
watch(
    () =>
        [
            props.config?.scope,
            props.config?.branch_id,
            props.config?.employee_id,
            props.period?.id,
            props.period?.radiography_ready,
        ] as const,
    async ([scope, branchId, employeeId, periodId, ready]) => {
        if (
            !ready ||
            !periodId ||
            (scope !== 'branch' && scope !== 'employee')
        ) {
            filteredData.value = null;

            return;
        }

        if (scope === 'branch' && !branchId) {
            filteredData.value = null;

            return;
        }

        if (scope === 'employee' && !employeeId) {
            filteredData.value = null;

            return;
        }

        filteredLoading.value = true;

        try {
            const p = new URLSearchParams({ scope: String(scope) });

            if (scope === 'branch') {
                p.set('branch_id', String(branchId));
            }

            if (scope === 'employee') {
                p.set('employee_id', String(employeeId));
            }

            const res = await fetch(
                `/reportes-mensuales/${periodId}/filtrado-datos?${p}`,
                {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                },
            );
            filteredData.value = res.ok ? await res.json() : null;
        } catch {
            filteredData.value = null;
        } finally {
            filteredLoading.value = false;
        }
    },
    { immediate: true },
);

// ── Labels ───────────────────────────────────────────────────────────────────
/** Etiqueta del alcance filtrado («Sucursal: X» / «Gestor: Y») o null en general. */
const scopeLabel = computed(() => {
    const s = props.config?.scope;

    if (s === 'branch') {
        return filteredData.value?.label
            ? `Sucursal: ${filteredData.value.label}`
            : null;
    }

    if (s === 'employee') {
        return filteredData.value?.label
            ? `Gestor: ${filteredData.value.label}`
            : null;
    }

    return null;
});

// ── Metric cards ─────────────────────────────────────────────────────────────
/** Tarjetas de métricas: las filtradas si hay datos de alcance; si no, las globales del periodo. */
const metricCards = computed(() => {
    const d = filteredData.value?.data;

    if (d) {
        const cards: { l: string; v: any }[] = [
            { l: 'Recuperación', v: money(d.recuperacion ?? 0) },
            { l: 'Colocación', v: money(d.colocacion ?? 0) },
            { l: 'Cartera', v: money(d.cartera ?? 0) },
            { l: 'Mora %', v: (d.mora_pct ?? 0).toFixed(2) + '%' },
        ];

        if (d.gastos !== undefined) {
            cards.push({ l: 'Gastos Op.', v: money(d.gastos) });
        }

        if (d.nomina !== undefined) {
            cards.push({ l: 'Nómina', v: money(d.nomina) });
        }

        if (d.operaciones !== undefined) {
            cards.push({ l: 'Operaciones', v: d.operaciones });
        }

        if (d.pagos !== undefined) {
            cards.push({ l: 'Pagos', v: money(d.pagos) });
        }

        if (d.neto !== undefined) {
            cards.push({ l: 'Neto nómina', v: money(d.neto) });
        }

        return cards;
    }

    const gm =
        props.period?.preview_summary?.global_metrics ??
        props.preview?.metrics ??
        {};

    return [
        { l: 'Empleados', v: gm.total_empleados ?? 0 },
        { l: 'Pagos', v: money(gm.pagos_total ?? 0) },
        { l: 'Recuperación', v: money(gm.recuperacion_total ?? 0) },
        { l: 'Colocación', v: money(gm.colocacion_total ?? 0) },
        { l: 'Cartera', v: money(gm.valor_cartera_total ?? 0) },
        { l: 'Mora %', v: (gm.mora_porcentaje ?? 0).toFixed(2) + '%' },
        { l: 'Gastos totales', v: money(gm.gasto_total ?? 0) },
        { l: 'Neto nómina', v: money(gm.neto_total ?? 0) },
    ];
});

// ── "Ver reporte completo" URL — preserva el filtro aplicado ─────────────────
/** URL de «Ver reporte completo» respetando el filtro aplicado (null si no está listo). */
const previewUrl = computed(() => {
    if (identityMatches.value && props.identityState.previewUrl) {
        return props.identityState.previewUrl;
    }

    if (!props.period?.radiography_ready) {
        return null;
    }

    const base = `/reportes-mensuales/${props.period.id}/preview`;

    if (props.config?.scope === 'branch' && props.config?.branch_id) {
        return `${base}?scope=branch&branch_id=${props.config.branch_id}`;
    }

    if (props.config?.scope === 'employee' && props.config?.employee_id) {
        return `${base}?scope=employee&employee_id=${props.config.employee_id}`;
    }

    return base;
});
</script>

<template>
    <section class="app-section">
        <div class="border-b border-border px-5 py-3.5">
            <SectionHeader
                eyebrow="Etapa 5"
                title="Vista previa web"
                description="Resumen del reporte generado. Usa Ver reporte para la vista completa con empleados, sucursales e incidencias."
            />
        </div>

        <div v-if="!period?.radiography_ready" class="p-5">
            <EmptyState
                title="Aún no hay reporte generado"
                description="Genera la Radiografía en la etapa anterior para habilitar la vista previa y las exportaciones."
            />
        </div>

        <template v-else>
            <!-- Encabezado del reporte generado + acción -->
            <div
                class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-lg font-semibold tracking-[-0.01em]">
                            {{ period.label }}
                        </h3>
                        <Badge variant="success">Radiografía generada</Badge>
                    </div>
                    <p
                        v-if="
                            scopeLabel || period.preview_summary?.generated_at
                        "
                        class="mt-0.5 text-xs text-muted-foreground"
                    >
                        <span v-if="scopeLabel">{{ scopeLabel }}</span>
                        <span
                            v-if="
                                scopeLabel &&
                                period.preview_summary?.generated_at
                            "
                            >&nbsp;·&nbsp;</span
                        >
                        <span
                            v-if="period.preview_summary?.generated_at"
                            class="tabular-nums"
                            >{{ period.preview_summary.generated_at }}</span
                        >
                    </p>
                </div>
                <Button
                    v-if="previewUrl"
                    as="a"
                    :href="previewUrl"
                    class="shrink-0"
                >
                    <ExternalLink aria-hidden="true" />
                    Ver reporte completo
                </Button>
            </div>

            <!-- Métricas (filtradas si scope=branch/employee) -->
            <div class="border-t border-border">
                <AppKpiStrip
                    v-if="filteredLoading"
                    bare
                    :columns="4"
                    aria-busy="true"
                    aria-label="Cargando datos filtrados…"
                >
                    <AppKpi v-for="n in 4" :key="n" label="Cargando…" loading />
                </AppKpiStrip>
                <AppKpiStrip v-else bare :columns="4">
                    <AppKpi
                        v-for="card in metricCards"
                        :key="card.l"
                        :label="card.l"
                        :value="card.v"
                        :title="String(card.v)"
                    />
                </AppKpiStrip>
            </div>

            <!-- Mini-tabla de empleados (desde la prop preview) -->
            <div
                v-if="preview?.employees?.length"
                class="border-t border-border"
            >
                <div class="px-5 py-3">
                    <h4 class="text-[13px] font-medium text-foreground">
                        Empleados (primeros {{ preview.employees.length }})
                    </h4>
                </div>
                <div class="app-table-content">
                    <table class="app-table">
                        <thead>
                            <tr>
                                <th class="sticky left-0 z-10 bg-muted">
                                    Empleado
                                </th>
                                <th>Sucursal</th>
                                <th class="text-right">Pagos</th>
                                <th class="text-right">Gastos</th>
                                <th class="text-right">Neto</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in preview.employees.slice(0, 10)"
                                :key="row.id"
                            >
                                <td
                                    class="sticky left-0 z-10 bg-card font-medium whitespace-nowrap text-foreground"
                                >
                                    {{ row.employee_name }}
                                </td>
                                <td class="text-muted-foreground">
                                    {{ row.branch_name ?? '—' }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    {{ money(row.total_payments) }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    {{ money(row.total_expenses) }}
                                </td>
                                <td
                                    class="text-right font-semibold whitespace-nowrap text-foreground"
                                >
                                    {{ money(row.net_amount) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </template>
    </section>
</template>
