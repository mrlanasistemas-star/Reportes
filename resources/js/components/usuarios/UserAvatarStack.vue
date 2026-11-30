<script setup lang="ts">
/**
 * UserAvatarStack — iniciales superpuestas de los usuarios de un rol
 * (máximo `max`, el resto como «+N»). Solo visual: el nombre completo va en
 * el título de cada círculo y la cuenta total la anuncia quien lo usa.
 *
 * Props:
 * - users: usuarios (id, nombre y si está bloqueado).
 * - max: círculos visibles antes de «+N» (por defecto 3).
 */
import { computed } from 'vue';
import { initialsOf } from './users';

const props = withDefaults(
    defineProps<{
        users: { id: number; name: string; blocked?: boolean }[];
        max?: number;
    }>(),
    { max: 3 },
);

const shown = computed(() => props.users.slice(0, props.max));
const rest = computed(() => Math.max(0, props.users.length - props.max));
</script>

<template>
    <span v-if="users.length" class="flex -space-x-1.5" aria-hidden="true">
        <span
            v-for="u in shown"
            :key="u.id"
            class="flex size-6 items-center justify-center rounded-full border-2 border-card bg-muted text-[10px] font-semibold text-foreground"
            :class="u.blocked ? 'opacity-50' : ''"
            :title="u.name"
            >{{ initialsOf(u.name) }}</span
        >
        <span
            v-if="rest"
            class="flex size-6 items-center justify-center rounded-full border-2 border-card bg-muted text-[10px] font-semibold text-muted-foreground tabular-nums"
            >+{{ rest }}</span
        >
    </span>
</template>
