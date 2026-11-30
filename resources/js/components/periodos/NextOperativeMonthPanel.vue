<script setup lang="ts">
/**
 * NextOperativeMonthPanel — flujo guiado «Crear siguiente mes» de la pantalla Periodos.
 *
 * Calcula (con `planNextOperativeMonth`) el periodo que sigue al último mes operativo
 * —después de P13 viene P01 del año siguiente— y lo arma en un solo flujo:
 * 1. Si faltan semanas, las genera con la acción existente «Generar semanas»
 *    (POST `/periodos` con `type: 'weekly'`, `year`, `month`; un mes calendario a la vez).
 * 2. Preselecciona las 4 semanas seguidas que empiezan el día siguiente al último mes.
 * 3. Muestra el resumen («P01 2027 · S2–S5 · 4 ene – 31 ene 2027»).
 * 4. Emite `create` (solo, justo después de generar, o con el botón principal) para que la página confirme con la acción «Crear mes operativo»
 *    (mismo endpoint y campos: `type: 'monthly'`, `year`, `month`, `week_ids`).
 *
 * Props:
 * - plan: resultado de `planNextOperativeMonth` (se recalcula solo al recargar props).
 * - creating: `true` mientras se envía el mes operativo.
 *
 * Emits: `create` (plan listo), `manual` (abrir «Crear mes operativo» a mano), `close`.
 */
import { router } from '@inertiajs/vue3';
import {
    ArrowRight,
    CalendarCheck,
    CalendarPlus,
    Check,
    CircleAlert,
    LoaderCircle,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

import { calendarMonthLabel } from '@/components/periodos/nextOperativeMonth';
import type {
    CalendarMonth,
    NextOperativeMonthPlan,
} from '@/components/periodos/nextOperativeMonth';
import {
    formatCompactRange,
    formatDayMonth,
} from '@/components/periodos/periodFormat';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    plan: NextOperativeMonthPlan;
    creating?: boolean;
}>();

const emit = defineEmits<{
    create: [plan: NextOperativeMonthPlan];
    manual: [];
    close: [];
}>();

/** `true` mientras se generan las semanas que faltan. */
const generating = ref(false);
/** Mes calendario que se está generando (para el texto del paso 1). */
const generatingMonth = ref<CalendarMonth | null>(null);
/** Error de validación devuelto al generar semanas. */
const generateError = ref<string | null>(null);
/** Meses que ya se intentaron generar en este flujo (para avisar si no aparecieron). */
const attempted = ref<string[]>([]);

/** Clave «2027-1» de un mes calendario. */
const monthKey = (m: CalendarMonth) => `${m.year}-${m.month}`;

// Si cambia el periodo objetivo (p. ej. se creó otro mes), se olvidan los intentos.
watch(
    () => props.plan.title,
    () => {
        attempted.value = [];
        generateError.value = null;
    },
);

/** Se intentó generar y aun así faltan semanas: el backend no las creó. */
const generationFailed = computed(
    () =>
        !generating.value &&
        props.plan.status === 'needs-weeks' &&
        props.plan.monthsToGenerate.some((m) =>
            attempted.value.includes(monthKey(m)),
        ),
);

/** Semanas que faltan por generar. */
const missingCount = computed(
    () => props.plan.weeks.filter((w) => w.status === 'missing').length,
);

/** «S2–S5» si todas las semanas ya existen. */
const sequenceRange = computed(() => {
    const seqs = props.plan.weeks.map((w) => w.sequence);

    if (!seqs.length || seqs.some((s) => s === null)) {
        return '';
    }

    return `S${seqs[0]}–S${seqs[seqs.length - 1]}`;
});

/** Meses a generar en texto («enero 2027» o «abril y mayo 2026»). */
const monthsText = computed(() =>
    props.plan.monthsToGenerate
        .map((m) => calendarMonthLabel(m).toLowerCase())
        .join(' y '),
);

