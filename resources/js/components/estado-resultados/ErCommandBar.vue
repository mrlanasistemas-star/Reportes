<script setup lang="ts">
/**
 * ErCommandBar — barra de comandos superior del Estado de Resultados.
 *
 * Se usa en pages/EstadoResultados/Index. Reúne el selector de periodo
 * (ErPeriodPicker), el de alcance (ErScopePicker), la píldora de estado del
 * reporte y la hora de cálculo con la huella de datos. A la derecha deja UNA sola
 * acción principal según el momento del cierre («Procesar conciliación» cuando hace
 * falta procesar, «Aprobar versión N» cuando está listo, «Abrir nueva versión» en una
 * versión aprobada) y el menú «Más» con el resto: procesar de nuevo, historial de
 * versiones, exportar a Excel/PDF y la guía «¿Cómo se calcula?»
 * (Pages/EstadoResultados/Guia). Todo respeta los permisos `can`.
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
 * - needsProcess: la ruta de cierre pide procesar (sin procesar o desactualizada).
 * - approving / reopening: aprobación o reapertura en curso.
 *
 * v-model:
 * - periodId: id del periodo seleccionado.
 * - scope: clave del alcance seleccionado.
 *
 * Emits:
 * - process: pedir el procesamiento de la conciliación.
 * - export: exportar en 'excel' o 'pdf'.
 * - approve: aprobar la versión (sólo se ofrece si es aprobable).
 * - reopen: abrir una nueva versión sobre la aprobada.
 * - history: abrir el historial de versiones.
 */
import { Link } from '@inertiajs/vue3';
import {
    BadgeCheck,
    BookOpenCheck,
    Clock3,
    FileSpreadsheet,
    FileText,
    History,
    Loader2,
    LockOpen,
    MoreHorizontal,
    RefreshCw,
} from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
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
    /** La ruta de cierre pide procesar la conciliación. */
    needsProcess?: boolean;
    approving?: boolean;
    reopening?: boolean;
}>();

const periodId = defineModel<number>('periodId', { required: true });
const scope = defineModel<string>('scope', { required: true });

defineEmits<{
    process: [];
    export: [kind: 'excel' | 'pdf'];
    approve: [];
    reopen: [];
    history: [];
}>();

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

/** Metadatos de la versión mostrada (null si aún no hay reporte). */
const report = computed(() => props.dataset?.meta.report ?? null);

/**
 * Acción principal del momento (una sola a la vista):
 * - versión congelada vigente → «Abrir nueva versión» (quien puede aprobar);
 * - falta procesar y se puede → «Procesar conciliación»;
 * - todo listo → «Aprobar versión N» (quien puede aprobar);
 * - si no, ninguna (el resto vive en «Más»).
 */
const primary = computed<'process' | 'approve' | 'reopen' | null>(() => {
    const r = report.value;

    if (props.snapshot) {
        return props.can.aprobar && r?.current && r.locked ? 'reopen' : null;
    }

    if (props.can.procesar && props.needsProcess && !processBlock.value) {
        return 'process';
    }

    return props.can.aprobar && r?.approvable ? 'approve' : null;
});
/** «Procesar conciliación» va en el menú «Más» cuando no es la acción principal. */
const processInMenu = computed(
    () => props.can.procesar && !props.snapshot && primary.value !== 'process',
);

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
                :report="report"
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

        <!-- Acción principal del momento + menú «Más» -->
        <div class="flex w-full items-center gap-2 lg:ml-auto lg:w-auto">
            <Button
                v-if="primary === 'process'"
                class="flex-1 lg:flex-none"
                :disabled="processing || loading || !dataset"
                @click="$emit('process')"
            >
                <Loader2 v-if="processing" class="animate-spin" />
                <RefreshCw v-else />
                Procesar conciliación
            </Button>
            <Button
                v-else-if="primary === 'approve' && report"
                class="flex-1 lg:flex-none"
                :disabled="approving || loading"
                :aria-busy="approving"
                title="Congela las cifras de todos los alcances en una versión que ya no cambia."
                @click="$emit('approve')"
            >
                <Loader2 v-if="approving" class="animate-spin" />
                <BadgeCheck v-else />
                Aprobar versión {{ report.version }}
            </Button>
            <Button
                v-else-if="primary === 'reopen'"
                variant="outline"
                class="flex-1 lg:flex-none"
                :disabled="reopening || loading"
                @click="$emit('reopen')"
            >
                <Loader2 v-if="reopening" class="animate-spin" />
                <LockOpen v-else />
                Abrir nueva versión
            </Button>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="outline"
                        :class="primary ? '' : 'flex-1 lg:flex-none'"
                        aria-label="Más acciones: versiones, exportar y guía"
                    >
                        <MoreHorizontal aria-hidden="true" />
                        Más
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="w-72">
                    <template v-if="processInMenu">
                        <DropdownMenuLabel
                            class="text-xs font-normal text-muted-foreground"
                            >Conciliación</DropdownMenuLabel
                        >
                        <DropdownMenuItem
                            :disabled="
                                processing ||
                                loading ||
                                !dataset ||
                                !!processBlock
                            "
                            class="items-start"
                            @select="$emit('process')"
                        >
                            <RefreshCw class="mt-0.5" />
                            <span class="min-w-0">
                                <span class="block">{{
                                    needsProcess
                                        ? 'Procesar conciliación'
                                        : 'Volver a procesar la conciliación'
                                }}</span>
                                <span
                                    v-if="processBlock"
                                    class="block text-xs text-muted-foreground"
                                    >{{ processBlock }}</span
                                >
                            </span>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                    </template>

                    <DropdownMenuLabel
                        class="text-xs font-normal text-muted-foreground"
                        >Versiones</DropdownMenuLabel
                    >
                    <DropdownMenuItem
                        :disabled="!dataset"
                        @select="$emit('history')"
                    >
                        <History /> Historial de versiones
                    </DropdownMenuItem>

                    <template v-if="can.exportar">
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel
                            class="text-xs font-normal text-muted-foreground"
                            >Exportar</DropdownMenuLabel
                        >
                        <DropdownMenuItem
                            :disabled="!dataset || loading"
                            @select="$emit('export', 'excel')"
                        >
                            <FileSpreadsheet /> Exportar a Excel
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :disabled="!dataset || loading"
                            @select="$emit('export', 'pdf')"
                        >
                            <FileText /> Exportar a PDF
                        </DropdownMenuItem>
                    </template>

                    <DropdownMenuSeparator />
                    <DropdownMenuItem as-child>
                        <Link href="/estado-resultados/como-se-calcula">
                            <BookOpenCheck /> ¿Cómo se calcula?
                        </Link>
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    </AppToolbar>
</template>
