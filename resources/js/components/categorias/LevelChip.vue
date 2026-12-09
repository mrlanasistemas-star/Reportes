<script setup lang="ts">
/** LevelChip — nombre de un nivel con el punto de su color. */
defineProps<{ label: string; color: string }>();
</script>

<template>
    <span
        class="inline-flex min-w-0 items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-semibold text-foreground ring-1 ring-inset"
        :style="{
            backgroundColor: `color-mix(in srgb, ${color} 14%, transparent)`,
            '--tw-ring-color': `color-mix(in srgb, ${color} 35%, transparent)`,
        }"
    >
        <span
            class="size-1.5 shrink-0 rounded-full"
            :style="{ backgroundColor: color }"
            aria-hidden="true"
        />
        <span class="truncate">{{ label }}</span>
    </span>
</template>
