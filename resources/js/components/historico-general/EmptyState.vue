<script setup lang="ts">
/**
 * Estado vacío genérico del flujo Histórico general: ícono de bandeja, título,
 * descripción opcional y un slot para acciones. Sin emits ni llamadas a rutas.
 */
import { Inbox } from 'lucide-vue-next';

/** Props: `title` texto principal; `description` explicación opcional. */
defineProps<{ title: string; description?: string }>();
</script>

<template>
    <div
        class="flex flex-col items-center rounded-xl border border-dashed border-border bg-card px-6 py-10 text-center"
    >
        <div
            class="flex size-10 items-center justify-center rounded-lg bg-muted text-muted-foreground"
            aria-hidden="true"
        >
            <Inbox class="size-5" />
        </div>
        <h3 class="mt-3 text-sm font-semibold text-foreground">
            {{ title }}
        </h3>
        <p
            v-if="description"
            class="mt-1 max-w-md text-[13px] leading-relaxed text-muted-foreground"
        >
            {{ description }}
        </p>
        <slot />
    </div>
</template>
