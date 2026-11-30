<script setup lang="ts">
/**
 * ControlTrazabilidad — panel desplegable "Control y trazabilidad" del cálculo
 * de efectividad: indicadores de ajustes, metas inferidas, diferencias al
 * cierre y contratos que desaparecieron sin soporte.
 *
 * Se usa en pages/EfectividadCobranza/Index. Marca con «Revisar» (ámbar) los
 * indicadores de riesgo distintos de cero y cuenta cuántos hay por revisar.
 *
 * Props:
 * - auditoria: cifras de control devueltas por el cálculo.
 * - metodologia: nombre de la metodología aplicada (opcional, pie del panel).
 * - engineVersion: versión del motor de cálculo (opcional, pie del panel).
 *
 * v-model:abierto: si el panel está desplegado (por defecto cerrado).
 */
import { ChevronDown, ListChecks } from 'lucide-vue-next';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import EstadoReporteBadge from './EstadoReporteBadge.vue';
import type { Auditoria } from './types';
import { fmtMoney } from './types';

const props = defineProps<{
    auditoria: Auditoria;
    metodologia?: string | null;
    engineVersion?: string | null;
}>();

const abierto = defineModel<boolean>('abierto', { default: false });

/** Indicador mostrado en la cuadrícula del panel. */
type Renglon = {
    clave: string;
    titulo: string;
    detalle: string;
    valor: string;
    /** Cifra que conviene revisar (distinta de cero en un contador de riesgo). */
    revisar: boolean;
};

/** Formatea un conteo con separadores es-MX; '—' si no es un número válido. */
const n = (v: number | null | undefined) =>
    typeof v === 'number' && Number.isFinite(v)
        ? v.toLocaleString('es-MX')
        : '—';
/** Formatea un importe en pesos; '—' si no es un número válido. */
const m = (v: number | null | undefined) =>
    typeof v === 'number' && Number.isFinite(v) ? fmtMoney(v) : '—';
/** true si el valor es un número válido distinto de cero (indicador por revisar). */
const distinto = (v: number | null | undefined) =>
    typeof v === 'number' && Number.isFinite(v) && v !== 0;

/** Lista de indicadores con su valor formateado y si conviene revisarlo. */
const renglones = computed<Renglon[]>(() => {
    const a = props.auditoria;

    return [
        {
            clave: 'contratos_ajustados',
            titulo: 'Contratos ajustados',
            detalle: 'Contratos con algún ajuste aplicado durante el cálculo.',
            valor: n(a.contratos_ajustados),
            revisar: false,
        },
        {
            clave: 'cuotas_inferidas',
            titulo: 'Cuotas con meta inferida',
            detalle:
                'Estimación por saldo de cartera (sin cuota explícita en el archivo).',
            valor: n(a.cuotas_inferidas),
            revisar: distinto(a.cuotas_inferidas),
        },
        {
            clave: 'importe_inferido',
            titulo: 'Importe inferido',
            detalle: 'Monto total de las metas estimadas por saldo.',
            valor: m(a.importe_inferido),
            revisar: distinto(a.importe_inferido),
        },
        {
            clave: 'contratos_con_diferencia',
            titulo: 'Contratos con diferencias al cierre',
            detalle:
                'El saldo final no cuadra con la cartera inicial y los pagos.',
            valor: n(a.contratos_con_diferencia),
            revisar: distinto(a.contratos_con_diferencia),
        },
        {
            clave: 'diferencia_sin_asignar',
            titulo: 'Diferencia sin asignar',
            detalle:
                'Importe de esas diferencias que no se atribuyó a ningún bucket.',
            valor: m(a.diferencia_sin_asignar),
            revisar: distinto(a.diferencia_sin_asignar),
        },
        {
            clave: 'desapariciones_sin_soporte',
            titulo: 'Desapariciones sin soporte',
            detalle:
                'Contratos que salieron de cartera sin pago que lo respalde; no se asumen liquidados.',
            valor: n(a.desapariciones_sin_soporte),
            revisar: distinto(a.desapariciones_sin_soporte),
        },
        {
            clave: 'saldo_sin_soporte',
            titulo: 'Saldo sin soporte',
            detalle: 'Saldo de los contratos que desaparecieron sin evidencia.',
            valor: m(a.saldo_sin_soporte),
            revisar: distinto(a.saldo_sin_soporte),
        },
        {
            clave: 'cierres_refi_comprobados',
            titulo: 'Cierres de refinanciamiento comprobados',
            detalle:
                'Contratos cerrados por refinanciamiento con evidencia en los archivos.',
            valor: n(a.cierres_refi_comprobados),
            revisar: false,
        },
    ];
});

