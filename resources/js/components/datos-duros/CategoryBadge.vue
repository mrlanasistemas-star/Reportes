<script setup lang="ts">
/**
 * CategoryBadge — etiqueta de la categoría del colaborador. El nombre y el
 * color los define el administrador en el módulo «Categorías», así que se
 * pinta con el color que llega (fondo tenue, punto y texto legibles en claro y
 * oscuro). Sin nombre/color (datos guardados antes) usa el respaldo fijo.
 *
 * - detail: por qué está en esa categoría; scheme: esquema que se le aplicó.
 *   Juntos forman el texto de ayuda: «General: EBITDA ≥ $100,000».
 */
import { computed } from 'vue';
import { categoryChipStyle, resolveCategory } from '@/lib/hardData';

const props = withDefaults(
    defineProps<{
        category: string | null | undefined;
        label?: string | null;
        color?: string | null;
        scheme?: string | null;
        detail?: string | null;
        size?: 'sm' | 'md';
    }>(),
    { label: null, color: null, scheme: null, detail: null, size: 'sm' },
);

const info = computed(() =>
    resolveCategory(props.category, props.label, props.color),
);
const tooltip = computed(
    () =>
        [props.scheme, props.detail].filter(Boolean).join(': ') ||
        info.value.hint ||
        undefined,
);
</script>

<template>
    <span
        :class="[
            'inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full font-semibold',
            size === 'sm' ? 'px-2 py-0.5 text-[11px]' : 'px-2.5 py-1 text-xs',
        ]"
        :style="categoryChipStyle(info.color)"
        :title="tooltip"
    >
        <span
            class="size-1.5 shrink-0 rounded-full"
            :style="{ backgroundColor: info.color }"
            aria-hidden="true"
        />
        <span class="truncate">{{ info.label }}</span>
    </span>
</template>
