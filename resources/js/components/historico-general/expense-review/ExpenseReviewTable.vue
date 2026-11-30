<script setup lang="ts">
/**
 * ExpenseReviewTable — listado de gastos de la Revisión de gastos.
 *
 * Tabla en escritorio y filas apiladas en móvil/tableta (sin marco propio: el padre la
 * envuelve en `.app-table-wrap` junto con la paginación). Muestra concepto, categoría (y la anterior
 * si una regla la cambió), fecha, monto, sucursal, colaborador, destino en el reporte e
 * insignias de estado. Con permiso de edición permite marcar filas y la página completa.
 * Sin peticiones propias: emite eventos al padre (`ExpenseReviewStep`).
 */
import { PencilLine } from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { money } from '@/lib/format';
import ExpenseStatusBadges from './ExpenseStatusBadges.vue';
import type { ExpenseRow } from './types';

/**
 * Props:
 * - `rows`: gastos de la página actual.
 * - `selected`: ids marcados.
 * - `allMatching`: `true` si la selección abarca todos los gastos del filtro (todas las filas se ven marcadas).
 * - `canEdit`: `true` si el usuario puede decidir (muestra casillas).
 */
const props = defineProps<{
    rows: ExpenseRow[];
    selected: Set<number>;
    allMatching: boolean;
    canEdit: boolean;
}>();

/**
 * Emits:
 * - `toggle(id, value)`: marcar/desmarcar un gasto.
 * - `toggle-page(value)`: marcar/desmarcar toda la página.
 * - `open(row)`: abrir el diálogo de decisión/detalle del gasto.
 */
const emit = defineEmits<{
    (e: 'toggle', id: number, value: boolean): void;
    (e: 'toggle-page', value: boolean): void;
    (e: 'open', row: ExpenseRow): void;
}>();

/** Estado de la casilla de cabecera: `true` (toda la página), `false` (ninguna) o `'indeterminate'` (parcial). */
const pageState = computed<boolean | 'indeterminate'>(() => {
    if (props.allMatching) {
        return true;
    }

    const n = props.rows.filter((r) => props.selected.has(r.id)).length;

    return n === 0 ? false : n === props.rows.length ? true : 'indeterminate';
});

/**
 * Indica si un gasto aparece marcado (por selección explícita o por «todos los del filtro»).
 *
 * @param id Id del gasto.
 * @returns `true` si está seleccionado.
 */
const isChecked = (id: number) => props.allMatching || props.selected.has(id);

/**
 * Convierte una fecha ISO `AAAA-MM-DD` a `DD/MM/AAAA`.
 *
 * @param d Fecha ISO o `null`.
 * @returns Fecha corta o «—» si no hay fecha.
 */
function shortDate(d: string | null) {
    if (!d) {
        return '—';
    }

    const [y, m, day] = d.split('-');

    return `${day}/${m}/${y}`;
}
</script>

