<script setup lang="ts">
/**
 * Selector de periodo del flujo Histórico general (paso ①). Lista buscable de periodos
 * (excluye semanas base) con su tipo y estatus resumido; muestra el periodo elegido.
 * Props: `periods` (de ReportUploadController::index()) y `modelValue` (id seleccionado).
 * Emits: `update:modelValue` con el id elegido (v-model). No llama rutas.
 */
import { CalendarDays, CheckCircle2, Search } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Input } from '@/components/ui/input';
import StatusBadge from './StatusBadge.vue';

/** Props: catálogo de periodos y id seleccionado (v-model). */
const props = defineProps<{ periods: any[]; modelValue: number | null }>();
/** `update:modelValue`: el usuario eligió otro periodo. */
const emit = defineEmits<{
    (event: 'update:modelValue', value: number): void;
}>();
/** Texto de búsqueda (por etiqueta, código o tipo). */
const query = ref('');

/** Periodo actualmente seleccionado o null. */
const selected = computed(
    () =>
        props.periods.find((period) => period.id === props.modelValue) ?? null,
);
/** Periodos elegibles: todos menos las semanas base (los archivos se suben al mes operativo). */
const nonWeeklyPeriods = computed(() =>
    props.periods.filter((p) => p.type !== 'weekly'),
);

/** Periodos visibles: los primeros 18 sin búsqueda, o hasta 24 coincidencias con búsqueda. */
const filteredPeriods = computed(() => {
    const term = query.value.trim().toLowerCase();

    if (!term) {
        return nonWeeklyPeriods.value.slice(0, 18);
    }

    return nonWeeklyPeriods.value
        .filter((period) =>
            [period.label, period.code, period.type]
                .join(' ')
                .toLowerCase()
                .includes(term),
        )
        .slice(0, 24);
});

/**
 * Nombre en español del tipo de periodo.
 * @param type Tipo (weekly, monthly, bimonthly, quarterly, semiannual, annual).
 * @returns Etiqueta legible; «Periodo» si es desconocido.
 */
const typeLabel = (type?: string) =>
    (
        ({
            weekly: 'Semana base',
            monthly: 'Mes operativo',
            bimonthly: 'Bimestre automático',
            quarterly: 'Trimestre automático',
            semiannual: 'Semestre automático',
            annual: 'Anual automático',
        }) as Record<string, string>
    )[type ?? ''] ?? 'Periodo';

/**
 * Estado de un periodo derivado: consolidado, listo para consolidar o esperando meses.
 * @param period Periodo derivado.
 * @returns Código de estado para StatusBadge.
 */
const automaticStatus = (period: any): string => {
    if (period.radiography_ready) {
        return 'consolidated';
    }

    if (period.can_generate_automatic) {
        return 'ready_to_consolidate';
    }

    return 'waiting';
};

/**
 * Código de estatus resumido de un periodo para StatusBadge (error, bloqueado por fuentes
 * faltantes, fuentes sin procesar, o completo; los derivados usan automaticStatus()).
 * @param period Periodo a evaluar.
 * @returns Código de estado.
 */
const status = (period: any): string => {
    if (period.is_derived) {
        return automaticStatus(period);
    }

    if (period.failed_count > 0) {
        return 'error';
    }

    if (period.missing_sources_count > 0) {
        return 'blocked';
    }

    if ((period.unprocessed_radiography_sources?.length ?? 0) > 0) {
        return 'running';
    }

    return 'completed';
};

/**
 * Texto del estatus resumido de un periodo (mismas reglas que status()).
 * @param period Periodo a evaluar.
 * @returns Etiqueta en español.
 */
const statusLabel = (period: any): string => {
    if (period.is_derived) {
        return (
            (
                {
                    consolidated: 'Consolidado',
                    ready_to_consolidate: 'Listo para consolidar',
                    waiting: 'Esperando meses',
                } as Record<string, string>
            )[automaticStatus(period)] ?? 'Automático'
        );
    }

    if (period.failed_count > 0) {
        return 'Con error';
    }

    if (period.missing_sources_count > 0) {
        return 'Incompleto';
    }

    // Fase 8.6: fuentes cargadas que aún no se leen — no es "procesando".
    if ((period.unprocessed_radiography_sources?.length ?? 0) > 0) {
        return 'Sin procesar';
    }

    return 'Completo';
};
</script>

