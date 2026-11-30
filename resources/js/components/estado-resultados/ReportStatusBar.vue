<script setup lang="ts">
/**
 * ReportStatusBar — barra de estado y versión del reporte (gobierno de versiones).
 *
 * Se usa en pages/EstadoResultados/Index. Muestra la banda de solo lectura de
 * una versión aprobada o sustituida, el número de versión con su sello, el
 * avance Borrador → Pendiente de conciliación → Listo para revisión → Aprobado,
 * las acciones (aprobar, abrir nueva versión, ver versiones), el aviso de la
 * versión anterior reabierta y el desplegable de lo que falta para aprobar.
 *
 * Props:
 * - report: metadatos de la versión mostrada (estado, bloqueos, sello, etc.).
 * - dataset: datos del reporte para la lista de revisión previa (ApprovalChecklist).
 * - canApprove: el usuario tiene permiso de aprobar / reabrir.
 * - approving / reopening: hay una aprobación o reapertura en curso.
 * - viewingHistoric: se consulta una versión anterior (?version=N).
 *
 * Emits:
 * - approve(): aprobar la versión actual (sólo si es aprobable).
 * - reopen(): abrir una nueva versión sobre la aprobada.
 * - history(): abrir el historial de versiones.
 * - backToCurrent(): volver a la versión vigente.
 * - go(tab): ir a la pestaña donde se resuelve un pendiente.
 */
import {
    ArrowLeft,
    BadgeCheck,
    Check,
    ChevronDown,
    FilePenLine,
    History,
    Loader2,
    Lock,
    LockOpen,
    ShieldAlert,
    Stamp,
} from 'lucide-vue-next';
import { computed, nextTick, ref } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { BLOCKER_GROUPS } from '@/composables/estado-resultados/useErGovernance';
import ApprovalChecklist from './ApprovalChecklist.vue';
import type { Dataset, ReportMeta } from './types';

const props = defineProps<{
    report: ReportMeta;
    /** Para el panel de aprobación: fuentes, diferencias abiertas. */
    dataset?: Dataset | null;
    canApprove: boolean;
    approving: boolean;
    reopening: boolean;
    /** Se consulta una versión anterior por ?version=N. */
    viewingHistoric: boolean;
}>();

const emit = defineEmits<{
    approve: [];
    reopen: [];
    history: [];
    backToCurrent: [];
    go: [tab: string];
}>();

/** Pasos del flujo de aprobación, con la explicación de cada uno. */
const STEPS = [
    {
        key: 'borrador',
        label: 'Borrador',
        hint: 'Faltan datos o alguna validación no cuadra.',
    },
    {
        key: 'pendiente_conciliacion',
        label: 'Pendiente de conciliación',
        hint: 'Hay movimientos sin clasificar o la conciliación no está al día.',
    },
    {
        key: 'listo_revision',
        label: 'Listo para revisión',
        hint: 'Sin pendientes, todo cuadra en $0.00: se puede aprobar.',
    },
    {
        key: 'aprobado',
        label: 'Aprobado',
        hint: 'Cifras congeladas: ya no cambian aunque cambien las fuentes.',
    },
];

/** Índice del paso actual en STEPS (una versión sustituida cuenta como aprobada). */
const currentIndex = computed(() => {
    const s =
        props.report.status === 'sustituido' ? 'aprobado' : props.report.status;

    return Math.max(
        0,
        STEPS.findIndex((x) => x.key === s),
    );
});

/** La versión mostrada es una foto congelada (aprobada o sustituida). */
const isSnapshot = computed(() => props.report.source === 'snapshot');
/** La versión fue sustituida por una posterior. */
const superseded = computed(() => props.report.status === 'sustituido');

