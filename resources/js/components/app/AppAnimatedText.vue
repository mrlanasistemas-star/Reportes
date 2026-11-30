<script setup lang="ts">
/**
 * AppAnimatedText — cuenta hasta una cifra que YA viene formateada como texto
 * («$13,351,612.00», «38.2 %», «1,245», «-$4,500»). Lo usan AppKpi y
 * AppStatCard para que sus cifras cuenten solas sin cambiar los formatos de
 * negocio: conserva prefijo, sufijo, decimales y separador de miles, y el
 * último cuadro es EXACTAMENTE el texto recibido.
 *
 * Si el texto no es una cifra simple (fechas, «P06», «3 de 5», «—», textos)
 * se muestra tal cual, sin animar. Con movimiento reducido salta directo. Los
 * lectores de pantalla reciben el texto final (aria-label), no los cuadros.
 *
 * Props:
 * - text: texto a mostrar (string o número).
 * - duration: duración en ms (700 por defecto; 0 = sin animación).
 */
import { computed } from 'vue';
import { useCountUp } from '@/composables/estado-resultados/useCountUp';

const props = withDefaults(
    defineProps<{
        text: string | number | null | undefined;
        duration?: number;
    }>(),
    { duration: 700 },
);

/** Prefijos y sufijos admitidos: solo signos, moneda y unidades cortas. */
const PREFIX_RE = /^[\s$€+\-−(]*$/;
const SUFFIX_RE = /^\s*(%|pts?|pp|[kKmM]|x|MXN|s|d|días)?\s*\)?$/;
const NUMBER_RE = /^(.*?)(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?(.*)$/s;

type Parsed = {
    prefix: string;
    suffix: string;
    value: number;
    decimals: number;
    grouping: boolean;
};

/** Separa el texto en prefijo, cifra y sufijo; null si no es una cifra simple. */
function parse(raw: string): Parsed | null {
    const m = NUMBER_RE.exec(raw);

    if (!m) {
        return null;
    }

    const [, prefix, int, frac = '', suffix] = m;

    if (!PREFIX_RE.test(prefix) || !SUFFIX_RE.test(suffix)) {
        return null;
    }

    // «06», «007»: códigos, no cantidades.
    if (int.length > 1 && int.startsWith('0')) {
        return null;
    }

    const value = Number(int.replace(/,/g, '') + frac);

    if (!Number.isFinite(value) || Math.abs(value) > 1e15) {
        return null;
    }

    return {
        prefix,
        suffix,
        value,
        decimals: Math.max(0, frac.length - 1),
        grouping: int.includes(','),
    };
}

const raw = computed(() =>
    props.text === null || props.text === undefined ? '' : String(props.text),
);
const parsed = computed(() => parse(raw.value));

const shown = useCountUp(() => parsed.value?.value ?? 0, props.duration);

const display = computed(() => {
    const p = parsed.value;

    // Último cuadro (o texto no numérico): el texto real, sin reformatear.
    if (!p || shown.value === p.value) {
        return raw.value;
    }

    const n = shown.value.toLocaleString('en-US', {
        minimumFractionDigits: p.decimals,
        maximumFractionDigits: p.decimals,
        useGrouping: p.grouping,
    });

    return `${p.prefix}${n}${p.suffix}`;
});
</script>

<template>
    <span class="tabular-nums" :aria-label="raw">{{ display }}</span>
</template>
