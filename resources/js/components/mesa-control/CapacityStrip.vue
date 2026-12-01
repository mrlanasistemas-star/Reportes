<script setup lang="ts">
/**
 * CapacityStrip — capacidad y control de la operación del equipo: analistas en
 * meta (sobre las que tienen meta válida), demanda (recibidas, distinta de las
 * procesadas), horas disponibles y Takt time (ritmo de salida necesario del
 * equipo, no por analista). Las definiciones viven en la «i» de cada uno.
 */
import { Clock, Inbox, Timer, Users } from 'lucide-vue-next';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import KpiLabel from '@/components/mesa-control/KpiLabel.vue';
import { count, metricText } from '@/lib/mesaControl';
import type { McTeamBoard } from '@/types/mesaControl';

defineProps<{ capacity: McTeamBoard['capacity']; processed: number }>();
</script>

<template>
    <AppKpiStrip :columns="4" bare>
        <AppKpi
            label="Analistas en meta"
            :value="`${count(capacity.analysts_in_goal)} de ${count(capacity.analysts_evaluable)}`"
            :tone="
                capacity.analysts_evaluable > 0 &&
                capacity.analysts_in_goal < capacity.analysts_evaluable
                    ? 'danger'
                    : 'default'
            "
        >
            <template #label>
                <KpiLabel
                    label="Analistas en meta"
                    :icon="Users"
                    accent="success"
                    hint="Analistas con cumplimiento ≥ 100 % sobre las que tienen meta válida en el periodo."
                />
            </template>
        </AppKpi>
        <AppKpi label="Demanda" :meta="`${count(processed)} procesadas`">
            <template #label>
                <KpiLabel
                    label="Demanda"
                    :icon="Inbox"
                    accent="info"
                    hint="Solicitudes recibidas en el periodo (distinto de las procesadas)."
                />
            </template>
            <template #value>
                <DrillNumber
                    :value="capacity.demand"
                    metric="received"
                    title="Solicitudes recibidas"
                />
            </template>
        </AppKpi>
        <AppKpi
            label="Horas disponibles"
            :value="metricText(capacity.available_hours, 'hours')"
        >
            <template #label>
                <KpiLabel
                    label="Horas disponibles"
                    :icon="Clock"
                    accent="muted"
                    hint="Horas-persona netas del equipo en el periodo."
                />
            </template>
        </AppKpi>
        <AppKpi
            label="Takt time"
            :value="metricText(capacity.takt_minutes, 'minutes')"
        >
            <template #label>
                <KpiLabel
                    label="Takt time"
                    :icon="Timer"
                    accent="warning"
                    hint="Ritmo de salida que necesita el equipo para atender la demanda: una solicitud cada… minutos (no es por analista)."
                />
            </template>
        </AppKpi>
    </AppKpiStrip>
</template>
