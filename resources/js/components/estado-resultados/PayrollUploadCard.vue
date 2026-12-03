<script setup lang="ts">
/**
 * PayrollUploadCard — tarjeta de carga del «NOI de corporativo».
 *
 * Se usa en SourcesPanel. Desde el 02-dic-2026 tiene DOS sub-tarjetas
 * independientes, «NOI fiscal» y «NOI», que se SUMAN por colaborador:
 * cada una con su archivo vigente, sustitución y botón para quitarlo. Arriba
 * muestra «Total nómina corporativa = fiscal + NOI», lo que suma a nómina
 * corporativa y los colaboradores que ya estaban en el NOI de sucursales;
 * abajo la regla anti-duplicado y el historial de cargas.
 *
 * Props:
 * - source: estado de la fuente NOI de corporativo.
 * - canUpload: el usuario puede subir archivos.
 * - uploadingPart: ranura en curso (1 = NOI fiscal, 2 = NOI) o null.
 * - uploadRules: extensiones/accept permitidos (si no, .xlsx/.xls/.xlsm).
 * - lockReason: motivo por el que no se puede cargar (oculta la zona de carga).
 *
 * Emits:
 * - upload(slot, file, part): slot 'noi_corporativo'; part 1 = NOI fiscal, 2 = NOI.
 * - remove(slot, part): quitar el archivo de una ranura.
 */
