<script setup lang="ts">
/**
 * PeopleEvidenceBadge — etiqueta corta con lo que MR LANA PEOPLE dice de la
 * persona: «Baja en People · 10/05/2026» o «Activo en People». El detalle
 * (sucursal, puesto, número, cómo se empató) va en el `title`.
 *
 * Se usa en MovementRow. Solo informa: no cambia la clasificación.
 *
 * Props:
 * - people: evidencia de People (null = no se encontró en People).
 * - expect: lo que se espera del movimiento — 'baja' (por conciliar o baja) o
 *   'activo' (alta/reingreso). Si People coincide, el tono es de confirmación;
 *   si contradice, es de aviso.
 */
import { UserCheck, UserX } from 'lucide-vue-next';
import { computed } from 'vue';
import { formatPeopleDate } from '@/components/asignaciones/people';
import { Badge } from '@/components/ui/badge';
import type { PeopleEvidence } from '@/types/asignaciones';

const props = defineProps<{
    people: PeopleEvidence;
    expect: 'baja' | 'activo';
}>();

/** People coincide con el movimiento. */
const agrees = computed(() =>
    props.expect === 'baja' ? props.people.is_baja : !props.people.is_baja,
);

/** Texto visible. */
const label = computed(() => {
    if (props.people.is_baja) {
        const date = formatPeopleDate(props.people.baja_date);

        return date ? `Baja en People · ${date}` : 'Baja en People';
    }

    return 'Activo en People';
});

/** Detalle para el `title` (sucursal, puesto, número y cómo se empató). */
const detail = computed(() =>
    [
        props.people.status ? `Estatus: ${props.people.status}` : null,
        props.people.branch ? `Sucursal: ${props.people.branch}` : null,
        props.people.position ? `Puesto: ${props.people.position}` : null,
        props.people.number ? `No. empleado: ${props.people.number}` : null,
        props.people.via === 'clave'
            ? 'Encontrado por clave'
            : 'Encontrado por nombre',
    ]
        .filter(Boolean)
        .join(' · '),
);
</script>

<template>
    <Badge
        :variant="agrees ? (people.is_baja ? 'danger' : 'success') : 'warning'"
        :title="detail"
    >
        <UserX v-if="people.is_baja" aria-hidden="true" />
        <UserCheck v-else aria-hidden="true" />
        {{ label }}
    </Badge>
</template>