/** Bloqueos agrupados por tipo, en el orden en que conviene resolverlos. */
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

    for (const b of props.report.blockers) {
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

/** Desplegable «Antes de aprobar» abierto. */
const showBlockers = ref(false);
/** Contenedor de la lista de bloqueos (para desplazarse y enfocarlo). */
const blockersEl = ref<HTMLElement | null>(null);
/**
 * Primeros 12 caracteres del sello de aprobación.
 * @param h hash completo o null.
 */
const shortHash = (h: string | null) => (h ? h.slice(0, 12) : '—');

/** Aprobar; si aún no se puede, abre y muestra la lista de lo que falta. */
async function onApprove(): Promise<void> {
    if (props.approving) {
        return;
    }

    if (props.report.approvable) {
        emit('approve');

        return;
    }

    showBlockers.value = true;
    await nextTick();
    blockersEl.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    blockersEl.value?.focus({ preventScroll: true });
}
</script>

<template>
    <section
        class="app-section overflow-hidden"
        :class="
            isSnapshot
                ? superseded
                    ? 'border-border'
                    : 'border-success-border'
                : ''
        "
        aria-label="Estado y versión del reporte"
    >
        <!-- Banda de solo lectura -->
        <div
            v-if="isSnapshot"
            class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm font-semibold"
            :class="
                superseded || viewingHistoric
                    ? 'border-b bg-muted text-foreground'
                    : 'border-b border-success-border bg-success-soft text-foreground'
            "
            role="status"
        >
            <Lock class="size-4 shrink-0" />
            <span>
                {{
                    superseded
                        ? `Versión ${report.version} sustituida — solo lectura`
                        : `Versión ${report.version} aprobada — solo lectura`
                }}
            </span>
            <span class="text-xs font-normal text-muted-foreground">
                {{
                    superseded
                        ? `Sustituida el ${report.superseded_at ?? '—'}. Se conserva tal como se aprobó.`
                        : 'Las cifras están congeladas: no cambian aunque cambien las fuentes.'
                }}
            </span>
            <button
                v-if="viewingHistoric"
                type="button"
                class="ml-auto inline-flex h-8 items-center gap-1.5 rounded-md border border-input bg-card px-3 text-xs font-medium shadow-soft-xs transition-colors hover:bg-hover focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                @click="emit('backToCurrent')"
            >
                <ArrowLeft class="size-3.5" /> Volver a la versión vigente
            </button>
        </div>

        <div class="flex flex-col gap-4 p-4 2xl:flex-row 2xl:items-center">
            <!-- Versión -->
            <div class="flex shrink-0 items-center gap-3">
                <span
                    class="flex size-11 flex-col items-center justify-center rounded-lg border leading-none"
                    :class="
                        isSnapshot && !superseded
                            ? 'border-success text-success'
                            : 'border-border text-foreground'
                    "
                >
                    <span class="text-[10px] font-medium text-muted-foreground"
                        >v</span
                    >
                    <span class="text-lg font-semibold tabular-nums">{{
                        report.version
                    }}</span>
                </span>
                <div class="min-w-0">
                    <p class="text-sm font-semibold">
                        Versión {{ report.version }} · {{ report.status_label }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        <template v-if="isSnapshot">
                            Aprobada por {{ report.approved_by ?? '—' }} el
                            {{ report.approved_at ?? '—' }}
                            <Tooltip v-if="report.snapshot_hash">
                                <TooltipTrigger as-child>
                                    <button
                                        type="button"
                                        class="ml-1 inline-flex items-center gap-1 rounded-md px-1 align-middle font-semibold text-success underline decoration-dotted underline-offset-2 hover:text-success focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none"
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
                        <template v-else>
                            En preparación · se recalcula con cada cambio ·
                            {{ report.generated_at }}
                        </template>
                    </p>
                </div>
            </div>

            <!-- Stepper de estados -->
            <ol
                class="grid min-w-0 flex-1 grid-cols-2 gap-2 sm:grid-cols-4 sm:gap-0"
                aria-label="Avance del reporte"
            >
                <li
                    v-for="(s, i) in STEPS"
                    :key="s.key"
                    class="relative flex items-center gap-2 sm:flex-col sm:gap-1.5 sm:px-1 sm:text-center"
                    :aria-current="i === currentIndex ? 'step' : undefined"
                >
                    <span
                        v-if="i < STEPS.length - 1"
                        aria-hidden="true"
                        class="absolute top-3.5 left-[calc(50%+16px)] hidden h-0.5 w-[calc(100%-32px)] sm:block"
                        :class="i < currentIndex ? 'bg-primary' : 'bg-border'"
                    />
                    <span
                        class="relative z-10 flex size-7 shrink-0 items-center justify-center rounded-full border text-xs font-semibold tabular-nums"
                        :class="
                            i < currentIndex
                                ? 'border-primary bg-primary text-primary-foreground'
                                : i === currentIndex
                                  ? s.key === 'aprobado'
                                      ? 'border-primary bg-primary text-primary-foreground'
                                      : 'border-primary bg-card text-primary ring-4 ring-selected'
                                  : 'border-border bg-card text-muted-foreground'
                        "
                    >
                        <Check
                            v-if="i < currentIndex"
                            class="size-3.5"
                            stroke-width="3"
                        />
                        <Stamp
                            v-else-if="
                                s.key === 'aprobado' && i === currentIndex
                            "
                            class="size-3.5"
                        />
                        <template v-else>{{ i + 1 }}</template>
                    </span>
                    <span class="min-w-0">
                        <span
                            class="block text-xs leading-tight font-semibold"
                            :class="
                                i > currentIndex ? 'text-muted-foreground' : ''
                            "
                            >{{ s.label }}</span
                        >
                        <span
                            v-if="i === currentIndex"
                            class="hidden text-[11px] leading-snug text-muted-foreground sm:block"
                            >{{
                                superseded && s.key === 'aprobado'
                                    ? 'Sustituida por una versión posterior.'
                                    : s.hint
                            }}</span
                        >
                    </span>
                </li>
            </ol>

            <!-- Acciones -->
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <Tooltip v-if="canApprove && !isSnapshot">
                    <TooltipTrigger as-child>
                        <!-- Sin "disabled": sigue enfocable y al pulsarlo muestra qué falta. -->
                        <button
                            type="button"
                            class="inline-flex h-9 items-center gap-2 rounded-md px-4 text-sm font-medium transition-colors focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                            :class="
                                report.approvable
                                    ? 'bg-primary text-primary-foreground hover:bg-primary/90'
                                    : 'border border-input text-muted-foreground shadow-soft-xs hover:bg-hover hover:text-foreground'
                            "
                            :aria-disabled="!report.approvable || approving"
                            :aria-busy="approving"
                            @click="onApprove"
                        >
                            <Loader2
                                v-if="approving"
                                class="size-4 animate-spin"
                            />
                            <BadgeCheck v-else class="size-4" />
                            Aprobar versión {{ report.version }}
                        </button>
                    </TooltipTrigger>
                    <TooltipContent class="max-w-xs">
                        {{
                            report.approvable
                                ? 'Congela las cifras de todos los alcances en una versión que ya no cambia.'
                                : `Aún no se puede aprobar: ${report.blockers.length} punto(s) por resolver. Haz clic para ver cuáles.`
                        }}
                    </TooltipContent>
                </Tooltip>
                <p
                    v-if="!canApprove && !isSnapshot"
                    class="max-w-xs text-xs text-muted-foreground"
                >
                    Solo quien tiene permiso de aprobar (Dirección /
                    Contraloría) puede aprobar esta versión.
                </p>
                <button
                    v-if="
                        canApprove &&
                        isSnapshot &&
                        report.current &&
                        report.locked
                    "
                    type="button"
                    class="inline-flex h-10 items-center gap-2 rounded-xl border px-4 text-sm font-semibold transition hover:border-warning-border hover:bg-warning-soft dark:hover:bg-warning-soft"
                    :disabled="reopening"
                    @click="emit('reopen')"
                >
                    <Loader2 v-if="reopening" class="size-4 animate-spin" />
                    <LockOpen v-else class="size-4" />
                    Abrir nueva versión
                </button>
                <button
                    type="button"
                    class="inline-flex h-10 items-center gap-2 rounded-xl px-3 text-sm font-semibold text-muted-foreground transition hover:bg-muted hover:text-foreground"
                    @click="emit('history')"
                >
                    <History class="size-4" /> Versiones
                </button>
            </div>
        </div>

        <!-- Versión anterior reabierta -->
        <p
            v-if="!isSnapshot && report.previous_version"
            class="flex items-start gap-2 border-t bg-muted/40 px-4 py-2.5 text-xs"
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
            v-if="isSnapshot && report.reopened"
            class="flex items-start gap-2 border-t bg-warning-soft px-4 py-2.5 text-xs text-warning"
        >
            <LockOpen class="mt-0.5 size-3.5 shrink-0" />
            {{ report.reopened.by ?? '—' }} abrió una nueva versión el
            {{ report.reopened.at }}: «{{ report.reopened.reason }}».
        </p>

        <!-- Qué falta para aprobar -->
        <div v-if="!isSnapshot && (groups.length || dataset)" class="border-t">
            <button
                type="button"
                class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm font-semibold transition hover:bg-muted/40"
                :aria-expanded="showBlockers"
                @click="showBlockers = !showBlockers"
            >
                <ShieldAlert class="size-4 text-warning" />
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
                ref="blockersEl"
                tabindex="-1"
                class="space-y-3 px-4 pb-4 outline-none"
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
                        <button
                            type="button"
                            class="mt-auto self-start rounded-lg bg-white px-2.5 py-1 text-xs font-semibold text-warning shadow-soft-xs transition hover:bg-warning-soft dark:bg-warning-soft dark:hover:bg-warning-soft"
                            @click="emit('go', g.meta.tab)"
                        >
                            {{ g.meta.action }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <p
            v-if="!isSnapshot && report.approvable && !groups.length"
            class="flex items-center gap-2 border-t bg-success-soft px-4 py-2.5 text-sm font-semibold text-success"
        >
            <BadgeCheck class="size-4" /> Todo cuadra y no hay pendientes: la
            versión {{ report.version }} está lista para aprobarse.
        </p>
    </section>
</template>