/** Estado visual de cada paso: `done`, `current`, `pending` o `blocked`. */
const stepState = computed(() => {
    const s = props.plan.status;
    const weeks =
        s === 'blocked'
            ? 'blocked'
            : s === 'needs-weeks'
              ? 'current'
              : ('done' as const);

    return {
        weeks,
        select: s === 'ready' ? 'done' : 'pending',
        confirm: s === 'ready' ? 'current' : 'pending',
    } as const;
});

/**
 * Genera las semanas de un mes calendario con la acción existente «Generar semanas».
 *
 * @param m Mes calendario.
 * @returns `true` si el backend respondió sin errores de validación.
 */
function postWeekly(m: CalendarMonth): Promise<boolean> {
    return new Promise((resolve) => {
        let ok = true;

        router.post(
            '/periodos',
            { type: 'weekly', year: m.year, month: m.month },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => {
                    ok = false;
                    generateError.value =
                        Object.values(errors)[0] ??
                        'No se pudieron generar las semanas.';
                },
                onFinish: () => resolve(ok),
            },
        );
    });
}

/** Genera, uno por uno, los meses calendario que faltan. */
async function generateMissingWeeks() {
    if (generating.value || !props.plan.monthsToGenerate.length) {
        return;
    }

    generating.value = true;
    generateError.value = null;

    try {
        for (const m of props.plan.monthsToGenerate) {
            generatingMonth.value = m;
            attempted.value = [...attempted.value, monthKey(m)];

            if (!(await postWeekly(m))) {
                break;
            }
        }
    } finally {
        generating.value = false;
        generatingMonth.value = null;
    }

    // Las props ya llegaron recargadas: si con eso quedó listo, sigue a la confirmación.
    await nextTick();

    if (props.plan.status === 'ready' && !generateError.value) {
        emit('create', props.plan);
    }
}

/** Acción principal según el estado del plan. */
function primaryAction() {
    if (props.plan.status === 'needs-weeks') {
        void generateMissingWeeks();
    } else if (props.plan.status === 'ready') {
        emit('create', props.plan);
    }
}

/** Texto del botón principal. */
const primaryLabel = computed(() => {
    if (generating.value) {
        return 'Generando semanas…';
    }

    if (props.creating) {
        return 'Creando…';
    }

    return props.plan.status === 'needs-weeks'
        ? 'Generar semanas y continuar'
        : `Crear ${props.plan.title}`;
});
</script>

