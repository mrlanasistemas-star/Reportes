<script setup lang="ts">
/**
 * OkrEvaluationContext — ficha de evaluación en pages/Okr/Show (4.5 / 8.10
 * §1, 19-oct-2026): deja EVIDENTE qué se evalúa (tipo de OKR, colaborador
 * evaluado, número de empleado, puesto, sucursal, jefe inmediato, base, meta,
 * incremento, semanas transcurridas) y QUÉ FALTA para poder evaluarlo. La
 * persona evaluada es la del OKR (gestor o titular), nunca el usuario que lo
 * creó.
 *
 * Props:
 * - objective: OKR mostrado.
 * - keyResults: KR del OKR (se usa el primero).
 * - canAssign: muestra la acción "Activar OKR".
 * - canUpdate: muestra la acción "Configurar KR".
 *
 * Emits (acciones de los pendientes):
 * - activate, configure, letter, upload, documents.
 */
import {
    BadgeCheck,
    Building2,
    CalendarClock,
    CircleAlert,
    ChevronRight,
    CircleCheck,
    IdCard,
    UserRound,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { formatByUnit, formatFriendlyDate } from '@/lib/okrFormat';

const props = defineProps<{
    objective: any;
    keyResults: any[];
    canAssign: boolean;
    canUpdate: boolean;
}>();
const emit = defineEmits<{
    activate: [];
    configure: [];
    letter: [];
    upload: [];
    documents: [];
}>();

/** true si es OKR de sucursal. */
const isBranch = computed(() => props.objective.scope_type === 'branch');
/** Persona evaluada (titular o gestor) o null. */
const subject = computed(() => props.objective.subject ?? null);
/** KR principal (el primero). */
const kr = computed(() => props.keyResults[0] ?? null);
/** Unidad del KPI principal. */
const unit = computed(() => kr.value?.kpi?.unit);
/** Incremento meta − base del KR principal. */
const increment = computed(() =>
    kr.value && kr.value.baseline_value !== null
        ? Number(kr.value.target_value) - Number(kr.value.baseline_value)
        : null,
);
/** Semanas transcurridas, acotadas a la duración. */
const elapsed = computed(() =>
    Math.max(
        0,
        Math.min(
            props.objective.duration_weeks,
            props.objective.current_week ?? 0,
        ),
    ),
);
/** true si la fecha de inicio ya llegó. */
const started = computed(
    () => new Date(`${props.objective.start_date}T00:00:00`) <= new Date(),
);

/** Pendiente para evaluar, con la acción opcional que lo resuelve. */
type Pending = {
    text: string;
    action?: 'activate' | 'configure' | 'letter' | 'upload' | 'documents';
    label?: string;
};

/**
 * Emite el evento de la acción del pendiente.
 * @param action acción a ejecutar.
 */
function run(action: NonNullable<Pending['action']>) {
    switch (action) {
        case 'activate':
            emit('activate');
            break;
        case 'configure':
            emit('configure');
            break;
        case 'letter':
            emit('letter');
            break;
        case 'upload':
            emit('upload');
            break;
        default:
            emit('documents');
    }
}

/** Qué falta para evaluar, derivado de los datos reales del OKR (sin inventar). */
const pending = computed<Pending[]>(() => {
    const o = props.objective;
    const out: Pending[] = [];

    if (!props.keyResults.length) {
        out.push({
            text: 'Configurar los Key Results (KPI, línea base, incremento y meta).',
            action: 'configure',
            label: 'Configurar KR',
        });
    }

    if (isBranch.value && !subject.value) {
        out.push({
            text: 'Asignar el titular del OKR de sucursal (quien acepta la responsabilidad general).',
            action: 'letter',
            label: 'Asignar titular',
        });
    }

    if (o.lifecycle_status === 'draft') {
        out.push({
            text: 'Activar el OKR: al activarlo se congela la línea base.',
            action: 'activate',
            label: 'Activar OKR',
        });
    }

    if (!started.value) {
        out.push({
            text: `El OKR inicia el ${formatFriendlyDate(o.start_date)}; todavía no hay semanas que evaluar.`,
        });
    }

    if (o.lifecycle_status === 'active' && !o.commitment_letter) {
        out.push({
            text: 'Emitir la Carta Compromiso (los Warnings se emiten con base en ella).',
            action: 'letter',
            label: 'Revisar carta',
        });
    } else if (o.commitment_letter && !o.commitment_letter.is_signed) {
        out.push({
            text: `Subir la copia firmada de la carta ${o.commitment_letter.folio}.`,
            action: 'documents',
            label: 'Ir a documentos',
        });
    }

    const weeks = (o.placement_weeks ?? []) as any[];
    const missingFiles = weeks
        .filter((w) => !w.uploaded && w.week_number < (o.current_week ?? 0))
        .map((w) => w.week_number);

    if (missingFiles.length) {
        out.push({
            text: `Falta cargar el reporte semanal de colocación de la(s) semana(s) ${missingFiles.join(', ')}.`,
            action: isBranch.value ? 'upload' : undefined,
            label: isBranch.value ? 'Cargar colocación' : undefined,
        });
    }

    const partialAbsent = isBranch.value
        ? []
        : weeks
              .filter((w) => w.uploaded && w.counted_amount === null)
              .map((w) => w.week_number);

    if (partialAbsent.length) {
        out.push({
            text: `Semana(s) ${partialAbsent.join(', ')}: no aparece en el reporte parcial de la sucursal; queda pendiente hasta cargar el reporte completo.`,
        });
    }

    return out;
});
</script>

<template>
    <section class="app-section" data-tour="okr-evaluation-context">
        <div class="grid grid-cols-1 lg:grid-cols-[1.4fr_1fr]">
            <!-- Quién y qué se evalúa -->
            <div class="space-y-5 p-5">
                <div class="flex flex-wrap items-center gap-2">
                    <Badge :variant="isBranch ? 'info' : 'success'">
                        <component
                            :is="isBranch ? Building2 : UserRound"
                            aria-hidden="true"
                        />
                        {{ isBranch ? 'OKR de sucursal' : 'OKR individual' }}
                    </Badge>
                    <span
                        class="inline-flex items-center gap-1 text-xs text-muted-foreground tabular-nums"
                        ><CalendarClock class="size-3.5" aria-hidden="true" />
                        Semana {{ elapsed }} de {{ objective.duration_weeks }} ·
                        {{ formatFriendlyDate(objective.start_date) }} –
                        {{ formatFriendlyDate(objective.end_date) }}</span
                    >
                </div>

                <div>
                    <p class="text-xs text-muted-foreground">Objetivo</p>
                    <p
                        class="mt-0.5 text-base leading-snug font-semibold text-balance text-foreground"
                    >
                        {{ objective.title }}
                    </p>
                </div>

                <dl
                    class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2"
                >
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            {{
                                isBranch
                                    ? 'Titular evaluado'
                                    : 'Colaborador evaluado'
                            }}
                        </dt>
                        <dd
                            v-if="subject"
                            class="mt-0.5 flex flex-wrap items-center gap-1.5 font-medium text-foreground"
                        >
                            {{ subject.full_name }}
                            <Badge
                                v-if="subject.is_active === false"
                                variant="muted"
                                >Baja</Badge
                            >
                        </dd>
                        <dd v-else class="mt-0.5 font-medium text-warning">
                            {{
                                isBranch
                                    ? 'Sin titular asignado'
                                    : 'Sin colaborador'
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">
                            Número de empleado
                        </dt>
                        <dd
                            class="mt-0.5 flex items-center gap-1.5 font-medium text-foreground tabular-nums"
                        >
                            <IdCard
                                class="size-3.5 text-muted-foreground"
                                aria-hidden="true"
                            />
                            {{ subject?.employee_code ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">Puesto</dt>
                        <dd class="mt-0.5 font-medium text-foreground">
                            {{
                                subject?.position ??
                                'No registrado en el directorio'
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-muted-foreground">Sucursal</dt>
                        <dd class="mt-0.5 font-medium text-foreground">
                            {{ objective.branch?.name ?? '—' }}
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-xs text-muted-foreground">
                            Jefe inmediato
                        </dt>
                        <dd
                            v-if="subject?.immediate_boss"
                            class="mt-0.5 flex flex-wrap items-center gap-1.5 font-medium text-foreground"
                        >
                            {{ subject.immediate_boss }}
                            <Badge
                                v-if="subject.immediate_boss_confirmed"
                                variant="success"
                                ><BadgeCheck aria-hidden="true" /> Confirmado en
                                la carta</Badge
                            >
                            <Badge v-else variant="warning"
                                >Sugerido por el directorio · por
                                confirmar</Badge
                            >
                        </dd>
                        <dd v-else class="mt-0.5 text-muted-foreground">
                            Por confirmar en la revisión de la carta
                        </dd>
                    </div>
                </dl>

                <dl
                    v-if="kr"
                    class="grid grid-cols-3 gap-4 border-t border-border pt-4"
                >
                    <div class="min-w-0">
                        <dt class="app-kpi-label">Línea base</dt>
                        <dd
                            class="app-kpi-value truncate text-base"
                            :title="formatByUnit(kr.baseline_value, unit)"
                        >
                            {{ formatByUnit(kr.baseline_value, unit) }}
                        </dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="app-kpi-label">Incremento</dt>
                        <dd class="app-kpi-value truncate text-base">
                            {{
                                increment === null
                                    ? '—'
                                    : formatByUnit(increment, unit)
                            }}
                        </dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="app-kpi-label">Meta</dt>
                        <dd
                            class="app-kpi-value truncate text-base text-primary"
                            :title="formatByUnit(kr.target_value, unit)"
                        >
                            {{ formatByUnit(kr.target_value, unit) }}
                        </dd>
                    </div>
                </dl>
            </div>

            <!-- Qué falta para evaluar -->
            <div
                class="border-t border-border bg-muted/30 p-5 lg:border-t-0 lg:border-l"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Qué falta para evaluar
                </h3>
                <ol v-if="pending.length" class="mt-3 space-y-3">
                    <li
                        v-for="p in pending"
                        :key="p.text"
                        class="flex items-start gap-2.5 text-[13px] leading-relaxed"
                    >
                        <CircleAlert
                            class="mt-0.5 size-4 shrink-0 text-warning"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 flex-1">
                            <p class="text-foreground">{{ p.text }}</p>
                            <button
                                v-if="
                                    p.action &&
                                    (p.action !== 'activate' || canAssign) &&
                                    (p.action !== 'configure' || canUpdate)
                                "
                                type="button"
                                class="group mt-1 inline-flex items-center gap-0.5 rounded-sm text-xs font-medium text-primary hover:underline"
                                @click="run(p.action)"
                            >
                                {{ p.label }}
                                <ChevronRight
                                    class="size-3.5 transition-transform duration-150 group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </button>
                        </div>
                    </li>
                </ol>
                <p
                    v-else
                    class="mt-3 flex items-start gap-2 text-[13px] leading-relaxed text-success"
                >
                    <CircleCheck
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    Todo listo: el OKR tiene datos suficientes para evaluarse
                    semana a semana.
                </p>
            </div>
        </div>
    </section>
</template>
