<script setup lang="ts">
/**
 * LaborHistoryPanel — tabla "Histórico laboral" con la plantilla NOI, altas,
 * bajas confirmadas y pendientes de cada periodo mensual.
 *
 * Se usa en pages/AsignacionSucursal/Index. Cada fila es un enlace (clic, Enter
 * o Espacio) que recarga la página con ese periodo seleccionado.
 *
 * Props:
 * - rows: resumen por periodo.
 * - selectedPeriodId: periodo abierto actualmente (se resalta su fila).
 */
import { router } from '@inertiajs/vue3';
import { ChevronRight } from 'lucide-vue-next';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import type { LaborHistoryRow } from '@/types/asignaciones';

defineProps<{
    rows: LaborHistoryRow[];
    selectedPeriodId: number | null;
}>();

/**
 * Navega a la pantalla de asignaciones con el periodo indicado.
 * @param periodId id del periodo a abrir
 */
function open(periodId: number) {
    router.get(
        '/asignaciones-empleado-sucursal',
        { period_id: periodId },
        { preserveScroll: false },
    );
}
</script>

<template>
    <AppSectionCard
        title="Histórico laboral"
        subtitle="Plantilla y movimientos de cada periodo mensual, tal como se calcularon. Solo las bajas confirmadas cuentan en la rotación. Haz clic en un periodo para abrirlo."
        :padded="false"
    >
        <div class="app-table-content">
            <table class="app-table min-w-[600px]">
                <thead>
                    <tr>
                        <th>Periodo</th>
                        <th class="text-right">Plantilla NOI</th>
                        <th class="text-right">Altas</th>
                        <th class="text-right">Bajas confirmadas</th>
                        <th class="text-right">Pendientes</th>
                        <th class="w-10"><span class="sr-only">Abrir</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in rows"
                        :key="row.period_id"
                        class="cursor-pointer focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                        :class="
                            row.period_id === selectedPeriodId
                                ? 'bg-selected hover:bg-selected'
                                : ''
                        "
                        tabindex="0"
                        role="link"
                        :aria-label="`Abrir periodo ${row.label}`"
                        :aria-current="
                            row.period_id === selectedPeriodId
                                ? 'page'
                                : undefined
                        "
                        @click="open(row.period_id)"
                        @keydown.enter.prevent="open(row.period_id)"
                        @keydown.space.prevent="open(row.period_id)"
                    >
                        <td class="font-medium whitespace-nowrap">
                            {{ row.label }}
                        </td>
                        <!-- Cifras del periodo, o aviso si su plantilla no se ha calculado -->
                        <template v-if="row.calculado">
                            <td class="text-right">
                                {{ row.plantilla }}
                            </td>
                            <td class="text-right">
                                {{ row.altas }}
                            </td>
                            <td
                                class="text-right"
                                :class="
                                    row.bajas_confirmadas ? 'text-danger' : ''
                                "
                            >
                                {{ row.bajas_confirmadas }}
                            </td>
                            <td
                                class="text-right"
                                :class="
                                    row.pendientes
                                        ? 'font-semibold text-warning'
                                        : ''
                                "
                            >
                                {{ row.pendientes }}
                            </td>
                        </template>
                        <td
                            v-else
                            colspan="4"
                            class="text-right text-xs text-muted-foreground"
                        >
                            Sin plantilla calculada
                        </td>
                        <td class="text-right text-muted-foreground">
                            <ChevronRight
                                class="ml-auto size-4"
                                aria-hidden="true"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppSectionCard>
</template>
