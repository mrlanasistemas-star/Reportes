<script setup lang="ts">
/**
 * MovementRow — fila de una persona en «Movimientos»: nombre, sucursal,
 * etiqueta de estado (opcional), lo que dice People y las acciones. La
 * evidencia de las fuentes y la nota de conciliación quedan detrás del botón
 * «Detalle» para que la lista se lea de un vistazo.
 *
 * Se renderiza como <li> dentro de una lista `divide-y`.
 *
 * Props:
 * - item: persona del roster.
 * - showStatus: muestra la etiqueta de estado (útil en «Por confirmar», donde
 *   hay varias categorías).
 * - peopleExpect: qué se espera de People para el tono de su etiqueta.
 * - branchPrefix: texto antes de la sucursal (p. ej. «Última sucursal»).
 *
 * Slots:
 * - actions: botones de la fila (confirmar / no es baja).
 */
import { ChevronDown } from 'lucide-vue-next';
import { computed, ref, useId } from 'vue';
import PeopleEvidenceBadge from '@/components/asignaciones/PeopleEvidenceBadge.vue';
import { statusVariant } from '@/components/asignaciones/rosterStatus';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { RosterMovementItem } from '@/types/asignaciones';

const props = withDefaults(
    defineProps<{
        item: RosterMovementItem;
        showStatus?: boolean;
        peopleExpect?: 'baja' | 'activo';
        branchPrefix?: string;
    }>(),
    { showStatus: false, peopleExpect: 'activo', branchPrefix: '' },
);

/** Detalle (fuentes y nota) desplegado. */
const open = ref(false);
/** Id del bloque de detalle (aria-controls). */
const detailId = useId();

/** Hay algo que mostrar en el detalle. */
const hasDetail = computed(
    () =>
        !!props.item.evidence?.length ||
        !!props.item.reconciliation_note ||
        !!props.item.people,
);
</script>

<template>
    <li class="px-4 py-3 sm:px-5">
        <div
            class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
        >
            <div class="min-w-0 flex-1">
                <p
                    class="truncate text-sm font-semibold text-foreground"
                    :title="item.employee_name"
                >
                    {{ item.employee_name }}
                </p>
                <div
                    class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground"
                >
                    <span class="min-w-0 truncate"
                        ><template v-if="branchPrefix"
                            >{{ branchPrefix }}: </template
                        >{{ item.branch_name || 'Sin sucursal' }}</span
                    >
                    <Badge
                        v-if="showStatus && item.status_label"
                        :variant="statusVariant(item.status)"
                    >
                        {{ item.status_label }}
                    </Badge>
                    <PeopleEvidenceBadge
                        v-if="item.people"
                        :people="item.people"
                        :expect="peopleExpect"
                    />
                </div>
            </div>

            <div
                v-if="$slots.actions || hasDetail"
                class="flex shrink-0 flex-wrap items-center gap-2"
            >
                <slot name="actions" />
                <Button
                    v-if="hasDetail"
                    variant="ghost"
                    size="sm"
                    class="text-muted-foreground"
                    :aria-expanded="open"
                    :aria-controls="detailId"
                    @click="open = !open"
                >
                    Detalle
                    <ChevronDown
                        class="transition-transform duration-150"
                        :class="open ? 'rotate-180' : ''"
                        aria-hidden="true"
                    />
                </Button>
            </div>
        </div>

        <!-- Fuentes y nota de conciliación -->
        <div
            v-if="open"
            :id="detailId"
            class="mt-2 space-y-1 border-l-2 border-border pl-3 text-xs text-muted-foreground"
        >
            <p v-if="item.reconciliation_note">
                {{ item.reconciliation_note }}
            </p>
            <ul v-if="item.evidence?.length" class="space-y-0.5">
                <li v-for="(e, i) in item.evidence" :key="i">
                    <span class="font-medium text-foreground"
                        >{{ e.fuente }}:</span
                    >
                    {{ e.detalle }}
                </li>
            </ul>
            <p v-if="item.people">
                <span class="font-medium text-foreground">People:</span>
                {{
                    [
                        item.people.status,
                        item.people.branch,
                        item.people.position,
                        item.people.number ? `No. ${item.people.number}` : null,
                    ]
                        .filter(Boolean)
                        .join(' · ') || 'sin datos'
                }}
            </p>
        </div>
    </li>
</template>
