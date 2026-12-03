<script setup lang="ts">
/**
 * SourcesPanel — pestaña «Fuentes» del Estado de Resultados.
 *
 * Se usa en pages/EstadoResultados/Index. Muestra, en orden: la lista de
 * verificación de fuentes (SourceChecklist), las tarjetas para subir aquí los
 * estados de cuenta por cuenta y el NOI de corporativo, las fuentes que se
 * cargan en Carga de archivos (Radiografía, ERP, Nómina) sólo como lectura y,
 * con permiso, el historial de intentos de carga.
 *
 * Props:
 * - sources: bloque `sources` del dataset.
 * - canUpload: el usuario puede subir archivos.
 * - uploadingSlot: clave de la cuenta/fuente que se está subiendo (null = ninguna).
 * - uploadingPart: archivo 1 o 2 de ese slot en proceso.
 * - uploadRules: reglas de tamaño/extensión para validar antes de subir.
 * - lockReason: motivo por el que la carga está bloqueada (p. ej. versión aprobada).
 * - attemptsUrl: URL de intentos de carga; sin ella no se muestra el historial.
 * - refreshKey: contador para refrescar el historial.
 * - periodId / periodLabel: periodo actual (para enlaces y textos).
 * - canProcess: el usuario puede lanzar el procesamiento.
 *
 * Emits:
 * - upload(slot, file, part?): subir un archivo a una cuenta o al NOI.
 * - removePart(slot, part): quitar el archivo 1 o 2 de una cuenta (o una ranura del NOI de corporativo: 1 = fiscal, 2 = NOI).
 * - tab(tab): cambiar a otra pestaña del módulo.
 * - process(): procesar las fuentes del periodo.
 */
import { Activity, Database, ExternalLink, Users } from 'lucide-vue-next';
import { computed, nextTick } from 'vue';
import AccountUploadCard from './AccountUploadCard.vue';
import PayrollUploadCard from './PayrollUploadCard.vue';
import SourceChecklist from './SourceChecklist.vue';
import { cargaUrl } from './sourceLinks';
import StatusBadge from './StatusBadge.vue';
import type { Dataset, SimpleSource, UploadRules } from './types';
import UploadAttemptsPanel from './UploadAttemptsPanel.vue';

const props = defineProps<{
    sources: Dataset['sources'];
    canUpload: boolean;
    uploadingSlot: string | null;
    /** Archivo (1 | 2) de `uploadingSlot` que se está cargando o quitando. */
    uploadingPart?: number | null;
    uploadRules?: UploadRules | null;
    lockReason?: string | null;
    /** URL de intentos de carga (sólo con permiso de cargar). */
    attemptsUrl?: string | null;
    refreshKey?: number;
    periodId?: number | null;
    periodLabel?: string | null;
    canProcess?: boolean;
}>();

const emit = defineEmits<{
    upload: [slot: string, file: File, part?: number];
    removePart: [slot: string, part: number];
    tab: [tab: string];
    process: [];
}>();

/** Fuentes que se cargan en Carga de archivos, con su icono y qué alimentan. */
const simple = computed<
    Array<{ src: SimpleSource; icon: typeof Database; feeds: string }>
>(() => [
    {
        src: props.sources.radiografia,
        icon: Activity,
        feeds: 'Ingresos y OPEX de sucursales (incluye su nómina)',
    },
    {
        src: props.sources.erp,
        icon: Database,
        feeds: 'Gastos corporativos; el banco se cruza contra él',
    },
    {
        src: props.sources.nomina,
        icon: Users,
        feeds: 'Nómina e IMSS por colaborador',
    },
]);

/** Frases técnicas del cálculo traducidas a lenguaje de negocio (sólo presentación). */
const PLAIN: Array<[RegExp, string]> = [
    [
        /el nivel 1 se calcula en vivo con las mismas reglas\.?/i,
        'los resultados de sucursales se calculan al momento con las mismas reglas de la Radiografía.',
    ],
    [
        /el nivel 1 usa sus mismas reglas\.?/i,
        'los resultados de sucursales usan sus mismas reglas.',
    ],
    [/\bnivel 1\b/gi, 'resultado de sucursales'],
];
/**
 * Aplica las sustituciones de PLAIN al texto de detalle de una fuente.
 * @param text texto técnico (nulo = cadena vacía).
 */
const plain = (text: string | null | undefined) =>
    PLAIN.reduce((t, [re, to]) => t.replace(re, to), text ?? '');

