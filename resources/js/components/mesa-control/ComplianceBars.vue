<script setup lang="ts">
/**
 * ComplianceBars — cumplimiento de cada analista contra SU meta (jornadas
 * distintas = metas distintas): barra verde si llegó al 100 %, roja si no, con
 * la línea del 100 % de referencia, procesadas / meta y la brecha. Al elegir un
 * nombre se abre su tablero con el mismo periodo y filtros.
 */
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    complianceTone,
    count,
    metricText,
    signed,
    toneBar,
    toneText,
} from '@/lib/mesaControl';
import type { McAnalystRow } from '@/types/mesaControl';

const props = defineProps<{
    analysts: McAnalystRow[];
    /** URL del tablero de una analista (conserva periodo y filtros). */
    hrefFor: (id: number) => string;
}>();

const rows = computed(() =>
    [...props.analysts]
        .filter((a) => a.goal > 0 || a.processed > 0)
        .sort(
            (a, b) =>
                (b.compliance.value ?? -1) - (a.compliance.value ?? -1) ||
                a.name.localeCompare(b.name),
        ),
);

/** Escala: al menos 120 % para que se vea la línea del 100 %. */
const scale = computed(() =>
    Math.max(120, ...rows.value.map((r) => r.compliance.value ?? 0)),
);

function width(r: McAnalystRow): string {
    return `${Math.min(100, ((r.compliance.value ?? 0) / scale.value) * 100)}%`;
}
</script>

<template>
    <div>
        <ul class="space-y-2.5" aria-label="Cumplimiento por analista">
            <li
                v-for="(r, i) in rows"
                :key="r.id"
                class="grid grid-cols-[minmax(0,9rem)_minmax(0,1fr)_auto] items-center gap-x-3 sm:grid-cols-[minmax(0,11rem)_minmax(0,1fr)_auto]"
            >
                <Link
                    :href="hrefFor(r.id)"
                    class="truncate text-sm text-foreground underline-offset-4 hover:underline"
                    :title="`Abrir el tablero de ${r.name}`"
                >
                    {{ r.name }}
                </Link>
                <div
                    class="relative h-2.5 rounded-sm bg-muted"
                    role="img"
                    :aria-label="`${r.name}: ${metricText(r.compliance, 'percent')} de su meta`"
                >
                    <div
                        class="app-fill-x absolute inset-y-0 left-0 rounded-sm"
                        :class="toneBar[complianceTone(r.compliance.value)]"
                        :style="{
                            width: width(r),
                            '--app-delay': `${i * 45}ms`,
                        }"
                    />
                    <span
                        class="absolute -inset-y-1 w-px bg-foreground/40"
                        :style="{ left: `${(100 / scale) * 100}%` }"
                        aria-hidden="true"
                    />
                </div>
                <p class="text-right text-xs whitespace-nowrap tabular-nums">
                    <span
                        class="font-semibold"
                        :class="toneText[complianceTone(r.compliance.value)]"
                        >{{ metricText(r.compliance, 'percent') }}</span
                    >
                    <span class="text-muted-foreground">
                        · {{ count(r.processed) }}/{{ count(r.goal) }} ·
                        {{ signed(r.gap) }}</span
                    >
                </p>
            </li>
        </ul>
        <p class="mt-3 text-xs text-muted-foreground">
            La línea marca el 100 % de la meta de cada analista.
        </p>
    </div>
</template>
