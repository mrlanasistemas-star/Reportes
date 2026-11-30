<script setup lang="ts">
/** Primitiva UI: Pie de la tarjeta (shadcn-vue), normalmente para acciones. */
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()
</script>

<template>
  <div
    data-slot="card-footer"
    :class="cn('flex items-center px-5 [.border-t]:pt-4', props.class)"
  >
    <slot />
  </div>
</template>
