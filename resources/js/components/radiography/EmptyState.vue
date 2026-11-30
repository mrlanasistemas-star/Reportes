<script setup lang="ts">
/**
 * EmptyState — aviso de "sin datos" con título y descripción.
 *
 * Se usa en las pestañas de la radiografía, en ReportesMensuales/Preview y en
 * pasos del Histórico general. Delega en `AppEmptyState` (sistema visual).
 *
 * Props:
 * - title: mensaje principal.
 * - description: explicación opcional.
 */
import AppEmptyState from '@/components/app/AppEmptyState.vue';

defineProps<{ title: string; description?: string }>();
</script>

<template>
    <AppEmptyState :title="title" :message="description ?? ''" />
</template>
