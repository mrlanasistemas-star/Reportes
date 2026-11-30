<script setup lang="ts">
/**
 * AutoPeriodsList — periodos agrupados automáticos (bimestres, trimestres,
 * semestres, anual) como fichas compactas por tipo: nombre, meses operativos
 * que agrupa (chips P05 P06), rango corto, avance de archivos, estado y la
 * acción de cerrar / reabrir.
 *
 * Se usa en pages/Periodos/Index. La acción se emite; la página la resuelve
 * con `usePeriodosIndex` (pide confirmación antes de cambiar el estado).
 *
 * Props:
 * - groups: periodos agrupados por tipo, ya ordenados.
 * - codeByLabel: nombre de mes operativo → código P (para los chips).
 *
 * Emits:
 * - toggle: cerrar o reabrir el periodo.
 */
import { Lock, LockOpen } from 'lucide-vue-next';
import {
    formatCompactRange,
    getPeriodTitle,
    getShortName,
} from '@/components/periodos/periodFormat';
import type {
    PeriodGroup,
    PeriodRow,
} from '@/components/periodos/periodFormat';
import PeriodProgress from '@/components/periodos/PeriodProgress.vue';
import PeriodStatusBadge from '@/components/periodos/PeriodStatusBadge.vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    groups: PeriodGroup[];
    codeByLabel: Record<string, string>;
}>();

defineEmits<{
    toggle: [period: PeriodRow];
}>();

/**
 * Texto del chip de un mes agrupado: su código P si se conoce; si no, su nombre corto.
 *
 * @param label Nombre del mes operativo.
 */
function chipText(label: string) {
    return props.codeByLabel[label] ?? getShortName(label);
}
</script>

<template>
    <div class="divide-y divide-border">
        <section
            v-for="group in groups"
            :key="group.key"
            class="grid gap-3 px-4 py-4 sm:px-5 lg:grid-cols-[8rem_minmax(0,1fr)] lg:gap-6"
        >
            <h3 class="pt-0.5 text-sm font-semibold text-foreground">
                {{ group.title }}
                <span
                    class="ml-1 font-normal text-muted-foreground tabular-nums"
                    >{{ group.periods.length }}</span
                >
            </h3>

            <ul
                class="app-stagger grid gap-2 sm:grid-cols-2 xl:grid-cols-3"
                style="--stagger-offset: 160ms"
            >
                <li
                    v-for="period in group.periods"
                    :key="period.id"
                    class="flex min-w-0 flex-col gap-2 rounded-lg bg-muted/60 p-3"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-foreground">
                                {{ getPeriodTitle(period) }}
                                <span
                                    class="font-normal text-muted-foreground tabular-nums"
                                    >{{ period.year }}</span
                                >
                            </p>
                            <p
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{
                                    formatCompactRange(
                                        period.start_date,
                                        period.end_date,
                                    )
                                }}
                            </p>
                        </div>
                        <PeriodStatusBadge :period="period" />
                    </div>

                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <div
                            v-if="period.component_labels?.length"
                            class="flex min-w-0 flex-wrap gap-1"
                            :aria-label="`Agrupa: ${period.component_labels.join(', ')}`"
                        >
                            <span
                                v-for="label in period.component_labels"
                                :key="label"
                                class="rounded-sm border border-border bg-card px-1.5 py-0.5 text-[11px] font-medium text-foreground tabular-nums"
                                :title="label"
                            >
                                {{ chipText(label) }}
                            </span>
                        </div>
                        <PeriodProgress :period="period" />
                        <Button
                            variant="ghost"
                            size="sm"
                            class="ml-auto h-7 gap-1 px-2 text-xs"
                            :class="
                                period.is_closed
                                    ? 'text-warning hover:text-warning'
                                    : 'text-muted-foreground'
                            "
                            :aria-label="`${period.is_closed ? 'Reabrir' : 'Cerrar'} ${period.label}`"
                            title="Se pide confirmación antes de cambiar el estado."
                            @click="$emit('toggle', period)"
                        >
                            <LockOpen
                                v-if="period.is_closed"
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            <Lock v-else class="size-3.5" aria-hidden="true" />
                            {{ period.is_closed ? 'Reabrir' : 'Cerrar' }}
                        </Button>
                    </div>
                </li>
            </ul>
        </section>
    </div>
</template>
