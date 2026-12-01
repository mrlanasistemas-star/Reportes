<script setup lang="ts">
/**
 * EmployeeAssignmentCard — fila de un colaborador con su sucursal asignada,
 * puesto, tipo y confianza del match (explicación en la «i»), notas y la
 * acción «Asignar sucursal». Se renderiza como <li> dentro de una lista `divide-y` (no es una
 * tarjeta con borde propio).
 *
 * Se usa en AssignmentsTab (listado de asignaciones).
 *
 * Props:
 * - item: asignación del colaborador (estado del match, sucursal, puesto, alias).
 *
 * Emits:
 * - assign: se pidió abrir el modal para asignar sucursal.
 * - update-position: nuevo puesto capturado (texto ya recortado).
 */
import { PenSquare } from 'lucide-vue-next';
import { computed } from 'vue';
import { appSwal as Swal } from '@/components/feedback/ConfirmDialog';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { Assignment } from '@/types/asignaciones';

const props = defineProps<{
    item: Assignment;
}>();

const emit = defineEmits<{ assign: []; 'update-position': [value: string] }>();

// 7 del cierre OKR (04-oct-2026): puesto/cargo no existe en ninguna fuente
// real del proyecto — se captura aquí, mínimo y persistente, y desde ahí la
// Carta Compromiso lo precarga sin volver a pedirlo.
/** Pide el puesto en un diálogo SweetAlert2 y, si se confirma, emite `update-position`. */
async function editPosition() {
    const { value, isConfirmed } = await Swal.fire({
        title: 'Puesto del colaborador',
        input: 'text',
        inputLabel: props.item.employee_name,
        inputValue: props.item.position ?? '',
        inputPlaceholder: 'Ej. Gestor de Cobranza',
        showCancelButton: true,
        confirmButtonText: 'Guardar',
        cancelButtonText: 'Cancelar',
    });

    if (isConfirmed) {
        emit('update-position', (value ?? '').trim());
    }
}

/** Iniciales del nombre (máx. 2 letras) para el avatar; '?' si no hay nombre. */
const initials = computed(() => {
    const parts = props.item.employee_name.trim().split(/\s+/).filter(Boolean);

    if (!parts.length) {
        return '?';
    }

    return (parts[0][0] + (parts[1]?.[0] ?? '')).toUpperCase();
});

/** Variante del Badge por estado del match. */
const statusVariant: Record<
    Assignment['ui_status'],
    'success' | 'info' | 'danger' | 'warning'
> = {
    matched: 'success',
    manual: 'info',
    unmatched: 'danger',
    pending: 'warning',
};

/** Texto visible de cada estado del match. */
const statusLabel: Record<Assignment['ui_status'], string> = {
    matched: 'Match correcto',
    manual: 'Manual',
    unmatched: 'Sin match',
    pending: 'Pendiente',
};

/** Variante del estado actual (pendiente si el estado es desconocido). */
const variant = computed(
    () => statusVariant[props.item.ui_status] ?? statusVariant.pending,
);

/**
 * Formatea la confianza del match como porcentaje entero.
 * @param value fracción entre 0 y 1; '—' si no hay valor
 */
function formatConfidence(value?: number | null) {
    if (value === null || value === undefined) {
        return '—';
    }

    return `${Math.round(value * 100)}%`;
}
</script>

<template>
    <li
        class="grid gap-3 px-4 py-3.5 sm:px-5 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1.1fr)_auto] lg:items-center lg:gap-6"
    >
        <!-- Identidad: iniciales, nombre, alias y estado del match -->
        <div class="flex min-w-0 items-start gap-3">
            <div
                class="flex size-9 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-semibold text-muted-foreground"
                aria-hidden="true"
            >
                {{ initials }}
            </div>
            <div class="min-w-0">
                <h3
                    class="truncate text-sm font-semibold text-foreground"
                    :title="item.employee_name"
                >
                    {{ item.employee_name }}
                </h3>
                <p
                    v-if="item.aliases && item.aliases.length > 0"
                    class="truncate text-xs text-warning"
                    :title="`Variantes fusionadas: ${item.aliases.map((a) => a.employee_name).join(', ')}`"
                >
                    También:
                    {{ item.aliases.map((a) => a.employee_name).join(' · ') }}
                </p>
                <p v-else class="truncate text-xs text-muted-foreground">
                    {{ item.normalized_name || 'Sin nombre normalizado' }}
                </p>
                <div class="mt-1.5 flex flex-wrap gap-1">
                    <Badge :variant="variant">
                        {{ statusLabel[item.ui_status] }}
                    </Badge>
                    <Badge v-if="item.was_manual_reviewed" variant="info">
                        Ajuste manual
                    </Badge>
                </div>
            </div>
        </div>

        <!-- Sucursal y puesto -->
        <dl class="min-w-0 space-y-1 text-sm">
            <div>
                <dt class="sr-only">Sucursal</dt>
                <dd class="truncate font-medium text-foreground">
                    {{ item.branch_name || 'Sin sucursal asignada' }}
                </dd>
            </div>
            <div class="flex items-center gap-2">
                <dt class="sr-only">Puesto</dt>
                <dd
                    class="min-w-0 truncate text-xs"
                    :class="
                        item.position
                            ? 'text-foreground'
                            : 'text-muted-foreground italic'
                    "
                >
                    {{ item.position || 'Sin puesto registrado' }}
                </dd>
                <Button
                    variant="link"
                    size="sm"
                    class="h-auto shrink-0 px-0 text-xs"
                    :aria-label="`Editar puesto de ${item.employee_name}`"
                    @click="editPosition"
                >
                    Editar
                </Button>
            </div>
        </dl>

        <!-- Match (la explicación va en la «i») y notas -->
        <div class="min-w-0 space-y-1 text-xs text-muted-foreground">
            <p class="flex items-center gap-1.5 text-sm text-foreground">
                <span class="truncate">{{
                    item.match_label || 'Pendiente'
                }}</span>
                <span class="text-muted-foreground tabular-nums"
                    >· {{ formatConfidence(item.confidence) }}</span
                >
                <InfoTip
                    v-if="item.match_explanation"
                    :text="item.match_explanation"
                    :label="`Cómo se asignó a ${item.employee_name}`"
                />
            </p>
            <p v-if="item.notes" class="line-clamp-2" :title="item.notes">
                {{ item.notes }}
            </p>
        </div>

        <!-- Acción -->
        <div class="flex items-center lg:justify-end">
            <Button
                variant="outline"
                size="sm"
                :title="
                    item.updated_at
                        ? `Última actualización: ${item.updated_at}`
                        : undefined
                "
                @click="$emit('assign')"
            >
                <PenSquare aria-hidden="true" />
                Asignar sucursal
            </Button>
        </div>
    </li>
</template>
