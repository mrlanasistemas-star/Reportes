<script setup lang="ts">
/**
 * AppKpiStrip — franja de indicadores: UNA superficie con celdas separadas por
 * líneas finas (en lugar de una tarjeta por cifra). Patrón de la franja de
 * resumen de Rentabilidad individual. Ver DESIGN.md → «Franja de KPIs».
 *
 * Uso:
 *   <AppKpiStrip :columns="4">
 *     <AppKpi label="EBITDA" :value="money(x)" meta="Margen 34.5 %" />
 *     ...
 *   </AppKpiStrip>
 *
 * Props:
 * - columns: columnas en escritorio (2–6, por defecto 4). En móvil son 2 y en
 *   tableta min(columns, 3).
 * - bare: sin borde ni fondo propio (para meterla dentro de un AppSectionCard).
 *
 * Slot por defecto: componentes AppKpi.
 */
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        columns?: 2 | 3 | 4 | 5 | 6;
        bare?: boolean;
    }>(),
    {
        columns: 4,
        bare: false,
    },
);

// Clases completas (Tailwind solo genera las que aparecen literales).
const COLS: Record<number, string> = {
    2: 'grid-cols-2',
    3: 'grid-cols-2 md:grid-cols-3',
    4: 'grid-cols-2 md:grid-cols-4',
    5: 'grid-cols-2 md:grid-cols-3 xl:grid-cols-5',
    6: 'grid-cols-2 md:grid-cols-3 xl:grid-cols-6',
};

/** Clases de la rejilla según columnas y variante. */
const gridClass = computed(() => [
    COLS[props.columns] ?? COLS[4],
    props.bare ? '' : 'rounded-xl border border-border',
]);
</script>

<template>
    <!-- gap-px sobre fondo de borde = líneas de 1 px entre celdas, en
         cualquier número de filas, sin bordes dobles. -->
    <dl
        class="app-kpi-strip grid gap-px overflow-hidden bg-border"
        :class="gridClass"
    >
        <slot />
    </dl>
</template>