<template>
    <section
        id="periodos-panel"
        class="origin-top rounded-xl border border-primary/25 bg-card p-4 shadow-soft-xs sm:p-5"
        aria-labelledby="periodos-panel-next"
    >
        <div class="mb-4 flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 id="periodos-panel-next" class="app-section-title">
                    Crear siguiente mes
                </h2>
                <p
                    v-if="plan.previous"
                    class="text-xs text-pretty text-muted-foreground"
                >
                    Continúa después de
                    <span class="font-medium text-foreground"
                        >{{ plan.previous.code }} {{ plan.previous.year }}</span
                    >, que termina el
                    {{ formatDayMonth(plan.previous.endDate) }}
                    {{ plan.previous.endDate.slice(0, 4) }}.
                    <template v-if="plan.previous.month === 13">
                        Después de P13 empieza el año nuevo con P01.
                    </template>
                </p>
            </div>
            <Button
                variant="ghost"
                size="icon-sm"
                class="-mt-1 -mr-1 size-7 shrink-0 text-muted-foreground"
                aria-label="Cerrar panel"
                @click="emit('close')"
            >
                <X aria-hidden="true" />
            </Button>
        </div>

        <!-- Sin base para continuar -->
        <div
            v-if="plan.status === 'no-base'"
            class="app-banner app-banner-warning py-2.5 text-xs"
        >
            <CircleAlert aria-hidden="true" />
            <p class="flex-1">
                {{ plan.problems[0] }}
                <Button
                    type="button"
                    variant="link"
                    size="sm"
                    class="h-auto p-0 text-xs"
                    @click="emit('manual')"
                >
                    Crear mes operativo
                </Button>
            </p>
        </div>

        <template v-else>
            <!-- Resumen del mes que se creará -->
            <div
                class="app-enter flex flex-col gap-3 rounded-lg bg-selected/60 p-3 sm:flex-row sm:items-center sm:gap-4"
            >
                <div class="flex items-center gap-3">
                    <span
                        class="grid size-12 shrink-0 place-items-center rounded-lg bg-primary text-base font-semibold text-primary-foreground tabular-nums"
                        aria-hidden="true"
                        >{{ plan.code }}</span
                    >
                    <div class="min-w-0">
                        <p
                            class="text-lg leading-tight font-semibold text-foreground"
                        >
                            {{ plan.title }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{
                                plan.month === 13
                                    ? 'Cierre de año (dic–ene)'
                                    : `Mes de ${plan.hint.toLowerCase()}`
                            }}
                        </p>
                    </div>
                </div>
                <p
                    class="text-sm text-foreground tabular-nums sm:ml-auto sm:text-right"
                    data-test="next-summary"
                    aria-live="polite"
                >
                    <span class="font-semibold">{{ plan.title }}</span>
                    <template v-if="sequenceRange">
                        · {{ sequenceRange }}</template
                    >
                    ·
                    {{ formatCompactRange(plan.startDate, plan.endDate) }}
                    <span class="block text-xs text-muted-foreground"
                        >{{ plan.weeks.length }} semanas seguidas</span
                    >
                </p>
            </div>

            <!-- Pasos -->
            <ol class="mt-4 space-y-4">
                <!-- 1. Semanas -->
                <li class="flex gap-3">
                    <span
                        class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-semibold transition-colors duration-200"
                        :class="{
                            'bg-primary text-primary-foreground':
                                stepState.weeks === 'done',
                            'bg-selected text-primary ring-1 ring-primary/40':
                                stepState.weeks === 'current',
                            'bg-destructive/10 text-destructive':
                                stepState.weeks === 'blocked',
                        }"
                        aria-hidden="true"
                    >
                        <LoaderCircle
                            v-if="generating"
                            class="size-3.5 animate-spin motion-reduce:animate-none"
                        />
                        <Check
                            v-else-if="stepState.weeks === 'done'"
                            class="size-3.5"
                        />
                        <CircleAlert
                            v-else-if="stepState.weeks === 'blocked'"
                            class="size-3.5"
                        />
                        <template v-else>1</template>
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-foreground">
                            Semanas
                        </p>
                        <p
                            class="text-xs text-muted-foreground"
                            aria-live="polite"
                        >
                            <template v-if="generating && generatingMonth">
                                Generando las semanas de
                                {{
                                    calendarMonthLabel(
                                        generatingMonth,
                                    ).toLowerCase()
                                }}…
                            </template>
                            <template v-else-if="plan.status === 'needs-weeks'">
                                {{
                                    missingCount === 1
                                        ? 'Falta 1 semana'
                                        : `Faltan ${missingCount} semanas`
                                }}: se generarán las de {{ monthsText }}.
                            </template>
                            <template v-else-if="plan.status === 'blocked'">
                                Hay algo que revisar antes de crearlo.
                            </template>
                            <template v-else> Listas y libres. </template>
                        </p>

                        <!-- Las 4 semanas esperadas -->
                        <ul
                            class="app-stagger mt-2 grid grid-cols-2 gap-1.5 sm:grid-cols-4"
                        >
                            <li
                                v-for="w in plan.weeks"
                                :key="`${w.start}-${w.status}`"
                                class="rounded-lg border px-2.5 py-2 transition-colors duration-200"
                                :class="{
                                    'border-primary/40 bg-selected':
                                        w.status === 'free',
                                    'border-dashed border-border bg-transparent':
                                        w.status === 'missing',
                                    'border-destructive/40 bg-destructive/5':
                                        w.status === 'taken',
                                }"
                            >
                                <span
                                    class="flex items-center gap-1 text-sm font-medium text-foreground"
                                >
                                    <Check
                                        v-if="w.status === 'free'"
                                        class="size-3.5 text-primary"
                                        aria-hidden="true"
                                    />
                                    {{
                                        w.sequence
                                            ? `Semana ${w.sequence}`
                                            : 'Por generar'
                                    }}
                                </span>
                                <span
                                    class="block text-xs text-muted-foreground tabular-nums"
                                >
                                    {{ formatDayMonth(w.start) }} –
                                    {{ formatDayMonth(w.end) }}
                                </span>
                                <span
                                    v-if="w.takenBy"
                                    class="block text-[11px] font-medium text-destructive"
                                >
                                    Ya es de {{ w.takenBy }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </li>

                <!-- 2. Selección -->
                <li class="flex gap-3">
                    <span
                        class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-semibold transition-colors duration-200"
                        :class="
                            stepState.select === 'done'
                                ? 'bg-primary text-primary-foreground'
                                : 'bg-muted text-muted-foreground'
                        "
                        aria-hidden="true"
                    >
                        <Check
                            v-if="stepState.select === 'done'"
                            class="size-3.5"
                        />
                        <template v-else>2</template>
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-foreground">
                            Semanas elegidas
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{
                                plan.status === 'ready'
                                    ? `Se tomarán las ${plan.weekIds.length} semanas de arriba, seguidas y sin saltos.`
                                    : 'Se eligen solas en cuanto existan las semanas.'
                            }}
                        </p>
                    </div>
                </li>

                <!-- 3. Confirmar -->
                <li class="flex gap-3">
                    <span
                        class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-semibold transition-colors duration-200"
                        :class="
                            stepState.confirm === 'current'
                                ? 'bg-selected text-primary ring-1 ring-primary/40'
                                : 'bg-muted text-muted-foreground'
                        "
                        aria-hidden="true"
                        >3</span
                    >
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-foreground">
                            Confirmar
                        </p>
                        <p class="text-xs text-muted-foreground">
                            Se pedirá confirmación antes de crear
                            {{ plan.title }}.
                        </p>
                    </div>
                </li>
            </ol>

            <!-- Motivos que impiden crearlo solo -->
            <Transition
                enter-active-class="transition-[opacity,transform] duration-200 ease-out motion-reduce:transition-none"
                enter-from-class="opacity-0 -translate-y-1"
                leave-active-class="transition-opacity duration-150 ease-out motion-reduce:transition-none"
                leave-to-class="opacity-0"
            >
                <div
                    v-if="
                        plan.status === 'blocked' ||
                        generationFailed ||
                        generateError
                    "
                    class="app-banner app-banner-danger mt-4 py-2.5 text-xs"
                    role="alert"
                >
                    <CircleAlert aria-hidden="true" />
                    <div class="flex-1 space-y-1">
                        <p v-for="problem in plan.problems" :key="problem">
                            {{ problem }}
                        </p>
                        <p v-if="generateError">{{ generateError }}</p>
                        <p v-else-if="generationFailed">
                            No se generaron las semanas de {{ monthsText }}.
                            Revisa el aviso del sistema o genéralas con «Generar
                            semanas».
                        </p>
                        <p>
                            Puedes armarlo a mano con
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                class="h-auto p-0 text-xs"
                                @click="emit('manual')"
                                >Crear mes operativo</Button
                            >.
                        </p>
                    </div>
                </div>
            </Transition>

            <div
                class="mt-4 flex flex-col gap-3 border-t border-border pt-4 sm:flex-row sm:items-center sm:justify-between"
            >
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    class="order-2 self-start text-muted-foreground sm:order-1"
                    @click="emit('manual')"
                >
                    Elegir otras semanas
                    <ArrowRight aria-hidden="true" />
                </Button>
                <Button
                    type="button"
                    class="order-1 w-full sm:order-2 sm:w-auto"
                    data-test="next-primary"
                    :disabled="
                        generating ||
                        creating ||
                        plan.status === 'blocked' ||
                        generationFailed
                    "
                    @click="primaryAction"
                >
                    <LoaderCircle
                        v-if="generating || creating"
                        class="animate-spin motion-reduce:animate-none"
                        aria-hidden="true"
                    />
                    <CalendarPlus
                        v-else-if="plan.status === 'needs-weeks'"
                        aria-hidden="true"
                    />
                    <CalendarCheck v-else aria-hidden="true" />
                    {{ primaryLabel }}
                </Button>
            </div>
        </template>
    </section>
</template>
