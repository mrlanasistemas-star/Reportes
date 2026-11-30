<script setup lang="ts">
/**
 * GuideRichText — pinta un texto del manual con sus **negritas** (nombres de
 * botones o pantallas) sin usar v-html. Lo usa GuideManual.
 *
 * Props:
 * - text: texto con marcas `**…**` (ver manualSteps.ts).
 */
import { computed } from 'vue';
import { richText } from './manualSteps';

const props = defineProps<{ text: string }>();
const parts = computed(() => richText(props.text));
</script>

<template>
    <template v-for="(part, i) in parts" :key="i">
        <strong v-if="part.bold" class="font-semibold text-foreground">{{
            part.text
        }}</strong>
        <template v-else>{{ part.text }}</template>
    </template>
</template>
