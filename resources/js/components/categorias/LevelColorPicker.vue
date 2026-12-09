<script setup lang="ts">
/**
 * LevelColorPicker — color de un nivel: una paleta corta para elegir (sin
 * selector libre). Si el nivel ya trae un color fuera de la paleta, se muestra
 * como una opción más.
 */
import { Check } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { LEVEL_COLORS } from './categorias';

const color = defineModel<string>({ required: true });
defineProps<{ label?: string }>();

const open = ref(false);

const options = computed(() => {
    const current = color.value.toLowerCase();

    return LEVEL_COLORS.some((c) => c.hex === current)
        ? LEVEL_COLORS
        : [{ hex: current, name: 'Color actual' }, ...LEVEL_COLORS];
});

function pick(hex: string): void {
    color.value = hex;
    open.value = false;
}
</script>

<template>
    <Popover v-model:open="open">
        <PopoverTrigger as-child>
            <button
                type="button"
                class="flex size-9 shrink-0 items-center justify-center rounded-md border border-input bg-card shadow-soft-xs transition-[border-color,transform] duration-150 hover:border-foreground/20 focus-visible:ring-[3px] focus-visible:ring-ring/25 focus-visible:outline-none active:scale-[0.97]"
                :aria-label="`Cambiar el color${label ? ` de ${label}` : ''}`"
                title="Cambiar color"
            >
                <span
                    class="size-4 rounded-full"
                    :style="{ backgroundColor: color }"
                    aria-hidden="true"
                />
            </button>
        </PopoverTrigger>
        <PopoverContent align="start" class="w-auto p-3">
            <p class="mb-2 text-xs font-medium text-muted-foreground">
                Color del nivel
            </p>
            <div class="grid grid-cols-5 gap-2">
                <button
                    v-for="c in options"
                    :key="c.hex"
                    type="button"
                    class="flex size-8 items-center justify-center rounded-full transition-transform duration-150 hover:scale-110 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-popover focus-visible:outline-none active:scale-95"
                    :style="{ backgroundColor: c.hex }"
                    :title="c.name"
                    :aria-label="c.name"
                    :aria-pressed="c.hex === color.toLowerCase()"
                    @click="pick(c.hex)"
                >
                    <Check
                        v-if="c.hex === color.toLowerCase()"
                        class="size-4 text-white"
                        aria-hidden="true"
                    />
                </button>
            </div>
        </PopoverContent>
    </Popover>
</template>