<template>
    <section class="app-section overflow-hidden">
        <!-- Encabezado: explicación + búsqueda -->
        <div
            class="flex flex-col gap-3 border-b border-border px-5 py-3.5 lg:flex-row lg:items-center lg:justify-between lg:gap-6"
        >
            <div class="min-w-0">
                <p class="text-xs text-muted-foreground">Paso 1</p>
                <h2 class="app-section-title">Selecciona el periodo</h2>
                <p
                    class="mt-0.5 max-w-2xl text-[13px] leading-relaxed text-muted-foreground"
                >
                    Selecciona un
                    <strong class="font-medium text-foreground"
                        >mes operativo</strong
                    >
                    para cargar archivos y generar reportes. Los periodos
                    automáticos (bimestre, trimestre, etc.) solo permiten
                    generar reportes.
                </p>
            </div>
            <label class="relative block w-full shrink-0 lg:w-80">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    v-model="query"
                    type="search"
                    class="pl-9"
                    aria-label="Buscar periodo"
                    placeholder="Buscar por nombre, código o tipo…"
                />
            </label>
        </div>

        <!-- Periodo seleccionado -->
        <div
            v-if="selected"
            class="flex flex-col gap-2 border-b border-border bg-selected px-5 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
        >
            <div class="flex min-w-0 items-start gap-2.5">
                <CalendarDays
                    class="mt-0.5 size-4 shrink-0 text-primary"
                    aria-hidden="true"
                />
                <div class="min-w-0">
                    <p class="text-xs text-muted-foreground">
                        Periodo seleccionado
                    </p>
                    <p class="truncate text-sm font-semibold text-foreground">
                        {{ selected.label }}
                    </p>
                    <p class="text-xs text-muted-foreground tabular-nums">
                        {{ selected.code }} · {{ typeLabel(selected.type) }} ·
                        {{ selected.start_date }} → {{ selected.end_date }}
                    </p>
                </div>
            </div>
            <StatusBadge
                class="shrink-0 self-start sm:self-center"
                :status="status(selected)"
                :label="statusLabel(selected)"
            />
        </div>

        <!-- Lista de periodos -->
        <div
            v-if="filteredPeriods.length"
            class="grid max-h-[19rem] gap-1 overflow-y-auto p-2 md:grid-cols-2 2xl:grid-cols-3"
            role="listbox"
            aria-label="Periodos"
        >
            <button
                v-for="period in filteredPeriods"
                :key="period.id"
                type="button"
                role="option"
                :aria-selected="modelValue === period.id"
                class="flex w-full items-start justify-between gap-3 rounded-lg px-3 py-2.5 text-left transition-colors duration-150 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                :class="
                    modelValue === period.id ? 'bg-selected' : 'hover:bg-hover'
                "
                @click="emit('update:modelValue', period.id)"
            >
                <div class="min-w-0">
                    <p
                        class="flex items-center gap-1.5 truncate text-sm font-medium text-foreground"
                    >
                        <CheckCircle2
                            v-if="modelValue === period.id"
                            class="size-3.5 shrink-0 text-primary"
                            aria-hidden="true"
                        />
                        <span class="truncate">{{ period.label }}</span>
                    </p>
                    <p
                        class="mt-0.5 truncate text-xs text-muted-foreground tabular-nums"
                    >
                        {{ typeLabel(period.type) }} · {{ period.start_date }} →
                        {{ period.end_date }}
                    </p>
                    <p
                        class="mt-0.5 text-xs text-muted-foreground tabular-nums"
                    >
                        {{ period.uploaded_sources_count }}/{{
                            period.required_sources_count
                        }}
                        fuentes ·
                        {{ period.pending_critical_incidents_count ?? 0 }}
                        incidencia(s) crítica(s)
                    </p>
                </div>
                <StatusBadge
                    class="shrink-0"
                    :status="status(period)"
                    :label="statusLabel(period)"
                />
            </button>
        </div>
        <p v-else class="px-5 py-8 text-center text-sm text-muted-foreground">
            Ningún periodo coincide con «{{ query }}». Prueba con otro nombre o
            código.
        </p>
    </section>
</template>
