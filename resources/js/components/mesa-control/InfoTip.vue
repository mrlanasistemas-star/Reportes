<script setup lang="ts">
/**
 * InfoTip — la «i» junto a una etiqueta: la explicación de una cifra vive aquí
 * y no como párrafo bajo el indicador. Es un popover (abre con clic y con
 * toque, no solo al pasar el ratón), en la capa --z-popover y con
 * collisionPadding de 8 px (PopoverContent), así no choca con el borde ni con
 * otros flotantes. Área táctil de 28 px en pantallas táctiles.
 *
 * Props:
 * - text: explicación (una o varias líneas separadas por \n).
 * - label: nombre accesible del disparador («Acerca de …»).
 */
import { Info } from 'lucide-vue-next';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';

withDefaults(defineProps<{ text: string; label?: string }>(), {
    label: 'Más información',
});
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <button
                type="button"
                class="relative inline-flex size-4 shrink-0 items-center justify-center rounded-full text-muted-foreground/80 transition-colors duration-(--duration-fast) outline-none before:absolute before:-inset-1.5 before:content-[''] hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:before:-inset-2.5"
                :aria-label="label"
                data-info-tip
                @click.stop
            >
                <Info class="size-3.5" aria-hidden="true" />
            </button>
        </PopoverTrigger>
        <PopoverContent
            class="w-72 p-3 text-xs leading-relaxed text-pretty whitespace-pre-line"
            :side-offset="6"
            @click.stop
        >
            {{ text }}
        </PopoverContent>
    </Popover>
</template>
