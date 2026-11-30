<script setup lang="ts">
/**
 * Tarjeta de una fuente de datos en la Etapa 1 (Archivos). Muestra nombre, si es necesaria
 * para BD o para el reporte, estatus de la carga (sin cargar, cargado sin procesar,
 * procesado, con error) y notas del procesamiento; permite elegir/arrastrar un archivo,
 * subirlo, descargar el original (GET /historico-general/{upload}/descargar) y eliminarlo.
 * Formatos: PDF para gastos_lendus; PDF/Excel para imss/rotacion; Excel para el resto.
 * Emits: `upload` ({ sourceId, file }) y `delete` (id de la carga); el padre hace la petición.
 */
import {
    CircleAlert,
    Download,
    FileCheck2,
    FileSpreadsheet,
    FileText,
    Trash2,
    UploadCloud,
    X,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { appSwal as Swal } from '@/components/feedback/ConfirmDialog';
import { Button } from '@/components/ui/button';
import StatusBadge from './StatusBadge.vue';

/**
 * Props: `source` fuente (id, code, name, description, is_required_for_bd/report);
 * `upload` carga vigente del periodo (si existe); `disabled`; `selectedPeriodId`.
 */
const props = defineProps<{
    source: any;
    upload?: any;
    disabled?: boolean;
    selectedPeriodId: number | null;
}>();
/** `upload`: subir el archivo elegido; `delete`: eliminar la carga vigente. */
const emit = defineEmits<{
    (event: 'upload', payload: { sourceId: number; file: File }): void;
    (event: 'delete', id: number): void;
}>();

/** Archivo elegido y validado, pendiente de subir. */
const file = ref<File | null>(null);
/** Hay un archivo arrastrándose sobre la zona (resalta la zona). */
const dragActive = ref(false);
/** Input file oculto (se limpia tras subir). */
const inputRef = ref<HTMLInputElement | null>(null);

/** La fuente solo acepta PDF (Gastos Lendus). */
const isPdf = computed(() => props.source.code === 'gastos_lendus');
/** La fuente acepta PDF o Excel (IMSS, Rotación). */
const isMultiFormat = computed(() =>
    ['imss', 'rotacion'].includes(props.source.code),
);
/** Valor del atributo `accept` del input según la fuente. */
const acceptAttr = computed(() => {
    if (isPdf.value) {
        return '.pdf';
    }

    if (isMultiFormat.value) {
        return '.pdf,.xls,.xlsx,.xlsm';
    }

    return '.xls,.xlsx,.xlsm';
});
/** Texto de formatos permitidos para mostrar al usuario. */
const acceptText = computed(() => {
    if (isPdf.value) {
        return '.pdf';
    }

    if (isMultiFormat.value) {
        return '.pdf, .xls, .xlsx, .xlsm';
    }

    return '.xls, .xlsx, .xlsm';
});
/**
 * Formatea un tamaño en bytes a B/KB/MB/GB.
 * @param bytes Tamaño en bytes.
 * @returns Texto legible o null si no hay tamaño válido.
 */
const formatFileSize = (bytes: number | null | undefined) => {
    if (!bytes || bytes <= 0) {
        return null;
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unitIndex = 0;

    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }

    return `${value.toFixed(unitIndex === 0 ? 0 : 1)} ${units[unitIndex]}`;
};

/** La fuente es obligatoria para cargar registros a BD. */
const isRequiredForDb = computed(() =>
    Boolean(props.source.is_required_for_bd),
);
/** La fuente es necesaria para generar el reporte. */
const isRequiredForReport = computed(() =>
    Boolean(props.source.is_required_for_report),
);
/** Estatus de la carga vigente ('pending' si no hay carga). */
const status = computed(() => props.upload?.status ?? 'pending');
// Fase 8.6: "cargado" y "procesado" son estados distintos y así se rotulan.
/** Etiqueta en español del estatus de la carga. */
const statusLabel = computed(
    () =>
        (
            ({
                pending: props.upload ? 'Cargado · sin procesar' : 'Sin cargar',
                processing: 'Procesando',
                processed: 'Procesado',
                failed: 'Con error',
            }) as Record<string, string>
        )[status.value] ?? 'Sin cargar',
);

/**
 * Valida la extensión del archivo elegido según la fuente y lo guarda en `file`;
 * si no es válida avisa con SweetAlert y no lo asigna.
 * @param selected Archivo elegido o soltado (null = nada que hacer).
 */
const assignFile = async (selected: File | null) => {
    if (!selected) {
        return;
    }

    const valid = isPdf.value
        ? /\.pdf$/i.test(selected.name)
        : isMultiFormat.value
          ? /\.(pdf|xls|xlsx|xlsm)$/i.test(selected.name)
          : /\.(xls|xlsx|xlsm)$/i.test(selected.name);

    if (!valid) {
        const msg = isPdf.value
            ? 'Carga únicamente archivos PDF para esta fuente.'
            : isMultiFormat.value
              ? 'Carga únicamente archivos PDF, xls, xlsx o xlsm.'
              : 'Carga únicamente archivos Excel: xls, xlsx o xlsm.';
        await Swal.fire({
            title: 'Formato no válido',
            text: msg,
            icon: 'error',
            confirmButtonText: 'Entendido',
        });

        return;
    }

    // Fase 8.6: sin ventana emergente — el nombre aparece en la tarjeta junto al botón para subirlo.
    file.value = selected;
};

/**
 * Maneja el soltado de un archivo en la zona (ignorado si la tarjeta está deshabilitada).
 * @param event Evento drop.
 */
const onDrop = (event: DragEvent) => {
    dragActive.value = false;

    if (props.disabled) {
        return;
    }

    assignFile(event.dataTransfer?.files?.[0] ?? null);
};

/**
 * Quita el resaltado solo cuando el puntero sale de la zona (no al pasar
 * sobre sus elementos internos, que también disparan `dragleave`).
 * @param event Evento dragleave.
 */
const onDragLeave = (event: DragEvent) => {
    const zone = event.currentTarget as HTMLElement | null;

    if (zone && event.relatedTarget instanceof Node) {
        if (zone.contains(event.relatedTarget)) {
            return;
        }
    }

    dragActive.value = false;
};

/** Emite `upload` con el archivo elegido y limpia la selección y el input. */
const doUpload = () => {
    if (!file.value) {
        return;
    }

    emit('upload', { sourceId: props.source.id, file: file.value });
    file.value = null;

    if (inputRef.value) {
        inputRef.value.value = '';
    }
};
</script>

<template>
    <article
        class="flex flex-col rounded-xl border bg-card"
        :class="
            upload?.status === 'failed'
                ? 'border-danger-border'
                : 'border-border'
        "
    >
        <!-- Encabezado: fuente, uso y estatus -->
        <div class="px-4 pt-4 pb-3">
            <div class="flex items-start justify-between gap-3">
                <div class="flex min-w-0 gap-2.5">
                    <div
                        class="flex size-8 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
                        :title="isPdf ? 'Archivo PDF' : 'Archivo Excel'"
                    >
                        <FileText
                            v-if="isPdf"
                            class="size-4"
                            aria-hidden="true"
                        />
                        <FileSpreadsheet
                            v-else
                            class="size-4"
                            aria-hidden="true"
                        />
                    </div>
                    <div class="min-w-0">
                        <h3
                            class="text-sm leading-snug font-semibold text-foreground"
                        >
                            {{ source.name }}
                        </h3>
                        <div class="mt-1 flex flex-wrap gap-1">
                            <span
                                v-if="isRequiredForDb"
                                class="app-pill app-pill-info"
                                title="Obligatoria para pasar a «Cargar registros»."
                                >Necesaria</span
                            >
                            <span
                                v-if="isRequiredForReport"
                                class="app-pill border-border bg-card text-foreground"
                                title="Se usa para generar la radiografía financiera."
                                >Para el reporte</span
                            >
                            <span
                                v-if="!isRequiredForDb && !isRequiredForReport"
                                class="app-pill app-pill-muted"
                                >Complementaria</span
                            >
                        </div>
                    </div>
                </div>
                <StatusBadge
                    class="shrink-0"
                    :status="
                        upload?.status === 'failed'
                            ? 'failed'
                            : upload?.status === 'processed'
                              ? 'processed'
                              : upload
                                ? 'queued'
                                : 'pending'
                    "
                    :label="statusLabel"
                />
            </div>

            <p
                v-if="source.description"
                class="mt-2 text-xs leading-relaxed text-muted-foreground"
            >
                {{ source.description }}
            </p>
        </div>

        <!-- Archivo actual -->
        <div v-if="upload" class="border-t border-border px-4 py-3">
            <div class="flex items-start gap-2">
                <FileCheck2
                    class="mt-0.5 size-4 shrink-0"
                    :class="
                        upload.status === 'failed'
                            ? 'text-danger'
                            : 'text-success'
                    "
                    aria-hidden="true"
                />
                <div class="min-w-0 text-xs">
                    <p
                        class="truncate text-[13px] font-medium text-foreground"
                        :title="upload.original_name"
                    >
                        {{ upload.original_name }}
                    </p>
                    <p class="mt-0.5 text-muted-foreground tabular-nums">
                        Cargado: {{ upload.uploaded_at ?? '—'
                        }}<span v-if="formatFileSize(upload.file_size)">
                            · {{ formatFileSize(upload.file_size) }}</span
                        >
                    </p>
                    <p
                        v-if="upload.covered_period_labels?.length"
                        class="mt-0.5 line-clamp-2 text-muted-foreground"
                        :title="upload.covered_period_labels.join(', ')"
                    >
                        Cobertura: {{ upload.covered_period_labels.join(', ') }}
                    </p>
                </div>
            </div>

            <div
                v-if="upload.notes && upload.status === 'failed'"
                class="app-banner app-banner-danger mt-2.5 px-3 py-2 text-xs"
                role="alert"
            >
                <CircleAlert aria-hidden="true" />
                <div class="min-w-0">
                    <p class="font-medium text-danger">Por qué falló</p>
                    <p class="mt-0.5">{{ upload.notes }}</p>
                    <p class="mt-1 text-muted-foreground">
                        Corrige el archivo (o elige el correcto) y vuelve a
                        subirlo.
                    </p>
                </div>
            </div>
            <p
                v-else-if="upload.notes"
                class="mt-2 rounded-md bg-muted px-2.5 py-2 text-xs leading-relaxed text-muted-foreground"
            >
                {{ upload.notes }}
            </p>
        </div>

        <!-- Zona para elegir o arrastrar archivo -->
        <div class="px-4 pb-4">
            <div
                class="rounded-lg border border-dashed transition-[background-color,border-color] duration-150"
                :class="[
                    dragActive
                        ? 'border-primary bg-selected'
                        : disabled
                          ? 'border-border'
                          : 'border-input hover:border-foreground/25 hover:bg-hover',
                    upload
                        ? 'flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2.5'
                        : 'flex flex-col items-center px-4 py-5 text-center',
                    disabled ? 'opacity-60' : '',
                ]"
                @dragenter.prevent="dragActive = true"
                @dragover.prevent="dragActive = true"
                @dragleave.prevent="onDragLeave"
                @drop.prevent="onDrop"
            >
                <UploadCloud
                    class="shrink-0 transition-colors duration-150"
                    :class="[
                        upload ? 'size-4' : 'size-5',
                        dragActive ? 'text-primary' : 'text-muted-foreground',
                    ]"
                    aria-hidden="true"
                />
                <div :class="upload ? 'min-w-48 flex-1' : 'mt-2'">
                    <p
                        class="text-[13px] font-medium text-foreground"
                        :class="upload ? 'leading-snug' : ''"
                    >
                        {{
                            dragActive
                                ? 'Suelta el archivo aquí'
                                : upload
                                  ? 'Para reemplazarlo, arrastra aquí otro archivo'
                                  : isPdf
                                    ? 'Arrastra el PDF aquí'
                                    : isMultiFormat
                                      ? 'Arrastra el PDF o Excel aquí'
                                      : 'Arrastra el Excel aquí'
                        }}
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Formatos: {{ acceptText }}
                    </p>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :class="upload ? 'ml-7 shrink-0' : 'mt-3'"
                    :disabled="disabled"
                    @click="inputRef?.click()"
                >
                    Seleccionar archivo
                </Button>
                <input
                    ref="inputRef"
                    type="file"
                    class="hidden"
                    :accept="acceptAttr"
                    :aria-label="`Seleccionar archivo para ${source.name}`"
                    @change="
                        assignFile(
                            ($event.target as HTMLInputElement).files?.[0] ??
                                null,
                        )
                    "
                />
            </div>
            <p v-if="disabled && !file" class="app-help mt-2">
                No disponible: hay una carga en curso o el periodo no recibe
                archivos.
            </p>

            <!-- Archivo elegido, listo para subir -->
            <div
                v-if="file"
                class="mt-2 flex items-center gap-2 rounded-md bg-selected py-1.5 pr-1.5 pl-2.5"
            >
                <FileCheck2
                    class="size-4 shrink-0 text-primary"
                    aria-hidden="true"
                />
                <span
                    class="min-w-0 flex-1 truncate text-xs font-medium text-foreground"
                    :title="file.name"
                    >{{ file.name }}</span
                >
                <span
                    v-if="formatFileSize(file.size)"
                    class="shrink-0 text-xs text-muted-foreground tabular-nums"
                    >{{ formatFileSize(file.size) }}</span
                >
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    class="size-7"
                    aria-label="Quitar archivo elegido"
                    @click="file = null"
                >
                    <X class="size-3.5" aria-hidden="true" />
                </Button>
            </div>
        </div>

        <!-- Acciones: subir/reemplazar, descargar original, eliminar -->
        <div
            v-if="file || upload"
            class="mt-auto flex flex-wrap items-center gap-2 border-t border-border px-4 py-2.5"
        >
            <Button
                v-if="file"
                type="button"
                size="sm"
                :disabled="disabled"
                @click="doUpload"
            >
                {{ upload ? 'Reemplazar archivo' : 'Subir archivo' }}
            </Button>
            <Button
                v-if="upload?.can_download"
                as="a"
                :href="`/historico-general/${upload.id}/descargar`"
                target="_blank"
                rel="noopener"
                variant="ghost"
                size="sm"
            >
                <Download aria-hidden="true" /> Descargar original
            </Button>
            <Button
                v-if="upload"
                type="button"
                variant="ghost"
                size="sm"
                class="ml-auto text-danger hover:bg-danger-soft hover:text-danger"
                :aria-label="`Eliminar el archivo de ${source.name}`"
                @click="emit('delete', upload.id)"
            >
                <Trash2 aria-hidden="true" /> Eliminar
            </Button>
        </div>
    </article>
</template>
