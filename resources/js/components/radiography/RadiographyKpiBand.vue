<script setup lang="ts">
/**
 * RadiographyKpiBand — indicadores clave de la radiografía (ReportesMensuales/Preview).
 *
 * Dos franjas (DESIGN.md «Franja de KPIs», una superficie con celdas separadas
 * por líneas finas, sin una tarjeta por cifra):
 *  1. Principal (4 celdas grandes): Recuperación, Colocación, Valor cartera y
 *     EBITDA, cada una con una barra que da contexto visual (recuperación vs
 *     colocación, parte vencida de la cartera, margen EBITDA).
 *  2. Detalle (8 celdas compactas): cartera vencida, mora %, OPEX, nómina,
 *     préstamo activo y nómina NOI (percepciones, deducciones, neto pagado).
 *
 * Las cifras llegan YA formateadas desde la página (mismos formatos de
 * lib/format.ts) y solo se animan (AnimatedFigure); los números crudos sirven
 * únicamente para el largo de las barras. Vue no calcula cifras de negocio.
 *
 * Props: ver `KpiBandProps`. `loading` muestra esqueletos con brillo.
 */
import { computed, onMounted, ref } from 'vue';
import { Skeleton } from '@/components/ui/skeleton';
import AnimatedFigure from './AnimatedFigure.vue';

type Tone = 'default' | 'danger' | 'success';

const props = defineProps<{
    loading?: boolean;
    recuperacion: string;
    colocacion: string;
    /** Números crudos solo para comparar las barras de recuperación y colocación. */
    recuperacionRaw: number;
    colocacionRaw: number;
    cartera: string;
    carteraVencida: string;
    moraPct: string;
    /** Índice de mora 0–100 (largo de la parte vencida de la barra). */
    moraPctRaw: number;
    moraAlta: boolean;
    ebitdaLabel: string;
    ebitda: string;
    ebitdaNegativo: boolean;
    margenEbitda: string;
    /** Margen EBITDA 0–100 (largo de la barra; negativo = barra vacía). */
    margenEbitdaRaw: number;
    opex: string;
    nomina: string;
    prestamoActivo: string;
    percepciones: string;
    deducciones: string;
    netoPagado: string;
}>();

/** Las barras arrancan en 0 y crecen a su largo una vez montadas. */
const grown = ref(false);
onMounted(() => requestAnimationFrame(() => (grown.value = true)));

/** Limita a [0, 1]. */
const clamp01 = (n: number) =>
    Number.isFinite(n) ? Math.min(1, Math.max(0, n)) : 0;

const maxRecCol = computed(() =>
    Math.max(Math.abs(props.recuperacionRaw), Math.abs(props.colocacionRaw)),
);
const recFrac = computed(() =>
    maxRecCol.value ? clamp01(props.recuperacionRaw / maxRecCol.value) : 0,
);
const colFrac = computed(() =>
    maxRecCol.value ? clamp01(props.colocacionRaw / maxRecCol.value) : 0,
);
const moraFrac = computed(() => clamp01(props.moraPctRaw / 100));
const margenFrac = computed(() => clamp01(props.margenEbitdaRaw / 100));

/** Estilo de una barra: escala horizontal (solo transform). */
function bar(frac: number) {
    return {
        transform: `scaleX(${grown.value && !props.loading ? frac : 0})`,
    };
}

/** Celdas de la franja de detalle. */
const detail = computed<{ label: string; value: string; tone: Tone }[]>(() => [
    {
        label: 'Cartera vencida',
        value: props.carteraVencida,
        tone: props.moraAlta ? 'danger' : 'default',
    },
    {
        label: 'Mora %',
        value: props.moraPct,
        tone: props.moraAlta ? 'danger' : 'default',
    },
    { label: 'OPEX', value: props.opex, tone: 'default' },
    {
        label: 'Nómina y Capital Humano',
        value: props.nomina,
        tone: 'default',
    },
    {
        label: 'Préstamo activo',
        value: props.prestamoActivo,
        tone: 'default',
    },
    { label: 'Percepciones', value: props.percepciones, tone: 'default' },
    { label: 'Deducciones', value: props.deducciones, tone: 'default' },
    {
        label: 'Neto pagado a trabajadores',
        value: props.netoPagado,
        tone: 'default',
    },
]);

const toneClass: Record<Tone, string> = {
    default: 'text-foreground',
    danger: 'text-danger',
    success: 'text-success',
};

const barTrack = 'mt-3 h-1.5 overflow-hidden rounded-full bg-muted';
const barFill =
    'h-full w-full origin-left rounded-full transition-transform duration-700 ease-(--ease-out) motion-reduce:transition-none';
</script>

