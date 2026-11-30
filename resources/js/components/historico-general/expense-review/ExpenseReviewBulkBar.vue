<script setup lang="ts">
/**
 * ExpenseReviewBulkBar — barra flotante de acciones sobre la selección de gastos.
 *
 * Aparece cuando hay al menos un gasto seleccionado. Ofrece ampliar la selección a todos los
 * gastos del filtro (cuando la página completa está marcada y hay más resultados), quitar la
 * selección o abrir el diálogo de decisión masiva.
 */
import { ListChecks, X } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { num } from '@/lib/format';

/**
 * Props:
 * - `count`: gastos seleccionados.
 * - `total`: gastos que cumplen el filtro actual.
 * - `allMatching`: `true` si la selección es «todos los del filtro».
 * - `pageCount`: filas visibles en la página actual.
 */
defineProps<{
    count: number;
    total: number;
    allMatching: boolean;
    pageCount: number;
}>();
/**
 * Emits:
 * - `decide`: abrir el diálogo de decisión para la selección.
 * - `select-all`: seleccionar todos los gastos del filtro.
 * - `clear`: quitar la selección.
 */
const emit = defineEmits<{
    (e: 'decide'): void;
    (e: 'select-all'): void;
    (e: 'clear'): void;
}>();
</script>

<template>
    <!-- Barra fija inferior: conteo de selección + acciones -->
    <div
        v-if="count > 0"
        class="sticky bottom-20 z-10 flex flex-col gap-3 rounded-xl border border-border bg-card/95 px-4 py-3 shadow-soft-md backdrop-blur sm:flex-row sm:items-center sm:justify-between md:bottom-4"
        role="region"
        aria-label="Acciones sobre la selección"
    >
        <div
            class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-sm"
        >
            <ListChecks class="size-4 text-primary" aria-hidden="true" />
            <span class="font-medium text-foreground tabular-nums"
                >{{ num(count) }} gasto(s) seleccionado(s)</span
            >
            <Button
                v-if="!allMatching && total > pageCount && count >= pageCount"
                type="button"
                variant="link"
                size="sm"
                class="h-auto px-0 has-[>svg]:px-0"
                @click="emit('select-all')"
            >
                Seleccionar los {{ num(total) }} del filtro
            </Button>
            <span v-if="allMatching" class="text-xs text-muted-foreground"
                >Incluye todos los gastos del filtro actual.</span
            >
        </div>
        <div class="flex flex-wrap gap-2">
            <Button type="button" variant="outline" @click="emit('clear')">
                <X aria-hidden="true" /> Quitar selección
            </Button>
            <Button type="button" @click="emit('decide')">
                Decidir para la selección
            </Button>
        </div>
    </div>
</template>