import {
    AlertTriangle,
    ChevronDown,
    History,
    Info,
    Users,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import PayrollVariantPart from './PayrollVariantPart.vue';
import StatusBadge from './StatusBadge.vue';
import { mxn } from './types';
import type {
    CorporatePayrollSource,
    CorporatePayrollUpload,
    UploadRules,
} from './types';

/**
 * NOI de corporativo: fuente PROPIA del Estado de Resultados (no se sube en Carga de
 * archivos). Mismo formato que el NOI de sucursales; sólo inserta este archivo.
 */
const props = defineProps<{
    source: CorporatePayrollSource;
    canUpload: boolean;
    uploadingPart: number | null;
    uploadRules?: UploadRules | null;
    lockReason?: string | null;
}>();

const emit = defineEmits<{
    upload: [slot: string, file: File, part: number];
    remove: [slot: string, part: number];
}>();

/** Historial de cargas desplegado. */
const showHistory = ref(false);
/** Explicación «cómo se evita contarla dos veces» desplegada. */
const showRule = ref(false);

/** Archivo vigente de cada ranura (cargas anteriores a 2 ranuras cuentan como «NOI»). */
const slots = computed<{
    fiscal: CorporatePayrollUpload | null;
    noi: CorporatePayrollUpload | null;
}>(() => ({
    fiscal: props.source.uploads?.fiscal ?? null,
    noi: props.source.uploads
        ? props.source.uploads.noi
        : (props.source.upload ?? null),
}));

/** Las dos ranuras en orden: 1 = NOI fiscal, 2 = NOI. */
const parts = computed(() => [
    { part: 1 as const, label: 'NOI fiscal', upload: slots.value.fiscal },
    { part: 2 as const, label: 'NOI', upload: slots.value.noi },
]);

/** Hay al menos un archivo vigente. */
const hasAny = computed(() => !!(slots.value.fiscal || slots.value.noi));

/** Total de percepciones = NOI fiscal + NOI. */
const total = computed(
    () =>
        props.source.total_percepciones ??
        (
            Number(slots.value.fiscal?.total_percepciones ?? 0) +
            Number(slots.value.noi?.total_percepciones ?? 0)
        ).toFixed(2),
);

/** Nombre de la ranura que falta cuando sólo hay una (aviso no bloqueante). */
const missing = computed(() =>
    !hasAny.value
        ? null
        : !slots.value.fiscal
          ? 'NOI fiscal'
          : !slots.value.noi
            ? 'NOI'
            : null,
);
</script>

<template>
    <div
        id="er-slot-noi_corporativo"
        class="group relative flex scroll-mt-24 flex-col overflow-hidden rounded-xl border bg-card"
        :class="
            !hasAny ? 'border-warning-border ring-1 ring-warning-border' : ''
        "
    >
        <div class="flex flex-1 flex-col gap-3 p-4">
            <div class="flex items-start justify-between gap-2">
                <div class="flex min-w-0 items-center gap-2.5">
                    <div
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground"
                    >
                        <Users class="size-4.5" />
                    </div>
                    <div class="min-w-0">
                        <p class="text-sm font-semibold">NOI de corporativo</p>
                        <p class="text-xs text-muted-foreground">
                            Nómina del personal de Corporativo ·
                            {{
                                source.required ? 'obligatoria' : 'recomendada'
                            }}
                        </p>
                    </div>
                </div>
                <StatusBadge :status="source.status" />
            </div>

            <!-- Total = fiscal + NOI -->
            <div v-if="hasAny" class="space-y-2 text-xs">
                <div class="rounded-lg bg-muted/50 p-2.5">
                    <p class="text-[11px] text-muted-foreground">
                        Total nómina corporativa = NOI fiscal + NOI
                    </p>
                    <p class="text-sm font-semibold tabular-nums">
                        {{ mxn(total) }}
                    </p>
                    <p class="mt-0.5 text-[11px] text-muted-foreground">
                        {{ mxn(slots.fiscal?.total_percepciones ?? '0') }} +
                        {{ mxn(slots.noi?.total_percepciones ?? '0') }} · suma a
                        nómina corp. {{ mxn(source.recognized) }}
                    </p>
                </div>
                <p
                    v-if="missing"
                    class="flex items-start gap-1 text-muted-foreground"
                >
                    <Info class="mt-0.5 size-3.5 shrink-0" />
                    Falta el «{{ missing }}». No detiene nada, pero si el
                    periodo lo tiene, súbelo para que la nómina quede completa.
                </p>
                <p
                    v-if="source.overlap.count > 0"
                    class="flex items-start gap-1 text-warning"
                >
                    <AlertTriangle class="mt-0.5 size-3.5 shrink-0" />
                    {{ source.overlap.count }} colaborador(es) ({{
                        mxn(source.overlap.amount)
                    }}) ya están en el NOI de sucursales: no se suman otra vez.
                </p>
            </div>
            <p v-else class="text-xs text-muted-foreground">
                Sin estos archivos, la nómina corporativa sólo incluye lo que
                llega por ERP o bancos ({{ mxn(source.other_sources_amount) }}).
                Usa el mismo reporte de nómina del NOI que el de sucursales.
            </p>

            <!-- Dos ranuras independientes que se suman -->
            <div class="grid gap-2">
                <PayrollVariantPart
                    v-for="p in parts"
                    :key="p.part"
                    :part="p.part"
                    :label="p.label"
                    :upload="p.upload"
                    :can-upload="canUpload"
                    :uploading="uploadingPart === p.part"
                    :busy="uploadingPart !== null && uploadingPart !== p.part"
                    :upload-rules="uploadRules"
                    :lock-reason="lockReason"
                    @upload="
                        (file) =>
                            emit('upload', 'noi_corporativo', file, p.part)
                    "
                    @remove="emit('remove', 'noi_corporativo', p.part)"
                />
            </div>

            <!-- Regla para no duplicar con el NOI de sucursales -->
            <Collapsible v-model:open="showRule">
                <CollapsibleTrigger
                    class="flex items-center gap-1 text-xs font-medium text-muted-foreground hover:text-foreground"
                >
                    <Info class="size-3.5" /> Cómo se evita contarla dos veces
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ source.rule }}
                    </p>
                </CollapsibleContent>
            </Collapsible>

            <!-- Historial de cargas -->
            <Collapsible
                v-if="source.history.length"
                v-model:open="showHistory"
            >
                <CollapsibleTrigger
                    class="flex w-full items-center gap-1 text-xs font-medium text-muted-foreground hover:text-foreground"
                >
                    <History class="size-3.5" /> Historial de cargas ({{
                        source.history.length
                    }})
                    <ChevronDown
                        class="ml-auto size-3.5 transition"
                        :class="showHistory ? 'rotate-180' : ''"
                    />
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <ul class="mt-2 space-y-1 text-[11px]">
                        <li
                            v-for="h in source.history"
                            :key="h.id"
                            class="flex items-center justify-between gap-2 rounded-lg bg-muted/40 px-2 py-1"
                        >
                            <span class="truncate" :title="h.name"
                                >{{
                                    h.variant === 'fiscal'
                                        ? 'NOI fiscal'
                                        : 'NOI'
                                }}
                                · {{ h.name }} · {{ h.movements }} colab.</span
                            >
                            <span
                                class="shrink-0 font-semibold"
                                :class="
                                    h.status === 'reemplazado'
                                        ? 'text-muted-foreground line-through'
                                        : 'text-success'
                                "
                                >{{
                                    h.status === 'reemplazado'
                                        ? 'Sustituido'
                                        : 'Vigente'
                                }}</span
                            >
                        </li>
                    </ul>
                </CollapsibleContent>
            </Collapsible>
        </div>
    </div>
</template>
