<script setup lang="ts">
/**
 * ComparativeHero — encabezado del comparativo financiero entre dos periodos.
 *
 * Se usa en pages/ReportesMensuales/ComparativePreview. Muestra el enlace de
 * regreso, el título "Periodo A vs Periodo B", el alcance y los botones para
 * descargar el comparativo en Excel y PDF.
 *
 * Props:
 * - labelA / labelB: nombres de los periodos comparados (A = actual, B = comparado).
 * - scopeLabel: descripción del alcance (General, sucursal o gestor).
 * - excelUrl / pdfUrl: rutas de exportación (null = no disponible).
 * - canExport: habilita o deshabilita los botones de descarga.
 * - backUrl: ruta para volver a Reportes mensuales.
 */
import { Link } from '@inertiajs/vue3';
import { ArrowLeft, FileSpreadsheet, FileText, Loader2 } from 'lucide-vue-next';
import { ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import { Button } from '@/components/ui/button';
import { useToast } from '@/composables/useToast';

defineProps<{
    labelA: string;
    labelB: string;
    scopeLabel: string;
    excelUrl: string | null;
    pdfUrl: string | null;
    canExport: boolean;
    backUrl: string;
}>();

/** Notificaciones tipo toast para informar fallos de descarga. */
const toast = useToast();
/** true mientras se descarga el Excel. */
const downloadingExcel = ref(false);
/** true mientras se descarga el PDF. */
const downloadingPdf = ref(false);

/**
 * Descarga por fetch/blob en vez de navegación `<a href>` (retoma 21-sep-2026,
 * punto 10) — un `<a href>` normal, si el backend responde 500 (texto plano, no
 * archivo), hace que el navegador NAVEGUE a esa respuesta y reemplace toda la
 * página del comparativo por el mensaje de error crudo. Con fetch(), un fallo
 * de export SOLO muestra un toast — el comparativo (que es un proceso
 * completamente distinto, ver comparativoData()) nunca desaparece de pantalla.
 *
 * @param url Ruta de exportación; si es null no hace nada.
 * @param kind Tipo de archivo a descargar ('excel' o 'pdf').
 */
async function downloadFile(url: string | null, kind: 'excel' | 'pdf') {
    if (!url) {
        return;
    }

    const busy = kind === 'excel' ? downloadingExcel : downloadingPdf;
    const label = kind === 'excel' ? 'Excel' : 'PDF';
    busy.value = true;

    try {
        const resp = await fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (!resp.ok) {
            const text = await resp.text().catch(() => '');
            toast.error(
                text?.trim().slice(0, 200) ||
                    `No se pudo generar el ${label}. El comparativo sigue disponible.`,
            );

            return;
        }

        const blob = await resp.blob();
        const disposition = resp.headers.get('Content-Disposition') ?? '';
        const match = /filename="?([^"]+)"?/i.exec(disposition);
        const filename =
            match?.[1] ?? `comparativo.${kind === 'excel' ? 'xlsx' : 'pdf'}`;

        const blobUrl = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = blobUrl;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        // Se libera después: revocar en el mismo tick puede cancelar la descarga en
        // algunos navegadores (mismo criterio que DashboardExportActions).
        setTimeout(() => URL.revokeObjectURL(blobUrl), 10_000);
    } catch {
        toast.error(
            `No se pudo descargar el ${label}. El comparativo sigue disponible.`,
        );
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-2">
        <Button
            as-child
            variant="ghost"
            size="sm"
            class="-ml-2 h-7 px-2 text-muted-foreground hover:text-foreground"
        >
            <Link :href="backUrl">
                <ArrowLeft aria-hidden="true" /> Volver a Reportes mensuales
            </Link>
        </Button>

        <div
            class="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between"
        >
            <AppPageHeader
                class="min-w-0"
                :title="`${labelA} vs ${labelB}`"
                subtitle="Analiza variaciones financieras entre periodos."
            >
                <template #meta>
                    <span>
                        Alcance:
                        <span class="font-medium text-foreground">{{
                            scopeLabel
                        }}</span>
                    </span>
                </template>
            </AppPageHeader>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <Button
                    :disabled="!canExport || downloadingExcel"
                    @click="downloadFile(excelUrl, 'excel')"
                >
                    <Loader2
                        v-if="downloadingExcel"
                        class="animate-spin"
                        aria-hidden="true"
                    />
                    <FileSpreadsheet v-else aria-hidden="true" />
                    {{ downloadingExcel ? 'Descargando…' : 'Descargar Excel' }}
                </Button>
                <Button
                    variant="outline"
                    :disabled="!canExport || downloadingPdf"
                    @click="downloadFile(pdfUrl, 'pdf')"
                >
                    <Loader2
                        v-if="downloadingPdf"
                        class="animate-spin"
                        aria-hidden="true"
                    />
                    <FileText v-else aria-hidden="true" />
                    {{ downloadingPdf ? 'Descargando…' : 'Descargar PDF' }}
                </Button>
            </div>
        </div>
    </div>
</template>