<template>
    <!-- Escritorio: tabla densa con la columna de concepto fija al desplazar -->
    <div class="app-table-content hidden lg:block">
        <table class="app-table">
            <thead>
                <tr>
                    <th class="sticky left-0 z-10 bg-muted">
                        <div class="flex items-center gap-3">
                            <Checkbox
                                v-if="canEdit"
                                :model-value="pageState"
                                aria-label="Seleccionar la página"
                                @update:model-value="
                                    (v) => emit('toggle-page', v === true)
                                "
                            />
                            Concepto
                        </div>
                    </th>
                    <th>Fecha</th>
                    <th class="text-right">Monto</th>
                    <th>Sucursal</th>
                    <th>Colaborador</th>
                    <th>Destino en el reporte</th>
                    <th class="w-12">
                        <span class="sr-only">Acciones</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="row in rows"
                    :key="row.id"
                    class="align-top"
                    :class="isChecked(row.id) ? 'bg-selected' : ''"
                >
                    <td
                        class="sticky left-0 z-10 max-w-xs min-w-60"
                        :class="isChecked(row.id) ? 'bg-selected' : 'bg-card'"
                    >
                        <div class="flex items-start gap-3">
                            <Checkbox
                                v-if="canEdit"
                                class="mt-0.5"
                                :model-value="isChecked(row.id)"
                                :aria-label="`Seleccionar ${row.concept ?? 'gasto'}`"
                                @update:model-value="
                                    (v) => emit('toggle', row.id, v === true)
                                "
                            />
                            <div class="min-w-0">
                                <p class="font-medium text-foreground">
                                    {{ row.concept || 'Sin concepto' }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ row.category || 'Sin categoría' }} ·
                                    {{ row.source_label }}
                                    <span
                                        v-if="row.category_before_rule"
                                        class="text-info"
                                        >(antes:
                                        {{ row.category_before_rule }})</span
                                    >
                                </p>
                                <p
                                    v-if="row.observations"
                                    class="mt-1 line-clamp-2 text-xs text-muted-foreground"
                                    :title="row.observations"
                                >
                                    {{ row.observations }}
                                </p>
                            </div>
                        </div>
                    </td>
                    <td class="whitespace-nowrap text-muted-foreground">
                        {{ shortDate(row.date) }}
                    </td>
                    <td
                        class="text-right font-medium whitespace-nowrap text-foreground"
                    >
                        {{ money(row.amount) }}
                    </td>
                    <td class="text-foreground">
                        {{ row.branch?.name ?? '—' }}
                    </td>
                    <td>
                        <p class="text-foreground">
                            {{ row.employee?.name ?? '—' }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ row.attribution_label }}
                        </p>
                    </td>
                    <td class="max-w-[14rem] min-w-44">
                        <p
                            class="text-xs font-medium text-foreground"
                            :title="row.classification.hint ?? ''"
                        >
                            {{ row.classification.label }}
                        </p>
                        <ExpenseStatusBadges :row="row" class="mt-1.5" />
                    </td>
                    <td class="text-right">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="
                                canEdit
                                    ? `Decidir sobre ${row.concept ?? 'gasto'}`
                                    : `Ver detalle de ${row.concept ?? 'gasto'}`
                            "
                            @click="emit('open', row)"
                        >
                            <PencilLine aria-hidden="true" />
                        </Button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- Móvil / tableta: una fila por gasto dentro de la misma superficie -->
    <ul class="divide-y divide-border lg:hidden">
        <li
            v-for="row in rows"
            :key="row.id"
            class="px-4 py-3"
            :class="isChecked(row.id) ? 'bg-selected' : ''"
        >
            <div class="flex items-start gap-3">
                <Checkbox
                    v-if="canEdit"
                    class="mt-1"
                    :model-value="isChecked(row.id)"
                    :aria-label="`Seleccionar ${row.concept ?? 'gasto'}`"
                    @update:model-value="
                        (v) => emit('toggle', row.id, v === true)
                    "
                />
                <button
                    type="button"
                    class="min-w-0 flex-1 rounded-md text-left"
                    @click="emit('open', row)"
                >
                    <div class="flex items-start justify-between gap-2">
                        <p class="min-w-0 font-medium text-foreground">
                            {{ row.concept || 'Sin concepto' }}
                        </p>
                        <p
                            class="shrink-0 font-medium text-foreground tabular-nums"
                        >
                            {{ money(row.amount) }}
                        </p>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{ shortDate(row.date) }} ·
                        {{ row.category || 'Sin categoría' }} ·
                        {{ row.source_label }}
                    </p>
                    <p class="mt-1 text-xs text-foreground">
                        {{ row.branch?.name ?? 'Sin sucursal' }} ·
                        {{ row.employee?.name ?? 'Sin colaborador' }}
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ row.classification.label }}
                    </p>
                    <ExpenseStatusBadges :row="row" class="mt-2" />
                </button>
            </div>
        </li>
    </ul>
</template>
