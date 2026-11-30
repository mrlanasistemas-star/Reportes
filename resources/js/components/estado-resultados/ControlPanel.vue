<script setup lang="ts">
/**
 * ControlPanel — pestaña de control técnico del Estado de Resultados.
 *
 * La usa la página EstadoResultados/Index. Muestra el hash del dataset (el
 * mismo que va en el Excel y el PDF), la versión de reglas y la tolerancia de
 * fechas; la tabla de validaciones matemáticas (esperado, calculado,
 * diferencia y si cuadra en $0.00); el estado del último procesamiento de la
 * conciliación y la bitácora de exportaciones.
 *
 * Props:
 * - dataset: dataset del reporte (meta, validaciones y fuentes).
 */
import { CheckCircle2, Download, Fingerprint, XCircle } from 'lucide-vue-next';
import { computed } from 'vue';
import StatusBadge from './StatusBadge.vue';
import { mxn } from './types';
import type { Dataset } from './types';

const props = defineProps<{ dataset: Dataset }>();

/** Número de validaciones que cuadran. */
const okCount = computed(() => props.dataset.checks.filter((c) => c.ok).length);
/** Estado del procesamiento de la conciliación del periodo. */
const proc = computed(() => props.dataset.sources.procesamiento);
</script>

<template>
    <div class="space-y-4">
        <div
            class="rounded-xl border bg-foreground p-4 text-background shadow-soft-xs"
        >
            <p
                class="flex items-center gap-1.5 text-xs font-semibold opacity-90"
            >
                <Fingerprint class="size-4" /> Hash del dataset
            </p>
            <p class="mt-1 font-mono text-xs break-all">
                {{ dataset.meta.dataset_hash }}
            </p>
            <p class="mt-2 text-xs opacity-85">
                El mismo hash aparece en el Excel (hoja FUENTES Y CONTROL) y en
                el PDF: web = Excel = PDF. Reglas
                {{ dataset.meta.rules_version }} · tolerancia de fechas
                {{ dataset.meta.tolerance_days }} día(s) · generado
                {{ dataset.meta.generated_at }}.
            </p>
        </div>

        <!-- Validaciones matemáticas -->
        <div class="overflow-hidden rounded-xl border bg-card shadow-soft-xs">
            <div class="flex items-center justify-between border-b px-4 py-2.5">
                <p class="text-sm font-semibold">Validaciones matemáticas</p>
                <span
                    class="rounded-sm px-2 py-0.5 text-xs font-semibold"
                    :class="
                        okCount === dataset.checks.length
                            ? 'bg-success-soft text-success'
                            : 'bg-danger-soft text-danger'
                    "
                    >{{ okCount }} / {{ dataset.checks.length }} en $0.00</span
                >
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-xs">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="px-3 py-1.5">Validación</th>
                            <th class="px-3 py-1.5 text-right">Esperado</th>
                            <th class="px-3 py-1.5 text-right">Calculado</th>
                            <th class="px-3 py-1.5 text-right">Diferencia</th>
                            <th class="px-3 py-1.5 text-center">OK</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="c in dataset.checks"
                            :key="c.key"
                            class="border-t"
                            :class="c.ok ? '' : 'bg-danger-soft'"
                        >
                            <td class="px-3 py-1.5">
                                {{ c.label }}
                                <span
                                    v-if="!c.ok && c.explain"
                                    class="block text-[10.5px] text-danger"
                                    >{{ c.explain }}</span
                                >
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums">
                                {{ mxn(c.expected) }}
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums">
                                {{ mxn(c.actual) }}
                            </td>
                            <td
                                class="px-3 py-1.5 text-right font-semibold tabular-nums"
                                :class="c.ok ? 'text-success' : 'text-danger'"
                            >
                                {{ mxn(c.difference) }}
                            </td>
                            <td class="px-3 py-1.5 text-center">
                                <CheckCircle2
                                    v-if="c.ok"
                                    class="mx-auto size-4 text-success"
                                />
                                <XCircle
                                    v-else
                                    class="mx-auto size-4 text-danger"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Procesamiento y exportaciones -->
        <div class="grid gap-3 lg:grid-cols-2">
            <div class="rounded-xl border bg-card p-4 shadow-soft-xs">
                <p class="mb-2 text-sm font-semibold">Procesamiento</p>
                <StatusBadge :status="proc.status" />
                <p
                    v-if="proc.last_run"
                    class="mt-2 text-xs text-muted-foreground"
                >
                    Último: {{ proc.last_run.at ?? '—' }} por
                    {{ proc.last_run.user ?? '—' }} · reglas
                    {{ proc.last_run.rules_version }} ·
                    {{ proc.last_run.status }}
                    <span v-if="proc.last_run.error" class="block text-danger"
                        >El último procesamiento no terminó. Vuelve a procesar
                        la conciliación; si se repite, avisa a sistemas.</span
                    >
                </p>
                <p v-else class="mt-2 text-xs text-muted-foreground">
                    Aún no se procesa la conciliación del periodo.
                </p>
            </div>
            <div class="rounded-xl border bg-card p-4 shadow-soft-xs">
                <p class="mb-2 flex items-center gap-1.5 text-sm font-semibold">
                    <Download class="size-4" /> Exportaciones
                </p>
                <p
                    v-if="!dataset.sources.exportaciones.length"
                    class="text-xs text-muted-foreground"
                >
                    Sin exportaciones registradas.
                </p>
                <ul class="space-y-1 text-xs">
                    <li
                        v-for="(e, i) in dataset.sources.exportaciones"
                        :key="i"
                        class="flex justify-between gap-2"
                    >
                        <span
                            ><b class="uppercase">{{ e.format }}</b> ·
                            {{ e.scope }} · {{ e.user ?? '—' }}</span
                        >
                        <span class="font-mono text-muted-foreground"
                            >{{ e.at }} · {{ e.hash }}</span
                        >
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>
