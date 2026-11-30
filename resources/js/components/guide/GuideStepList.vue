<script setup lang="ts">
/**
 * GuideStepList — lista numerada de pasos para el manual de la guía.
 *
 * La usa GuideManual.
 *
 * Props:
 * - steps: textos de cada paso, en orden.
 */
defineProps<{ steps: string[] }>();
</script>

<template>
    <ol class="mt-4 space-y-3">
        <li v-for="(step, i) in steps" :key="i" class="flex items-start gap-3">
            <span
                class="flex size-6 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground"
                >{{ i + 1 }}</span
            >
            <span class="pt-0.5 text-sm leading-6 text-muted-foreground">{{
                step
            }}</span>
        </li>
    </ol>
</template>
