<script setup lang="ts">
/** Primitiva UI: Tarjeta contenedora (shadcn-vue) con borde, fondo y sombra para agrupar contenido. */
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()
</script>

<template>
  <div
    data-slot="card"
    :class="
      cn(
        'bg-card text-card-foreground flex flex-col gap-5 rounded-xl border border-border py-5 shadow-soft-xs',
        props.class,
      )
    "
  >
    <slot />
  </div>
</template>
