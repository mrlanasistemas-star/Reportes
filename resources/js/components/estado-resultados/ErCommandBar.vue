<script setup lang="ts">
/**
 * ErCommandBar — barra de comandos superior del Estado de Resultados.
 *
 * Se usa en pages/EstadoResultados/Index. Reúne el selector de periodo
 * (ErPeriodPicker), el de alcance (ErScopePicker), la píldora de estado del
 * reporte, la hora de cálculo con la huella de datos y los botones
 * "Procesar conciliación", Excel y PDF según permisos, y el enlace
 * «¿Cómo se calcula?» a la guía (Pages/EstadoResultados/Guia).
 *
 * Props:
 * - periods: periodos disponibles (id, código, etiqueta y fechas opcionales).
 * - scopes: alcances disponibles (clave y etiqueta).
 * - dataset: datos del reporte cargado (null mientras no hay).
 * - loading: se están recalculando las cifras.
 * - processing: se está procesando la conciliación.
 * - can: permisos del usuario (procesar, exportar...).
 * - complete / blockers: si el reporte está completo y qué falta (para la píldora).
 * - lockReason: motivo por el que no se puede procesar (bloquea el botón).
 * - snapshot: versión congelada (aprobada o sustituida); oculta "Procesar".
 *
 * v-model:
 * - periodId: id del periodo seleccionado.
 * - scope: clave del alcance seleccionado.
 *
 * Emits:
 * - process: pedir el procesamiento de la conciliación.
 * - export: exportar en 'excel' o 'pdf'.
 */
import { Link } from '@inertiajs/vue3';
import {
    BookOpenCheck,
    Clock3,
    FileSpreadsheet,
    FileText,
    Loader2,
    Lock,
    RefreshCw,
} from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import ErPeriodPicker from './ErPeriodPicker.vue';
import type { PeriodStatus } from './ErPeriodPicker.vue';
import ErScopePicker from './ErScopePicker.vue';
import ReportStatusPill from './ReportStatusPill.vue';
import type { Dataset, Permissions } from './types';

const props = defineProps<{
    periods: Array<{
        id: number;
        code: string;
        label: string;
        start?: string;
        end?: string;
    }>;
    scopes: Array<{ key: string; label: string }>;
    dataset: Dataset | null;
    loading: boolean;
    processing: boolean;
    can: Permissions;
    complete: boolean;
    blockers: string[];
    lockReason?: string | null;
    /** Versión aprobada o sustituida (congelada): no se procesa. */
    snapshot?: boolean;
}>();

const periodId = defineModel<number>('periodId', { required: true });
const scope = defineModel<string>('scope', { required: true });

defineEmits<{ process: []; export: [kind: 'excel' | 'pdf'] }>();

/** Estados de cuenta cargados: sin ninguno no hay nada que conciliar. */
const accounts = computed(() => {
    const list = props.dataset?.sources.cuentas ?? [];

    return {
        loaded: list.filter((c) => !!c.upload).length,
        total: list.length,
    };
});
/** Motivo por el que no se puede procesar (null = se puede). */
const processBlock = computed<string | null>(() => {
    if (props.lockReason) {
        return props.lockReason;
    }

    if (props.dataset && accounts.value.total && !accounts.value.loaded) {
        return `Primero carga los estados de cuenta (0 de ${accounts.value.total}) en la pestaña Fuentes.`;
    }

    return null;
});

/**
 * Estado de cada periodo ya consultado en esta pestaña (sale del dataset que llega; no se
 * pide nada extra al servidor). Solo se toma de la versión vigente, no de una consultada.
 */
const statuses = reactive<Record<number, PeriodStatus>>({});
// Guarda el estado del periodo cada vez que llega un dataset de la versión vigente.
watch(
    () => props.dataset?.meta,
    (m) => {
        const r = m?.report;

        if (m && r && r.current !== false) {
            statuses[m.period.id] = {
                status: r.status,
                label: r.status_label,
                preliminary: !!r.preliminary,
            };
        }
    },
    { immediate: true },
);
</script>

<template>
    <AppToolbar label="Periodo, alcance y acciones del reporte">
        <div
            class="flex w-full max-w-full flex-col gap-2 sm:w-auto sm:flex-[1_1_32rem] sm:flex-row"
        >
            <!-- Selectores de periodo y alcance -->
            <ErPeriodPicker
                v-model="periodId"
                class="min-w-0 sm:min-w-[17rem] sm:flex-[1.15]"
                :periods="periods"
                :statuses="statuses"
                :loading="loading"
            />
            <ErScopePicker
                v-model="scope"
                class="min-w-0 sm:min-w-[15rem] sm:flex-1"
                :scopes="scopes"
                :loading="loading"
            />
        </div>

        <div class="flex min-w-0 flex-[1_1_auto] flex-wrap items-center gap-2">
            <!-- Estado del reporte, hora de cálculo e indicador de recálculo -->
            <ReportStatusPill
                v-if="dataset"
                :report="dataset.meta.report ?? null"
                :complete="complete"
                :blockers="blockers"
            />
            <Tooltip v-if="dataset">
                <TooltipTrigger as-child>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="h-8 gap-1 px-2 text-xs font-normal text-muted-foreground"
                        aria-label="Cuándo se calcularon estas cifras"
                    >
                        <Clock3 class="size-3.5" />
                        <span class="hidden tabular-nums sm:inline"
                            >Calculado {{ dataset.meta.generated_at }}</span
                        >
                    </Button>
                </TooltipTrigger>
                <TooltipContent class="max-w-xs">
                    <p>
                        Calculado el {{ dataset.meta.generated_at }}. La web, el
                        Excel y el PDF salen de los mismos datos.
                    </p>
                    <p class="mt-1 opacity-75">
                        Huella de datos:
                        <span class="tabular-nums">{{
                            dataset.meta.dataset_hash.slice(0, 12)
                        }}</span>
                    </p>
                </TooltipContent>
            </Tooltip>
            <Loader2
                v-if="loading"
                class="size-4 animate-spin text-muted-foreground"
                aria-label="Recalculando"
            />
        </div>

        <!-- Acciones: procesar conciliación y exportar -->
        <div
            class="flex w-full flex-wrap items-center gap-2 lg:ml-auto lg:w-auto"
        >
            <Button
                variant="ghost"
                size="sm"
                class="text-muted-foreground"
                as-child
            >
                <Link href="/estado-resultados/como-se-calcula">
                    <BookOpenCheck /> ¿Cómo se calcula?
                </Link>
            </Button>
            <span
                v-if="can.procesar && !snapshot"
                class="inline-flex"
                :title="processBlock ?? undefined"
            >
                <Button
                    :variant="processBlock ? 'outline' : 'default'"
                    :disabled="
                        processing || loading || !dataset || !!processBlock
                    "
                    @click="$emit('process')"
                >
                    <Loader2 v-if="processing" class="animate-spin" />
                    <Lock v-else-if="processBlock" />
                    <RefreshCw v-else />
                    Procesar conciliación
                </Button>
            </span>
            <template v-if="can.exportar">
                <Button
                    variant="outline"
                    :disabled="!dataset || loading"
                    @click="$emit('export', 'excel')"
                >
                    <FileSpreadsheet /> Excel
                </Button>
                <Button
                    variant="outline"
                    :disabled="!dataset || loading"
                    @click="$emit('export', 'pdf')"
                >
                    <FileText /> PDF
                </Button>
            </template>
        </div>
    </AppToolbar>
</template>
