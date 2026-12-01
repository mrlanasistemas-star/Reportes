<script setup lang="ts">
/**
 * ExportMenu — un solo botón «Exportar» con todas las descargas de Mesa de
 * Control, con el periodo y los filtros de la pantalla (panel de Gerencia o,
 * con `analystId`, el tablero de esa analista):
 * - Tablero en PDF (carta horizontal, una página, folio y firmas) y en PNG;
 * - en Gerencia, el diagrama de Pareto solo (PDF / PNG);
 * - vista previa del tablero en una pestaña nueva;
 * - Excel con el detalle para validación.
 * Las descargas usan downloadFile(): pantalla de carga y errores en español.
 */
import {
    ChevronDown,
    Download,
    Eye,
    FileImage,
    FileSpreadsheet,
    FileText,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { downloadFile } from '@/lib/downloadOverlay';
import { sheetUrl, toSearch } from '@/lib/mesaControl';
import type { McQuery } from '@/types/mesaControl';

const props = defineProps<{
    query: McQuery;
    analystId?: number | null;
    disabled?: boolean;
}>();

const busy = ref(false);

const board = computed(() =>
    props.analystId
        ? ({ kind: 'analyst', id: props.analystId } as const)
        : ({ kind: 'team' } as const),
);

async function run(url: string): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        await downloadFile(url);
    } finally {
        busy.value = false;
    }
}

function excel(): Promise<void> {
    return run(
        `/mesa-de-control/exportar/excel?${toSearch(props.query, {
            board_analyst: props.analystId ?? null,
        })}`,
    );
}

function preview(): void {
    window.open(
        sheetUrl(board.value, 'html', props.query),
        '_blank',
        'noopener',
    );
}
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="outline"
                :disabled="disabled || busy"
                data-export-menu
            >
                <span
                    v-if="busy"
                    class="app-spinner size-4"
                    aria-hidden="true"
                />
                <Download v-else aria-hidden="true" />
                Exportar
                <ChevronDown class="opacity-60" aria-hidden="true" />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-60">
            <DropdownMenuLabel
                class="text-xs font-normal text-muted-foreground"
            >
                {{ analystId ? 'Tablero individual' : 'Tablero gerencial' }}
            </DropdownMenuLabel>
            <DropdownMenuItem @select="run(sheetUrl(board, 'pdf', query))">
                <FileText aria-hidden="true" /> PDF para firma
            </DropdownMenuItem>
            <DropdownMenuItem @select="run(sheetUrl(board, 'png', query))">
                <FileImage aria-hidden="true" /> Imagen PNG
            </DropdownMenuItem>
            <DropdownMenuItem @select="preview">
                <Eye aria-hidden="true" /> Vista previa
            </DropdownMenuItem>
            <template v-if="!analystId">
                <DropdownMenuSeparator />
                <DropdownMenuLabel
                    class="text-xs font-normal text-muted-foreground"
                >
                    Diagrama de Pareto
                </DropdownMenuLabel>
                <DropdownMenuItem
                    @select="run(sheetUrl({ kind: 'pareto' }, 'pdf', query))"
                >
                    <FileText aria-hidden="true" /> Pareto en PDF
                </DropdownMenuItem>
                <DropdownMenuItem
                    @select="run(sheetUrl({ kind: 'pareto' }, 'png', query))"
                >
                    <FileImage aria-hidden="true" /> Pareto en PNG
                </DropdownMenuItem>
            </template>
            <DropdownMenuSeparator />
            <DropdownMenuItem @select="excel">
                <FileSpreadsheet aria-hidden="true" /> Excel con el detalle
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