/** «Súbelo aquí»: lleva a la tarjeta y abre el selector de archivo. */
/**
 * @param slot clave de la cuenta (id `er-slot-<slot>`).
 * @param part archivo 1 o 2; con 2 se abre el input del segundo archivo.
 */
async function goUpload(slot: string, part?: number): Promise<void> {
    await nextTick();
    document
        .getElementById(`er-slot-${slot}`)
        ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    document
        .getElementById(
            part && part > 1
                ? `er-slot-input-${slot}-${part}`
                : `er-slot-input-${slot}`,
        )
        ?.click();
}
</script>

<template>
    <div class="space-y-4">
        <SourceChecklist
            v-if="sources.checklist"
            :checklist="sources.checklist"
            :period-id="periodId ?? null"
            :period-label="periodLabel"
            :can-upload="canUpload"
            :can-process="canProcess"
            :lock-reason="lockReason"
            @upload="goUpload"
            @tab="(t) => emit('tab', t)"
            @process="emit('process')"
        />

        <!-- Tarjetas de carga directa: cuentas bancarias y NOI de corporativo -->
        <section aria-labelledby="er-uploads-title" class="space-y-3">
            <div>
                <h3 id="er-uploads-title" class="text-base font-semibold">
                    Se suben aquí
                </h3>
                <p class="text-xs text-muted-foreground">
                    Estados de cuenta del banco y NOI de corporativo. Cada
                    archivo se agrega solo: no se vuelve a cargar ni a
                    recalcular lo que ya está. Cada cuenta lleva su archivo 1
                    (obligatorio) y, si el mes viene partido, un archivo 2
                    opcional.
                </p>
            </div>
            <div class="grid content-start gap-4 md:grid-cols-2 xl:grid-cols-3">
                <AccountUploadCard
                    v-for="acc in sources.cuentas"
                    :key="acc.key"
                    :account="acc"
                    :can-upload="canUpload"
                    :uploading-part="
                        uploadingSlot === acc.key ? (uploadingPart ?? 1) : null
                    "
                    :upload-rules="uploadRules"
                    :lock-reason="lockReason"
                    @upload="
                        (slot, file, part) => emit('upload', slot, file, part)
                    "
                    @remove="(slot, part) => emit('removePart', slot, part)"
                />
                <PayrollUploadCard
                    v-if="sources.noi_corporativo"
                    :source="sources.noi_corporativo"
                    :can-upload="canUpload"
                    :uploading-part="
                        uploadingSlot === 'noi_corporativo'
                            ? (uploadingPart ?? 1)
                            : null
                    "
                    :upload-rules="uploadRules"
                    :lock-reason="lockReason"
                    @upload="
                        (slot, file, part) => emit('upload', slot, file, part)
                    "
                    @remove="(slot, part) => emit('removePart', slot, part)"
                />
            </div>
        </section>

        <!-- Fuentes de sólo lectura que vienen de Carga de archivos -->
        <section class="rounded-xl border bg-card shadow-soft-xs">
            <header
                class="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-4"
            >
                <div>
                    <h3 class="text-base font-semibold">
                        Se cargan en Carga de archivos
                    </h3>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        El Estado de Resultados sólo las lee (no se suben otra
                        vez aquí). Si una falta, entra a Carga de archivos, sube
                        el archivo del mes y pulsa «Cargar registros».
                    </p>
                </div>
                <a
                    :href="cargaUrl(periodId)"
                    class="inline-flex items-center gap-1 text-xs font-semibold text-success hover:underline"
                >
                    Abrir Carga de archivos <ExternalLink class="size-3.5" />
                </a>
            </header>
            <ul class="grid divide-y md:grid-cols-3 md:divide-y-0">
                <li
                    v-for="s in simple"
                    :key="s.src.label"
                    class="flex items-start gap-3 px-5 py-4"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-foreground/80"
                    >
                        <component :is="s.icon" class="size-4.5" />
                    </span>
                    <span class="min-w-0 flex-1 space-y-1">
                        <span class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-semibold">{{
                                s.src.label
                            }}</span>
                            <StatusBadge :status="s.src.status" />
                        </span>
                        <span class="block text-xs text-muted-foreground">{{
                            plain(s.src.detail)
                        }}</span>
                        <span class="block text-[11px] text-muted-foreground/80"
                            >Alimenta: {{ s.feeds }}</span
                        >
                    </span>
                </li>
            </ul>
        </section>

        <!-- Historial de intentos de carga -->
        <UploadAttemptsPanel
            v-if="attemptsUrl"
            :url="attemptsUrl"
            :refresh-key="refreshKey ?? 0"
        />
    </div>
</template>
