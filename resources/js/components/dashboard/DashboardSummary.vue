<script setup lang="ts">
/**
 * DashboardSummary — franja de indicadores del Dashboard en una sola
 * superficie (misma pieza que AppKpiStrip, con celdas AppKpi): EBITDA como cifra principal, margen, OPEX y la
 * operación (colocación, recuperación, cartera, mora, colaboradores).
 *
 * Se usa en pages/Dashboard.
 *
 * Props:
 * - kpis: KPI del periodo y alcance (null mientras llega la primera respuesta).
 * - loading: hay una petición en curso. Sin cifras previas muestra esqueletos
 *   (y «—» si la carga terminó sin cifras, p. ej. por un error);
 *   con cifras previas las atenúa y, al llegar las nuevas, cuentan hasta su valor.
 * - money / pct: formateadores de la página (los formatos de negocio no cambian aquí).
 */
import { computed } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AnimatedValue from '@/components/datos-duros/AnimatedValue.vue';

type Kpis = {
    ebitda: number;
    margen_ebitda: number;
    opex: number;
    colocacion: number;
    recuperacion: number;
    cartera: number;
    mora_pct: number;
    colaboradores: number;
};

type Tone = 'default' | 'success' | 'warning' | 'danger';

const props = defineProps<{
    kpis: Kpis | null | undefined;
    loading?: boolean;
    money: (v: number) => string;
    pct: (v: number) => string;
}>();

/** Conteo de colaboradores (es-MX, sin decimales). */
const count = (v: number) => Number(v || 0).toLocaleString('es-MX');

/**
 * Celdas en orden de lectura: rentabilidad primero, luego operación y cartera.
 * `wide`: ocupa la fila completa en móvil (2 columnas) para que la cifra
 * principal no se corte y la retícula de 8 celdas cierre sin huecos.
 */
const cells = computed(() => {
    const k = props.kpis;

    if (!k) {
        return [];
    }

    return [
        {
            label: 'EBITDA',
            n: k.ebitda,
            fmt: props.money,
            tone: (k.ebitda < 0 ? 'danger' : 'default') as Tone,
            meta: 'Ingreso base EBITDA − gastos totales',
            emphasis: true,
            wide: true,
        },
        {
            label: 'Margen EBITDA',
            n: k.margen_ebitda,
            fmt: props.pct,
            tone: (k.margen_ebitda < 0 ? 'danger' : 'default') as Tone,
            meta: 'EBITDA sobre ingreso base',
        },
        { label: 'OPEX', n: k.opex, fmt: props.money },
        { label: 'Colocación', n: k.colocacion, fmt: props.money },
        { label: 'Recuperación', n: k.recuperacion, fmt: props.money },
        { label: 'Cartera', n: k.cartera, fmt: props.money },
        {
            label: 'Mora',
            n: k.mora_pct,
            fmt: props.pct,
            tone: (k.mora_pct > 15 ? 'danger' : 'success') as Tone,
            meta: k.mora_pct > 15 ? 'Arriba del 15 %' : 'Dentro del 15 %',
        },
        {
            label: 'Colaboradores',
            n: k.colaboradores,
            fmt: count,
            wide: true,
        },
    ];
});

/** Etiquetas para los esqueletos de la primera carga (misma retícula final). */
const SKELETON_LABELS = [
    'EBITDA',
    'Margen EBITDA',
    'OPEX',
    'Colocación',
    'Recuperación',
    'Cartera',
    'Mora',
    'Colaboradores',
];
</script>

<template>
    <!-- Retícula por ANCHO DISPONIBLE (container query), no por viewport: con
         el menú lateral abierto en tableta el panel es angosto y 4 columnas
         cortaban las cifras. gap-px sobre bg-border = líneas de 1 px. -->
    <section
        aria-label="Indicadores clave"
        :aria-busy="loading"
        class="@container"
    >
        <dl
            class="grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-border bg-border @3xl:grid-cols-4"
        >
            <template v-if="cells.length">
                <AppKpi
                    v-for="c in cells"
                    :key="c.label"
                    :label="c.label"
                    :tone="c.tone ?? 'default'"
                    :meta="c.meta ?? null"
                    :emphasis="c.emphasis ?? false"
                    :class="[
                        'transition-opacity duration-200',
                        c.wide && 'col-span-2 @3xl:col-span-1',
                        loading && 'opacity-55',
                    ]"
                >
                    <template #value>
                        <span :title="c.fmt(c.n)">
                            <AnimatedValue
                                :value="c.n"
                                :format="c.fmt"
                                :duration="600"
                            />
                        </span>
                    </template>
                </AppKpi>
            </template>
            <template v-else>
                <AppKpi
                    v-for="(label, i) in SKELETON_LABELS"
                    :key="label"
                    :label="label"
                    :emphasis="i === 0"
                    :class="
                        (i === 0 || i === 7) && 'col-span-2 @3xl:col-span-1'
                    "
                    :loading="loading"
                />
            </template>
        </dl>
    </section>
</template>
