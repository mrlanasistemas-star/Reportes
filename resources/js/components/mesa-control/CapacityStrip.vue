<script setup lang="ts">
/**
 * CapacityStrip — capacidad y control de la operación del equipo: analistas en
 * meta (sobre las que tienen meta válida), demanda (recibidas, distinta de las
 * procesadas), horas disponibles y Takt time (ritmo de salida necesario del
 * equipo, no por analista).
 */
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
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
            meta="Con cumplimiento ≥ 100 %"
        />
        <AppKpi
            label="Demanda"
            :meta="`Recibidas · ${count(processed)} procesadas`"
        >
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
            meta="Horas-persona netas"
        />
        <AppKpi
            label="Takt time"
            :value="metricText(capacity.takt_minutes, 'minutes')"
            meta="Una solicitud cada… (equipo)"
        />
    </AppKpiStrip>
</template>
