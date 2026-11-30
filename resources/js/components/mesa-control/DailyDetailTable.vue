<script setup lang="ts">
/**
 * DailyDetailTable — detalle diario: procesadas, meta, cumplimiento,
 * autorizadas, rechazadas y canceladas por día, con el total del periodo al
 * pie (coincide con las cifras de arriba). Cada cifra abre las solicitudes de
 * ese día (y de ese resultado).
 */
import { computed } from 'vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import { complianceTone, count, metricText, toneText } from '@/lib/mesaControl';
import type { McDayRow, McGoal, McResults } from '@/types/mesaControl';

const props = defineProps<{
    days: McDayRow[];
    results: McResults;
    goal: McGoal;
}>();

const rows = computed(() =>
    props.days.filter((d) => d.worked || d.processed > 0),
);

const OUTCOMES = [
    { key: 'approved', label: 'Autorizadas' },
    { key: 'rejected', label: 'Rechazadas' },
    { key: 'cancelled', label: 'Canceladas' },
] as const;
</script>

<template>
    <div class="app-table-content">
        <table class="app-table min-w-[36rem]">
            <thead>
                <tr>
                    <th scope="col">Día</th>
                    <th scope="col" class="text-right">Procesadas</th>
                    <th scope="col" class="text-right">Meta</th>
                    <th scope="col" class="text-right">Cumplimiento</th>
                    <th
                        v-for="o in OUTCOMES"
                        :key="o.key"
                        scope="col"
                        class="text-right"
                    >
                        {{ o.label }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="d in rows" :key="d.date">
                    <td class="whitespace-nowrap">{{ d.label }}</td>
                    <td class="text-right font-medium">
                        <DrillNumber
                            :value="d.processed"
                            :metric="`day:${d.date}`"
                            :title="`Procesadas el ${d.label}`"
                        />
                    </td>
                    <td class="text-right">{{ count(d.goal) }}</td>
                    <td
                        class="text-right"
                        :class="toneText[complianceTone(d.compliance.value)]"
                    >
                        {{ metricText(d.compliance, 'percent') }}
                    </td>
                    <td v-for="o in OUTCOMES" :key="o.key" class="text-right">
                        <DrillNumber
                            :value="d[o.key]"
                            :metric="`day:${d.date}`"
                            :title="`${o.label} el ${d.label}`"
                            :extra="{ outcome: o.key }"
                        />
                    </td>
                </tr>
                <tr v-if="!rows.length">
                    <td colspan="7" class="text-center text-muted-foreground">
                        No hubo días laborados en este periodo.
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="border-t border-border font-semibold">
                    <td class="px-4 py-3">Total del periodo</td>
                    <td class="px-4 text-right">
                        {{ count(results.processed) }}
                    </td>
                    <td class="px-4 text-right">{{ count(goal.goal) }}</td>
                    <td
                        class="px-4 text-right"
                        :class="toneText[complianceTone(goal.compliance.value)]"
                    >
                        {{ metricText(goal.compliance, 'percent') }}
                    </td>
                    <td
                        v-for="o in OUTCOMES"
                        :key="o.key"
                        class="px-4 text-right"
                    >
                        {{ count(results[o.key]) }}
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
