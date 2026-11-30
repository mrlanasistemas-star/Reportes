<script setup lang="ts">
/**
 * DrillNumber — cifra que abre el detalle de las solicitudes que la integran
 * (drill-down). Cuenta hasta su valor al aparecer; con valor 0 o sin
 * proveedor de detalle se muestra como texto normal.
 *
 * Props:
 * - value: número a mostrar (conteo).
 * - metric / title / extra: qué lista abrir (ver useDrill()).
 * - text: texto ya formateado (opcional, sustituye al conteo).
 */
import AppAnimatedText from '@/components/app/AppAnimatedText.vue';
import { useDrill } from '@/composables/useMesaControl';
import { count } from '@/lib/mesaControl';
import type { McDetailMetric, McQuery } from '@/types/mesaControl';

const props = defineProps<{
    value: number;
    metric: McDetailMetric;
    title: string;
    extra?: Partial<McQuery>;
    text?: string;
}>();

const drill = useDrill();

function open(): void {
    drill?.({ metric: props.metric, title: props.title, extra: props.extra });
}
</script>

<template>
    <button
        v-if="drill && value > 0"
        type="button"
        class="app-pressable -mx-1 inline-flex items-baseline rounded-sm px-1 tabular-nums underline decoration-foreground/20 decoration-dotted underline-offset-4 transition-colors hover:bg-hover hover:decoration-foreground/60"
        :title="`Ver las solicitudes: ${title}`"
        @click="open"
    >
        <AppAnimatedText :text="text ?? count(value)" />
    </button>
    <span v-else class="tabular-nums">{{ text ?? count(value) }}</span>
</template>
