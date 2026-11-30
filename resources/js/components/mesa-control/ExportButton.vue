<script setup lang="ts">
/**
 * ExportButton — descarga el Excel de Mesa de Control con el periodo y los
 * filtros de la pantalla (panel de Gerencia o, con `analystId`, el tablero de
 * esa analista). Usa downloadFile(): pantalla de carga y errores en español.
 */
import { FileSpreadsheet } from 'lucide-vue-next';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { downloadFile } from '@/lib/downloadOverlay';
import { toSearch } from '@/lib/mesaControl';
import type { McQuery } from '@/types/mesaControl';

const props = defineProps<{
    query: McQuery;
    analystId?: number | null;
    disabled?: boolean;
}>();

const busy = ref(false);

async function run(): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        await downloadFile(
            `/mesa-de-control/exportar/excel?${toSearch(props.query, {
                board_analyst: props.analystId ?? null,
            })}`,
        );
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Button variant="outline" :disabled="disabled || busy" @click="run">
        <span v-if="busy" class="app-spinner size-4" aria-hidden="true" />
        <FileSpreadsheet v-else aria-hidden="true" />
        Exportar Excel
    </Button>
</template>
