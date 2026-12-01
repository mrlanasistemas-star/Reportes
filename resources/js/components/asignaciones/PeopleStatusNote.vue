<script setup lang="ts">
/**
 * PeopleStatusNote — indicador mínimo de la conexión con MR LANA PEOPLE
 * (punto de color + texto corto). No se muestra si People no está configurado.
 *
 * Props:
 * - status: estado de la conexión (del controlador).
 */
import { computed } from 'vue';
import type { PeopleStatus } from '@/types/asignaciones';

const props = defineProps<{ status: PeopleStatus }>();

/** Texto y color del punto según el estado. */
const state = computed(() => {
    if (!props.status.connected) {
        return { text: 'People sin conexión', dot: 'bg-danger' };
    }

    return props.status.stale
        ? { text: 'People: última copia', dot: 'bg-warning' }
        : { text: 'People conectado', dot: 'bg-success' };
});

/** Hora de la última lectura, para el `title`. */
const syncedAt = computed(() => {
    if (!props.status.synced_at) {
        return undefined;
    }

    const d = new Date(props.status.synced_at);

    return Number.isNaN(d.getTime())
        ? undefined
        : `Leído ${d.toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' })}`;
});
</script>

<template>
    <p
        v-if="status.configured"
        class="inline-flex items-center gap-1.5 text-xs text-muted-foreground"
        :title="syncedAt"
    >
        <span
            class="size-2 rounded-full"
            :class="state.dot"
            aria-hidden="true"
        />
        {{ state.text }}
    </p>
</template>
