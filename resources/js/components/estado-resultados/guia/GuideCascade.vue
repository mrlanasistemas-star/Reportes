<script setup lang="ts">
/**
 * GuideCascade — vista «Arquitectura» de la guía del Estado de Resultados.
 *
 * Se usa en Pages/EstadoResultados/Guia. Pinta la cascada completa
 * (Ingresos → OPEX → EBITDA → … → Utilidad neta → Retiros → Resultado
 * después de retiros) con la nota de cada paso a la derecha.
 */
import { CASCADE } from './guideData';
import GuideStep from './GuideStep.vue';
</script>

<template>
    <section aria-label="Cascada del Estado de Resultados">
        <div
            class="mb-2 hidden grid-cols-[minmax(0,1fr)_15rem] gap-3 px-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase md:grid"
        >
            <span>Paso</span>
            <span class="text-center">Qué afecta</span>
        </div>
        <GuideStep
            v-for="(row, i) in CASCADE"
            :key="row.id"
            :row="row"
            :connector="i < CASCADE.length - 1"
        />
    </section>
</template>
