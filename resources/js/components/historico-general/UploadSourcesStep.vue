<script setup lang="ts">
/**
 * Etapa 1 del flujo Histórico general: cuadrícula de tarjetas (SourceUploadCard) para
 * subir el archivo de cada fuente del periodo. En periodos derivados muestra
 * AutomaticPeriodInfo en lugar de la cuadrícula. No llama rutas: reenvía eventos al padre.
 * Emits: `upload` ({ sourceId, file }) y `delete` (id de la carga).
 * Slot `status`: aviso de avance (lo pone el padre) entre el encabezado y las tarjetas.
 */
import { CircleAlert, CircleCheck, CircleDashed, Clock } from 'lucide-vue-next';
import { computed } from 'vue';
import AutomaticPeriodInfo from './AutomaticPeriodInfo.vue';
import SectionHeader from './SectionHeader.vue';
import SourceUploadCard from './SourceUploadCard.vue';

/**
 * Props: `sources` catálogo de fuentes; `uploadsBySource` carga vigente por código de fuente;
 * `selectedPeriodId`; `period` periodo actual; `uploading` deshabilita las tarjetas durante una subida.
 */
const props = defineProps<{
    sources: any[];
    uploadsBySource: Record<string, any>;
    selectedPeriodId: number | null;
    period: any;
    uploading?: boolean;
}>();
/** Eventos reenviados desde cada tarjeta: `upload` y `delete`. */
const emit = defineEmits(['upload', 'delete']);

// Rotación e IMSS ya no se cargan manualmente — se calculan automáticamente
// desde NOI Nómina + NOI Nómina Fiscal. Se ocultan de la grilla de carga.
const AUTO_DERIVED_CODES = ['rotacion', 'imss'];
/** Fuentes que se muestran para carga manual (excluye las derivadas de NOI). */
const visibleSources = computed(() =>
    props.sources.filter((s) => !AUTO_DERIVED_CODES.includes(s.code)),
);

/** Conteo por estado de las fuentes visibles (chips del encabezado). */
const counts = computed(() => {
    const result = { processed: 0, pending: 0, failed: 0, missing: 0 };

    for (const source of visibleSources.value) {
        const status = props.uploadsBySource[source.code]?.status;

        if (!status) {
            result.missing += 1;
        } else if (status === 'processed') {
            result.processed += 1;
        } else if (status === 'failed') {
            result.failed += 1;
        } else {
            result.pending += 1;
        }
    }

    return result;
});

/** Chips de conteo: solo los estados con al menos una fuente. */
const chips = computed(() =>
    [
        {
            key: 'processed',
            label: 'procesadas',
            count: counts.value.processed,
            icon: CircleCheck,
            cls: 'app-pill-success',
        },
        {
            key: 'pending',
            label: 'sin procesar',
            count: counts.value.pending,
            icon: Clock,
            cls: 'app-pill-info',
        },
        {
            key: 'failed',
            label: 'con error',
            count: counts.value.failed,
            icon: CircleAlert,
            cls: 'app-pill-danger',
        },
        {
            key: 'missing',
            label: 'sin cargar',
            count: counts.value.missing,
            icon: CircleDashed,
            cls: 'app-pill-muted',
        },
    ].filter((chip) => chip.count > 0),
);
</script>

<template>
    <div class="space-y-4">
        <SectionHeader
            step="files"
            hint="Sube un archivo por fuente; arrástralo sobre su tarjeta."
            title="Archivos y periodo"
            description='Carga los archivos del mes. Las fuentes marcadas "Necesaria" son obligatorias para activar la carga de registros; las marcadas "Para el reporte" son necesarias para generar la radiografía financiera.'
        >
            <span
                v-for="chip in period?.is_derived ? [] : chips"
                :key="chip.key"
                class="app-pill tabular-nums"
                :class="chip.cls"
            >
                <component :is="chip.icon" class="size-3" aria-hidden="true" />
                <span class="font-semibold">{{ chip.count }}</span>
                {{ chip.label }}
            </span>
        </SectionHeader>
        <slot name="status" />
        <AutomaticPeriodInfo v-if="period?.is_derived" :period="period" />
        <template v-else>
            <div class="app-stagger grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <SourceUploadCard
                    v-for="source in visibleSources"
                    :key="source.id"
                    :source="source"
                    :upload="uploadsBySource[source.code]"
                    :selected-period-id="selectedPeriodId"
                    :disabled="
                        !selectedPeriodId || period?.is_derived || uploading
                    "
                    @upload="emit('upload', $event)"
                    @delete="emit('delete', $event)"
                />
            </div>
        </template>
    </div>
</template>
