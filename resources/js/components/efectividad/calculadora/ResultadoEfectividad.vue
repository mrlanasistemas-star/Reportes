<script setup lang="ts">
/**
 * ResultadoEfectividad — cuerpo del resultado del cálculo de efectividad:
 * avisos, KPIs de la vista filtrada, tabla por sucursal/ruta/promotor con su
 * leyenda, semanas incluidas (modo mensual) y el detalle de notas e incidencias.
 *
 * Se usa en pages/EfectividadCobranza/Index, debajo de ResultadoHero.
 *
 * Props:
 * - resultado: resultado completo del cálculo.
 * - filas: filas a mostrar (ya filtradas por la página).
 * - filtrado: hay un filtro aplicado (muestra los KPIs de la vista).
 * - cargando: se está recalculando la vista filtrada (atenúa la tabla).
 */
import { AlertTriangle, Info, Loader2, SearchX } from 'lucide-vue-next';
import { computed } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import DetalleAuditoria from './DetalleAuditoria.vue';
import TablaEfectividad from './TablaEfectividad.vue';
import type { FilaEfectividad, Resultado } from './types';
import {
    fmtMoney,
    fmtPct,
    nivelSemaforo,
    partesLeyenda,
    semaforo,
    TEXTO_SEMAFORO,
    tienePct,
} from './types';

const props = defineProps<{
    resultado: Resultado;
    filas: FilaEfectividad[];
    /** Hay un filtro de Sucursal/Ruta/Promotor aplicado. */
    filtrado?: boolean;
    /** Se está cargando la vista filtrada. */
    cargando?: boolean;
}>();

/** GRAN TOTAL de la vista actual (cambia con los filtros). */
const total = computed(
    () => props.filas.find((f) => f.tipo === 'gran_total') ?? null,
);

/** Nivel del semáforo de la vista filtrada (null si no aplica). */
const nivelVista = computed(() =>
    total.value ? nivelSemaforo(total.value) : null,
);

/** Tono de la mora: positiva en rojo, negativa (más de 100 %) en verde. */
const tonoMora = computed(() => {
    const v = total.value?.mora ?? 0;

    return v > 0 ? 'danger' : v < 0 ? 'success' : 'default';
});

/** Frases de la leyenda del resultado, separadas para mostrarlas como lista. */
const leyenda = computed(() => partesLeyenda(props.resultado.leyenda));
</script>

<template>
    <div class="space-y-6">
        <!-- Avisos del cálculo -->
        <div v-if="resultado.avisos.length" class="space-y-2">
            <div
                v-for="a in resultado.avisos"
                :key="a"
                class="app-banner app-banner-warning"
                role="note"
            >
                <AlertTriangle aria-hidden="true" />
                <span>{{ a }}</span>
            </div>
        </div>

        <!-- KPIs de la vista filtrada (solo con filtros aplicados) -->
        <Transition
            enter-active-class="transition-[opacity,transform] duration-200 ease-out"
            enter-from-class="opacity-0 -translate-y-1"
            leave-active-class="transition-opacity duration-150 ease-in"
            leave-to-class="opacity-0"
        >
            <div
                v-if="filtrado && total"
                aria-label="Resumen de la vista filtrada"
            >
                <AppKpiStrip :columns="4">
                    <AppKpi
                        label="Sano por cobrar · vista filtrada"
                        :value="fmtMoney(total.sano_pc)"
                        :loading="cargando"
                    />
                    <AppKpi
                        label="Cobranza total · vista filtrada"
                        :value="fmtMoney(total.cobranza_total)"
                        :loading="cargando"
                    />
                    <AppKpi
                        label="% Efectividad · vista filtrada"
                        :value="fmtPct(total.pct_total)"
                        :tone="nivelVista ?? 'default'"
                        :meta="
                            nivelVista
                                ? TEXTO_SEMAFORO[nivelVista]
                                : tienePct(total.pct_total)
                                  ? null
                                  : 'Sin base'
                        "
                        :loading="cargando"
                    />
                    <AppKpi
                        label="Mora · vista filtrada"
                        :value="fmtMoney(total.mora)"
                        :tone="tonoMora"
                        :loading="cargando"
                    />
                </AppKpiStrip>
            </div>
        </Transition>

        <!-- Tabla de efectividad (o vacío) con indicador de actualización -->
        <AppSectionCard
            title="Efectividad por sucursal, ruta y promotor"
            :padded="false"
            class="overflow-hidden"
        >
            <div class="relative">
                <AppEmptyState
                    v-if="!filas.length"
                    bare
                    title="Sin movimientos"
                    message="No hay movimientos para este corte con los filtros elegidos. Quita filtros o elige otro corte."
                >
                    <template #icon><SearchX /></template>
                </AppEmptyState>
                <TablaEfectividad
                    v-else
                    :filas="filas"
                    class="transition-opacity duration-200"
                    :class="cargando ? 'opacity-50' : ''"
                    :aria-busy="cargando ? 'true' : 'false'"
                />
                <div
                    v-if="cargando"
                    class="pointer-events-none absolute inset-x-0 top-20 z-40 flex justify-center"
                    role="status"
                >
                    <span
                        class="inline-flex items-center gap-2 rounded-md border bg-card px-3 py-1.5 text-xs font-medium shadow-soft-md"
                    >
                        <Loader2
                            class="size-3.5 animate-spin"
                            aria-hidden="true"
                        />
                        Actualizando vista…
                    </span>
                </div>
            </div>

            <!-- Leyenda del resultado -->
            <template v-if="leyenda.length" #footer>
                <p
                    class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground"
                >
                    <Info class="size-3.5 shrink-0" aria-hidden="true" />
                    <template v-for="(parte, i) in leyenda" :key="parte">
                        <span v-if="i > 0" aria-hidden="true">·</span>
                        <span
                            :class="
                                i === 0 ? 'font-medium text-foreground' : ''
                            "
                            >{{ parte }}</span
                        >
                    </template>
                    <span>
                        · Sin base (Sano por cobrar en cero) se muestra “—”.
                    </span>
                </p>
            </template>
        </AppSectionCard>

        <!-- Semanas incluidas y su efectividad (modo mensual) -->
        <AppSectionCard
            v-if="resultado.semanas.length"
            title="Semanas incluidas"
            :padded="false"
            class="overflow-hidden"
        >
            <table class="app-table">
                <thead>
                    <tr>
                        <th scope="col">Semana</th>
                        <th scope="col" class="text-right">Efectividad</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="s in resultado.semanas" :key="s.corte">
                        <td class="w-full max-w-0 truncate" :title="s.titulo">
                            {{ s.titulo }}
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <span
                                v-if="s.gran_total"
                                class="font-semibold"
                                :class="
                                    tienePct(s.gran_total.pct_total)
                                        ? semaforo(s.gran_total)
                                        : 'text-muted-foreground'
                                "
                                >{{ fmtPct(s.gran_total.pct_total)
                                }}<span
                                    v-if="nivelSemaforo(s.gran_total)"
                                    class="sr-only"
                                >
                                    ({{
                                        TEXTO_SEMAFORO[
                                            nivelSemaforo(s.gran_total)!
                                        ]
                                    }})</span
                                ></span
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </AppSectionCard>

        <!-- Notas e incidencias; la key reinicia pestañas y filtro en cada cálculo nuevo -->
        <DetalleAuditoria
            :key="resultado.generado"
            :notas="resultado.notas"
            :incidencias="resultado.incidencias"
        />
    </div>
</template>
