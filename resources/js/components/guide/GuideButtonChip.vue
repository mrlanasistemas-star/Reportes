<script setup lang="ts">
/**
 * GuideButtonChip — nombre de un botón del sistema y qué hace, en un renglón.
 *
 * Lo usa GuideManual para explicar los botones de cada pantalla.
 *
 * Props:
 * - name: texto del botón tal como aparece en la app.
 * - desc: explicación de su función.
 */
defineProps<{ name: string; desc: string }>();
</script>

<template>
    <div
        class="flex flex-col gap-1 py-3 sm:flex-row sm:items-baseline sm:gap-4"
    >
        <span class="shrink-0 sm:w-44">
            <span
                class="inline-block rounded-md border border-border bg-card px-2 py-0.5 text-[13px] font-medium text-foreground shadow-soft-xs"
                >{{ name }}</span
            >
        </span>
        <span class="text-sm leading-6 text-muted-foreground">{{ desc }}</span>
    </div>
</template>