<template>
    <section aria-label="Indicadores clave" class="space-y-3">
        <!-- 1. Franja principal -->
        <dl
            class="app-kpi-strip grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-border bg-border lg:grid-cols-4"
        >
            <div class="min-w-0 bg-card px-4 py-4 sm:px-5">
                <dt class="app-kpi-label">Recuperación</dt>
                <dd class="m-0">
                    <Skeleton v-if="loading" class="mt-2 h-7 w-36" />
                    <p
                        v-else
                        class="app-enter mt-1 truncate text-lg font-semibold tracking-[-0.02em] text-foreground tabular-nums sm:text-[1.375rem]"
                        :title="recuperacion"
                    >
                        <AnimatedFigure :value="recuperacion" :duration="900" />
                    </p>
                    <div :class="barTrack" aria-hidden="true">
                        <div
                            :class="barFill"
                            class="bg-primary"
                            :style="bar(recFrac)"
                        />
                    </div>
                    <p class="app-kpi-meta truncate">Frente a colocación</p>
                </dd>
            </div>

            <div class="min-w-0 bg-card px-4 py-4 sm:px-5">
                <dt class="app-kpi-label">Colocación</dt>
                <dd class="m-0">
                    <Skeleton v-if="loading" class="mt-2 h-7 w-36" />
                    <p
                        v-else
                        class="app-enter mt-1 truncate text-lg font-semibold tracking-[-0.02em] text-foreground tabular-nums sm:text-[1.375rem]"
                        :title="colocacion"
                    >
                        <AnimatedFigure :value="colocacion" :duration="900" />
                    </p>
                    <div :class="barTrack" aria-hidden="true">
                        <div
                            :class="barFill"
                            class="bg-chart-2"
                            :style="bar(colFrac)"
                        />
                    </div>
                    <p class="app-kpi-meta truncate">Frente a recuperación</p>
                </dd>
            </div>

            <div class="min-w-0 bg-card px-4 py-4 sm:px-5">
                <dt class="app-kpi-label">Valor cartera</dt>
                <dd class="m-0">
                    <Skeleton v-if="loading" class="mt-2 h-7 w-36" />
                    <p
                        v-else
                        class="app-enter mt-1 truncate text-lg font-semibold tracking-[-0.02em] text-foreground tabular-nums sm:text-[1.375rem]"
                        :title="cartera"
                    >
                        <AnimatedFigure :value="cartera" :duration="900" />
                    </p>
                    <!-- Parte vencida de la cartera (índice de mora) -->
                    <div :class="barTrack" aria-hidden="true">
                        <div
                            :class="barFill"
                            class="bg-danger"
                            :style="bar(moraFrac)"
                        />
                    </div>
                    <Skeleton v-if="loading" class="mt-1.5 h-3.5 w-24" />
                    <p v-else class="app-kpi-meta truncate">
                        Vencida
                        <span
                            class="font-medium tabular-nums"
                            :class="
                                moraAlta ? 'text-danger' : 'text-foreground'
                            "
                            >{{ moraPct }}</span
                        >
                    </p>
                </dd>
            </div>

            <div class="min-w-0 bg-card px-4 py-4 sm:px-5">
                <dt class="app-kpi-label truncate">{{ ebitdaLabel }}</dt>
                <dd class="m-0">
                    <Skeleton v-if="loading" class="mt-2 h-7 w-36" />
                    <p
                        v-else
                        class="app-enter mt-1 truncate text-lg font-semibold tracking-[-0.02em] tabular-nums sm:text-[1.375rem]"
                        :class="
                            ebitdaNegativo ? 'text-danger' : 'text-foreground'
                        "
                        :title="ebitda"
                    >
                        <AnimatedFigure :value="ebitda" :duration="900" />
                    </p>
                    <div :class="barTrack" aria-hidden="true">
                        <div
                            :class="barFill"
                            class="bg-success"
                            :style="bar(margenFrac)"
                        />
                    </div>
                    <Skeleton v-if="loading" class="mt-1.5 h-3.5 w-24" />
                    <p v-else class="app-kpi-meta truncate">
                        Margen EBITDA
                        <span
                            class="font-medium tabular-nums"
                            :class="
                                margenEbitdaRaw < 0
                                    ? 'text-danger'
                                    : 'text-foreground'
                            "
                            >{{ margenEbitda }}</span
                        >
                    </p>
                </dd>
            </div>
        </dl>

        <!-- 2. Franja de detalle -->
        <dl
            class="app-kpi-strip grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-border bg-border lg:grid-cols-4"
        >
            <div
                v-for="d in detail"
                :key="d.label"
                class="min-w-0 bg-card px-4 py-2.5 sm:px-5"
            >
                <dt class="app-kpi-label truncate" :title="d.label">
                    {{ d.label }}
                </dt>
                <dd class="m-0">
                    <Skeleton v-if="loading" class="mt-1.5 h-5 w-24" />
                    <p
                        v-else
                        class="app-enter mt-0.5 truncate text-[15px] font-semibold tabular-nums"
                        :class="toneClass[d.tone]"
                        :title="d.value"
                    >
                        <AnimatedFigure :value="d.value" />
                    </p>
                </dd>
            </div>
        </dl>
    </section>
</template>
