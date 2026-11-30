<script setup lang="ts">
/**
 * ResultsStrip — resultados generales del periodo (tablero individual o del
 * equipo): procesadas, autorizadas / rechazadas / canceladas con su
 * participación, monto autorizado, ticket promedio, productividad y minutos
 * por solicitud. Los conteos abren el detalle. Debajo, «sin resultado» y
 * «administrativas» se informan aparte (no son producción).
 */
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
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
        dot: 'bg-success',
    },
    {
        key: 'rejected',
        pct: 'rejected_pct',
        label: 'Rechazadas',
        dot: 'bg-danger',
    },
    {
        key: 'cancelled',
        pct: 'cancelled_pct',
        label: 'Canceladas',
        dot: 'bg-warning',
    },
] as const;
</script>

<template>
    <div class="space-y-2">
        <AppKpiStrip :columns="4">
            <AppKpi
                label="Solicitudes procesadas"
                emphasis
                :loading="loading || !results"
                :meta="goal ? `Meta del periodo: ${count(goal.goal)}` : null"
            >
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
                        ? `${metricText(results[o.pct], 'percent')} de las procesadas`
                        : null
                "
            >
                <template #label>
                    <span
                        class="size-2 shrink-0 rounded-full"
                        :class="o.dot"
                        aria-hidden="true"
                    />
                    {{ o.label }}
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
                meta="Capital aprobado, no necesariamente colocado"
            />
            <AppKpi
                label="Ticket promedio"
                :loading="loading || !results"
                :value="
                    results
                        ? metricText(results.average_ticket, 'moneyCents')
                        : null
                "
                :meta="
                    results && isMissing(results.average_ticket)
                        ? reasonHint(results.average_ticket.reason)
                        : 'Monto ÷ autorizadas'
                "
            />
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
            />
            <AppKpi
                label="Minutos por solicitud"
                :loading="loading || !results"
                :value="
                    results
                        ? metricText(results.minutes_per_request, 'minutes')
                        : null
                "
                meta="Tiempo de jornada por solicitud"
            />
        </AppKpiStrip>

        <p
            v-if="
                results && (results.without_outcome || results.administrative)
            "
            class="flex flex-wrap gap-x-4 gap-y-1 px-1 text-xs text-muted-foreground"
        >
            <span v-if="results.without_outcome">
                Sin resultado (por clasificar):
                <DrillNumber
                    class="font-medium text-foreground"
                    :value="results.without_outcome"
                    metric="without_outcome"
                    title="Sin resultado (por clasificar)"
                />
            </span>
            <span v-if="results.administrative">
                Administrativas sin trabajo:
                <DrillNumber
                    class="font-medium text-foreground"
                    :value="results.administrative"
                    metric="administrative"
                    title="Administrativas sin trabajo"
                />
            </span>
            <span>No cuentan como procesadas.</span>
        </p>
    </div>
</template>
