<script setup lang="ts">
/** Primitiva UI: Texto secundario/descripción bajo el título de la tarjeta. */
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()
</script>

<template>
  <p
    data-slot="card-description"
    :class="cn('text-muted-foreground text-[13px] leading-relaxed', props.class)"
  >
    <slot />
  </p>
</template>
