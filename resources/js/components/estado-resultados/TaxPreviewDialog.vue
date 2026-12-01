<script setup lang="ts">
/**
 * TaxPreviewDialog — vista previa del archivo de impuestos antes de importarlo.
 *
 * La usa TaxesPanel. Muestra conteos (válidos, con error, ya cargados, repetidos, nuevos),
 * errores por renglón con su diferencia, totales por categoría, periodos del ER que recibe y
 * cada renglón con su clasificación automática. Si ya hay impuestos cargados, deja elegir
 * «Sustituir» (archivo completo) o «Agregar» (sólo lo nuevo), con el modo sugerido marcado.
 * Con errores no se puede importar (el archivo entra completo o no entra).
 *
 * Props: preview (vista previa), confirming (importando).
 * Emits: confirm(mode), close().
 */
import { AlertTriangle, FileSpreadsheet, Loader2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import ErModal from './ErModal.vue';
import { dmy } from './financialExpenses';
import { CATEGORY_TONE, FISCAL_LABEL, monthLabel } from './taxes';
import type { TaxPreview, TaxPreviewRow } from './taxes';
import { mxn } from './types';

const props = defineProps<{
    preview: TaxPreview | null;
    confirming: boolean;
}>();
const emit = defineEmits<{
    confirm: [mode: 'sustituir' | 'agregar'];
    close: [];
}>();

const open = computed(() => props.preview !== null);
/** Modo elegido (arranca en el sugerido). */
const mode = ref<'sustituir' | 'agregar'>('sustituir');
watch(
    () => props.preview?.token,
    () => {
        mode.value = props.preview?.suggested_mode ?? 'sustituir';
    },
    { immediate: true },
);

/** Chips de conteo (sólo los que aplican). */
const chips = computed(() => {
    const c = props.preview?.counts;

    if (!c) {
        return [];
    }

    return [
        { label: 'renglones', n: c.total, tone: 'bg-muted' },
        {
            label: 'con error',
            n: c.con_error,
            tone: 'bg-danger-soft text-danger',
        },
        { label: 'nuevos', n: c.nuevos, tone: 'bg-success-soft text-success' },
        { label: 'ya cargados', n: c.ya_cargados, tone: 'bg-muted' },
        {
            label: 'repetidos',
            n: c.repetidos_en_archivo,
            tone: 'bg-warning-soft text-warning',
        },
        {
            label: 'mismo impuesto y fecha con otro importe',
            n: c.conflictos,
            tone: 'bg-warning-soft text-warning',
        },
        {
            label: 'sin clasificar',
            n: c.pendientes,
            tone: 'bg-danger-soft text-danger',
        },
        {
            label: 'sin periodo del ER',
            n: c.sin_periodo,
            tone: 'bg-warning-soft text-warning',
        },
        {
            label: 'mes fiscal desconocido',
            n: c.fiscal_desconocido,
            tone: 'bg-muted',
        },
    ].filter((x, i) => i === 0 || x.n > 0);
});

const STATUS: Record<TaxPreviewRow['status'], [string, string]> = {
    nuevo: ['Nuevo', 'text-success'],
    error: ['Error', 'text-danger'],
    repetido_en_archivo: ['Repetido', 'text-warning'],
    ya_cargado: ['Ya cargado', 'text-muted-foreground'],
    conflicto: ['Otro importe', 'text-warning'],
};

const hasCurrent = computed(() => (props.preview?.current.rows ?? 0) > 0);
</script>

<template>
    <ErModal
        :open="open"
        title="Vista previa de impuestos"
        :description="
            preview
                ? `${preview.file.name} · hoja ${preview.file.sheet}, encabezados en la fila ${preview.file.header_row}`
                : null
        "
        :icon="FileSpreadsheet"
        size="2xl"
        @update:open="(v) => !v && emit('close')"
    >
        <div v-if="preview" class="space-y-4 text-sm">
            <div class="flex flex-wrap gap-1.5">
                <span
                    v-for="c in chips"
                    :key="c.label"
                    class="rounded-md px-2 py-0.5 text-xs font-semibold tabular-nums"
                    :class="c.tone"
                    >{{ c.n }} {{ c.label }}</span
                >
            </div>

            <div
                v-if="preview.idempotent"
                class="rounded-lg border border-info-border bg-info-soft p-3 text-info"
            >
                Este archivo ya está cargado: importarlo otra vez no duplica
                nada.
            </div>
            <div
                v-else-if="preview.previously_uploaded"
                class="rounded-lg border border-warning-border bg-warning-soft p-3 text-warning"
            >
                Este archivo se cargó antes ({{
                    preview.previously_uploaded.at
                }}) y luego se sustituyó.
            </div>

            <div
                v-if="!preview.valid"
                class="space-y-2 rounded-lg border border-danger-border bg-danger-soft p-3 text-danger"
            >
                <p class="flex items-center gap-2 font-semibold">
                    <AlertTriangle class="size-4" /> No se puede importar:
                    corrige estos renglones y vuelve a subir el archivo
                    completo.
                </p>
                <ul class="max-h-40 space-y-1 overflow-auto text-xs">
                    <li v-for="(e, i) in preview.errors" :key="i">
                        <b>Fila {{ e.row ?? '—' }}</b>
                        <span v-if="e.column"> · {{ e.column }}</span
                        >:
                        {{ e.message }}
                    </li>
                </ul>
            </div>
            <ul
                v-if="preview.warnings.length"
                class="space-y-1 text-xs text-muted-foreground"
            >
                <li v-for="(w, i) in preview.warnings" :key="i">• {{ w }}</li>
            </ul>

            <div class="grid gap-3 lg:grid-cols-[1fr_auto]">
                <table class="w-full text-xs">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-1 font-medium">Categoría</th>
                            <th class="py-1 text-right font-medium">Pagos</th>
                            <th class="py-1 text-right font-medium">
                                Impuesto
                            </th>
                            <th class="py-1 text-right font-medium">
                                Act. + rec.
                            </th>
                            <th class="py-1 text-right font-medium">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="c in preview.by_category"
                            :key="c.key"
                            class="border-t"
                        >
                            <td class="py-1">
                                <span
                                    class="rounded px-1.5 py-px font-semibold"
                                    :class="CATEGORY_TONE[c.key]"
                                    >{{ c.label }}</span
                                >
                            </td>
                            <td class="py-1 text-right tabular-nums">
                                {{ c.count }}
                            </td>
                            <td class="py-1 text-right tabular-nums">
                                {{ mxn(c.principal) }}
                            </td>
                            <td class="py-1 text-right tabular-nums">
                                {{
                                    mxn(Number(c.update) + Number(c.surcharge))
                                }}
                            </td>
                            <td
                                class="py-1 text-right font-semibold tabular-nums"
                            >
                                {{ mxn(c.total) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div class="space-y-1 text-xs lg:w-56">
                    <p class="font-semibold text-muted-foreground">
                        Periodo del ER (por fecha de pago)
                    </p>
                    <p
                        v-for="p in preview.periods"
                        :key="p.id"
                        class="flex justify-between gap-2"
                    >
                        <span class="truncate">{{ p.label }}</span>
                        <span class="tabular-nums"
                            >{{ p.count }} · {{ mxn(p.total) }}</span
                        >
                    </p>
                    <p
                        v-if="!preview.periods.length"
                        class="text-muted-foreground"
                    >
                        Ninguno
                    </p>
                </div>
            </div>

            <div class="max-h-72 overflow-auto rounded-lg border">
                <table class="w-full text-xs">
                    <thead
                        class="sticky top-0 bg-muted text-left text-muted-foreground"
                    >
                        <tr>
                            <th class="px-2 py-1.5 font-medium">Fila</th>
                            <th class="px-2 py-1.5 font-medium">Impuesto</th>
                            <th class="px-2 py-1.5 font-medium">Pago</th>
                            <th class="px-2 py-1.5 font-medium">Mes fiscal</th>
                            <th class="px-2 py-1.5 text-right font-medium">
                                Total
                            </th>
                            <th class="px-2 py-1.5 font-medium">Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in preview.rows"
                            :key="r.source_row"
                            class="border-t"
                            :class="
                                r.in_this_period ? '' : 'text-muted-foreground'
                            "
                        >
                            <td class="px-2 py-1 tabular-nums">
                                {{ r.source_row }}
                            </td>
                            <td class="px-2 py-1">
                                <span
                                    class="block max-w-xs truncate"
                                    :title="r.concept"
                                    >{{ r.concept }}</span
                                >
                                <span
                                    class="rounded px-1 text-[10px] font-semibold"
                                    :class="CATEGORY_TONE[r.category]"
                                    >{{ r.category_label }}</span
                                >
                            </td>
                            <td class="px-2 py-1 whitespace-nowrap">
                                {{ dmy(r.payment_date) }}
                            </td>
                            <td class="px-2 py-1 whitespace-nowrap">
                                {{ monthLabel(r.fiscal_period) }}
                                <span
                                    class="text-[10px] text-muted-foreground"
                                    >{{ FISCAL_LABEL[r.fiscal_status] }}</span
                                >
                            </td>
                            <td class="px-2 py-1 text-right tabular-nums">
                                {{ mxn(r.total) }}
                                <span
                                    v-if="!r.valid && r.difference"
                                    class="block text-[10px] text-danger"
                                    >dif. {{ mxn(r.difference) }}</span
                                >
                            </td>
                            <td
                                class="px-2 py-1 font-semibold"
                                :class="STATUS[r.status][1]"
                            >
                                {{ STATUS[r.status][0] }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <fieldset
                v-if="hasCurrent && preview.valid && !preview.idempotent"
                class="grid gap-2 sm:grid-cols-2"
            >
                <legend
                    class="mb-1 text-xs font-semibold text-muted-foreground"
                >
                    Ya hay {{ preview.current.rows }} pago(s) cargados
                </legend>
                <label
                    v-for="m in ['sustituir', 'agregar'] as const"
                    :key="m"
                    class="flex cursor-pointer gap-2 rounded-lg border p-3 transition-colors"
                    :class="
                        mode === m
                            ? 'border-primary bg-primary/5'
                            : 'hover:bg-hover'
                    "
                >
                    <input
                        v-model="mode"
                        type="radio"
                        :value="m"
                        class="mt-0.5 accent-primary"
                    />
                    <span>
                        <span class="font-semibold">{{
                            m === 'sustituir' ? 'Sustituir' : 'Agregar'
                        }}</span>
                        <span
                            v-if="preview.suggested_mode === m"
                            class="ml-1 rounded bg-primary/10 px-1.5 text-[10px] font-semibold text-primary"
                            >Sugerido</span
                        >
                        <span class="block text-xs text-muted-foreground">
                            {{
                                m === 'sustituir'
                                    ? `Archivo completo: reemplaza lo cargado (queda en el historial)${preview.current.missing_in_file ? `; ${preview.current.missing_in_file} pago(s) cargados no vienen en este archivo` : ''}.`
                                    : 'Archivo parcial: sólo suma los pagos nuevos; lo ya cargado no se repite.'
                            }}
                        </span>
                    </span>
                </label>
            </fieldset>
        </div>

        <template #footer>
            <div class="flex w-full flex-wrap items-center justify-end gap-2">
                <span class="mr-auto text-xs text-muted-foreground"
                    >Tolerancia por renglón: {{ mxn(preview?.tolerance) }}</span
                >
                <Button
                    variant="outline"
                    :disabled="confirming"
                    @click="emit('close')"
                    >Cancelar</Button
                >
                <Button
                    :disabled="!preview?.valid || confirming"
                    @click="emit('confirm', mode)"
                >
                    <Loader2 v-if="confirming" class="size-4 animate-spin" />
                    {{ preview?.idempotent ? 'Entendido' : 'Importar' }}
                </Button>
            </div>
        </template>
    </ErModal>
</template>
