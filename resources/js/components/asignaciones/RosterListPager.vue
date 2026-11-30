<script setup lang="ts">
/**
 * RosterListPager — pie de paginación de las listas del roster: rango mostrado
 * ("1–8 de 40") y botones anterior/siguiente cuando hay más de una página.
 *
 * Se usa en RosterOverviewPanel, PeriodMovementsPanel, PendingReconciliationPanel
 * y en la lista de asignaciones de pages/AsignacionSucursal/Index.
 *
 * Props:
 * - total: registros totales tras los filtros.
 * - pageSize: registros por página.
 * - totalPages: total de páginas.
 *
 * v-model: página actual (empieza en 1).
 */
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    total: number;
    pageSize: number;
    totalPages: number;
}>();

/** Página actual (v-model). */
const page = defineModel<number>({ required: true });

/** Texto del rango visible, o "Sin registros" si la lista está vacía. */
const range = computed(() => {
    if (!props.total) {
        return 'Sin registros';
    }

    const start = (page.value - 1) * props.pageSize + 1;
    const end = Math.min(page.value * props.pageSize, props.total);

    return `${start}–${end} de ${props.total}`;
});
</script>

<template>
    <div
        class="flex items-center justify-between gap-3 border-t border-border px-5 py-2.5"
    >
        <p class="text-xs text-muted-foreground tabular-nums">{{ range }}</p>
        <!-- Botones de navegación (solo con más de una página) -->
        <div v-if="totalPages > 1" class="flex items-center gap-1.5">
            <Button
                variant="outline"
                size="icon-sm"
                :disabled="page === 1"
                aria-label="Página anterior"
                @click="page--"
            >
                <ChevronLeft aria-hidden="true" />
            </Button>
            <span
                class="min-w-16 text-center text-xs font-medium text-muted-foreground tabular-nums"
                >{{ page }} / {{ totalPages }}</span
            >
            <Button
                variant="outline"
                size="icon-sm"
                :disabled="page === totalPages"
                aria-label="Página siguiente"
                @click="page++"
            >
                <ChevronRight aria-hidden="true" />
            </Button>
        </div>
    </div>
</template>
