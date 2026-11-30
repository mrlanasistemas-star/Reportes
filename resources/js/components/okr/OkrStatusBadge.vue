<script setup lang="ts">
/**
 * OkrStatusBadge — insignia semántica del módulo OKR (sección AS): semáforo
 * de salud, estado del ciclo de vida o resultado final. Colores suaves; el
 * texto siempre acompaña al color (accesibilidad, nunca solo color). Usa las
 * variantes semánticas de Badge (DESIGN.md §8). Si el valor es nulo o
 * desconocido muestra "—".
 *
 * Se usa en OkrRiskProjectionPanel, OkrWeeklyHistory, OkrGestorTable,
 * OkrKpiResultsTable, OkrObjectiveSummary y OkrTrackingHeader, entre otros.
 *
 * Props:
 * - kind: 'lifecycle' (borrador/activo/cerrado/cancelado), 'health'
 *   (semáforo) o 'final' (cumplido/parcial/no cumplido).
 * - value: clave del estado que llega del servidor (o null).
 */
import {
    AlertTriangle,
    CheckCircle2,
    TrendingDown,
    TrendingUp,
} from 'lucide-vue-next';
import type { Component } from 'vue';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';

const props = defineProps<{
    kind: 'lifecycle' | 'health' | 'final';
    value: string | null;
}>();

type Variant = 'success' | 'warning' | 'danger' | 'info' | 'muted' | 'outline';
type Entry = { label: string; variant: Variant; icon?: Component };

/** Etiqueta y variante semántica por estado del ciclo de vida. */
const lifecycleMap: Record<string, Entry> = {
    draft: { label: 'Borrador', variant: 'muted' },
    active: { label: 'Activo', variant: 'success' },
    closed: { label: 'Cerrado', variant: 'outline' },
    cancelled: { label: 'Cancelado', variant: 'danger' },
};

/** Etiqueta, variante e ícono por estado del semáforo de salud. */
const healthMap: Record<string, Entry> = {
    ahead: { label: 'Adelantado', variant: 'success', icon: TrendingUp },
    on_track: { label: 'En trayectoria', variant: 'info', icon: CheckCircle2 },
    risk: { label: 'En riesgo', variant: 'warning', icon: AlertTriangle },
    off_track: {
        label: 'Fuera de trayectoria',
        variant: 'danger',
        icon: TrendingDown,
    },
};

/** Etiqueta y variante por resultado final del OKR. */
const finalMap: Record<string, Entry> = {
    completed: { label: 'Cumplido', variant: 'success' },
    partially_completed: { label: 'Parcialmente cumplido', variant: 'warning' },
    not_completed: { label: 'No cumplido', variant: 'danger' },
};

/** Configuración de la insignia según kind y value; null si no aplica. */
const resolved = computed<Entry | null>(() => {
    if (!props.value) {
        return null;
    }

    if (props.kind === 'lifecycle') {
        return lifecycleMap[props.value] ?? null;
    }

    if (props.kind === 'final') {
        return finalMap[props.value] ?? null;
    }

    return healthMap[props.value] ?? null;
});
</script>

<template>
    <Badge v-if="resolved" :variant="resolved.variant">
        <component
            :is="resolved.icon"
            v-if="resolved.icon"
            aria-hidden="true"
        />
        {{ resolved.label }}
    </Badge>
    <span v-else class="text-xs text-muted-foreground">—</span>
</template>
