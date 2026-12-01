<script setup lang="ts">
/**
 * BranchHeadcountPanel — colaboradores por sucursal en barras compactas.
 * Solo se listan sucursales con personas (nunca una fila de ceros); las que
 * quedan en 0 se resumen en una línea.
 *
 * Se usa en AssignmentsTab (pestaña «Por sucursal»). Sin tarjeta propia.
 *
 * Props:
 * - distribution: conteo por sucursal (incluye las de 0).
 * - basis: 'plantilla' = personas de la nómina NOI; 'asignaciones' =
 *   registros (la plantilla del periodo aún no se calcula).
 * - withoutBranch: personas de la plantilla sin sucursal.
 */
import { computed } from 'vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import type { BranchHeadcount } from '@/types/asignaciones';

const props = defineProps<{
    distribution: BranchHeadcount[];
    basis: 'plantilla' | 'asignaciones';
    withoutBranch?: number;
}>();

/** Sucursales con al menos una persona. */
const withPeople = computed(() => props.distribution.filter((d) => d.count));
/** Sucursales en 0. */
const empty = computed(() => props.distribution.filter((d) => !d.count));
/** Total contado. */
const total = computed(() =>
    withPeople.value.reduce((sum, d) => sum + d.count, 0),
);
/** Mayor conteo (mínimo 1), base del ancho de las barras. */
const max = computed(() =>
    Math.max(1, ...withPeople.value.map((d) => d.count)),
);
/** Qué se cuenta, para la «i». */
const hint = computed(() =>
    props.basis === 'plantilla'
        ? 'Personas de la plantilla NOI por sucursal. Cada persona cuenta una vez aunque tenga varios registros.'
        : 'La plantilla del periodo aún no se calcula: se cuentan registros de asignación, no personas.',
);
</script>

<template>
    <div class="px-4 py-4 sm:px-5">
        <p class="mb-3 flex flex-wrap items-center gap-x-2 text-sm">
            <span
                ><strong class="tabular-nums">{{ total }}</strong>
                {{ basis === 'plantilla' ? 'personas' : 'registros' }}
                con sucursal</span
            >
            <span v-if="withoutBranch" class="text-warning"
                >· {{ withoutBranch }} sin sucursal</span
            >
            <InfoTip :text="hint" label="Qué se cuenta por sucursal" />
        </p>

        <ul
            v-if="withPeople.length"
            class="grid gap-x-8 gap-y-2 sm:grid-cols-2"
        >
            <li
                v-for="d in withPeople"
                :key="d.name"
                class="grid grid-cols-[minmax(0,8rem)_1fr_2rem] items-center gap-3 text-sm"
            >
                <span class="truncate text-muted-foreground" :title="d.name">{{
                    d.name
                }}</span>
                <span
                    class="h-1.5 overflow-hidden rounded-sm bg-muted"
                    aria-hidden="true"
                >
                    <span
                        class="block h-full rounded-sm bg-primary/70"
                        :style="{ width: `${(d.count / max) * 100}%` }"
                    />
                </span>
                <span class="text-right font-medium tabular-nums">{{
                    d.count
                }}</span>
            </li>
        </ul>
        <p
            v-if="empty.length && withPeople.length"
            class="mt-3 text-xs text-muted-foreground"
        >
            Sin personas: {{ empty.map((d) => d.name).join(', ') }}.
        </p>
        <p v-if="!withPeople.length" class="text-sm text-muted-foreground">
            Nadie tiene sucursal asignada en este periodo.
        </p>
    </div>
</template>
