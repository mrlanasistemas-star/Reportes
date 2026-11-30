<script setup lang="ts">
/**
 * ComparativeTable — tabla con todas las métricas del comparativo de periodos.
 *
 * Se usa en pages/ReportesMensuales/ComparativePreview. Columnas: métrica,
 * periodo A, periodo B, diferencia y variación % (coloreada como buena/mala
 * según la métrica, siempre con signo). Permite alternar entre todas las
 * métricas y solo las principales (HEADLINE_METRICS).
 *
 * Props:
 * - rows: filas con valores previo/actual, diferencia, variación y formato.
 * - labelA / labelB: nombres de los periodos para los encabezados.
 */
import { computed, ref } from 'vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { Button } from '@/components/ui/button';
import { HEADLINE_METRICS, toneFor } from '@/lib/comparative-metrics';
import { money, num, percent } from '@/lib/format';

type Row = {
    label: string;
    prev: number;
    curr: number;
    diff: number;
    var_pct: number;
    fmt: 'currency' | 'percent' | 'integer';
};

const props = defineProps<{
    rows: Row[];
    labelA: string;
    labelB: string;
}>();

/** true = se muestran todas las métricas; false = solo las principales. */
const showAll = ref(true);

/** Filas visibles según el modo (todas o principales). */
const visibleRows = computed(() =>
    showAll.value
        ? props.rows
        : props.rows.filter((r) => HEADLINE_METRICS.includes(r.label)),
);

/** Clase de color de la variación según si el cambio es favorable. */
const TONE_CLASS = {
    good: 'text-success',
    bad: 'text-danger',
    neutral: 'text-muted-foreground',
} as const;

/**
 * Formatea un valor según su tipo de métrica.
 *
 * @param v Valor numérico.
 * @param fmt Formato: moneda, porcentaje o entero.
 */
function fmtValue(v: number, fmt: Row['fmt']): string {
    return fmt === 'percent'
        ? percent(v)
        : fmt === 'integer'
          ? num(v)
          : money(v);
}
</script>

<template>
    <AppSectionCard
        title="Comparativo de métricas"
        subtitle="Todas las métricas disponibles para este alcance — nunca se ocultan de forma permanente."
        :padded="false"
    >
        <template #actions>
            <Button
                variant="outline"
                size="sm"
                :aria-pressed="!showAll"
                @click="showAll = !showAll"
            >
                {{ showAll ? 'Mostrar principales' : 'Mostrar todas' }}
            </Button>
        </template>

        <div class="app-table-content max-h-[520px] overflow-y-auto">
            <table class="app-table">
                <thead>
                    <tr>
                        <th class="sticky top-0 z-10 bg-muted">Métrica</th>
                        <th class="sticky top-0 z-10 bg-muted text-right">
                            {{ labelA }}
                        </th>
                        <th class="sticky top-0 z-10 bg-muted text-right">
                            {{ labelB }}
                        </th>
                        <th class="sticky top-0 z-10 bg-muted text-right">
                            Diferencia
                        </th>
                        <th class="sticky top-0 z-10 bg-muted text-right">
                            Var %
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in visibleRows" :key="row.label">
                        <td
                            class="font-medium whitespace-nowrap text-foreground"
                        >
                            {{ row.label }}
                        </td>
                        <td
                            class="text-right whitespace-nowrap text-foreground"
                        >
                            {{ fmtValue(row.curr, row.fmt) }}
                        </td>
                        <td
                            class="text-right whitespace-nowrap text-muted-foreground"
                        >
                            {{ fmtValue(row.prev, row.fmt) }}
                        </td>
                        <td
                            class="text-right whitespace-nowrap text-foreground"
                        >
                            {{ row.diff >= 0 ? '+' : '−'
                            }}{{ fmtValue(Math.abs(row.diff), row.fmt) }}
                        </td>
                        <td
                            class="text-right font-medium whitespace-nowrap"
                            :class="TONE_CLASS[toneFor(row.label, row.var_pct)]"
                        >
                            {{ row.var_pct >= 0 ? '+' : ''
                            }}{{ row.var_pct.toFixed(2) }}%
                        </td>
                    </tr>
                    <tr v-if="visibleRows.length === 0">
                        <td
                            colspan="5"
                            class="py-8 text-center text-sm text-muted-foreground"
                        >
                            Sin métricas para este alcance.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppSectionCard>
</template>
