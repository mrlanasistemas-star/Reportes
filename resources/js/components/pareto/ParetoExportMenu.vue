<script setup lang="ts">
/**
 * ParetoExportMenu — «Descargar» de la barra: tabla en Excel (servidor, con
 * filtros, periodo, universo y conciliación) y gráfica en PNG (navegador, con
 * un encabezado que dice qué indicador, periodo y universo muestra).
 */
import {
    Download,
    FileSpreadsheet,
    FileText,
    ImageDown,
} from 'lucide-vue-next';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useToast } from '@/composables/useToast';
import { downloadFile } from '@/lib/downloadOverlay';

const props = defineProps<{
    excelUrl: string | null;
    disabled?: boolean;
    pngDisabled?: boolean;
    fileName: string;
    makePng: () => Promise<string | null>;
    makePdf: () => Promise<Blob | null>;
}>();

const toast = useToast();
const busy = ref(false);

async function excel(): Promise<void> {
    if (!props.excelUrl || busy.value) {
        return;
    }

    busy.value = true;

    try {
        await downloadFile(props.excelUrl);
    } finally {
        busy.value = false;
    }
}

async function png(): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        const uri = await props.makePng();

        if (!uri) {
            toast.warning('La gráfica todavía se está dibujando.');

            return;
        }

        const a = document.createElement('a');
        a.href = uri;
        a.download = `${props.fileName}.png`;
        document.body.appendChild(a);
        a.click();
        a.remove();
    } catch {
        toast.error('No se pudo generar la imagen de la gráfica.');
    } finally {
        busy.value = false;
    }
}

async function pdf(): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;

    try {
        const blob = await props.makePdf();

        if (!blob) {
            toast.warning('La gráfica todavía se está dibujando.');

            return;
        }

        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${props.fileName}.pdf`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    } catch {
        toast.error('No se pudo generar el PDF de la gráfica.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button variant="outline" :disabled="disabled || busy">
                <span v-if="busy" class="app-spinner size-4 text-primary" />
                <Download v-else class="size-4" aria-hidden="true" />
                <span class="hidden sm:inline">Descargar</span>
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-56">
            <DropdownMenuLabel class="text-xs font-medium text-muted-foreground"
                >Lo que estás viendo</DropdownMenuLabel
            >
            <DropdownMenuSeparator />
            <DropdownMenuItem :disabled="!excelUrl" @select="excel">
                <FileSpreadsheet class="size-4 text-success" /> Tabla en Excel
            </DropdownMenuItem>
            <DropdownMenuItem :disabled="pngDisabled" @select="png">
                <ImageDown class="size-4 text-info" /> Gráfica en PNG
            </DropdownMenuItem>
            <DropdownMenuItem :disabled="pngDisabled" @select="pdf">
                <FileText class="size-4 text-danger" /> Gráfica en PDF
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
