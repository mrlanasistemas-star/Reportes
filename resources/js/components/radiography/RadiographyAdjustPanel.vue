<script setup lang="ts">
/**
 * RadiographyAdjustPanel — contenedor plegable de un ajuste temporal de OPEX
 * (gestor, sucursal o general) en ReportesMensuales/Preview.
 *
 * Antes el formulario ocupaba siempre ~280 px arriba de las pestañas. Ahora es
 * una fila compacta (título + estado) que se despliega al pulsarla. Si hay un
 * ajuste aplicado se abre sola y lo indica con una insignia, para que nunca
 * quede oculto un ajuste que está cambiando las cifras. El contenido (slot) es
 * el mismo formulario/tarjeta de siempre: no cambia ninguna lógica.
 *
 * Props:
 * - title: «Ajuste temporal general», «… de la sucursal», «… del gestor».
 * - applied: hay un ajuste aplicado (abre el panel y muestra «Activo»).
 * - appliedLabel: texto de la insignia cuando está aplicado (p. ej. «+$200.00»).
 */
import { ChevronDown, SlidersHorizontal } from 'lucide-vue-next';
import { ref, useId, watch } from 'vue';
import { Badge } from '@/components/ui/badge';

const props = defineProps<{
    title: string;
    applied: boolean;
    appliedLabel?: string;
}>();

const open = ref(props.applied);
const bodyId = useId();

/** Un ajuste recién aplicado deja el panel abierto. */
watch(
    () => props.applied,
    (isApplied) => {
        if (isApplied) {
            open.value = true;
        }
    },
);
</script>

<template>
    <section
        class="rounded-xl border bg-card"
        :class="applied ? 'border-primary/40' : 'border-border'"
    >
        <button
            type="button"
            class="flex w-full items-center gap-3 rounded-xl px-4 py-2.5 text-left transition-colors duration-150 hover:bg-hover"
            :aria-expanded="open"
            :aria-controls="bodyId"
            @click="open = !open"
        >
            <SlidersHorizontal
                class="size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
            <span class="min-w-0 flex-1">
                <span class="text-sm font-medium text-foreground">{{
                    title
                }}</span>
                <span
                    class="ml-2 hidden text-xs text-muted-foreground sm:inline"
                    >Solo afecta esta vista y sus descargas</span
                >
            </span>
            <Badge v-if="applied" variant="success" class="tabular-nums">
                Activo{{ appliedLabel ? ` · ${appliedLabel}` : '' }}
            </Badge>
            <ChevronDown
                class="size-4 shrink-0 text-muted-foreground transition-transform duration-200"
                :class="open ? 'rotate-180' : ''"
                aria-hidden="true"
            />
        </button>
        <Transition
            enter-active-class="transition-[opacity,transform] duration-(--duration-base) ease-(--ease-out) motion-reduce:transition-none"
            enter-from-class="-translate-y-1 opacity-0"
        >
            <div
                v-show="open"
                :id="bodyId"
                class="border-t border-border px-4 py-4 sm:px-5"
            >
                <slot />
            </div>
        </Transition>
    </section>
</template>
