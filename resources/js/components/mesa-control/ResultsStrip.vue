<script setup lang="ts">
/**
 * ResultsStrip — la franja de resultados de ambos tableros, con el mismo
 * dibujo que la Mesa de Control de Chat Manager: procesadas en grande sobre
 * un panel teal (abre el detalle), cómo terminaron en una barra apilada
 * (autorizadas / rechazadas / canceladas, cada una abre su lista) y el dinero
 * y el ritmo a la derecha. Debajo, «sin resultado» y «administrativas» se
 * informan aparte (no son producción).
 */
import {
    ChevronRight,
    FileStack,
    Gauge,
    HandCoins,
    ReceiptText,
    Timer,
} from 'lucide-vue-next';
import { computed } from 'vue';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { useDrill } from '@/composables/useMesaControl';
import {
    count,
    formatValue,
    pctShort,
    reasonHint,
    reasonLabel,
} from '@/lib/mesaControl';
import type { McGoal, McMetric, McResults } from '@/types/mesaControl';

const props = defineProps<{
    results: McResults | null;
    goal: McGoal | null;
    loading?: boolean;
}>();

const drill = useDrill();

const outcomes = computed(() => {
    const r = props.results;

    if (!r) {
        return [];
    }

    return [
        {
            key: 'approved' as const,
            label: 'Autorizadas',
            title: 'Solicitudes autorizadas',
            value: r.approved,
            pct: r.approved_pct.value,
            bar: 'bg-[#7CC23A]',
            ink: 'text-[#3F7A12] dark:text-[#9BDD4F]',
        },
        {
            key: 'rejected' as const,
            label: 'Rechazadas',
            title: 'Solicitudes rechazadas',
            value: r.rejected,
            pct: r.rejected_pct.value,
            bar: 'bg-rose-500',
            ink: 'text-rose-700 dark:text-rose-300',
        },
        {
            key: 'cancelled' as const,
            label: 'Canceladas',
            title: 'Solicitudes canceladas',
            value: r.cancelled,
            pct: r.cancelled_pct.value,
            bar: 'bg-slate-400',
            ink: 'text-slate-600 dark:text-slate-300',
        },
    ];
});

const total = computed(() => Math.max(1, props.results?.processed ?? 0));

const money = computed(() => {
    const r = props.results;

    if (!r) {
        return [];
    }

    const item = (
        key: string,
        label: string,
        icon: typeof Gauge,
        metric: McMetric,
        text: (v: number) => string,
        hint: string,
    ) => ({
        key,
        label,
        icon,
        hint,
        value: metric.value === null ? null : text(metric.value),
        missing: reasonLabel(metric.reason),
        missingHint: reasonHint(metric.reason),
    });

    return [
        {
            key: 'amount',
            label: 'Monto aut.',
            icon: HandCoins,
            hint: 'Suma del monto de las autorizadas.',
            value: formatValue(r.authorized_amount, 'money'),
            missing: '',
            missingHint: '',
        },
        item(
            'ticket',
            'Ticket prom.',
            ReceiptText,
            r.average_ticket,
            (v) => formatValue(Math.round(v), 'money'),
            'Monto autorizado ÷ número de autorizadas.',
        ),
        item(
            'productivity',
            'Productividad',
            Gauge,
            r.productivity,
            (v) => `${formatValue(v, 'decimal')} sol/h`,
            'Procesadas ÷ horas netas trabajadas.',
        ),
        item(
            'minutes',
            'Min. por solicitud',
            Timer,
            r.minutes_per_request,
            (v) => formatValue(v, 'minutes'),
            'Tiempo de jornada por solicitud: 60 ÷ productividad.',
        ),
    ];
});

