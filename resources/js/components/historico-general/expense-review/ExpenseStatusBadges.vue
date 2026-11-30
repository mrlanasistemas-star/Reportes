<script setup lang="ts">
/**
 * ExpenseStatusBadges — insignias de estado de un gasto en la Revisión de gastos.
 *
 * Muestra el estado del colaborador (manual / confirmado sin colaborador / sin colaborador),
 * el de la sucursal (Corporativo / manual / confirmada sin sucursal / sin sucursal) y si la
 * atribución automática requiere revisión. Solo presentación: sin emits ni peticiones.
 */
import { Badge } from '@/components/ui/badge';
import type { ExpenseRow } from './types';

/** Props: `row` = fila de gasto cuyos estados se muestran. */
defineProps<{ row: ExpenseRow }>();
</script>

<template>
    <!-- Insignias: colaborador, sucursal y aviso de revisión -->
    <div class="flex flex-wrap gap-1">
        <Badge
            v-if="row.employee_review_status === 'asignado'"
            variant="success"
            >Colaborador manual</Badge
        >
        <Badge
            v-else-if="row.employee_review_status === 'sin_empleado'"
            variant="muted"
            >Sin colaborador (confirmado)</Badge
        >
        <Badge v-else-if="!row.employee" variant="warning"
            >Sin colaborador</Badge
        >

        <Badge v-if="row.branch_review_status === 'corporativo'" variant="info"
            >Corporativo</Badge
        >
        <Badge
            v-else-if="row.branch_review_status === 'asignada'"
            variant="success"
            >Sucursal manual</Badge
        >
        <Badge
            v-else-if="row.branch_review_status === 'sin_sucursal'"
            variant="muted"
            >Sin sucursal (confirmado)</Badge
        >
        <Badge v-else-if="!row.branch" variant="danger">Sin sucursal</Badge>

        <Badge v-if="row.needs_review" variant="warning"
            >Revisar atribución</Badge
        >
    </div>
</template>
