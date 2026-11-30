<script setup lang="ts">
/**
 * ExpenseReviewSummaryCards — franja de resumen de la Revisión de gastos.
 *
 * Cuatro contadores (Sin colaborador, Sin sucursal, Corporativo, Revisados) con ícono de
 * color, conteo y monto; la nota va en el título. Cada contador es un botón que aplica su
 * filtro al listado.
 */
import { Building2, CircleCheck, MapPinOff, UserRoundX } from 'lucide-vue-next';
import { computed } from 'vue';
import { Skeleton } from '@/components/ui/skeleton';
import { money, num } from '@/lib/format';
import CounterTile from '../CounterTile.vue';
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
            icon: UserRoundX,
            tone: sinEmpleado > 0 ? ('warning' as const) : ('muted' as const),
            count: sinEmpleado,
            total: s?.sin_empleado.total ?? 0,
            note: s?.confirmados_sin_empleado
                ? `${num(s.confirmados_sin_empleado)} confirmados como «no pertenece»`
                : 'Pendientes de revisar (opcional)',
        },
        {
            key: 'sin_sucursal' as const,
            label: 'Sin sucursal',
            icon: MapPinOff,
            tone: sinSucursal > 0 ? ('danger' as const) : ('muted' as const),
            count: sinSucursal,
            total: s?.sin_sucursal.total ?? 0,
            note: s?.confirmados_sin_sucursal
                ? `${num(s.confirmados_sin_sucursal)} confirmados sin sucursal`
                : 'No suman a ninguna sucursal',
        },
        {
            key: 'corporativo' as const,
            label: 'Corporativo',
            icon: Building2,
            tone: 'info' as const,
            count: s?.corporativo.count ?? 0,
            total: s?.corporativo.total ?? 0,
            note: 'Fuera de sucursales · Estado de Resultados',
        },
        {
            key: 'revisados' as const,
            label: 'Revisados',
            icon: CircleCheck,
            tone:
                (s?.revisados ?? 0) > 0
                    ? ('success' as const)
                    : ('muted' as const),
            count: s?.revisados ?? 0,
            total: null,
            note: `de ${num(s?.total.count ?? 0)} gastos · ${money(s?.total.total ?? 0)}`,
        },
    ];
});
</script>

<template>
    <!-- Contadores pulsables: aplican su filtro al listado -->
    <div
        v-if="!summary"
        class="grid grid-cols-2 gap-2.5 lg:grid-cols-4"
        aria-busy="true"
        aria-label="Cargando resumen"
    >
        <Skeleton v-for="n in 4" :key="n" class="h-[74px] rounded-xl" />
    </div>
    <div v-else class="app-stagger grid grid-cols-2 gap-2.5 lg:grid-cols-4">
        <CounterTile
            v-for="card in cards"
            :key="card.key"
            interactive
            :active="active === card.key"
            :label="card.label"
            :value="num(card.count)"
            :meta="card.total !== null ? money(card.total) : card.note"
            :icon="card.icon"
            :tone="card.tone"
            :title="card.note"
            @click="emit('select', card.key)"
        />
    </div>
</template>
