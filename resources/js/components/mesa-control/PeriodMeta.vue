<script setup lang="ts">
/**
 * PeriodMeta — metadatos del encabezado: periodo consultado, hora de
 * actualización en Chat Manager, «En curso» si el periodo sigue abierto (avance
 * al momento) y aviso de datos de ejemplo en modo local.
 */
import { Badge } from '@/components/ui/badge';
import { dateTime } from '@/lib/mesaControl';
import type { McPeriod } from '@/types/mesaControl';

defineProps<{ period: McPeriod | null; sample?: boolean }>();
</script>

<template>
    <span v-if="period" class="font-medium text-foreground">{{
        period.label
    }}</span>
    <span
        v-if="period?.open"
        class="inline-flex items-center gap-1.5 text-success"
        title="El periodo sigue abierto: las cifras son el avance al momento."
    >
        <span class="app-live-dot text-success" aria-hidden="true" />
        En curso
    </span>
    <span v-if="period">
        Actualizado {{ dateTime(period.generated_at, period.timezone) }}
    </span>
    <Badge
        v-if="sample"
        variant="warning"
        title="CHATMANAGER_FAKE=true: cifras de ejemplo del requerimiento, no son reales."
    >
        Datos de ejemplo
    </Badge>
</template>
