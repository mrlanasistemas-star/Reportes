<script setup lang="ts">
/**
 * GuideButtonChip — muestra el nombre de un botón del sistema y qué hace.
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
        class="flex items-start gap-2.5 rounded-xl border border-border bg-card px-3 py-2.5"
    >
        <span
            class="mt-0.5 rounded-lg bg-foreground px-2 py-1 text-[11px] font-semibold text-background"
            >{{ name }}</span
        >
        <span class="text-xs leading-5 text-muted-foreground">{{ desc }}</span>
    </div>
</template>
