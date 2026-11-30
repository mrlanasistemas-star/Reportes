<script setup lang="ts">
/**
 * AnalystTable — comparativo entre analistas: una fila por analista y la fila
 * del equipo al pie (SLA y FPY del equipo vienen de Chat Manager sumando
 * numeradores y denominadores, nunca promediando). Columnas ordenables; el
 * nombre abre el tablero individual con el mismo periodo y filtros y la cifra
 * de procesadas abre sus solicitudes.
 */
import { Link } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronRight } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import {
    complianceTone,
    count,
    metricText,
    signed,
    toneText,
} from '@/lib/mesaControl';
import type { McAnalystRow, McMetric } from '@/types/mesaControl';

const props = defineProps<{
    analysts: McAnalystRow[];
    teamRow: McAnalystRow | null;
    hrefFor: (id: number) => string;
}>();

type SortKey =
    | 'name'
    | 'processed'
    | 'goal'
    | 'compliance'
    | 'gap'
    | 'productivity'
    | 'sla_closures'
    | 'fpy';

const COLUMNS: { key: SortKey; label: string; numeric: boolean }[] = [
    { key: 'name', label: 'Analista', numeric: false },
    { key: 'processed', label: 'Procesadas', numeric: true },
    { key: 'goal', label: 'Meta', numeric: true },
    { key: 'compliance', label: 'Cumplimiento', numeric: true },
    { key: 'gap', label: 'Brecha', numeric: true },
    { key: 'productivity', label: 'Sol/h', numeric: true },
    { key: 'sla_closures', label: 'SLA de cierres', numeric: true },
    { key: 'fpy', label: 'FPY', numeric: true },
];

const sortKey = ref<SortKey>('compliance');
const sortDir = ref<'asc' | 'desc'>('desc');

function value(row: McAnalystRow, key: SortKey): number | string | null {
    const v = row[key] as number | string | McMetric | null;

    return v !== null && typeof v === 'object' ? v.value : v;
}

const sorted = computed(() => {
    const dir = sortDir.value === 'asc' ? 1 : -1;

    return [...props.analysts].sort((a, b) => {
        const va = value(a, sortKey.value);
        const vb = value(b, sortKey.value);

        // Los «No aplica / No disponible» siempre al final.
        if (va === null || vb === null) {
            return va === vb ? 0 : va === null ? 1 : -1;
        }

        const diff =
            typeof va === 'string'
                ? va.localeCompare(String(vb), 'es')
                : va - (vb as number);

        return diff * dir || a.name.localeCompare(b.name, 'es');
    });
});

function sortBy(key: SortKey): void {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortKey.value = key;
        sortDir.value = key === 'name' ? 'asc' : 'desc';
    }
}

function ariaSort(key: SortKey): 'ascending' | 'descending' | 'none' {
    if (sortKey.value !== key) {
        return 'none';
    }

    return sortDir.value === 'asc' ? 'ascending' : 'descending';
}
</script>

<template>
    <div class="app-table-content">
        <table class="app-table min-w-[44rem]">
            <thead>
                <tr>
                    <th
                        v-for="c in COLUMNS"
                        :key="c.key"
                        scope="col"
                        :aria-sort="ariaSort(c.key)"
                        :class="[
                            c.numeric
                                ? 'text-right'
                                : 'sticky left-0 z-(--z-raised) bg-muted text-left',
                        ]"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm hover:text-foreground"
                            :class="c.numeric ? 'flex-row-reverse' : ''"
                            @click="sortBy(c.key)"
                        >
                            {{ c.label }}
                            <ArrowUp
                                v-if="sortKey === c.key && sortDir === 'asc'"
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            <ArrowDown
                                v-else-if="sortKey === c.key"
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            <ArrowUpDown
                                v-else
                                class="size-3.5 opacity-40"
                                aria-hidden="true"
                            />
                        </button>
                    </th>
                    <th scope="col" class="w-8">
                        <span class="sr-only">Abrir</span>
                    </th>
                </tr>
            </thead>
            <TransitionGroup tag="tbody" name="app-list">
                <tr v-for="a in sorted" :key="a.id" class="group">
                    <td
                        class="sticky left-0 z-(--z-raised) bg-card group-hover:bg-hover"
                    >
                        <Link
                            :href="hrefFor(a.id)"
                            class="font-medium text-foreground underline-offset-4 hover:underline"
                        >
                            {{ a.name }}
                        </Link>
                        <p class="text-xs text-muted-foreground">
                            {{ metricText(a.net_hours, 'hours') }} netas
                        </p>
                    </td>
                    <td class="text-right">
                        <DrillNumber
                            :value="a.processed"
                            metric="processed"
                            :title="`Procesadas de ${a.name}`"
                            :extra="{ analyst: a.id }"
                        />
                    </td>
                    <td class="text-right">{{ count(a.goal) }}</td>
                    <td
                        class="text-right font-medium"
                        :class="toneText[complianceTone(a.compliance.value)]"
                    >
                        {{ metricText(a.compliance, 'percent') }}
                    </td>
                    <td
                        class="text-right"
                        :class="toneText[complianceTone(a.compliance.value)]"
                    >
                        {{ signed(a.gap) }}
                    </td>
                    <td class="text-right">
                        {{ metricText(a.productivity, 'decimal') }}
                    </td>
                    <td class="text-right">
                        {{ metricText(a.sla_closures, 'percent') }}
                    </td>
                    <td class="text-right">
                        {{ metricText(a.fpy, 'percent') }}
                    </td>
                    <td class="pr-3 text-right">
                        <Link
                            :href="hrefFor(a.id)"
                            class="inline-flex size-7 items-center justify-center rounded-md text-muted-foreground hover:bg-hover hover:text-foreground"
                            :aria-label="`Abrir el tablero de ${a.name}`"
                        >
                            <ChevronRight class="size-4" />
                        </Link>
                    </td>
                </tr>
            </TransitionGroup>
            <tfoot v-if="teamRow">
                <tr class="border-t border-border font-semibold">
                    <td class="sticky left-0 z-(--z-raised) bg-card px-4 py-3">
                        Equipo
                    </td>
                    <td class="px-4 text-right">
                        {{ count(teamRow.processed) }}
                    </td>
                    <td class="px-4 text-right">{{ count(teamRow.goal) }}</td>
                    <td
                        class="px-4 text-right"
                        :class="
                            toneText[complianceTone(teamRow.compliance.value)]
                        "
                    >
                        {{ metricText(teamRow.compliance, 'percent') }}
                    </td>
                    <td
                        class="px-4 text-right"
                        :class="
                            toneText[complianceTone(teamRow.compliance.value)]
                        "
                    >
                        {{ signed(teamRow.gap) }}
                    </td>
                    <td class="px-4 text-right">
                        {{ metricText(teamRow.productivity, 'decimal') }}
                    </td>
                    <td class="px-4 text-right">
                        {{ metricText(teamRow.sla_closures, 'percent') }}
                    </td>
                    <td class="px-4 text-right">
                        {{ metricText(teamRow.fpy, 'percent') }}
                    </td>
                    <td />
                </tr>
            </tfoot>
        </table>
    </div>
</template>
