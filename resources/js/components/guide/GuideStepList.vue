<script setup lang="ts">
/**
 * GuideStepList — instrucciones numeradas de un paso del manual.
 *
 * La usa GuideManual.
 *
 * Props:
 * - steps: textos de cada instrucción, en orden (admiten **negritas**).
 */
import GuideRichText from './GuideRichText.vue';

defineProps<{ steps: string[] }>();
</script>

<template>
    <ol class="space-y-3">
        <li v-for="(step, i) in steps" :key="i" class="flex items-start gap-3">
            <span
                class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-selected text-xs font-semibold text-primary tabular-nums"
                aria-hidden="true"
                >{{ i + 1 }}</span
            >
            <span class="text-[15px] leading-7 text-foreground"
                ><GuideRichText :text="step"
            /></span>
        </li>
    </ol>
</template>
