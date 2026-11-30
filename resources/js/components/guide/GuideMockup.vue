<script setup lang="ts">
/**
 * GuideMockup — marco de "ventana" ilustrativa para las capturas simuladas del manual.
 *
 * Lo usa GuideManual. El contenido simulado se pasa por el slot por defecto.
 *
 * Props:
 * - title: texto de la barra de título de la ventana.
 */
defineProps<{ title: string }>();
</script>

<template>
    <figure
        class="overflow-hidden rounded-xl border border-border bg-card"
        role="img"
        :aria-label="`Ilustración de la pantalla ${title}`"
    >
        <div
            class="flex items-center gap-1.5 border-b border-border bg-muted px-3 py-2"
        >
            <span class="size-2 rounded-full bg-border"></span>
            <span class="size-2 rounded-full bg-border"></span>
            <span class="size-2 rounded-full bg-border"></span>
            <span
                class="ml-2 truncate text-[11px] font-medium text-muted-foreground"
                >{{ title }}</span
            >
        </div>
        <div class="bg-muted/50 p-4">
            <slot />
        </div>
    </figure>
</template>
