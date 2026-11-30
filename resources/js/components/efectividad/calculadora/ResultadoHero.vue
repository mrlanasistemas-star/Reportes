<script setup lang="ts">
/**
 * ResultadoHero — sección principal del resultado: título, ventana de ingresos
 * y corte, estado del reporte, efectividad total del GRAN TOTAL (cifra
 * principal) y cifras clave en una franja de KPIs.
 *
 * Se usa en pages/EfectividadCobranza/Index. Las cifras son siempre del reporte
 * completo (sin filtros). Si el reporte es preliminar muestra un aviso con
 * botón para ir al control y trazabilidad.
 *
 * Props:
 * - resultado: resultado completo del cálculo.
 * - duracionMs: tiempo que tardó el cálculo, en milisegundos (opcional).
 *
 * Emits:
 * - verControl: se pidió abrir el panel de control y trazabilidad.
 */
import { ArrowDown, Clock, Info, ShieldAlert } from 'lucide-vue-next';
import { computed } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import EstadoReporteBadge from './EstadoReporteBadge.vue';
import type { Resultado } from './types';
import {
    fmtFecha,
    fmtMoney,
    fmtPct,
    nivelSemaforo,
    TEXTO_SEMAFORO,
    tienePct,
} from './types';

const props = defineProps<{
    resultado: Resultado;
    /** Tiempo que tardó el cálculo (ms); null si no se midió. */
    duracionMs?: number | null;
}>();

defineEmits<{ verControl: [] }>();

/** Nombre visible de cada modalidad. */
const MODO: Record<Resultado['modo'], string> = {
    DIARIO: 'Diario',
    ACUMULADO: 'Acumulado',
    SEMANAL: 'Semanal',
    MENSUAL: 'Mensual',
};

/** GRAN TOTAL del reporte completo (sin filtros). */
const total = computed(
    () => props.resultado.filas.find((f) => f.tipo === 'gran_total') ?? null,
);
/** Parámetros de la ventana de cálculo (fechas de ingresos, corte y domingo base). */
const p = computed(() => props.resultado.parametros);
/** Control del cálculo; null en resultados que no lo traen. */
const auditoria = computed(() => props.resultado.auditoria ?? null);
/** true si el reporte quedó como PRELIMINAR. */
const preliminar = computed(() => auditoria.value?.estado === 'PRELIMINAR');

/** Duración del cálculo en texto ("menos de 1 s", "2.5 s"); null si no se midió. */
const duracion = computed(() => {
    const ms = props.duracionMs;

    if (ms === null || ms === undefined || !Number.isFinite(ms)) {
        return null;
    }

    return ms < 1000
        ? 'menos de 1 s'
        : `${(ms / 1000).toLocaleString('es-MX', { maximumFractionDigits: 1 })} s`;
});

/** Nivel del semáforo de la efectividad total (null si no aplica). */
const nivel = computed(() => (total.value ? nivelSemaforo(total.value) : null));

/** Tono de la mora: positiva en rojo, negativa (más de 100 %) en verde. */
const tonoMora = computed(() => {
    const v = total.value?.mora ?? 0;

    return v > 0 ? 'danger' : v < 0 ? 'success' : 'default';
});
</script>

