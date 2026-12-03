<script setup lang="ts">
/**
 * PayrollVariantPart — sub-tarjeta de UNA ranura del NOI de corporativo
 * («NOI fiscal» o «NOI»). Las dos ranuras se suman.
 *
 * La usa PayrollUploadCard (una instancia por ranura). Muestra el archivo
 * vigente (colaboradores y percepciones), sus avisos, la zona para arrastrar o
 * elegir el Excel (con confirmación si sustituye) y el botón para quitarlo.
 * Sustituir o quitar una ranura nunca toca la otra.
 *
 * Props:
 * - part: 1 = «NOI fiscal», 2 = «NOI» (arma el id del input).
 * - label: nombre visible de la ranura.
 * - upload: archivo vigente de la ranura (null si falta).
 * - canUpload: el usuario puede subir archivos.
 * - uploading: esta ranura se está cargando o quitando.
 * - busy: la otra ranura está trabajando (deshabilita ésta).
 * - uploadRules: extensiones/accept permitidos.
 * - lockReason: motivo por el que no se puede cargar (oculta la zona).
 *
 * Emits:
 * - upload(file): archivo elegido (y confirmado si sustituye).
 * - remove(): el usuario confirmó quitar el archivo de la ranura.
 */
import { Loader2, Lock, Trash2, UploadCloud } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { swal } from '@/composables/estado-resultados/erSwal';
import { escapeHtml, mxn } from './types';
import type { CorporatePayrollUpload, UploadRules } from './types';

const props = defineProps<{
    part: 1 | 2;
    label: string;
    upload: CorporatePayrollUpload | null;
    canUpload: boolean;
    uploading: boolean;
    busy?: boolean;
    uploadRules?: UploadRules | null;
    lockReason?: string | null;
}>();

const emit = defineEmits<{ upload: [file: File]; remove: [] }>();

/** Hay un archivo arrastrándose encima de la zona. */
const dragging = ref(false);
/** Input oculto (se limpia tras cada elección). */
const input = ref<HTMLInputElement | null>(null);
/** Id del input: la ranura 1 conserva el id histórico (la checklist lo abre). */
const inputId = computed(() =>
    props.part === 1
        ? 'er-slot-input-noi_corporativo'
        : 'er-slot-input-noi_corporativo-2',
);
/** Zona deshabilitada mientras ésta u otra ranura trabaja. */
const disabled = computed(() => props.uploading || !!props.busy);

/**
 * Toma el primer archivo; si la ranura ya tiene uno, pide confirmar la
 * sustitución (sólo de esta ranura) y emite `upload`.
 * @param files lista de archivos del input o del arrastre.
 */
async function pick(files: FileList | null | undefined): Promise<void> {
    const file = files?.[0];

    if (input.value) {
        input.value.value = '';
    }

    if (!file) {
        return;
    }

    const current = props.upload;

    if (current) {
        const r = await swal.fire({
            icon: 'warning',
            title: `¿Sustituir el ${props.label}?`,
            html: `<p>Vas a sustituir <b>«${escapeHtml(current.name)}»</b> (${current.employees} colaborador(es)) por <b>«${escapeHtml(file.name)}»</b> en «${escapeHtml(props.label)}».</p><p style="margin-top:8px">Sólo cambia este archivo; el otro archivo del NOI de corporativo se sigue sumando igual. El anterior queda en el historial.</p>`,
            showCancelButton: true,
            confirmButtonText: 'Sí, sustituir',
            cancelButtonText: 'Conservar el actual',
            focusCancel: true,
        });

        if (!r.isConfirmed) {
            return;
        }
    }

    emit('upload', file);
}

/**
 * Archivo soltado: sólo se procesa con permiso, sin bloqueo y sin otra operación en curso.
 * @param e evento de soltar.
 */
function onDrop(e: DragEvent): void {
    dragging.value = false;

    if (props.canUpload && !props.lockReason && !disabled.value) {
        pick(e.dataTransfer?.files);
    }
}

/** Pide confirmación para quitar el archivo de esta ranura y emite `remove`. */
async function askRemove(): Promise<void> {
    const current = props.upload;

    if (!current || disabled.value) {
        return;
    }

    const r = await swal.fire({
        icon: 'warning',
        title: `¿Quitar el ${props.label}?`,
        html: `<p>Se quitará <b>«${escapeHtml(current.name)}»</b> (${current.employees} colaborador(es), ${mxn(current.total_percepciones)}).</p><p style="margin-top:8px">Sus percepciones dejan de sumarse a la nómina corporativa. El otro archivo se queda como está y éste queda en el historial.</p>`,
        showCancelButton: true,
        confirmButtonText: 'Sí, quitar',
        cancelButtonText: 'Conservarlo',
        focusCancel: true,
    });

    if (r.isConfirmed) {
        emit('remove');
    }
}
</script>

