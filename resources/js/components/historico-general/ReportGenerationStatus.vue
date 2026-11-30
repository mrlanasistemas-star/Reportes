<script setup lang="ts">
/**
 * Tarjeta de estado de la generación de la Radiografía de un periodo: fallida (con botón
 * de reintento y detalle técnico colapsable con el id del run), en proceso, completada o
 * pendiente. Props: `period` (radiography_run_status, radiography_running,
 * radiography_ready, radiography_run_log, radiography_run_id). Emits: `retry`. No llama rutas.
 */
import {
    AlertCircle,
    CheckCircle2,
    ChevronDown,
    Clock3,
    Loader2,
    MailCheck,
    RefreshCw,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import StatusBadge from './StatusBadge.vue';

/** Props: periodo con los campos de estado del run de radiografía. */
const props = defineProps<{ period: any }>();
/** `retry`: el usuario pidió reintentar la generación. */
const emit = defineEmits<{ (e: 'retry'): void }>();

/** Muestra/oculta el detalle técnico del error. */
const showTechDetail = ref(false);

/** El último run terminó en 'failed'. */
const isFailed = computed(
    () => props.period?.radiography_run_status === 'failed',
);
/** Hay una generación en curso. */
const isRunning = computed(() => props.period?.radiography_running);
/** El reporte quedó listo (tiene prioridad sobre un run fallido). */
const isSuccess = computed(() => props.period?.radiography_ready);

/** Código para StatusBadge: completed > running > error > pending. */
const statusKey = computed(() => {
    if (isSuccess.value) {
        return 'completed';
    }

    if (isRunning.value) {
        return 'running';
    }

    if (isFailed.value) {
        return 'error';
    }

    return 'pending';
});

/** Mensaje público del run (log visible al usuario). */
const publicLog = computed(() => props.period?.radiography_run_log ?? '');
</script>

<template>
    <section class="app-section p-5">
        <!-- Estado fallido — solo si el reporte no quedó listo realmente -->
        <template v-if="isFailed && !isSuccess">
            <div
                class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between sm:gap-6"
            >
                <div class="flex min-w-0 gap-3">
                    <div
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-danger-soft text-danger"
                        aria-hidden="true"
                    >
                        <AlertCircle class="size-[18px]" />
                    </div>
                    <div class="min-w-0">
                        <p class="text-xs text-muted-foreground">
                            Estado de generación
                        </p>
                        <h3 class="app-section-title mt-0.5">
                            La generación falló
                        </h3>
                        <p
                            class="mt-1 text-sm leading-relaxed whitespace-pre-line text-muted-foreground"
                        >
                            {{
                                publicLog ||
                                'No se pudo generar la Radiografía. Revisa las fuentes cargadas e inténtalo nuevamente.'
                            }}
                        </p>
                        <p
                            v-if="period?.radiography_run_finished_at"
                            class="mt-1 text-xs text-muted-foreground tabular-nums"
                        >
                            Falló el {{ period.radiography_run_finished_at }}
                        </p>
                    </div>
                </div>
                <StatusBadge status="error" class="self-start" />
            </div>

            <!-- Acciones -->
            <div class="mt-4 flex flex-wrap items-center gap-2 sm:pl-12">
                <Button type="button" @click="emit('retry')">
                    <RefreshCw aria-hidden="true" />
                    Reintentar generación
                </Button>

                <Button
                    type="button"
                    variant="ghost"
                    :aria-expanded="showTechDetail"
                    @click="showTechDetail = !showTechDetail"
                >
                    <ChevronDown
                        class="transition-transform duration-150"
                        :class="{ 'rotate-180': showTechDetail }"
                        aria-hidden="true"
                    />
                    Ver detalle técnico
                </Button>
            </div>

            <!-- Detalle técnico colapsable -->
            <div
                v-if="showTechDetail"
                class="mt-3 rounded-lg border border-border bg-muted/40 p-4 text-xs text-muted-foreground sm:ml-12"
            >
                <p class="font-medium text-foreground">
                    Información de referencia
                </p>
                <p class="mt-1 tabular-nums">
                    Código de referencia: Run #{{
                        period?.radiography_run_id ?? '—'
                    }}
                </p>
                <p class="mt-1">
                    El equipo técnico puede consultar el error completo en los
                    logs del sistema usando este código.
                </p>
            </div>
        </template>

        <!-- Estado normal (en progreso / completado / pendiente) -->
        <template v-else>
            <div
                class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between sm:gap-6"
            >
                <div class="flex min-w-0 gap-3">
                    <div
                        class="flex size-9 shrink-0 items-center justify-center rounded-lg"
                        :class="
                            isSuccess
                                ? 'bg-success-soft text-success'
                                : isRunning
                                  ? 'bg-info-soft text-info'
                                  : 'bg-muted text-muted-foreground'
                        "
                        aria-hidden="true"
                    >
                        <CheckCircle2 v-if="isSuccess" class="size-[18px]" />
                        <Loader2
                            v-else-if="isRunning"
                            class="size-[18px] animate-spin"
                        />
                        <Clock3 v-else class="size-[18px]" />
                    </div>
                    <div
                        class="min-w-0"
                        :aria-live="isRunning ? 'polite' : undefined"
                    >
                        <p class="text-xs text-muted-foreground">
                            Estado de generación
                        </p>
                        <h3 class="app-section-title mt-0.5">
                            {{ publicLog || 'Sin generación en curso' }}
                        </h3>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Cuando el job termine, el usuario recibirá un correo
                            y el reporte quedará en Reportes mensuales.
                        </p>
                    </div>
                </div>
                <StatusBadge :status="statusKey" class="self-start" />
            </div>
            <div class="app-banner app-banner-info mt-4">
                <MailCheck aria-hidden="true" />
                <p>
                    Te avisaremos por correo cuando la Radiografía esté lista o
                    si falla.
                </p>
            </div>
        </template>
    </section>
</template>
