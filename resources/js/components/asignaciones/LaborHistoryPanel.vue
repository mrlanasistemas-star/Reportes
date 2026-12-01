<script setup lang="ts">
/**
 * LaborHistoryPanel — pestaña «Histórico»: altas vs bajas confirmadas por
 * periodo mensual (mini gráfica de columnas, últimos 12 con plantilla) y la
 * tabla compacta con plantilla y pendientes. Clic en una columna o una fila
 * abre ese periodo.
 *
 * Props:
 * - rows: resumen por periodo (del más reciente al más antiguo).
 * - selectedPeriodId: periodo abierto (se resalta).
 * - branchId: sucursal filtrada (se conserva al abrir otro periodo).
 */
import { router } from '@inertiajs/vue3';
import { ChevronRight } from 'lucide-vue-next';
import { computed } from 'vue';
import type { LaborHistoryRow } from '@/types/asignaciones';

const props = defineProps<{
    rows: LaborHistoryRow[];
    selectedPeriodId: number | null;
    branchId?: number | null;
}>();

/** Columnas máximas de la gráfica. */
const MAX_BARS = 12;

/** Etiqueta corta del periodo (sin el rango de fechas entre paréntesis). */
const short = (label: string) => label.replace(/\s*\(.*\)\s*$/, '');

/** Periodos con plantilla, del más antiguo al más reciente (para la gráfica). */
const bars = computed(() =>
    props.rows
        .filter((r) => r.calculado)
        .slice(0, MAX_BARS)
        .reverse(),
);

/** Mayor valor de altas o bajas (mínimo 1), base de la altura. */
const max = computed(() =>
    Math.max(1, ...bars.value.flatMap((r) => [r.altas, r.bajas_confirmadas])),
);

/**
 * Altura en % de una barra.
 * @param value cifra de la barra
 */
const height = (value: number) =>
    value ? `${Math.max(4, (value / max.value) * 100)}%` : '0%';

/**
 * Abre la pantalla con el periodo indicado.
 * @param periodId id del periodo
 */
function open(periodId: number) {
    router.get(
        '/asignaciones-empleado-sucursal',
        { period_id: periodId, branch_id: props.branchId || undefined },
        { preserveScroll: false },
    );
}
</script>

<template>
    <section class="app-section">
        <!-- Mini gráfica: altas vs bajas confirmadas -->
        <div
            v-if="bars.length"
            class="border-b border-border px-4 py-4 sm:px-5"
        >
            <div
                class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
            >
                <span class="inline-flex items-center gap-1.5"
                    ><span
                        class="size-2.5 rounded-sm bg-success"
                        aria-hidden="true"
                    />Altas</span
                >
                <span class="inline-flex items-center gap-1.5"
                    ><span
                        class="size-2.5 rounded-sm bg-danger"
                        aria-hidden="true"
                    />Bajas confirmadas</span
                >
            </div>
            <div class="overflow-x-auto">
                <ol
                    class="flex h-36 min-w-max items-end gap-2"
                    aria-label="Altas y bajas por periodo"
                >
                    <li
                        v-for="row in bars"
                        :key="row.period_id"
                        class="flex h-full w-12 shrink-0 flex-col"
                    >
                        <button
                            type="button"
                            class="flex h-full w-full flex-col justify-end rounded-md px-1 pt-1 transition-colors duration-150 outline-none hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring"
                            :class="
                                row.period_id === selectedPeriodId
                                    ? 'bg-selected'
                                    : ''
                            "
                            :aria-label="`${short(row.label)}: ${row.altas} altas, ${row.bajas_confirmadas} bajas. Abrir periodo`"
                            :aria-current="
                                row.period_id === selectedPeriodId
                                    ? 'page'
                                    : undefined
                            "
                            @click="open(row.period_id)"
                        >
                            <span
                                class="flex min-h-0 flex-1 items-end justify-center gap-1"
                                aria-hidden="true"
                            >
                                <span
                                    class="w-3 rounded-t-sm bg-success"
                                    :style="{ height: height(row.altas) }"
                                />
                                <span
                                    class="w-3 rounded-t-sm bg-danger"
                                    :style="{
                                        height: height(row.bajas_confirmadas),
                                    }"
                                />
                            </span>
                            <span
                                class="mt-1 block truncate text-center text-[11px] text-muted-foreground"
                                aria-hidden="true"
                                >{{ short(row.label) }}</span
                            >
                        </button>
                    </li>
                </ol>
            </div>
        </div>

        <!-- Tabla compacta -->
        <div class="app-table-content">
            <table class="app-table min-w-[520px]">
                <thead>
                    <tr>
                        <th>Periodo</th>
                        <th class="text-right">Plantilla</th>
                        <th class="text-right">Altas</th>
                        <th class="text-right">Bajas</th>
                        <th class="text-right">Por confirmar</th>
                        <th class="w-8"><span class="sr-only">Abrir</span></th>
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
                            {{ short(row.label) }}
                        </td>
                        <template v-if="row.calculado">
                            <td class="text-right tabular-nums">
                                {{ row.plantilla }}
                            </td>
                            <td class="text-right tabular-nums">
                                {{ row.altas }}
                            </td>
                            <td
                                class="text-right tabular-nums"
                                :class="
                                    row.bajas_confirmadas ? 'text-danger' : ''
                                "
                            >
                                {{ row.bajas_confirmadas }}
                            </td>
                            <td
                                class="text-right tabular-nums"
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
                            Sin calcular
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
    </section>
</template>
