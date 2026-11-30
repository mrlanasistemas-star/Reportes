<script setup lang="ts">
/**
 * Encabezado de sección de cada etapa del flujo Histórico general (contexto
 * corto, título y descripción) con un slot a la derecha para acciones. Sin
 * emits ni rutas.
 */
/** Props: `eyebrow` contexto corto (p. ej. «Etapa 1»); `title`; `description` opcional. */
defineProps<{ eyebrow?: string; title: string; description?: string }>();
</script>

<template>
    <div
        class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between sm:gap-6"
    >
        <div class="min-w-0">
            <p v-if="eyebrow" class="text-xs text-muted-foreground">
                {{ eyebrow }}
            </p>
            <h2
                class="text-base font-semibold tracking-[-0.01em] text-foreground"
                :class="eyebrow ? 'mt-0.5' : ''"
            >
                {{ title }}
            </h2>
            <p
                v-if="description"
                class="mt-1 max-w-3xl text-[13px] leading-relaxed text-muted-foreground"
            >
                {{ description }}
            </p>
        </div>
        <div
            v-if="$slots.default"
            class="flex shrink-0 flex-wrap items-center gap-2"
        >
            <slot />
        </div>
    </div>
</template>
