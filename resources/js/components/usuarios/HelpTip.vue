<script setup lang="ts">
/**
 * HelpTip — ícono «?» que muestra una aclaración en tooltip (al pasar el
 * cursor o enfocarlo con teclado). Sustituye las notas largas al pie en
 * Usuarios y Roles y permisos.
 *
 * Props:
 * - text: aclaración.
 * - label: nombre accesible del botón (por defecto «Más información»).
 */
import { CircleHelp } from 'lucide-vue-next';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

withDefaults(defineProps<{ text: string; label?: string }>(), {
    label: 'Más información',
});
</script>

<template>
    <TooltipProvider :delay-duration="150">
        <Tooltip>
            <TooltipTrigger as-child>
                <button
                    type="button"
                    class="inline-flex size-5 shrink-0 items-center justify-center rounded-full text-muted-foreground transition-colors duration-150 hover:text-foreground"
                    :aria-label="label"
                    @click.stop.prevent
                >
                    <CircleHelp class="size-3.5" aria-hidden="true" />
                </button>
            </TooltipTrigger>
            <TooltipContent class="z-(--z-popover) max-w-72 text-left">
                {{ text }}
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>
</template>
