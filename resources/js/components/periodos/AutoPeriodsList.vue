<script setup lang="ts">
/**
 * AutoPeriodsList — bloque «Periodos agrupados automáticos» del listado de
 * Periodos: una tabla por tipo (bimestres, trimestres, semestres, anual) con
 * rango, meses operativos que lo forman, avance de archivos, estado y la
 * acción de cerrar / reabrir.
 *
 * Se usa en pages/Periodos/Index. La acción se emite; la página la resuelve
 * con `usePeriodosIndex` (pide confirmación antes de cambiar el estado).
 *
 * Props:
 * - groups: periodos agrupados por tipo, ya ordenados.
 *
 * Emits:
 * - toggle: cerrar o reabrir el periodo.
 */
import { Lock, LockOpen } from 'lucide-vue-next';
import {
    formatRange,
    getPeriodTitle,
    getStatusLabel,
    getStatusVariant,
} from '@/components/periodos/periodFormat';
import type {
    PeriodGroup,
    PeriodRow,
} from '@/components/periodos/periodFormat';
import PeriodProgress from '@/components/periodos/PeriodProgress.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

defineProps<{
    groups: PeriodGroup[];
}>();

defineEmits<{
    toggle: [period: PeriodRow];
}>();
</script>

<template>
    <div class="divide-y divide-border">
        <div v-for="group in groups" :key="group.key">
            <div class="flex items-baseline gap-2 px-5 pt-4 pb-2">
                <h4 class="text-sm font-semibold text-foreground">
                    {{ group.title }}
                </h4>
                <p class="text-xs text-muted-foreground">
                    {{ group.periods.length }} periodo(s) generados
                    automáticamente
                </p>
            </div>

            <div class="app-table-content">
                <table class="app-table min-w-[960px]">
                    <thead>
                        <tr>
                            <th class="w-36">Periodo</th>
                            <th>Rango</th>
                            <th>Meses operativos</th>
                            <th class="w-52">Progreso del periodo</th>
                            <th class="w-36">Estado</th>
                            <th class="w-40 text-right">
                                <span class="sr-only">Acciones</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="period in group.periods" :key="period.id">
                            <td class="font-medium whitespace-nowrap">
                                {{ getPeriodTitle(period) }}
                            </td>
                            <td class="whitespace-nowrap text-muted-foreground">
                                {{
                                    formatRange(
                                        period.start_date,
                                        period.end_date,
                                    )
                                }}
                            </td>
                            <td class="min-w-56 text-xs text-muted-foreground">
                                {{
                                    period.component_labels?.length
                                        ? period.component_labels.join(', ')
                                        : 'Agrupación de meses operativos.'
                                }}
                            </td>
                            <td>
                                <PeriodProgress :period="period" />
                            </td>
                            <td>
                                <Badge :variant="getStatusVariant(period)">
                                    {{ getStatusLabel(period) }}
                                </Badge>
                            </td>
                            <td class="text-right">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    :class="
                                        period.is_closed
                                            ? 'text-warning hover:text-warning'
                                            : ''
                                    "
                                    title="Se pide confirmación antes de cambiar el estado."
                                    @click="$emit('toggle', period)"
                                >
                                    <LockOpen
                                        v-if="period.is_closed"
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    <Lock
                                        v-else
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {{
                                        period.is_closed
                                            ? 'Reabrir periodo'
                                            : 'Cerrar periodo'
                                    }}
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
