<script setup lang="ts">
/**
 * PeriodStatusBadge — estado de un periodo como Badge de color con icono
 * (Disponible / Requiere revisión / Cerrado). El icono acompaña al color para
 * que el estado no dependa solo del color.
 *
 * Se usa en OperativeMonthsList y AutoPeriodsList (pantalla Periodos).
 *
 * Props:
 * - period: periodo con `is_closed` y `can_close`.
 */
import { CircleCheck, Lock, TriangleAlert } from 'lucide-vue-next';
import { computed } from 'vue';
import {
    getStatusLabel,
    getStatusVariant,
} from '@/components/periodos/periodFormat';
import { Badge } from '@/components/ui/badge';

const props = defineProps<{
    period: { is_closed?: boolean; can_close?: boolean };
}>();

/** Variante semántica del Badge. */
const variant = computed(() => getStatusVariant(props.period));

/** Icono según el estado. */
const icon = computed(
    () =>
        ({ muted: Lock, warning: TriangleAlert, success: CircleCheck })[
            variant.value
        ],
);
</script>

<template>
    <Badge :variant="variant">
        <component :is="icon" aria-hidden="true" />
        {{ getStatusLabel(period) }}
    </Badge>
</template>
