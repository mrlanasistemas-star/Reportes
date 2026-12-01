<script setup lang="ts">
/**
 * TimesQuality — tiempos y calidad del periodo. Tiempos en filas compactas
 * (lead time medio, desviación, P90 si la API lo trae, atención activa y
 * cola), cada uno con su «i»; calidad como tres anillos pequeños (FPY,
 * reprocesos y SLA de cierres) y el desglose de reprocesos por causa. Un
 * valor nulo se lee «No aplica» / «No disponible», nunca 0.
 */
import { computed } from 'vue';
import type { McAccent } from '@/components/mesa-control/accents';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import MiniRing from '@/components/mesa-control/MiniRing.vue';
import { count, isMissing, metricText, reasonHint } from '@/lib/mesaControl';
import type { McMetric, McQuality, McTimes } from '@/types/mesaControl';

const props = defineProps<{ times: McTimes; quality: McQuality }>();

type Row = { label: string; metric: McMetric; hint: string };

const timeRows = computed<Row[]>(() => [
    {
        label: 'Lead time medio',
        metric: props.times.lead_time,
        hint: 'De la recepción a la resolución comunicada.',
    },
    {
        label: 'Desviación estándar',
        metric: props.times.lead_time_stddev,
        hint: 'Dispersión del lead time: qué tan parejos son los tiempos.',
    },
    ...(props.times.lead_time_p90
        ? [
              {
                  label: 'Lead time P90',
                  metric: props.times.lead_time_p90,
                  hint: '9 de cada 10 solicitudes se resuelven en este tiempo o menos.',
              },
          ]
        : []),
    {
        label: 'Atención activa',
        metric: props.times.active_attention,
        hint: 'Tiempo medio de trabajo efectivo, sin esperas ni pausas.',
    },
    {
        label: 'Tiempo en cola',
        metric: props.times.queue_time,
        hint: 'Tiempo medio desde que la solicitud queda lista hasta que se toma.',
    },
]);

/** Mismos colores que la hoja impresa: ≥ 100 % verde; ≥ 90 % ámbar; debajo, rojo. */
function slaAccent(v: number | null): McAccent {
    if (v === null) {
        return 'muted';
    }

    return v >= 100 ? 'success' : v >= 90 ? 'warning' : 'danger';
}

const causeMax = computed(() =>
    Math.max(1, ...props.quality.reprocess_by_cause.map((c) => c.count)),
);
const causes = computed(() =>
    props.quality.reprocess_by_cause.filter((c) => c.count > 0),
);
</script>

<template>
    <div class="grid gap-x-8 gap-y-6 md:grid-cols-2">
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
                    class="flex items-center justify-between gap-3 py-2"
                >
                    <dt
                        class="flex min-w-0 items-center gap-1.5 text-sm text-foreground"
                    >
                        <span class="truncate">{{ r.label }}</span>
                        <InfoTip
                            :text="r.hint"
                            :label="`Acerca de ${r.label}`"
                        />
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
                        {{ metricText(r.metric, 'minutes') }}
                    </dd>
                </div>
            </dl>
        </section>

        <section aria-labelledby="mc-quality">
            <h3
                id="mc-quality"
                class="mb-3 text-xs font-medium text-muted-foreground"
            >
                Calidad y servicio
            </h3>
            <div class="grid grid-cols-3 gap-2">
                <MiniRing
                    label="FPY"
                    :metric="quality.fpy"
                    :accent="isMissing(quality.fpy) ? 'muted' : 'success'"
                    sub="A la primera"
                    hint="Correctas a la primera: procesadas sin reproceso ÷ procesadas evaluables."
                />
                <MiniRing
                    label="Reprocesos"
                    :metric="quality.reprocess_pct"
                    :accent="
                        isMissing(quality.reprocess_pct) ? 'muted' : 'warning'
                    "
                    :sub="
                        causes.length
                            ? `${count(causes.reduce((s, c) => s + c.count, 0))} casos`
                            : 'Sin casos'
                    "
                    hint="Procesadas que repitieron una revisión por una causa registrada."
                />
                <MiniRing
                    label="SLA"
                    :metric="times.sla_closures"
                    :accent="slaAccent(times.sla_closures.value)"
                    :sub="`≤ ${times.sla_minutes} min`"
                    :hint="`Cerradas dentro de ${times.sla_minutes} minutos sobre ${count(times.evaluable)} evaluables.`"
                />
            </div>
            <ul v-if="causes.length" class="mt-4 space-y-1.5">
                <li
                    v-for="(c, i) in quality.reprocess_by_cause"
                    :key="c.cause"
                    class="grid grid-cols-[5rem_minmax(0,1fr)_2rem] items-center gap-2 text-xs"
                >
                    <span class="truncate text-muted-foreground">{{
                        c.label
                    }}</span>
                    <span class="h-1.5 rounded-sm bg-muted">
                        <span
                            class="app-fill-x block h-full rounded-sm bg-warning/70"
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
        </section>
    </div>
</template>
