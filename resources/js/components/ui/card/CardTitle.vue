<script setup lang="ts">
/** Primitiva UI: Título de la tarjeta (shadcn-vue). */
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()
</script>

<template>
  <h3
    data-slot="card-title"
    :class="cn('text-[0.9375rem] leading-snug font-semibold tracking-[-0.01em]', props.class)"
  >
    <slot />
  </h3>
</template>