function open(
    metric: 'processed' | 'approved' | 'rejected' | 'cancelled',
    title: string,
): void {
    drill?.({ metric, title });
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <Skeleton v-if="loading || !results" class="h-44 rounded-xl" />

        <section
            v-else
            class="grid overflow-hidden rounded-xl border bg-card md:grid-cols-[minmax(11rem,0.8fr)_minmax(0,2fr)] 2xl:grid-cols-[minmax(12rem,0.75fr)_minmax(0,2fr)_minmax(0,1.6fr)]"
            aria-label="Resultados del periodo"
            data-results
        >
            <!-- Procesadas -->
            <component
                :is="drill ? 'button' : 'div'"
                :type="drill ? 'button' : undefined"
                class="group relative flex flex-col justify-between gap-3 overflow-hidden bg-[#1E6672] px-5 py-4 text-left text-white outline-none focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:ring-inset"
                :title="drill ? 'Ver las solicitudes procesadas' : undefined"
                @click="open('processed', 'Solicitudes procesadas')"
            >
                <span
                    class="flex items-center gap-2 text-sm font-semibold text-white/80"
                >
                    <FileStack
                        class="size-4 text-[#9BDD4F]"
                        aria-hidden="true"
                    />
                    Procesadas
                </span>
                <span class="text-5xl leading-none font-bold tabular-nums">{{
                    count(results.processed)
                }}</span>
                <span
                    class="flex items-center gap-1 text-xs text-white/70 group-hover:text-white"
                >
                    <template v-if="goal && goal.goal > 0"
                        >Meta {{ count(goal.goal) }}</template
                    >
                    <template v-else>Con resultado</template>
                    <ChevronRight
                        v-if="drill"
                        class="size-3.5 transition group-hover:translate-x-0.5"
                        aria-hidden="true"
                    />
                </span>
                <span
                    class="pointer-events-none absolute -right-6 -bottom-8 size-28 rounded-full bg-[#80D8E8]/15"
                    aria-hidden="true"
                />
            </component>

            <!-- Cómo terminaron -->
            <div class="flex flex-col justify-center gap-3 px-5 py-4">
                <div
                    class="flex h-3 overflow-hidden rounded-full bg-muted"
                    role="img"
                    :aria-label="
                        outcomes
                            .map((item) => `${item.label}: ${item.value}`)
                            .join(', ')
                    "
                >
                    <span
                        v-for="item in outcomes"
                        :key="item.key"
                        class="outcome-bar h-full"
                        :class="item.bar"
                        :style="{ width: `${(item.value / total) * 100}%` }"
                    />
                </div>
                <div class="grid grid-cols-3 gap-2">
                    <component
                        :is="drill ? 'button' : 'div'"
                        v-for="item in outcomes"
                        :key="item.key"
                        :type="drill ? 'button' : undefined"
                        class="-mx-2 flex flex-col rounded-lg px-2 py-1.5 text-left outline-none hover:bg-muted/70 focus-visible:ring-2 focus-visible:ring-ring"
                        :title="
                            drill
                                ? `Ver las ${item.label.toLowerCase()}`
                                : undefined
                        "
                        @click="open(item.key, item.title)"
                    >
                        <span
                            class="flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap text-muted-foreground"
                        >
                            <span
                                class="size-2 rounded-full"
                                :class="item.bar"
                                aria-hidden="true"
                            />
                            {{ item.label }}
                        </span>
                        <span class="flex items-baseline gap-1.5">
                            <span
                                class="text-2xl font-bold tabular-nums"
                                :class="item.ink"
                                >{{ count(item.value) }}</span
                            >
                            <span
                                class="text-xs font-semibold text-muted-foreground tabular-nums"
                                >{{
                                    item.pct === null
                                        ? 'Sin base'
                                        : pctShort(item.pct)
                                }}</span
                            >
                        </span>
                    </component>
                </div>
            </div>

            <!-- Dinero y ritmo -->
            <div
                class="grid grid-cols-2 gap-x-4 gap-y-3 border-t px-5 py-4 sm:grid-cols-4 md:col-span-2 2xl:col-span-1 2xl:grid-cols-2 2xl:border-t-0 2xl:border-l"
            >
                <div
                    v-for="item in money"
                    :key="item.key"
                    class="flex min-w-0 flex-col justify-center"
                >
                    <span
                        class="flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap text-muted-foreground"
                        :title="item.hint"
                    >
                        <component
                            :is="item.icon"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        {{ item.label }}
                    </span>
                    <span
                        v-if="item.value !== null"
                        class="text-xl font-bold whitespace-nowrap tabular-nums"
                        :class="
                            item.key === 'amount'
                                ? 'text-[#1E6672] dark:text-[#80D8E8]'
                                : 'text-foreground'
                        "
                        >{{ item.value }}</span
                    >
                    <span
                        v-else
                        class="text-sm font-semibold text-muted-foreground"
                        :title="item.missingHint"
                        >{{ item.missing }}</span
                    >
                </div>
            </div>
        </section>

        <p
            v-if="
                results &&
                !loading &&
                (results.without_outcome || results.administrative)
            "
            class="flex flex-wrap items-center gap-x-4 gap-y-1 px-1 text-xs text-muted-foreground"
        >
            <span v-if="results.without_outcome">
                Sin resultado:
                <DrillNumber
                    class="font-medium text-foreground"
                    :value="results.without_outcome"
                    metric="without_outcome"
                    title="Sin resultado (por clasificar)"
                />
            </span>
            <span v-if="results.administrative">
                Administrativas:
                <DrillNumber
                    class="font-medium text-foreground"
                    :value="results.administrative"
                    metric="administrative"
                    title="Administrativas sin trabajo"
                />
            </span>
            <InfoTip
                text="Cerradas sin resultado (por clasificar) y administrativas sin trabajo. No cuentan como procesadas."
                label="Acerca de las no procesadas"
            />
        </p>
    </div>
</template>

<style scoped>
.outcome-bar {
    transform-origin: left;
    animation: grow 0.7s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes grow {
    from {
        transform: scaleX(0);
    }
}

@media (prefers-reduced-motion: reduce) {
    .outcome-bar {
        animation: none;
    }
}
</style>
