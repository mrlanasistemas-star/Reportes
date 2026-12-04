<script setup lang="ts">
/**
 * ParetoBlock — Pareto de solicitudes procesadas por analista, tal como lo
 * calcula Chat Manager y con el mismo dibujo que su Mesa de Control: barras de
 * mayor a menor (grupo hasta el 80 % en lima sobre una banda clara, resto en
 * cian), curva del acumulado en teal, referencia del 80 % y corte en rojo; las
 * analistas sin procesadas aparecen al final, en ceros. Debajo, el resumen
 * grupo / resto.
 */
import { computed } from 'vue';
import BrandParetoChart from '@/components/charts/BrandParetoChart.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import { count, pctShort } from '@/lib/mesaControl';
import type { McPareto } from '@/types/mesaControl';

const props = defineProps<{ pareto: McPareto }>();

const total = computed(
    () => props.pareto.group.count + props.pareto.rest.count,
);

const noun = (n: number): string => (n === 1 ? 'analista' : 'analistas');

const description = computed(
    () =>
        `Pareto de ${count(props.pareto.total)} solicitudes procesadas entre ${count(props.pareto.items.length)} ${noun(props.pareto.items.length)}. ${props.pareto.reading}`,
);

const legend = [
    { key: 'group', label: 'Grupo hasta 80%' },
    { key: 'rest', label: 'Resto' },
    { key: 'line', label: '% acumulado' },
    { key: 'cut', label: 'Referencia 80%' },
];
</script>

<template>
    <div class="flex flex-col gap-3">
        <p
            v-if="pareto.no_base"
            class="py-10 text-center text-sm text-muted-foreground"
        >
            Sin solicitudes procesadas en el periodo.
        </p>
        <template v-else>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <ul
                    class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
                    aria-hidden="true"
                >
                    <li
                        v-for="item in legend"
                        :key="item.key"
                        class="inline-flex items-center gap-1.5"
                    >
                        <span
                            v-if="item.key === 'group'"
                            class="h-2.5 w-3.5 rounded-[3px] bg-[#8fd147]"
                        />
                        <span
                            v-else-if="item.key === 'rest'"
                            class="h-2.5 w-3.5 rounded-[3px] bg-[#6fd0e2]"
                        />
                        <span
                            v-else-if="item.key === 'line'"
                            class="relative inline-flex w-5 items-center"
                        >
                            <span
                                class="h-0.5 w-full rounded-full bg-[#1f6170] dark:bg-[#7fd3e3]"
                            />
                            <span
                                class="absolute left-1/2 size-2 -translate-x-1/2 rounded-full border-2 border-[#1f6170] bg-card dark:border-[#7fd3e3]"
                            />
                        </span>
                        <span
                            v-else
                            class="w-5 border-t-2 border-dashed border-[#b03a3a]"
                        />
                        {{ item.label }}
                    </li>
                </ul>
                <InfoTip
                    text="Qué parte de las analistas concentra el 80 % de las solicitudes procesadas. Las que no procesaron aparecen al final, en ceros. Es una lectura de concentración, no un ranking de productividad."
                    label="Cómo leer el Pareto"
                />
            </div>

            <BrandParetoChart
                :items="pareto.items"
                :cut-position="pareto.cut_position"
                value-label="Solicitudes"
                :description="description"
                :format="count"
                :plot-height="200"
            />

            <div class="grid gap-2 sm:grid-cols-2">
                <div class="rounded-lg bg-[#8fd147]/15 px-3 py-2 text-center">
                    <p
                        class="text-[0.6875rem] font-bold tracking-[0.05em] text-[#3f7a12] uppercase dark:text-[#9bdd4f]"
                    >
                        {{ count(pareto.group.count) }} de {{ count(total) }}
                        {{ noun(total) }} ({{
                            pctShort(pareto.group.categories_pct)
                        }})
                    </p>
                    <p class="text-sm font-bold tabular-nums">
                        {{ count(pareto.group.value) }} solicitudes ·
                        {{ pctShort(pareto.group.value_pct) }}
                    </p>
                </div>
                <div class="rounded-lg bg-[#6fd0e2]/15 px-3 py-2 text-center">
                    <p
                        class="text-[0.6875rem] font-bold tracking-[0.05em] text-[#1e6672] uppercase dark:text-[#80d8e8]"
                    >
                        {{ count(pareto.rest.count) }} de {{ count(total) }}
                        {{ noun(total) }} ({{
                            pctShort(pareto.rest.categories_pct)
                        }})
                    </p>
                    <p class="text-sm font-bold tabular-nums">
                        {{ count(pareto.rest.value) }} solicitudes ·
                        {{ pctShort(pareto.rest.value_pct) }}
                    </p>
                </div>
            </div>
        </template>
    </div>
</template>
