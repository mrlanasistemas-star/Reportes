<script setup lang="ts">
/**
 * TimesQuality — tiempos y calidad del periodo en filas compactas:
 * Lead time (medio y desviación estándar), atención activa, tiempo en cola y
 * SLA de cierres; FPY, reprocesos y su desglose por causa (barras). Un valor
 * nulo se lee «No aplica» / «No disponible» con su explicación al pasar.
 */
import { computed } from 'vue';
import { count, isMissing, metricText, reasonHint } from '@/lib/mesaControl';
import type { McMetric, McQuality, McTimes } from '@/types/mesaControl';

const props = defineProps<{ times: McTimes; quality: McQuality }>();

type Row = {
    label: string;
    metric: McMetric;
    format: 'minutes' | 'percent';
    note?: string;
};

const timeRows = computed<Row[]>(() => [
    {
        label: 'Lead time medio',
        metric: props.times.lead_time,
        format: 'minutes',
        note: 'Recepción → resolución comunicada',
    },
    {
        label: 'Desviación estándar',
        metric: props.times.lead_time_stddev,
        format: 'minutes',
        note: 'Dispersión del lead time',
    },
    ...(props.times.lead_time_p90
        ? [
              {
                  label: 'Lead time P90',
                  metric: props.times.lead_time_p90,
                  format: 'minutes' as const,
                  note: '9 de cada 10 se resuelven en este tiempo o menos',
              },
          ]
        : []),
    {
        label: 'Atención activa media',
        metric: props.times.active_attention,
        format: 'minutes',
        note: 'Sin esperas ni pausas',
    },
    {
        label: 'Tiempo en cola medio',
        metric: props.times.queue_time,
        format: 'minutes',
        note: 'Lista → tomada',
    },
    {
        label: 'SLA de cierres',
        metric: props.times.sla_closures,
        format: 'percent',
        note: `Cerradas en ≤ ${props.times.sla_minutes} min · ${count(props.times.evaluable)} evaluables`,
    },
]);

const qualityRows = computed<Row[]>(() => [
    {
        label: 'FPY (correctas a la primera)',
        metric: props.quality.fpy,
        format: 'percent',
    },
    {
        label: 'Reprocesos',
        metric: props.quality.reprocess_pct,
        format: 'percent',
    },
]);

const causeMax = computed(() =>
    Math.max(1, ...props.quality.reprocess_by_cause.map((c) => c.count)),
);
</script>

<template>
    <div class="grid gap-x-8 gap-y-5 md:grid-cols-2">
        <section aria-labelledby="mc-times">
            <h3
                id="mc-times"
                class="mb-1 text-xs font-medium text-muted-foreground"
            >
                Tiempos
            </h3>
            <dl class="divide-y divide-border">
                <div
                    v-for="r in timeRows"
                    :key="r.label"
                    class="flex items-baseline justify-between gap-3 py-2"
                >
                    <dt class="min-w-0">
                        <p class="text-sm text-foreground">{{ r.label }}</p>
                        <p
                            v-if="r.note"
                            class="truncate text-xs text-muted-foreground"
                        >
                            {{ r.note }}
                        </p>
                    </dt>
                    <dd
                        class="shrink-0 text-sm font-semibold tabular-nums"
                        :class="
                            isMissing(r.metric)
                                ? 'font-normal text-muted-foreground'
                                : 'text-foreground'
                        "
                        :title="
                            isMissing(r.metric)
                                ? reasonHint(r.metric.reason)
                                : undefined
                        "
                    >
                        {{ metricText(r.metric, r.format) }}
                    </dd>
                </div>
            </dl>
        </section>

        <section aria-labelledby="mc-quality">
            <h3
                id="mc-quality"
                class="mb-1 text-xs font-medium text-muted-foreground"
            >
                Calidad
            </h3>
            <dl class="divide-y divide-border">
                <div
                    v-for="r in qualityRows"
                    :key="r.label"
                    class="flex items-baseline justify-between gap-3 py-2"
                >
                    <dt class="text-sm text-foreground">{{ r.label }}</dt>
                    <dd
                        class="text-sm font-semibold tabular-nums"
                        :class="
                            isMissing(r.metric)
                                ? 'font-normal text-muted-foreground'
                                : 'text-foreground'
                        "
                        :title="
                            isMissing(r.metric)
                                ? reasonHint(r.metric.reason)
                                : undefined
                        "
                    >
                        {{ metricText(r.metric, r.format) }}
                    </dd>
                </div>
            </dl>
            <h4 class="mt-3 mb-2 text-xs text-muted-foreground">
                Reprocesos por causa
            </h4>
            <ul v-if="quality.reprocess_by_cause.length" class="space-y-1.5">
                <li
                    v-for="(c, i) in quality.reprocess_by_cause"
                    :key="c.cause"
                    class="grid grid-cols-[5.5rem_minmax(0,1fr)_2.5rem] items-center gap-2 text-xs"
                >
                    <span class="truncate text-foreground">{{ c.label }}</span>
                    <span class="h-2 rounded-sm bg-muted">
                        <span
                            class="app-fill-x block h-full rounded-sm bg-chart-2"
                            :style="{
                                width: `${(c.count / causeMax) * 100}%`,
                                '--app-delay': `${i * 45}ms`,
                            }"
                        />
                    </span>
                    <span class="text-right text-foreground tabular-nums">{{
                        count(c.count)
                    }}</span>
                </li>
            </ul>
            <p v-else class="text-xs text-muted-foreground">
                Sin reprocesos registrados.
            </p>
        </section>
    </div>
</template>
