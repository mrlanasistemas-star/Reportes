<script setup lang="ts">
/**
 * FlowBlock — conciliación del flujo de solicitudes del periodo:
 * iniciales + recibidas − procesadas − sin resultado − administrativas =
 * pendientes finales. Si no cuadra, la diferencia se muestra («Diferencia por
 * conciliar»), nunca se oculta. Cada cifra con lista abre su detalle.
 */
import { AlertTriangle } from 'lucide-vue-next';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import { count } from '@/lib/mesaControl';
import type { McDetailMetric, McFlow } from '@/types/mesaControl';

defineProps<{ flow: McFlow }>();

type Term = {
    key: keyof McFlow;
    label: string;
    op: '' | '+' | '−' | '=';
    metric: McDetailMetric | null;
};

const TERMS: Term[] = [
    { key: 'initial', label: 'Iniciales', op: '', metric: null },
    { key: 'received', label: 'Recibidas', op: '+', metric: 'received' },
    { key: 'processed', label: 'Procesadas', op: '−', metric: 'processed' },
    {
        key: 'without_outcome',
        label: 'Sin resultado',
        op: '−',
        metric: 'without_outcome',
    },
    {
        key: 'administrative',
        label: 'Administrativas',
        op: '−',
        metric: 'administrative',
    },
    {
        key: 'final_pending',
        label: 'Pendientes finales',
        op: '=',
        metric: 'final_pending',
    },
];
</script>

<template>
    <div>
        <ol
            class="flex flex-wrap items-stretch gap-x-1 gap-y-2"
            aria-label="Conciliación del flujo"
        >
            <template v-for="t in TERMS" :key="t.key">
                <li
                    v-if="t.op"
                    class="flex items-center px-0.5 text-sm text-muted-foreground"
                    aria-hidden="true"
                >
                    {{ t.op }}
                </li>
                <li
                    class="min-w-[5.5rem] rounded-md px-2.5 py-1.5"
                    :class="t.op === '=' ? 'bg-selected' : 'bg-muted/60'"
                >
                    <p class="text-[11px] text-muted-foreground">
                        {{ t.label }}
                    </p>
                    <p
                        class="text-base font-semibold text-foreground tabular-nums"
                    >
                        <DrillNumber
                            v-if="t.metric"
                            :value="flow[t.key]"
                            :metric="t.metric"
                            :title="t.label"
                        />
                        <span v-else>{{ count(flow[t.key]) }}</span>
                    </p>
                </li>
            </template>
        </ol>

        <div class="mt-3 space-y-1.5 text-xs">
            <p
                v-if="flow.unreconciled !== 0"
                class="flex items-center gap-1.5 text-warning"
                role="status"
            >
                <AlertTriangle class="size-3.5" aria-hidden="true" />
                Diferencia por conciliar: {{ flow.unreconciled > 0 ? '+' : '−'
                }}{{ count(Math.abs(flow.unreconciled)) }} solicitudes
            </p>
            <p
                :class="
                    flow.out_of_sla_pending > 0
                        ? 'text-danger'
                        : 'text-muted-foreground'
                "
            >
                {{ count(flow.out_of_sla_pending) }}
                {{ flow.out_of_sla_pending === 1 ? 'pendiente' : 'pendientes' }}
                fuera del SLA
            </p>
        </div>
    </div>
</template>
