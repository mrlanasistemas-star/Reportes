<script setup lang="ts">
/**
 * RosterMovementCard — fila de un movimiento laboral del roster: nombre,
 * sucursal, periodo, etiqueta de estado, nota de conciliación y fuentes de
 * evidencia desplegables. Se renderiza como <li> dentro de una lista
 * `divide-y` (no es una tarjeta con borde propio).
 *
 * Se usa en PeriodMovementsPanel y PendingReconciliationPanel.
 *
 * Props:
 * - item: movimiento del roster.
 * - branchPrefix: texto antes de la sucursal (opcional).
 *
 * Slots:
 * - actions: botones de acción de la fila (p. ej. confirmar baja).
 */
import { ChevronRight } from 'lucide-vue-next';
import { ref } from 'vue';
import { statusVariant } from '@/components/asignaciones/rosterStatus';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { RosterMovementItem } from '@/types/asignaciones';

defineProps<{
    item: RosterMovementItem;
    /** Texto antes de la sucursal (p. ej. "Última sucursal conocida"). */
    branchPrefix?: string;
}>();

/** Si la lista de fuentes de evidencia está desplegada. */
const showEvidence = ref(false);
</script>

<template>
    <li class="px-5 py-3">
        <div
            class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between sm:gap-4"
        >
            <!-- Nombre, estado, sucursal y periodo -->
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <p
                        class="min-w-0 truncate text-sm font-semibold text-foreground"
                        :title="item.employee_name"
                    >
                        {{ item.employee_name }}
                    </p>
                    <Badge
                        v-if="item.status_label"
                        :variant="statusVariant(item.status)"
                    >
                        {{ item.status_label }}
                    </Badge>
                </div>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    <template v-if="branchPrefix">{{ branchPrefix }}: </template
                    >{{ item.branch_name || 'Sin sucursal asignada' }}
                    <template v-if="item.period_label">
                        · {{ item.period_label }}</template
                    >
                </p>
                <p
                    v-if="item.reconciliation_note"
                    class="mt-1 text-xs text-muted-foreground"
                >
                    {{ item.reconciliation_note }}
                </p>

                <!-- Fuentes de evidencia (desplegables) -->
                <div v-if="item.evidence?.length" class="mt-1">
                    <Button
                        variant="ghost"
                        size="sm"
                        class="-ml-2 h-7 px-2 text-xs text-muted-foreground"
                        :aria-expanded="showEvidence"
                        @click="showEvidence = !showEvidence"
                    >
                        <ChevronRight
                            class="size-3.5 transition-transform duration-150"
                            :class="showEvidence ? 'rotate-90' : ''"
                            aria-hidden="true"
                        />
                        {{
                            showEvidence
                                ? 'Ocultar fuentes'
                                : `Ver fuentes (${item.evidence.length})`
                        }}
                    </Button>
                    <ul
                        v-if="showEvidence"
                        class="mt-1 space-y-1 border-l border-border pl-3 text-xs text-muted-foreground"
                    >
                        <li v-for="(e, i) in item.evidence" :key="i">
                            <span class="font-medium text-foreground"
                                >{{ e.fuente }}:</span
                            >
                            {{ e.detalle }}
                        </li>
                    </ul>
                </div>
            </div>

            <!-- Acciones del slot -->
            <div
                v-if="$slots.actions"
                class="flex shrink-0 flex-wrap items-center gap-2"
            >
                <slot name="actions" />
            </div>
        </div>
    </li>
</template>
