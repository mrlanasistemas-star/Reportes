<script setup lang="ts">
/**
 * FlowBlock — conciliación del flujo de solicitudes del periodo como cadena de
 * chips: Iniciales + Recibidas − Procesadas − Sin resultado − Administrativas
 * = Pendientes. El signo va pegado a su chip, así la cadena se parte en
 * renglones limpios en móvil. Si no cuadra, la diferencia se muestra
 * («Diferencia por conciliar»), nunca se oculta. Cada cifra con lista abre su
 * detalle.
 */
import { AlertTriangle } from 'lucide-vue-next';
import DrillNumber from '@/components/mesa-control/DrillNumber.vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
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
        label: 'Pendientes',
        op: '=',
        metric: 'final_pending',
    },
];
</script>

<template>
    <div>
        <ol
            class="app-stagger flex flex-wrap items-center gap-x-1.5 gap-y-2"
            aria-label="Conciliación del flujo: iniciales más recibidas menos procesadas, sin resultado y administrativas, igual a pendientes"
        >
            <li
                v-for="t in TERMS"
                :key="t.key"
                class="flex items-center gap-1.5"
            >
                <span
                    v-if="t.op"
                    class="w-3 text-center text-sm text-muted-foreground"
                    aria-hidden="true"
                    >{{ t.op }}</span
                >
                <span
                    class="flex min-w-[4.75rem] flex-col rounded-md px-2.5 py-1.5"
                    :class="t.op === '=' ? 'bg-selected' : 'bg-muted/60'"
                >
                    <span class="text-[11px] text-muted-foreground">{{
                        t.label
                    }}</span>
                    <span
                        class="text-base font-semibold text-foreground tabular-nums"
                    >
                        <DrillNumber
                            v-if="t.metric"
                            :value="flow[t.key]"
                            :metric="t.metric"
                            :title="t.label"
                        />
                        <template v-else>{{ count(flow[t.key]) }}</template>
                    </span>
                </span>
            </li>
        </ol>

        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs">
            <p
                class="inline-flex items-center gap-1.5"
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
            <p
                v-if="flow.unreconciled !== 0"
                class="inline-flex items-center gap-1.5 text-warning"
                role="status"
            >
                <AlertTriangle class="size-3.5" aria-hidden="true" />
                Diferencia por conciliar: {{ flow.unreconciled > 0 ? '+' : '−'
                }}{{ count(Math.abs(flow.unreconciled)) }}
            </p>
            <InfoTip
                text="Pendientes al cierre = iniciales (abiertas al empezar el periodo) + recibidas − procesadas − sin resultado − administrativas. Toca una cifra para ver sus solicitudes."
                label="Acerca del flujo"
            />
        </div>
    </div>
</template>