<template>
    <div class="space-y-2 rounded-lg border border-border p-3">
        <div class="flex items-center justify-between gap-2">
            <p class="text-xs font-semibold">{{ label }}</p>
            <span
                class="shrink-0 rounded-sm px-2 py-0.5 text-[10px] font-semibold"
                :class="
                    upload
                        ? 'bg-success-soft text-success'
                        : 'bg-muted text-muted-foreground dark:text-foreground'
                "
            >
                {{ upload ? 'Cargado' : 'Sin archivo' }}
            </span>
        </div>

        <div v-if="upload" class="space-y-2 text-xs">
            <p class="truncate font-medium" :title="upload.name">
                {{ upload.name }}
            </p>
            <div class="grid grid-cols-2 gap-2">
                <div class="rounded-lg bg-muted/50 p-2">
                    <p class="text-[11px] text-muted-foreground">
                        Colaboradores
                    </p>
                    <p class="font-semibold tabular-nums">
                        {{ upload.employees }}
                    </p>
                </div>
                <div class="rounded-lg bg-muted/50 p-2">
                    <p class="text-[11px] text-muted-foreground">
                        Percepciones
                    </p>
                    <p class="font-semibold tabular-nums">
                        {{ mxn(upload.total_percepciones) }}
                    </p>
                </div>
            </div>
            <ul
                v-if="upload.warnings.length"
                class="space-y-1 rounded-lg bg-muted/60 p-2 text-muted-foreground"
            >
                <li v-for="(w, i) in upload.warnings" :key="i">· {{ w }}</li>
            </ul>
            <p class="text-muted-foreground">
                {{ upload.uploaded_by ?? '—' }} · {{ upload.uploaded_at }}
            </p>
        </div>
        <p v-else class="text-xs text-muted-foreground">
            Sin archivo. Si el periodo tiene {{ label }}, súbelo: se suma al
            otro archivo.
        </p>

        <p
            v-if="canUpload && lockReason"
            class="flex items-start gap-2 rounded-lg bg-muted/50 p-2 text-xs text-muted-foreground"
        >
            <Lock class="mt-0.5 size-3.5 shrink-0" />
            No se pueden cargar archivos: {{ lockReason }}
        </p>
        <template v-else-if="canUpload">
            <label
                class="flex cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-input bg-card p-3 text-center text-xs transition-colors focus-within:ring-3 focus-within:ring-ring/50"
                :class="[
                    dragging
                        ? 'border-primary bg-selected'
                        : 'hover:border-foreground/20 hover:bg-hover',
                    busy && !uploading ? 'pointer-events-none opacity-60' : '',
                ]"
                @dragover.prevent="dragging = true"
                @dragleave.prevent="dragging = false"
                @drop.prevent="onDrop"
            >
                <Loader2
                    v-if="uploading"
                    class="size-5 animate-spin text-info"
                />
                <span class="font-semibold">{{
                    uploading
                        ? 'Trabajando con el archivo…'
                        : upload
                          ? 'Sustituir (te pediremos confirmar)'
                          : 'Arrastra el Excel aquí o elígelo'
                }}</span>
                <span
                    v-if="!uploading"
                    class="mt-1 inline-flex h-8 items-center gap-1.5 rounded-md bg-primary px-3 text-xs font-medium text-primary-foreground"
                    aria-hidden="true"
                >
                    <UploadCloud class="size-3.5" />
                    {{ upload ? 'Elegir archivo nuevo' : `Subir ${label}` }}
                </span>
                <span class="text-muted-foreground">{{
                    uploadRules
                        ? uploadRules.extensions.map((x) => '.' + x).join(' / ')
                        : '.xlsx / .xls / .xlsm'
                }}</span>
                <input
                    :id="inputId"
                    ref="input"
                    type="file"
                    class="sr-only"
                    :accept="uploadRules?.accept ?? '.xlsx,.xls,.xlsm'"
                    :disabled="disabled"
                    @change="pick(($event.target as HTMLInputElement).files)"
                />
            </label>
            <button
                v-if="upload"
                type="button"
                class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-danger-border px-3 py-1.5 text-xs font-semibold text-danger transition hover:bg-danger-soft disabled:opacity-60 dark:hover:bg-danger-soft"
                :disabled="disabled"
                @click="askRemove"
            >
                <Trash2 class="size-3.5" /> Quitar {{ label }}
            </button>
        </template>
    </div>
</template>
