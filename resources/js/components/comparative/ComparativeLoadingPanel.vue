<script setup lang="ts">
/**
 * ComparativeLoadingPanel — pantalla de espera mientras se arma el comparativo.
 *
 * Se usa en pages/ReportesMensuales/ComparativePreview. Muestra la etapa
 * estimada, los segundos transcurridos, una barra de avance aproximada y
 * esqueletos con la forma final (franja de KPIs y gráficas).
 *
 * Props:
 * - labelA / labelB: nombres de los periodos (opcionales, para el título).
 */
// Pantalla de carga del comparativo (16-oct-2026): la primera consulta de un
// periodo arma su radiografía completa (~10-20 s). Antes solo se veían
// esqueletos sin explicación; ahora hay mensaje, etapas y contador, y la carga
// espera lo necesario (sin tiempo límite artificial).
import { Loader2 } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { HEADLINE_METRICS } from '@/lib/comparative-metrics';

defineProps<{ labelA?: string | null; labelB?: string | null }>();

/** Segundos transcurridos desde que se montó el panel. */
const elapsed = ref(0);
let timer: ReturnType<typeof setInterval> | undefined;

/** Inicia el contador de segundos al montar y lo detiene al desmontar. */
onMounted(() => {
    timer = setInterval(() => (elapsed.value += 1), 1000);
});
onBeforeUnmount(() => clearInterval(timer));

/** Mensaje de la etapa estimada según el tiempo transcurrido (solo orientativo). */
const stage = computed(() => {
    if (elapsed.value < 4) {
        return 'Leyendo la radiografía del primer periodo…';
    }

    if (elapsed.value < 9) {
        return 'Leyendo la radiografía del segundo periodo…';
    }

    if (elapsed.value < 15) {
        return 'Calculando variaciones y gráficas…';
    }

    return 'Casi listo — los periodos con mucha información tardan un poco más.';
});
/** Avance aproximado (curva exponencial, tope 95 %) para la barra de progreso. */
const progress = computed(() =>
    Math.min(95, Math.round(100 * (1 - Math.exp(-elapsed.value / 7)))),
);
</script>

<template>
    <div class="space-y-6" role="status" aria-live="polite">
        <section class="app-section p-5">
            <div class="flex items-start gap-3">
                <Loader2
                    class="mt-0.5 size-4 shrink-0 animate-spin text-primary"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-foreground">
                        Construyendo el comparativo<template
                            v-if="labelA && labelB"
                        >
                            {{ labelA }} vs {{ labelB }}</template
                        >
                    </p>
                    <p class="mt-0.5 text-[13px] text-muted-foreground">
                        {{ stage }}
                    </p>
                </div>
                <span
                    class="shrink-0 text-xs font-medium text-muted-foreground tabular-nums"
                    >{{ elapsed }} s</span
                >
            </div>
            <div
                class="mt-4 h-1.5 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                aria-label="Avance aproximado"
                :aria-valuenow="progress"
                aria-valuemin="0"
                aria-valuemax="100"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width] duration-1000 ease-out"
                    :style="{ width: `${progress}%` }"
                />
            </div>
            <p class="app-help mt-2">
                La primera consulta de cada periodo puede tardar unos segundos;
                después queda lista al instante. No cierres la ventana.
            </p>
        </section>

        <AppKpiStrip :columns="4" aria-hidden="true">
            <AppKpi
                v-for="label in HEADLINE_METRICS"
                :key="label"
                :label="label"
                loading
            />
        </AppKpiStrip>

        <div class="grid gap-4 xl:grid-cols-2" aria-hidden="true">
            <Skeleton v-for="i in 2" :key="i" class="h-[380px] rounded-xl" />
        </div>
    </div>
</template>
