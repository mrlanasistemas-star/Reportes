<script setup lang="ts">
/**
 * OkrObjectiveSummary — franja de indicadores (AppKpiStrip) con el resumen
 * del objetivo en pages/Okr/Show: SOLO los indicadores principales del KR
 * principal + cumplimiento ponderado (el estado y la semana ya están en el
 * encabezado). Para colocación con carga
 * semanal, el "real" es lo colocado en el periodo y el incremento se compara
 * contra la base proporcional a las semanas transcurridas.
 *
 * Props:
 * - objective: OKR mostrado (compliance, expected_compliance, semanas, estados).
 * - keyResults: KR del OKR; se toma el primero como KR principal.
 */
import { computed } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import OkrHelpTooltip from '@/components/okr/OkrHelpTooltip.vue';
import { formatByUnit } from '@/lib/okrFormat';

const props = defineProps<{ objective: any; keyResults: any[] }>();

/** KR principal (el primero de la lista) o null. */
const kr = computed(() => props.keyResults[0] ?? null);
/** Unidad del KPI del KR principal (currency, percentage, etc.). */
const unit = computed(() => kr.value?.kpi?.unit);
/** true si el KPI es acumulado y sus datos vienen de cargas semanales. */
const isWeeklyFlow = computed(
    () =>
        kr.value?.kpi?.type === 'cumulative' &&
        (kr.value?.snapshots ?? []).some(
            (s: any) => s.source_granularity === 'weekly',
        ),
);

/**
 * Formatea un incremento con signo (+/-): en puntos porcentuales si la unidad
 * es porcentaje o con la unidad del KPI en otro caso.
 * @param n incremento a formatear.
 * @returns texto formateado o "—" si no hay valor.
 */
function signed(n: number | null): string {
    if (n === null || Number.isNaN(n)) {
        return '—';
    }

    return unit.value === 'percentage'
        ? `${n > 0 ? '+' : ''}${n.toFixed(2)} pp`
        : `${n > 0 ? '+' : ''}${formatByUnit(n, unit.value)}`;
}

/** Incremento esperado: meta menos línea base (null sin línea base). */
const expectedIncrement = computed(() =>
    kr.value && kr.value.baseline_value !== null
        ? Number(kr.value.target_value) - Number(kr.value.baseline_value)
        : null,
);
/**
 * Incremento alcanzado: valor actual menos línea base. En flujo semanal la
 * base se prorratea a la última semana con dato real.
 */
const achievedIncrement = computed(() => {
    if (
        !kr.value ||
        kr.value.current_value === null ||
        kr.value.baseline_value === null
    ) {
        return null;
    }

    if (isWeeklyFlow.value) {
        // Proporción a la ÚLTIMA semana con dato real (no a la semana en curso sin archivo).
        const lastWeek =
            [...(kr.value.snapshots ?? [])]
                .reverse()
                .find((s: any) => s.actual_value !== null)?.week_number ??
            props.objective.current_week ??
            0;
        const fraction = Math.min(
            1,
            lastWeek / Math.max(1, props.objective.duration_weeks),
        );

        return (
            Number(kr.value.current_value) -
            Number(kr.value.baseline_value) * fraction
        );
    }

    return Number(kr.value.current_value) - Number(kr.value.baseline_value);
});

/** Indicadores a mostrar: etiqueta, valor, pista, ayuda y clave del recorrido guiado. */
const tiles = computed(() => [
    {
        label: 'Línea base',
        value: kr.value
            ? formatByUnit(kr.value.baseline_value, unit.value)
            : '—',
        hint: kr.value?.baseline_locked_at
            ? 'Congelada'
            : 'Se congela al activar',
        help: 'Es el valor inicial que se conservará al activar este objetivo. Cuando activas el OKR se congela para comparar tus avances.',
        tourKey: 'okr-baseline',
    },
    {
        label: 'Meta final',
        value: kr.value ? formatByUnit(kr.value.target_value, unit.value) : '—',
        hint: kr.value?.kpi?.name ?? '',
        help: 'Es el resultado que quieres alcanzar al terminar el plazo de este objetivo.',
        tourKey: 'okr-goal',
    },
    {
        label: 'Incremento esperado',
        value: signed(expectedIncrement.value),
        hint: 'Meta − base',
        help: 'Es cuánto deseas mejorar respecto a tu línea base (meta menos línea base).',
        tourKey: 'okr-increment',
    },
    {
        label: isWeeklyFlow.value ? 'Colocado en el periodo' : 'Valor actual',
        value: kr.value
            ? formatByUnit(kr.value.current_value, unit.value)
            : '—',
        hint:
            kr.value?.current_value === null
                ? 'Sin datos todavía'
                : 'Acumulado real',
        help: 'El dato real más reciente que Reportería tiene de este KPI.',
    },
    {
        label: 'Incremento alcanzado',
        value: signed(achievedIncrement.value),
        hint: isWeeklyFlow.value
            ? 'vs. base proporcional a la fecha'
            : 'Actual − base',
        help: 'Cuánto has avanzado hasta ahora respecto a tu línea base.',
    },
    {
        label: 'Cumplimiento',
        value: `${props.objective.compliance ?? 0}%`,
        hint: `Esperado ${props.objective.expected_compliance ?? 0}%`,
        emphasis: true,
        help: 'Muestra cuánto deberías haber avanzado hasta la fecha de acuerdo con tu meta y plazo, comparado contra tu avance real.',
    },
]);
</script>

<template>
    <AppKpiStrip :columns="6">
        <AppKpi
            v-for="t in tiles"
            :key="t.label"
            :data-tour="t.tourKey"
            :label="t.label"
            :value="t.value"
            :meta="t.hint"
            :emphasis="t.emphasis"
        >
            <template #label>
                <span class="truncate">{{ t.label }}</span>
                <OkrHelpTooltip v-if="t.help" :text="t.help" />
            </template>
        </AppKpi>
    </AppKpiStrip>
</template>