/** Cantidad de indicadores marcados para revisión. */
const pendientes = computed(
    () => renglones.value.filter((r) => r.revisar).length,
);

/** Sincroniza el v-model con el estado nativo del <details> al abrir o cerrar. */
function alAlternar(e: Event) {
    abierto.value = (e.target as HTMLDetailsElement).open;
}
</script>

<template>
    <details
        class="group app-section overflow-hidden"
        :open="abierto"
        @toggle="alAlternar"
    >
        <!-- Encabezado clicable: título, estado preliminar/conciliado e insignia -->
        <summary
            class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 px-5 py-3.5 transition-colors duration-150 hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset [&::-webkit-details-marker]:hidden"
        >
            <span class="flex min-w-0 items-start gap-3">
                <ListChecks
                    class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <span class="min-w-0">
                    <span class="app-section-title block"
                        >Control y trazabilidad</span
                    >
                    <span class="block text-xs text-muted-foreground">
                        {{
                            auditoria.estado === 'PRELIMINAR'
                                ? 'Preliminar: revisar evidencias antes de comisionar.'
                                : 'Reporte conciliado con las evidencias cargadas.'
                        }}
                        <template v-if="pendientes">
                            · {{ pendientes }}
                            {{
                                pendientes === 1
                                    ? 'indicador por revisar'
                                    : 'indicadores por revisar'
                            }}</template
                        >
                    </span>
                </span>
            </span>
            <span class="flex items-center gap-2">
                <EstadoReporteBadge :auditoria="auditoria" />
                <ChevronDown
                    class="size-4 text-muted-foreground transition-transform duration-200 group-open:rotate-180"
                    aria-hidden="true"
                />
            </span>
        </summary>

        <!-- Contenido: texto del estado, indicadores y metodología -->
        <div class="border-t border-border">
            <p
                v-if="auditoria.estado_texto"
                class="px-5 py-3 text-sm text-muted-foreground"
            >
                {{ auditoria.estado_texto }}
            </p>
            <dl
                class="grid gap-px bg-border sm:grid-cols-2 xl:grid-cols-4"
                :class="auditoria.estado_texto ? 'border-t border-border' : ''"
            >
                <div
                    v-for="r in renglones"
                    :key="r.clave"
                    class="min-w-0 bg-card px-5 py-3.5"
                >
                    <dt
                        class="flex flex-wrap items-center gap-1.5 text-xs font-medium text-muted-foreground"
                    >
                        {{ r.titulo }}
                        <Badge v-if="r.revisar" variant="warning"
                            >Revisar</Badge
                        >
                    </dt>
                    <dd
                        class="app-kpi-value text-lg"
                        :class="r.revisar ? 'text-warning' : ''"
                    >
                        {{ r.valor }}
                    </dd>
                    <dd
                        class="mt-0.5 text-xs leading-relaxed text-muted-foreground"
                    >
                        {{ r.detalle }}
                    </dd>
                </div>
            </dl>
            <p
                v-if="metodologia || engineVersion"
                class="border-t border-border px-5 py-3 text-xs text-muted-foreground"
            >
                <template v-if="metodologia"
                    >Metodología {{ metodologia }}</template
                >
                <template v-if="metodologia && engineVersion"> · </template>
                <template v-if="engineVersion"
                    >Versión del motor {{ engineVersion }}</template
                >
            </p>
        </div>
    </details>
</template>
