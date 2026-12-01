<script setup lang="ts">
/**
 * ColaboradoresFilters — selector compacto de periodo y sucursal del
 * encabezado de Colaboradores. Ambos filtros se aplican en el SERVIDOR: al
 * cambiar recarga la página conservando el otro filtro.
 *
 * Props:
 * - periods / branches: catálogos.
 * - periodId / branchId: selección vigente.
 */
import { router } from '@inertiajs/vue3';
import { computed } from 'vue';
import SelectField from '@/components/forms/SelectField.vue';
import type { Branch, PeriodOption } from '@/types/asignaciones';

const props = defineProps<{
    periods: PeriodOption[];
    branches: Branch[];
    periodId: number | null;
    branchId: number | null;
}>();

/**
 * Recarga la página con el periodo y la sucursal indicados.
 * @param periodId periodo ('' = el más reciente)
 * @param branchId sucursal ('' = todas)
 */
function reload(
    periodId: string | number | null,
    branchId: string | number | null,
) {
    router.get(
        '/asignaciones-empleado-sucursal',
        { period_id: periodId || undefined, branch_id: branchId || undefined },
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

/** Periodo elegido (texto). */
const period = computed({
    get: () => (props.periodId ? String(props.periodId) : ''),
    set: (value: string) => reload(value, props.branchId),
});

/** Sucursal elegida (texto, '' = todas). */
const branch = computed({
    get: () => (props.branchId ? String(props.branchId) : ''),
    set: (value: string) => reload(props.periodId, value),
});

/** Opciones del periodo (etiqueta con su rango de fechas). */
const periodOptions = computed(() =>
    props.periods.map((p) => ({ value: String(p.id), label: p.label })),
);

/** Opciones de sucursal. */
const branchOptions = computed(() => [
    { value: '', label: 'Todas las sucursales' },
    ...props.branches.map((b) => ({ value: String(b.id), label: b.name })),
]);
</script>

<template>
    <div
        class="grid w-full grid-cols-1 gap-2 sm:w-auto sm:grid-cols-[18rem_13rem]"
    >
        <SelectField
            v-model="period"
            aria-label="Periodo"
            :options="periodOptions"
            placeholder="Selecciona un periodo"
        />
        <SelectField
            v-model="branch"
            aria-label="Sucursal"
            :options="branchOptions"
            placeholder="Todas las sucursales"
        />
    </div>
</template>
