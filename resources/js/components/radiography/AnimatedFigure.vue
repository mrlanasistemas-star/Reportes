<script setup lang="ts">
/**
 * AnimatedFigure — cifra YA formateada que «cuenta» hasta su valor.
 *
 * Recibe el texto final tal como lo produce lib/format.ts («$17,888,526.74»,
 * «37.49%», «+2», «-$1,965.67») y anima solo la parte numérica conservando
 * prefijo, sufijo, separador de miles y decimales. El último cuadro es
 * SIEMPRE el texto recibido, idéntico carácter por carácter; si el texto no es
 * una cifra («No atribuible», «—») se muestra tal cual. Con movimiento
 * reducido salta directo y el lector de pantalla recibe el valor final.
 *
 * Props:
 * - value: texto final formateado.
 * - duration: ms de la cuenta (700 por defecto).
 */
import { computed } from 'vue';
import { useCountUp } from '@/composables/estado-resultados/useCountUp';

const props = withDefaults(
    defineProps<{
        value: string;
        duration?: number;
    }>(),
    { duration: 700 },
);

/** Partes de la cifra: prefijo, signo, número, decimales, si lleva comas y sufijo. */
const parsed = computed(() => {
    const m = /^([^\d-]*)(-?)([^\d-]*)(\d[\d,]*)(?:\.(\d+))?(\D*)$/.exec(
        props.value ?? '',
    );

    if (!m) {
        return null;
    }

    const [, pre, sign, mid, int, dec = '', post] = m;
    const n = Number(int.replace(/,/g, '') + (dec ? `.${dec}` : ''));

    if (!Number.isFinite(n)) {
        return null;
    }

    return {
        pre,
        sign,
        mid,
        post,
        decimals: dec.length,
        grouped: int.includes(','),
        target: n,
    };
});

const shown = useCountUp(() => parsed.value?.target ?? 0, props.duration);

/** Texto del cuadro actual (o el final cuando no hay nada que animar). */
const text = computed(() => {
    const p = parsed.value;

    if (!p) {
        return props.value;
    }

    if (shown.value === p.target) {
        return props.value;
    }

    const body = shown.value.toLocaleString('en-US', {
        minimumFractionDigits: p.decimals,
        maximumFractionDigits: p.decimals,
        useGrouping: p.grouped,
    });

    return `${p.pre}${p.sign}${p.mid}${body}${p.post}`;
});
</script>

<template>
    <span class="tabular-nums"
        ><span aria-hidden="true">{{ text }}</span
        ><span class="sr-only">{{ value }}</span></span
    >
</template>
