<script setup lang="ts">
/**
 * ExpenseReviewSummaryCards — franja de resumen de la Revisión de gastos.
 *
 * Cuatro celdas (Sin colaborador, Sin sucursal, Corporativo, Revisados) con conteo, monto y
 * una nota, en una sola superficie (AppKpiStrip). Cada celda funciona como botón que aplica
 * su filtro al listado.
 */
import { computed } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import { money, num } from '@/lib/format';
import type { ReviewFilter, ReviewSummary } from './types';

/** Props: `summary` = resumen del periodo (o `null` mientras carga); `active` = filtro activo. */
const props = defineProps<{
    summary: ReviewSummary | null;
    active: ReviewFilter;
}>();
/** Emits: `select` con el filtro de la celda pulsada. */
const emit = defineEmits<{ (e: 'select', filter: ReviewFilter): void }>();

/**
 * Definición de las celdas a partir del resumen: clave de filtro, etiqueta, tono (solo cuando
 * hay pendientes que atender), conteo, monto (`null` en «Revisados», que no muestra monto) y
 * nota descriptiva.
 */
const cards = computed(() => {
    const s = props.summary;
    const sinEmpleado = s?.sin_empleado.count ?? 0;
    const sinSucursal = s?.sin_sucursal.count ?? 0;

    return [
        {
            key: 'sin_empleado' as const,
            label: 'Sin colaborador',
            tone: sinEmpleado > 0 ? ('warning' as const) : ('default' as const),
            count: sinEmpleado,
            total: s?.sin_empleado.total ?? 0,
            note: s?.confirmados_sin_empleado
                ? `${num(s.confirmados_sin_empleado)} confirmados como «no pertenece»`
                : 'Pendientes de revisar (opcional)',
        },
        {
            key: 'sin_sucursal' as const,
            label: 'Sin sucursal',
            tone: sinSucursal > 0 ? ('danger' as const) : ('default' as const),
            count: sinSucursal,
            total: s?.sin_sucursal.total ?? 0,
            note: s?.confirmados_sin_sucursal
                ? `${num(s.confirmados_sin_sucursal)} confirmados sin sucursal`
                : 'No suman a ninguna sucursal',
        },
        {
            key: 'corporativo' as const,
            label: 'Corporativo',
            tone: 'default' as const,
            count: s?.corporativo.count ?? 0,
            total: s?.corporativo.total ?? 0,
            note: 'Fuera de sucursales · Estado de Resultados',
        },
        {
            key: 'revisados' as const,
            label: 'Revisados',
            tone: 'default' as const,
            count: s?.revisados ?? 0,
            total: null,
            note: `de ${num(s?.total.count ?? 0)} gastos · ${money(s?.total.total ?? 0)}`,
        },
    ];
});
</script>

<template>
    <!-- Celdas pulsables: aplican su filtro al listado -->
    <AppKpiStrip :columns="4">
        <AppKpi
            v-for="card in cards"
            :key="card.key"
            :label="card.label"
            :value="num(card.count)"
            :tone="card.tone"
            :loading="!summary"
            role="button"
            tabindex="0"
            :aria-pressed="active === card.key"
            :title="card.note"
            class="cursor-pointer transition-colors duration-150 hover:bg-hover focus-visible:-outline-offset-2"
            :class="active === card.key ? 'bg-selected!' : ''"
            @click="emit('select', card.key)"
            @keydown.enter.prevent="emit('select', card.key)"
            @keydown.space.prevent="emit('select', card.key)"
        >
            <template #meta>
                <span
                    v-if="card.total !== null"
                    class="font-medium text-foreground"
                    >{{ money(card.total) }} ·
                </span>
                {{ card.note }}
            </template>
        </AppKpi>
    </AppKpiStrip>
</template>
