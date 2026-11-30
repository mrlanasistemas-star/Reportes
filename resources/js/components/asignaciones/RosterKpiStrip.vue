<script setup lang="ts">
/**
 * RosterKpiStrip — franja de 7 indicadores laborales del periodo: plantilla NOI,
 * con sucursal, altas, reingresos, cambios de sucursal, bajas confirmadas y
 * casos por conciliar. Cada cifra explica su criterio al pasar el cursor.
 *
 * Se usa en pages/AsignacionSucursal/Index. Una sola superficie (AppKpiStrip);
 * la plantilla es la cifra principal y ocupa dos celdas en móvil y tableta para
 * que la rejilla cierre sin huecos.
 *
 * Props:
 * - labor: datos laborales del periodo (conteos, plantilla y movimientos).
 */
import { computed } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import type { LaborData } from '@/types/asignaciones';

const props = defineProps<{
    labor: LaborData;
}>();

/** Tono de la cifra: solo se colorea cuando hay casos (el color es la noticia). */
type Tone = 'default' | 'warning' | 'danger';

// Cada cifra cuenta EXACTAMENTE lo que dice su etiqueta (personas del roster
// laboral, nunca registros de asignación de sucursal).
/** Indicadores con etiqueta, valor, tono y explicación (tooltip). */
const stats = computed(() => {
    const c = props.labor.counts;
    const r = props.labor.roster;

    return [
        {
            label: 'Plantilla NOI',
            value: r.plantilla,
            tone: 'default' as Tone,
            title: 'Personas distintas (sin duplicados) en la nómina NOI normal o fiscal del periodo.',
        },
        {
            label: 'Con sucursal',
            value: r.con_sucursal ?? r.plantilla,
            tone: 'default' as Tone,
            title: `De las ${r.plantilla} personas de la plantilla, cuántas tienen sucursal resuelta (${r.sin_sucursal ?? 0} sin sucursal).`,
        },
        {
            label: 'Altas confirmadas',
            value: c.altas_confirmadas ?? props.labor.movements.altas.length,
            tone: 'default' as Tone,
            title: 'Primera vez en la nómina NOI de este periodo, sin registro anterior.',
        },
        {
            label: 'Reingresos',
            value: c.reingresos ?? props.labor.movements.reingresos.length,
            tone: 'default' as Tone,
            title: 'Vuelven a nómina después de una baja confirmada.',
        },
        {
            label: 'Cambios de sucursal',
            value:
                c.cambios_sucursal ??
                props.labor.movements.cambios_sucursal.length,
            tone: 'default' as Tone,
            title: 'Siguen en nómina con otra sucursal respecto al periodo anterior. No son alta ni baja.',
        },
        {
            label: 'Bajas confirmadas',
            value: c.bajas_confirmadas,
            tone: (c.bajas_confirmadas ? 'danger' : 'default') as Tone,
            title: 'Solo con evidencia válida para el periodo: directorio laboral INACTIVO, finiquito en NOI o conciliación autorizada. Son las que cuentan en la rotación.',
        },
        {
            label: 'Por conciliar',
            value: c.pendientes,
            tone: (c.pendientes ? 'warning' : 'default') as Tone,
            title: 'Posibles bajas, ausencias, duplicados y contradicciones de fuentes. No cuentan como bajas.',
        },
    ];
});
</script>

<template>
    <AppKpiStrip :columns="4" class="xl:grid-cols-7">
        <AppKpi
            v-for="(stat, index) in stats"
            :key="stat.label"
            :label="stat.label"
            :value="stat.value"
            :tone="stat.tone"
            :emphasis="index === 0"
            :title="stat.title"
            :class="index === 0 ? 'col-span-2 xl:col-span-1' : ''"
        />
    </AppKpiStrip>
</template>
