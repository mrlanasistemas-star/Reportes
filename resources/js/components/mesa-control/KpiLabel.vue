<script setup lang="ts">
/**
 * KpiLabel — etiqueta de un indicador de Mesa de Control (slot `label` de
 * AppKpi): chip con icono lucide en el color del acento, el nombre y, si
 * hay explicación, su «i» (InfoTip) en lugar de un subtítulo.
 */
import type { Component } from 'vue';
import type { McAccent } from '@/components/mesa-control/accents';
import { accentChip } from '@/components/mesa-control/accents';
import InfoTip from '@/components/mesa-control/InfoTip.vue';

defineProps<{
    label: string;
    icon: Component;
    accent: McAccent;
    hint?: string | null;
}>();
</script>

<template>
    <span
        class="inline-flex size-6 shrink-0 items-center justify-center rounded-sm"
        :class="accentChip(accent)"
        aria-hidden="true"
    >
        <component :is="icon" class="size-3.5" />
    </span>
    <span class="min-w-0 truncate">{{ label }}</span>
    <InfoTip v-if="hint" :text="hint" :label="`Acerca de ${label}`" />
</template>
