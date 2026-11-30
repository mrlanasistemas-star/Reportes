<script setup lang="ts">
/**
 * Tarjeta de una fuente de datos en la Etapa 1 (Archivos). Muestra nombre, si es necesaria
 * para BD o para el reporte, estatus de la carga (sin cargar, cargado sin procesar,
 * procesado, con error) y notas del procesamiento; permite elegir o arrastrar un archivo
 * sobre toda la tarjeta, subirlo, descargar el original (GET /historico-general/{upload}/descargar)
 * y eliminarlo. Formatos: PDF para gastos_lendus; PDF/Excel para imss/rotacion; Excel para el resto.
 * Emits: `upload` ({ sourceId, file }) y `delete` (id de la carga); el padre hace la petición.
 */
import {
    CircleAlert,
    CircleHelp,
    Download,
    FileSpreadsheet,
    FileText,
    Trash2,
    UploadCloud,
    X,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { appSwal as Swal } from '@/components/feedback/ConfirmDialog';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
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
/** Hay un archivo arrastrándose sobre la tarjeta (muestra la capa «Suelta aquí»). */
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
/** Código para StatusBadge según la carga vigente. */
const badgeStatus = computed(() => {
    if (props.upload?.status === 'failed') {
        return 'failed';
    }

    if (props.upload?.status === 'processed') {
        return 'processed';
    }

    return props.upload ? 'queued' : 'pending';
});
/** Color del ícono de la fuente según su estado (se reconoce de un vistazo). */
const tileClass = computed(
    () =>
        (
            ({
                failed: 'bg-danger-soft text-danger',
                processed: 'bg-success-soft text-success',
                queued: 'bg-info-soft text-info',
            }) as Record<string, string>
        )[badgeStatus.value] ?? 'bg-muted text-muted-foreground',
);
/** Extensión del archivo vigente en mayúsculas («XLSX», «PDF»). */
const fileExt = computed(() => {
    const name = String(props.upload?.original_name ?? '');

    return name.includes('.')
        ? name.split('.').pop()!.toUpperCase().slice(0, 4)
        : null;
});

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

/** Muestra la capa «Suelta aquí» (ignorado si la tarjeta está deshabilitada). */
const onDragOver = () => {
    if (!props.disabled) {
        dragActive.value = true;
    }
};

/**
 * Maneja el soltado de un archivo en la tarjeta (ignorado si está deshabilitada).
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
 * Quita la capa solo cuando el puntero sale de la tarjeta (no al pasar sobre sus
 * elementos internos, que también disparan `dragleave`).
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
        class="relative flex flex-col rounded-xl border bg-card"
        :class="
            upload?.status === 'failed'
                ? 'border-danger-border'
                : upload
                  ? 'border-border'
                  : 'border-dashed border-input'
        "
        @dragenter.prevent="onDragOver"
        @dragover.prevent="onDragOver"
        @dragleave.prevent="onDragLeave"
        @drop.prevent="onDrop"
    >
        <!-- Encabezado: ícono (color = estado), fuente, uso y estatus -->
        <div class="flex items-start gap-3 px-4 pt-4 pb-3">
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-lg"
                :class="tileClass"
                :title="isPdf ? 'Archivo PDF' : 'Archivo Excel'"
                aria-hidden="true"
            >
                <FileText v-if="isPdf" class="size-5" />
                <FileSpreadsheet v-else class="size-5" />
            </span>
            <div class="min-w-0 flex-1">
                <div class="flex items-start justify-between gap-2">
                    <h3
                        class="min-w-0 text-sm leading-snug font-semibold text-foreground"
                    >
                        {{ source.name }}
                    </h3>
                    <StatusBadge
                        class="shrink-0"
                        :status="badgeStatus"
                        :label="statusLabel"
                    />
                </div>
                <div class="mt-1.5 flex flex-wrap items-center gap-1">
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
                    <Popover v-if="source.description">
                        <PopoverTrigger as-child>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                class="size-6 text-muted-foreground hover:text-foreground"
                                :aria-label="`Qué es ${source.name}`"
                            >
                                <CircleHelp
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                            </Button>
                        </PopoverTrigger>
                        <PopoverContent
                            align="start"
                            class="w-72 max-w-[calc(100vw-2rem)] p-3 text-[13px] leading-relaxed text-muted-foreground"
                        >
                            {{ source.description }}
                            <span class="mt-1.5 block text-xs"
                                >Formatos: {{ acceptText }}</span
                            >
                        </PopoverContent>
                    </Popover>
                </div>
            </div>
        </div>

        <!-- Archivo actual -->
        <div v-if="upload" class="px-4 pb-3">
            <div
                class="flex items-center gap-2.5 rounded-lg bg-muted px-3 py-2.5"
            >
                <span
                    v-if="fileExt"
                    class="shrink-0 rounded-sm border border-border bg-card px-1.5 py-0.5 text-[10px] font-semibold text-muted-foreground"
                    >{{ fileExt }}</span
                >
                <div class="min-w-0 flex-1">
                    <p
                        class="truncate text-[13px] font-medium text-foreground"
                        :title="upload.original_name"
                    >
                        {{ upload.original_name }}
                    </p>
                    <p
                        class="truncate text-xs text-muted-foreground tabular-nums"
                    >
                        {{ upload.uploaded_at ?? '—'
                        }}<span v-if="formatFileSize(upload.file_size)">
                            · {{ formatFileSize(upload.file_size) }}</span
                        ><span
                            v-if="upload.covered_period_labels?.length"
                            :title="`Cobertura: ${upload.covered_period_labels.join(', ')}`"
                        >
                            · {{ upload.covered_period_labels.length }}
                            {{
                                upload.covered_period_labels.length === 1
                                    ? 'semana'
                                    : 'semanas'
                            }}</span
                        >
                    </p>
                </div>
            </div>

            <div
                v-if="upload.notes && upload.status === 'failed'"
                class="app-banner app-banner-danger mt-2 px-3 py-2 text-xs"
                role="alert"
            >
                <CircleAlert aria-hidden="true" />
                <div class="min-w-0">
                    <p class="font-medium text-danger">Por qué falló</p>
                    <p class="mt-0.5">{{ upload.notes }}</p>
                    <p class="mt-1 text-muted-foreground">
                        Corrige el archivo y vuelve a subirlo.
                    </p>
                </div>
            </div>
            <p
                v-else-if="upload.notes"
                class="mt-2 line-clamp-2 px-1 text-xs leading-relaxed text-muted-foreground"
                :title="upload.notes"
            >
                {{ upload.notes }}
            </p>
        </div>

        <!-- Sin archivo: zona para elegir o arrastrar -->
        <div v-else class="px-4 pb-4">
            <button
                type="button"
                class="flex w-full flex-col items-center gap-1 rounded-lg bg-muted px-4 py-5 text-center transition-colors duration-150 outline-none hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60"
                :disabled="disabled"
                @click="inputRef?.click()"
            >
                <UploadCloud
                    class="size-6 text-muted-foreground"
                    aria-hidden="true"
                />
                <span class="mt-1 text-[13px] font-medium text-foreground">
                    {{
                        isPdf
                            ? 'Arrastra el PDF o haz clic'
                            : isMultiFormat
                              ? 'Arrastra el PDF o Excel o haz clic'
                              : 'Arrastra el Excel o haz clic'
                    }}
                </span>
                <span class="text-xs text-muted-foreground">{{
                    acceptText
                }}</span>
            </button>
        </div>
        <input
            ref="inputRef"
            type="file"
            class="hidden"
            :accept="acceptAttr"
            :aria-label="`Seleccionar archivo para ${source.name}`"
            @change="
                assignFile(
                    ($event.target as HTMLInputElement).files?.[0] ?? null,
                )
            "
        />

        <p v-if="disabled && !file" class="app-help px-4 pb-3">
            No disponible: hay una carga en curso o el periodo no recibe
            archivos.
        </p>

        <!-- Archivo elegido, listo para subir -->
        <Transition name="picked">
            <div
                v-if="file"
                class="mx-4 mb-3 flex items-center gap-2 rounded-md border border-primary/30 bg-selected py-1.5 pr-1.5 pl-2.5"
            >
                <UploadCloud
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
        </Transition>

        <!-- Acciones: subir/reemplazar, descargar original, eliminar -->
        <div
            v-if="file || upload"
            class="mt-auto flex flex-wrap items-center gap-1.5 border-t border-border px-3 py-2"
        >
            <Button
                v-if="file"
                type="button"
                size="sm"
                :disabled="disabled"
                @click="doUpload"
            >
                <UploadCloud aria-hidden="true" />
                {{ upload ? 'Reemplazar archivo' : 'Subir archivo' }}
            </Button>
            <Button
                v-else
                type="button"
                variant="outline"
                size="sm"
                :disabled="disabled"
                :title="`Elige otro archivo (${acceptText}) o arrástralo sobre la tarjeta`"
                @click="inputRef?.click()"
            >
                <UploadCloud aria-hidden="true" />
                Reemplazar
            </Button>
            <Button
                v-if="upload?.can_download"
                as="a"
                :href="`/historico-general/${upload.id}/descargar`"
                target="_blank"
                rel="noopener"
                variant="ghost"
                size="sm"
                title="Descargar el archivo original"
            >
                <Download aria-hidden="true" /> Original
            </Button>
            <Button
                v-if="upload"
                type="button"
                variant="ghost"
                size="icon-sm"
                class="ml-auto text-danger hover:bg-danger-soft hover:text-danger"
                :aria-label="`Eliminar el archivo de ${source.name}`"
                :title="`Eliminar el archivo de ${source.name}`"
                @click="emit('delete', upload.id)"
            >
                <Trash2 aria-hidden="true" />
            </Button>
        </div>

        <!-- Capa al arrastrar: toda la tarjeta recibe el archivo -->
        <Transition name="drop">
            <div
                v-if="dragActive"
                class="pointer-events-none absolute inset-0 z-10 flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-primary bg-card/95"
                aria-hidden="true"
            >
                <span
                    class="drop-icon flex size-11 items-center justify-center rounded-full bg-primary text-primary-foreground"
                >
                    <UploadCloud class="size-5" />
                </span>
                <p class="text-sm font-medium text-foreground">
                    {{
                        upload
                            ? 'Suelta para reemplazar'
                            : 'Suelta el archivo aquí'
                    }}
                </p>
                <p class="text-xs text-muted-foreground">{{ acceptText }}</p>
            </div>
        </Transition>
    </article>
</template>

<style scoped>
/* Capa de arrastre: aparece desde 0.98 con opacidad; sale más rápido. */
.drop-enter-active {
    transition:
        opacity var(--duration-fast) var(--ease-out),
        transform var(--duration-fast) var(--ease-out);
}
.drop-leave-active {
    transition: opacity 100ms var(--ease-out);
}
.drop-enter-from {
    opacity: 0;
    transform: scale(0.98);
}
.drop-leave-to {
    opacity: 0;
}
/* El ícono «sube» al entrar la capa (una vez, no en bucle). */
.drop-enter-active .drop-icon {
    animation: drop-icon-in var(--duration-slow) var(--ease-out) backwards;
}
@keyframes drop-icon-in {
    from {
        transform: translateY(6px) scale(0.96);
        opacity: 0;
    }
}
/* Archivo elegido: entra con fade + 4 px. */
.picked-enter-active {
    transition:
        opacity var(--duration-base) var(--ease-out),
        transform var(--duration-base) var(--ease-out);
}
.picked-leave-active {
    transition: opacity 100ms var(--ease-out);
}
.picked-enter-from {
    opacity: 0;
    transform: translateY(-4px);
}
.picked-leave-to {
    opacity: 0;
}
</style>
