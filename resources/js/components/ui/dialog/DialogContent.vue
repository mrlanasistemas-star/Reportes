<script setup lang="ts">
/** Primitiva UI: Panel del diálogo centrado con overlay, animaciones y botón de cierre (X) en un portal. */
import type { DialogContentEmits, DialogContentProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { X } from "lucide-vue-next"
import {
  DialogClose,
  DialogContent,
  DialogPortal,
  injectDialogRootContext,
  useForwardPropsEmits,
} from "reka-ui"
import { useModalLayer } from "@/composables/useModalLayer"
import { cn } from "@/lib/utils"
import DialogOverlay from "./DialogOverlay.vue"

defineOptions({
  inheritAttrs: false,
})

const props = withDefaults(defineProps<DialogContentProps & { class?: HTMLAttributes["class"], showCloseButton?: boolean }>(), {
  showCloseButton: true,
})
const emits = defineEmits<DialogContentEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)

// Capa propia: el último diálogo abierto queda encima (también sobre los ErModal).
const rootContext = injectDialogRootContext()
const { zIndex } = useModalLayer(() => rootContext.open.value)
</script>

<template>
  <DialogPortal>
    <DialogOverlay :style="{ zIndex }" />
    <DialogContent
      data-slot="dialog-content"
      :style="{ zIndex: zIndex + 1 }"
      v-bind="{ ...$attrs, ...forwarded }"
      :class="
        cn(
          'bg-card text-card-foreground data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-[0.97] data-[state=open]:zoom-in-[0.96] fixed top-[50%] left-[50%] z-50 grid w-full max-w-[calc(100%-2rem)] translate-x-[-50%] translate-y-[-50%] gap-4 rounded-(--radius-overlay) border p-6 shadow-soft-lg duration-200 ease-out data-[state=closed]:duration-150 sm:max-w-lg',
          props.class,
        )"
    >
      <slot />

      <DialogClose
        v-if="showCloseButton"
        data-slot="dialog-close"
        class="text-muted-foreground absolute top-3.5 right-3.5 inline-flex size-7 items-center justify-center rounded-md transition-[background-color,color,transform] duration-150 hover:bg-hover hover:text-foreground active:scale-[0.94] focus-visible:ring-[3px] focus-visible:ring-ring/30 focus-visible:outline-none disabled:pointer-events-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4"
      >
        <X />
        <span class="sr-only">Cerrar</span>
      </DialogClose>
    </DialogContent>
  </DialogPortal>
</template>
