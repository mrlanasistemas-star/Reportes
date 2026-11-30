<script setup lang="ts">
/**
 * Encabezado compacto de cada etapa del flujo Histórico general: ícono de la etapa,
 * título pequeño, una línea de ayuda y, si hay explicación larga, un botón «?» que
 * la abre en un popover (no ocupa espacio en la página). Slot a la derecha para
 * acciones. Sin emits ni rutas.
 */
import { CircleHelp } from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { STEP_ICONS } from './stepMeta';

/**
 * Props: `step` clave de la etapa (elige el ícono); `title`; `hint` una línea de
 * ayuda; `description` explicación completa (va en el popover «?»).
 */
const props = defineProps<{
    step?: string;
    title: string;
    hint?: string;
    description?: string;
}>();

const icon = computed(() => (props.step ? STEP_ICONS[props.step] : null));
</script>

<template>
    <div
        class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-6"
    >
        <div class="flex min-w-0 items-center gap-3">
            <span
                v-if="icon"
                class="flex size-9 shrink-0 items-center justify-center rounded-lg border border-border bg-card text-primary shadow-soft-xs"
                aria-hidden="true"
            >
                <component :is="icon" class="size-[18px]" />
            </span>
            <div class="min-w-0">
                <div class="flex items-center gap-1">
                    <h2 class="text-sm font-semibold text-foreground">
                        {{ title }}
                    </h2>
                    <Popover v-if="description">
                        <PopoverTrigger as-child>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                class="size-6 text-muted-foreground hover:text-foreground"
                                :aria-label="`Más información: ${title}`"
                            >
                                <CircleHelp
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent
                            align="start"
                            class="w-80 max-w-[calc(100vw-2rem)] p-3 text-[13px] leading-relaxed text-muted-foreground"
                        >
                            {{ description }}
                        </PopoverContent>
                    </Popover>
                </div>
                <p
                    v-if="hint"
                    class="truncate text-xs text-muted-foreground"
                    :title="hint"
                >
                    {{ hint }}
                </p>
            </div>
        </div>
        <div
            v-if="$slots.default"
            class="flex shrink-0 flex-wrap items-center gap-2"
        >
            <slot />
        </div>
    </div>
</template>
