<script setup lang="ts">
/**
 * ReportStatusBar — franja «Estado del cierre» del periodo (encabezado del reporte).
 *
 * Se usa en pages/EstadoResultados/Index, debajo de la barra de comandos. En una sola
 * tarjeta responde tres preguntas: ¿en qué estado está el mes? (versión, borrador /
 * pendiente / listo / aprobado, quién aprobó y su comprobante), ¿qué falta para
 * cerrarlo? (ruta de cierre, fuentes faltantes y la lista «Antes de aprobar») y
 * ¿qué hago ahora? (botón del siguiente paso). No calcula nada: lee lo que ya
 * entregan el backend (`report`), la ruta de cierre (useCloseRoute) y la lista de
 * fuentes (`dataset.sources.checklist`).
 *
 * Aprobar, abrir una nueva versión y ver el historial viven en la barra de comandos
 * (ErCommandBar): aquí sólo se explica y se guía.
 *
 * Props:
 * - report: metadatos de la versión mostrada (null si el backend no los mandó).
 * - dataset: datos del reporte (fuentes, periodo, lista de revisión previa).
 * - steps / noData: pasos de la ruta de cierre y si no llegó nada del banco.
 * - showRoute: mostrar la ruta de cierre (no en versiones de solo lectura).
 * - showMissing: mostrar el aviso de fuentes faltantes (no en la pestaña Fuentes).
 * - canApprove: el usuario tiene permiso de aprobar.
 * - viewingHistoric: se consulta una versión anterior (?version=N).
 *
 * Emits:
 * - backToCurrent(): volver a la versión vigente.
 * - go(tab, filter?): ir a la pestaña (y filtro) donde se resuelve un pendiente.
 */