<template>
    <article
        class="app-section overflow-hidden"
        aria-labelledby="resultado-hero-titulo"
    >
        <!-- Encabezado: confirmación, título, ventana y estado del reporte -->
        <header
            class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0">
                <p class="text-xs font-medium text-muted-foreground">
                    {{
                        total
                            ? 'Reporte generado'
                            : 'Cálculo terminado sin movimientos'
                    }}
                    · {{ MODO[resultado.modo] }}
                </p>
                <h2
                    id="resultado-hero-titulo"
                    class="mt-0.5 text-lg font-semibold tracking-[-0.015em] text-foreground"
                >
                    {{ resultado.titulo }}
                </h2>
                <p class="mt-1 text-[13px] text-muted-foreground tabular-nums">
                    Ingresos del {{ fmtFecha(p.inicio_ingresos) }} al
                    {{ fmtFecha(p.fin_ingresos) }} · Corte
                    {{ fmtFecha(p.fecha_corte) }} · Domingo base
                    {{ fmtFecha(p.domingo_base) }}
                </p>
            </div>
            <div
                class="flex shrink-0 flex-col items-start gap-1.5 sm:items-end"
            >
                <EstadoReporteBadge v-if="auditoria" :auditoria="auditoria" />
                <p
                    class="flex items-center gap-1 text-xs text-muted-foreground"
                >
                    <Clock class="size-3.5" aria-hidden="true" />
                    Generado {{ resultado.generado
                    }}<template v-if="duracion"> · en {{ duracion }}</template>
                </p>
            </div>
        </header>

        <!-- Cifras principales del GRAN TOTAL -->
        <div v-if="total" class="border-t border-border">
            <AppKpiStrip bare :columns="4">
                <AppKpi
                    label="Efectividad total · Gran total"
                    :value="fmtPct(total.pct_total)"
                    :tone="nivel ?? 'default'"
                    emphasis
                >
                    <template #meta>
                        <span
                            v-if="tienePct(total.pct_total)"
                            class="inline-flex max-w-full items-center gap-1.5"
                            title="Cobranza total sobre Sano por cobrar, sin tope."
                        >
                            <Badge v-if="nivel" :variant="nivel">{{
                                TEXTO_SEMAFORO[nivel]
                            }}</Badge>
                            <span class="truncate"
                                >Sobre Sano por cobrar, sin tope</span
                            >
                        </span>
                        <template v-else
                            >Sin base: no hay Sano por cobrar en este
                            corte.</template
                        >
                    </template>
                </AppKpi>
                <AppKpi
                    label="Sano por cobrar"
                    :value="fmtMoney(total.sano_pc)"
                />
                <AppKpi
                    label="Cobranza total"
                    :value="fmtMoney(total.cobranza_total)"
                >
                    <template #meta>
                        <span
                            class="tabular-nums"
                            :title="`Sano ${fmtMoney(total.sano_cob)} · Atraso y vencida ${fmtMoney(total.atraso_cob + total.vencido_cob)}`"
                            >Sano {{ fmtMoney(total.sano_cob) }} · Atraso y
                            vencida
                            {{
                                fmtMoney(total.atraso_cob + total.vencido_cob)
                            }}</span
                        >
                    </template>
                </AppKpi>
                <AppKpi
                    label="Mora"
                    :value="fmtMoney(total.mora)"
                    :tone="tonoMora"
                    :meta="
                        total.mora < 0
                            ? 'Negativa: se cobró más de lo que había por cobrar.'
                            : null
                    "
                />
            </AppKpiStrip>
        </div>
        <p
            v-else
            class="flex items-start gap-2 border-t border-border px-5 py-4 text-sm text-muted-foreground"
        >
            <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            Los archivos se procesaron correctamente, pero no hay cartera ni
            cobranza para este corte.
        </p>

        <!-- Aviso de reporte preliminar -->
        <div
            v-if="preliminar"
            class="flex flex-col gap-3 border-t border-warning-border bg-warning-soft px-5 py-3 text-sm text-foreground sm:flex-row sm:items-center sm:justify-between"
        >
            <p class="flex items-start gap-2">
                <ShieldAlert
                    class="mt-0.5 size-4 shrink-0 text-warning"
                    aria-hidden="true"
                />
                <span>
                    <b class="font-semibold">Reporte preliminar.</b>
                    Revisar evidencias antes de comisionar.
                    <span
                        v-if="auditoria?.estado_texto"
                        class="text-muted-foreground"
                        >{{ auditoria.estado_texto }}</span
                    >
                </span>
            </p>
            <Button
                variant="outline"
                size="sm"
                class="shrink-0 self-start sm:self-auto"
                @click="$emit('verControl')"
            >
                Ver control y trazabilidad
                <ArrowDown aria-hidden="true" />
            </Button>
        </div>
    </article>
</template>
