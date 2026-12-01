<script setup lang="ts">
/**
 * ResultsStrip — resultados generales del periodo (tablero individual o del
 * equipo): procesadas, autorizadas / rechazadas / canceladas con su
 * participación, monto autorizado, ticket promedio, productividad y minutos
 * por solicitud. Cada indicador lleva su icono y acento; las explicaciones
 * viven en la «i» (InfoTip), no como subtítulo. Los conteos abren el detalle.
 * Debajo, «sin resultado» y «administrativas» se informan aparte (no son
 * producción).
 */
import {
    Ban,
    CircleCheck,
    CircleX,
    FileStack,
    Gauge,
    HandCoins,
    ReceiptText,
    Timer,
} from 'lucide-vue-next';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import KpiLabel from '@/components/mesa-control/KpiLabel.vue';
import { count, isMissing, metricText, reasonHint } from '@/lib/mesaControl';
import type { McGoal, McResults } from '@/types/mesaControl';

defineProps<{
    results: McResults | null;
    goal: McGoal | null;
    loading?: boolean;
}>();

const OUTCOMES = [
    {
        key: 'approved',
        pct: 'approved_pct',
        label: 'Autorizadas',
        icon: CircleCheck,
        accent: 'success',
    },
    {
        key: 'rejected',
        pct: 'rejected_pct',
        label: 'Rechazadas',
        icon: CircleX,
        accent: 'danger',
    },
    {
        key: 'cancelled',
        pct: 'cancelled_pct',
        label: 'Canceladas',
        icon: Ban,
        accent: 'warning',
    },
] as const;

/** Nota de una cifra que falta: su motivo; si no falta, nada. */
function missingNote(metric: McResults['average_ticket']): string | null {
    return isMissing(metric) ? reasonHint(metric.reason) : null;
}
</script>

<template>
    <div class="space-y-2">
        <AppKpiStrip :columns="4">
            <AppKpi
                label="Solicitudes procesadas"
                emphasis
                :loading="loading || !results"
                :meta="goal ? `Meta ${count(goal.goal)}` : null"
            >
                <template #label>
                    <KpiLabel
                        label="Procesadas"
                        :icon="FileStack"
                        accent="success"
                        hint="Autorizadas + rechazadas + canceladas con trabajo de la analista. Cada solicitud cuenta una sola vez, en el periodo de su cierre."
                    />
                </template>
                <template v-if="results" #value>
                    <DrillNumber
                        :value="results.processed"
                        metric="processed"
                        title="Solicitudes procesadas"
                    />
                </template>
            </AppKpi>
            <AppKpi
                v-for="o in OUTCOMES"
                :key="o.key"
                :label="o.label"
                :loading="loading || !results"
                :meta="
                    results
                        ? `${metricText(results[o.pct], 'percent')} del total`
                        : null
                "
            >
                <template #label>
                    <KpiLabel
                        :label="o.label"
                        :icon="o.icon"
                        :accent="o.accent"
                    />
                </template>
                <template v-if="results" #value>
                    <DrillNumber
                        :value="results[o.key]"
                        :metric="o.key"
                        :title="o.label"
                    />
                </template>
            </AppKpi>
            <AppKpi
                label="Monto autorizado"
                :loading="loading || !results"
                :value="
                    results
                        ? metricText(
                              {
                                  value: results.authorized_amount,
                                  reason: null,
                              },
                              'money',
                          )
                        : null
                "
            >
                <template #label>
                    <KpiLabel
                        label="Monto autorizado"
                        :icon="HandCoins"
                        accent="info"
                        hint="Capital aprobado en las autorizadas del periodo; no necesariamente colocado."
                    />
                </template>
            </AppKpi>
            <AppKpi
                label="Ticket promedio"
                :loading="loading || !results"
                :value="
                    results
                        ? metricText(results.average_ticket, 'moneyCents')
                        : null
                "
            >
                <template #label>
                    <KpiLabel
                        label="Ticket promedio"
                        :icon="ReceiptText"
                        accent="info"
                        :hint="
                            [
                                'Monto autorizado ÷ número de autorizadas.',
                                results
                                    ? missingNote(results.average_ticket)
                                    : null,
                            ]
                                .filter(Boolean)
                                .join('\n')
                        "
                    />
                </template>
            </AppKpi>
            <AppKpi
                label="Productividad"
                :loading="loading || !results"
                :value="
                    results
                        ? isMissing(results.productivity)
                            ? metricText(results.productivity, 'decimal')
                            : `${metricText(results.productivity, 'decimal')} sol/h`
                        : null
                "
                :meta="
                    results
                        ? `${metricText(results.net_hours, 'hours')} netas`
                        : null
                "
            >
                <template #label>
                    <KpiLabel
                        label="Productividad"
                        :icon="Gauge"
                        accent="warning"
                        hint="Procesadas ÷ horas netas trabajadas."
                    />
                </template>
            </AppKpi>
            <AppKpi
                label="Minutos por solicitud"
                :loading="loading || !results"
                :value="
                    results
                        ? metricText(results.minutes_per_request, 'minutes')
                        : null
                "
            >
                <template #label>
                    <KpiLabel
                        label="Min. por solicitud"
                        :icon="Timer"
                        accent="muted"
                        hint="Tiempo de jornada por solicitud: 60 ÷ productividad (sin redondear)."
                    />
                </template>
            </AppKpi>
        </AppKpiStrip>

        <p
            v-if="
                results && (results.without_outcome || results.administrative)
            "
            class="flex flex-wrap items-center gap-x-4 gap-y-1 px-1 text-xs text-muted-foreground"
        >
            <span v-if="results.without_outcome">
                Sin resultado:
                <DrillNumber
                    class="font-medium text-foreground"
                    :value="results.without_outcome"
                    metric="without_outcome"
                    title="Sin resultado (por clasificar)"
                />
            </span>
            <span v-if="results.administrative">
                Administrativas:
                <DrillNumber
                    class="font-medium text-foreground"
                    :value="results.administrative"
                    metric="administrative"
                    title="Administrativas sin trabajo"
                />
            </span>
            <InfoTip
                text="Cerradas sin resultado (por clasificar) y administrativas sin trabajo. No cuentan como procesadas."
                label="Acerca de las no procesadas"
            />
        </p>
    </div>
</template>
