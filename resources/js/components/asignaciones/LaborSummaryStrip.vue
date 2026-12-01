<script setup lang="ts">
/**
 * LaborSummaryStrip — las 4 cifras clave del periodo: Plantilla, Altas,
 * Bajas (confirmadas) y Por confirmar. Cada celda es un botón que lleva a su
 * lista (pestaña Plantilla o la vista correspondiente de Movimientos). La
 * explicación de cada cifra vive en su «i», no en párrafos.
 *
 * Reingresos y cambios de sucursal no se muestran aquí: están en Movimientos.
 *
 * Props:
 * - labor: datos laborales del periodo.
 * - peopleBacked: ausencias que People ya registra como baja.
 *
 * Emits:
 * - select: se eligió una cifra ('plantilla' | 'altas' | 'bajas' | 'pendientes').
 */
import { computed } from 'vue';
import InfoTip from '@/components/mesa-control/InfoTip.vue';
import type { LaborData } from '@/types/asignaciones';

/** Destino de cada cifra. */
type Target = 'plantilla' | 'altas' | 'bajas' | 'pendientes';

const props = defineProps<{
    labor: LaborData;
    peopleBacked: number;
}>();

defineEmits<{ select: [target: Target] }>();

/** Celdas con cifra, nota, tono y explicación. */
const cells = computed(() => {
    const r = props.labor.roster;
    const c = props.labor.counts;
    const diff = r.plantilla - r.plantilla_anterior;
    const reingresos = c.reingresos ?? props.labor.movements.reingresos.length;

    return [
        {
            key: 'plantilla' as Target,
            label: 'Plantilla',
            value: r.plantilla,
            meta:
                r.periodo_anterior && r.plantilla_anterior
                    ? `${diff > 0 ? '+' : ''}${diff} vs periodo anterior`
                    : null,
            metaTone: r.mass_drop_detected
                ? 'text-danger'
                : 'text-muted-foreground',
            tone: 'text-foreground',
            hint: 'Personas distintas en la nómina NOI (normal o fiscal) del periodo. Cada persona cuenta una vez.',
        },
        {
            key: 'altas' as Target,
            label: 'Altas',
            value: c.altas_confirmadas ?? props.labor.movements.altas.length,
            meta: reingresos ? `+${reingresos} reingreso(s)` : null,
            metaTone: 'text-muted-foreground',
            tone: 'text-foreground',
            hint: 'Primera vez en la nómina NOI en este periodo. Los reingresos (vuelven tras una baja confirmada) se ven en Movimientos.',
        },
        {
            key: 'bajas' as Target,
            label: 'Bajas',
            value: c.bajas_confirmadas,
            meta: 'Cuentan en rotación',
            metaTone: 'text-muted-foreground',
            tone: c.bajas_confirmadas ? 'text-danger' : 'text-foreground',
            hint: 'Solo bajas confirmadas: directorio laboral INACTIVO, finiquito en NOI o confirmación manual. Son las únicas que cuentan en la rotación.',
        },
        {
            key: 'pendientes' as Target,
            label: 'Por confirmar',
            value: c.pendientes,
            meta: props.peopleBacked
                ? `${props.peopleBacked} con baja en People`
                : null,
            metaTone: 'text-muted-foreground',
            tone: c.pendientes ? 'text-warning' : 'text-foreground',
            hint: 'Ausencias de nómina, duplicados o fuentes que se contradicen. No cuentan como bajas hasta que alguien con permiso las confirme.',
        },
    ];
});
</script>

<template>
    <div
        class="grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-border bg-border md:grid-cols-4"
    >
        <div
            v-for="cell in cells"
            :key="cell.key"
            class="relative min-w-0 bg-card"
        >
            <button
                type="button"
                class="block w-full px-4 py-3 text-left transition-colors duration-150 outline-none hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset sm:px-5"
                :aria-label="`${cell.label}: ${cell.value}. Ver lista`"
                @click="$emit('select', cell.key)"
            >
                <span class="app-kpi-label block truncate pr-5">{{
                    cell.label
                }}</span>
                <span
                    class="app-kpi-value block truncate tabular-nums"
                    :class="cell.tone"
                    >{{ cell.value }}</span
                >
                <span
                    v-if="cell.meta"
                    class="app-kpi-meta block truncate"
                    :class="cell.metaTone"
                    >{{ cell.meta }}</span
                >
            </button>
            <!-- La «i» queda fuera del botón (no se anidan controles). -->
            <span class="absolute top-3 right-3 sm:right-4">
                <InfoTip :text="cell.hint" :label="`Acerca de ${cell.label}`" />
            </span>
        </div>
    </div>
</template>