import {
    ArrowLeft,
    ArrowRight,
    BadgeCheck,
    ChevronDown,
    CircleDashed,
    FilePenLine,
    Lock,
    LockOpen,
    ShieldAlert,
    Stamp,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { shownSteps } from '@/composables/estado-resultados/useCloseRoute';
import type { CloseStep } from '@/composables/estado-resultados/useCloseRoute';
import { BLOCKER_GROUPS } from '@/composables/estado-resultados/useErGovernance';
import ApprovalChecklist from './ApprovalChecklist.vue';
import CloseRoute from './CloseRoute.vue';
import MissingSourcesBanner from './MissingSourcesBanner.vue';
import type { Dataset, ReportMeta } from './types';

const props = defineProps<{
    report: ReportMeta | null;
    dataset: Dataset | null;
    steps: CloseStep[];
    noData: boolean;
    showRoute: boolean;
    showMissing: boolean;
    canApprove: boolean;
    viewingHistoric: boolean;
}>();

const emit = defineEmits<{
    backToCurrent: [];
    go: [tab: string, filter?: string];
}>();

/** Explicación de cada estado del flujo de aprobación (para el tooltip del estado). */
const STATUS_HINT: Record<string, string> = {
    borrador: 'Faltan datos o alguna validación no cuadra.',
    pendiente_conciliacion:
        'Hay movimientos sin clasificar o la conciliación no está al día.',
    listo_revision: 'Sin pendientes, todo cuadra en $0.00: se puede aprobar.',
    aprobado: 'Cifras congeladas: ya no cambian aunque cambien las fuentes.',
    sustituido: 'Sustituida por una versión posterior.',
};

/** La versión mostrada es una foto congelada (aprobada o sustituida). */
const isSnapshot = computed(() => props.report?.source === 'snapshot');
/** La versión fue sustituida por una posterior. */
const superseded = computed(() => props.report?.status === 'sustituido');

/** Pasos tal como se muestran (los que pasan sólo por falta de datos no cuentan). */
const view = computed(() => shownSteps(props.steps, props.noData));
/** Pasos listos de la ruta. */
const doneSteps = computed(() => view.value.filter((s) => s.done).length);
/** Paso por resolver ahora (el primero sin terminar), o null. */
const currentStep = computed(
    () => props.steps.find((s) => s.state === 'current') ?? null,
);

/** Bloqueos de aprobación agrupados por tipo, en el orden en que conviene resolverlos. */
const groups = computed(() => {
    const order = [
        'procesamiento',
        'pendientes',
        'diferencias',
        'validaciones',
        'fuentes',
        'datos_faltantes',
    ];
    const map = new Map<string, string[]>();

    for (const b of props.report?.blockers ?? []) {
        map.set(b.code, [...(map.get(b.code) ?? []), b.message]);
    }

    return [...map.entries()]
        .sort((a, b) => order.indexOf(a[0]) - order.indexOf(b[0]))
        .map(([code, messages]) => ({
            code,
            messages,
            meta: BLOCKER_GROUPS[code] ?? {
                title: 'Pendiente',
                action: 'Ver detalle',
                tab: 'control',
            },
        }));
});

/** Fuentes pendientes (para decidir si se muestra el aviso dentro de la franja). */
const missingCount = computed(
    () =>
        props.dataset?.sources.checklist?.items.filter(
            (i) => i.state !== 'lista',
        ).length ?? 0,
);

/** Titular, explicación, tono e icono de la franja según el estado real del periodo. */
const headline = computed(() => {
    const r = props.report;
    const total = props.steps.length;

    if (r && isSnapshot.value) {
        return superseded.value
            ? {
                  tone: 'muted',
                  icon: CircleDashed,
                  title: `Versión ${r.version} sustituida · solo lectura`,
                  text: `Sustituida el ${r.superseded_at ?? '—'}. Se conserva tal como se aprobó.`,
              }
            : {
                  tone: 'success',
                  icon: Lock,
                  title: `Versión ${r.version} aprobada · solo lectura`,
                  text: 'Las cifras están congeladas: no cambian aunque cambien las fuentes.',
              };
    }

    if (r?.approvable) {
        return {
            tone: 'success',
            icon: BadgeCheck,
            title: 'Listo para aprobar',
            text: props.canApprove
                ? `Todo cuadra en $0.00 y no hay pendientes. Usa «Aprobar versión ${r.version}» arriba para congelar las cifras.`
                : 'Todo cuadra y no hay pendientes. Solo quien tiene permiso de aprobar (Dirección / Contraloría) puede aprobar esta versión.',
        };
    }

    if (currentStep.value) {
        const left = total - doneSteps.value;

        return {
            tone: 'warning',
            icon: ShieldAlert,
            title:
                left === 1
                    ? 'Falta 1 paso para cerrar el mes'
                    : `Faltan ${left} de ${total} pasos para cerrar el mes`,
            text: `Siguiente: ${currentStep.value.title} (${currentStep.value.detail.toLowerCase()}). Mientras tanto las cifras son preliminares.`,
        };
    }

    if (r && groups.value.length) {
        return {
            tone: 'warning',
            icon: ShieldAlert,
            title:
                r.blockers.length === 1
                    ? 'Falta 1 punto para poder aprobar'
                    : `Faltan ${r.blockers.length} puntos para poder aprobar`,
            text: 'La ruta de cierre está completa, pero aún hay algo que impide aprobar. Revisa «Antes de aprobar».',
        };
    }

    return {
        tone: 'success',
        icon: BadgeCheck,
        title: 'Ruta de cierre completa',
        text: 'No hay pasos pendientes para este periodo.',
    };
});

/** Clases del icono de la franja según el tono. */
const TONE_ICON: Record<string, string> = {
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    muted: 'bg-muted text-muted-foreground',
};

/** Siguiente paso recomendado (botón): el paso actual de la ruta o el primer bloqueo. */
const next = computed<{ label: string; tab: string; filter?: string } | null>(
    () => {
        if (isSnapshot.value) {
            return null;
        }

        if (currentStep.value) {
            return {
                label: currentStep.value.go.label,
                tab: currentStep.value.go.tab,
                filter: currentStep.value.go.filter,
            };
        }

        const g = groups.value[0];

        return g && !props.report?.approvable
            ? { label: g.meta.action, tab: g.meta.tab, filter: g.meta.filter }
            : null;
    },
);

/** Desplegable «Antes de aprobar» abierto. */
const showBlockers = ref(false);

/**
 * Primeros 12 caracteres del sello de aprobación.
 * @param h hash completo o null.
 */
const shortHash = (h: string | null) => (h ? h.slice(0, 12) : '—');

/** Botón de un paso de la ruta: va a su pestaña (y filtro, si lo trae). */
function onStep(s: CloseStep): void {
    emit('go', s.go.tab, s.go.filter);
}
</script>

<template>
    <section
        class="app-section overflow-hidden"
        :class="
            isSnapshot && !superseded && !viewingHistoric
                ? 'border-success-border'
                : ''
        "
        aria-labelledby="er-status-title"
    >
        <!-- Estado, qué falta y siguiente paso -->
        <div class="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:p-5">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-xl"
                :class="TONE_ICON[headline.tone]"
                aria-hidden="true"
            >
                <component :is="headline.icon" class="size-5" />
            </span>
            <div class="min-w-0 flex-1">
                <p
                    class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground"
                >
                    <span v-if="dataset" class="font-medium text-foreground">{{
                        dataset.meta.period.label
                    }}</span>
                    <template v-if="report">
                        <span aria-hidden="true">·</span>
                        <span class="tabular-nums"
                            >Versión {{ report.version }}</span
                        >
                        <Tooltip>
                            <TooltipTrigger as-child>
                                <button
                                    type="button"
                                    class="rounded-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <Badge
                                        :variant="
                                            report.status === 'aprobado'
                                                ? 'success'
                                                : report.status ===
                                                    'listo_revision'
                                                  ? 'info'
                                                  : report.status ===
                                                      'sustituido'
                                                    ? 'muted'
                                                    : 'warning'
                                        "
                                        >{{ report.status_label }}</Badge
                                    >
                                </button>
                            </TooltipTrigger>
                            <TooltipContent class="max-w-xs">
                                {{
                                    STATUS_HINT[report.status] ??
                                    report.status_label
                                }}
                            </TooltipContent>
                        </Tooltip>
                        <template v-if="isSnapshot">
                            <span
                                >Aprobada por {{ report.approved_by ?? '—' }} el
                                {{ report.approved_at ?? '—' }}</span
                            >
                            <Tooltip v-if="report.snapshot_hash">
                                <TooltipTrigger as-child>
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded-sm font-semibold text-success underline decoration-dotted underline-offset-2 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <Stamp class="size-3" /> Comprobante
                                    </button>
                                </TooltipTrigger>
                                <TooltipContent class="max-w-xs">
                                    Sello de aprobación
                                    <span class="tabular-nums">{{
                                        shortHash(report.snapshot_hash)
                                    }}</span
                                    >: identifica estas cifras exactas y es el
                                    mismo en la web, el Excel y el PDF.
                                </TooltipContent>
                            </Tooltip>
                        </template>
                        <span v-else class="hidden sm:inline"
                            >Se recalcula con cada cambio</span
                        >
                    </template>
                </p>
                <h2
                    id="er-status-title"
                    class="mt-1 text-base font-semibold text-foreground"
                >
                    {{ headline.title }}
                </h2>
                <p class="mt-0.5 text-sm text-muted-foreground">
                    {{ headline.text }}
                </p>
            </div>
            <Button
                v-if="viewingHistoric"
                variant="outline"
                class="shrink-0 self-start sm:self-center"
                @click="emit('backToCurrent')"
            >
                <ArrowLeft /> Volver a la versión vigente
            </Button>
            <Button
                v-else-if="next"
                variant="soft"
                class="shrink-0 self-start sm:self-center"
                @click="emit('go', next.tab, next.filter)"
            >
                {{ next.label }} <ArrowRight />
            </Button>
        </div>

        <!-- Fuentes faltantes (aviso compacto dentro de la franja) -->
        <div
            v-if="showMissing && missingCount && dataset?.sources.checklist"
            class="px-4 pb-4 sm:px-5"
        >
            <MissingSourcesBanner
                :checklist="dataset.sources.checklist"
                @go="emit('go', 'fuentes')"
            />
        </div>

        <!-- Ruta de cierre: los cinco pasos -->
        <div
            v-if="showRoute && steps.length"
            class="border-t bg-muted/20 px-2 py-3 sm:px-4"
        >
            <p class="mb-1 px-2 text-xs text-muted-foreground">
                <span class="font-semibold text-foreground"
                    >Ruta de cierre</span
                >
                · {{ doneSteps }} de {{ steps.length }} pasos listos. Cuando los
                cinco estén listos, las cifras dejan de ser preliminares.
            </p>
            <CloseRoute
                embedded
                :steps="steps"
                :done-count="doneSteps"
                :no-data="noData"
                @go="onStep"
            />
        </div>

        <!-- Versión anterior reabierta -->
        <p
            v-if="report && !isSnapshot && report.previous_version"
            class="flex items-start gap-2 border-t bg-muted/40 px-4 py-2.5 text-xs sm:px-5"
        >
            <FilePenLine class="mt-0.5 size-3.5 shrink-0 text-warning" />
            <span>
                La versión {{ report.previous_version.version }} fue aprobada
                por {{ report.previous_version.approved_by ?? '—' }} el
                {{ report.previous_version.approved_at ?? '—' }}
                <template v-if="report.previous_version.reopened">
                    y {{ report.previous_version.reopened.by ?? '—' }} abrió
                    esta versión el {{ report.previous_version.reopened.at }}:
                    «{{ report.previous_version.reopened.reason }}».</template
                >
                Sigue siendo la oficial hasta que se apruebe la versión
                {{ report.version }}.
            </span>
        </p>
        <p
            v-if="report && isSnapshot && report.reopened"
            class="flex items-start gap-2 border-t bg-warning-soft px-4 py-2.5 text-xs text-warning sm:px-5"
        >
            <LockOpen class="mt-0.5 size-3.5 shrink-0" />
            {{ report.reopened.by ?? '—' }} abrió una nueva versión el
            {{ report.reopened.at }}: «{{ report.reopened.reason }}».
        </p>

        <!-- Qué falta para aprobar (lista de revisión previa y bloqueos) -->
        <div
            v-if="report && !isSnapshot && (groups.length || dataset)"
            class="border-t"
        >
            <button
                type="button"
                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm font-semibold transition-colors hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset sm:px-5"
                :aria-expanded="showBlockers"
                aria-controls="er-approval-detail"
                @click="showBlockers = !showBlockers"
            >
                <ShieldAlert
                    class="size-4"
                    :class="
                        groups.length ? 'text-warning' : 'text-muted-foreground'
                    "
                />
                {{
                    groups.length
                        ? `Antes de aprobar la versión ${report.version}`
                        : `Revisión previa de la versión ${report.version}`
                }}
                <span
                    v-if="groups.length"
                    class="rounded-sm bg-warning-soft px-1.5 text-[11px] font-semibold text-warning tabular-nums"
                    >{{ report.blockers.length }}</span
                >
                <ChevronDown
                    class="ml-auto size-4 text-muted-foreground transition-transform"
                    :class="showBlockers ? 'rotate-180' : ''"
                />
            </button>
            <div
                v-show="showBlockers"
                id="er-approval-detail"
                class="space-y-3 px-4 pb-4 sm:px-5"
            >
                <ApprovalChecklist
                    v-if="dataset"
                    :dataset="dataset"
                    @go="(t) => emit('go', t)"
                />
                <p v-if="groups.length" class="text-sm font-semibold">
                    Qué impide aprobar
                </p>
                <div
                    v-if="groups.length"
                    class="grid gap-2 md:grid-cols-2 2xl:grid-cols-3"
                >
                    <div
                        v-for="g in groups"
                        :key="g.code"
                        class="flex flex-col gap-2 rounded-xl border border-warning-border bg-warning-soft p-3"
                    >
                        <p class="text-sm font-semibold text-warning">
                            {{ g.meta.title }}
                        </p>
                        <ul
                            class="space-y-1 text-xs leading-relaxed text-warning"
                        >
                            <li
                                v-for="(m, i) in g.messages"
                                :key="i"
                                class="flex gap-1.5"
                            >
                                <span
                                    class="mt-1.5 size-1 shrink-0 rounded-full bg-current"
                                />
                                {{ m }}
                            </li>
                        </ul>
                        <Button
                            variant="outline"
                            size="sm"
                            class="mt-auto self-start"
                            @click="emit('go', g.meta.tab, g.meta.filter)"
                        >
                            {{ g.meta.action }}
                        </Button>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>
