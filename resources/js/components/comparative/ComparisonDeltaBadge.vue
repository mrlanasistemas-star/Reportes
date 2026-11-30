<script setup lang="ts">
/**
 * ComparisonDeltaBadge — insignia con la diferencia y la variación % de una métrica.
 *
 * La usa ComparativeKpiCard. La variante (success/danger/muted) depende de si el
 * cambio es favorable para esa métrica (toneFor); el signo y la flecha también
 * lo dicen, así el color nunca es la única señal.
 *
 * Props:
 * - label: nombre de la métrica (define si subir es bueno o malo).
 * - diff: diferencia absoluta.
 * - varPct: variación porcentual (define la flecha).
 * - fmt: formato de la diferencia ('currency', 'percent' o 'integer').
 */
import { ArrowDown, ArrowUp, Minus } from 'lucide-vue-next';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { toneFor } from '@/lib/comparative-metrics';
import { money, num, percent } from '@/lib/format';

const props = defineProps<{
    label: string;
    diff: number;
    varPct: number;
    fmt: 'currency' | 'percent' | 'integer';
}>();

/** Variante del Badge según el tono de la variación. */
const variant = computed(
    () =>
        (
            ({
                good: 'success',
                bad: 'danger',
                neutral: 'muted',
            }) as const
        )[toneFor(props.label, props.varPct)],
);

/** Diferencia formateada con signo (+ / −). */
const diffLabel = computed(() => {
    const abs = Math.abs(props.diff);
    const formatted =
        props.fmt === 'percent'
            ? percent(abs)
            : props.fmt === 'integer'
              ? num(abs)
              : money(abs);
    const sign = props.diff > 0 ? '+' : props.diff < 0 ? '−' : '';

    return `${sign}${formatted}`;
});
</script>

<template>
    <Badge
        :variant="variant"
        class="max-w-full justify-start whitespace-normal tabular-nums"
    >
        <ArrowUp v-if="varPct > 0" aria-hidden="true" />
        <ArrowDown v-else-if="varPct < 0" aria-hidden="true" />
        <Minus v-else aria-hidden="true" />
        <span>
            {{ diffLabel }}
            <span class="opacity-75"
                >({{ varPct >= 0 ? '+' : '' }}{{ varPct.toFixed(2) }}%)</span
            >
        </span>
    </Badge>
</template>
