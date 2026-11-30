<script setup lang="ts">
/**
 * GuideManualMockup — ilustración simplificada de la pantalla de un paso del
 * manual (no son datos reales). La usa GuideManual cuando el paso tiene
 * `mockup: true` en manualSteps.ts.
 *
 * Props:
 * - step: id del paso (s3, s4, s5, s7, s8, s9, s11, s14).
 */
import {
    CheckCircle2,
    Clock,
    FileCheck2,
    Filter,
    RefreshCw,
    Search,
    Upload,
} from 'lucide-vue-next';
import GuideMockup from './GuideMockup.vue';

defineProps<{ step: string }>();

/** Título de la ventana ilustrada de cada paso. */
const TITLES: Record<string, string> = {
    s3: 'Periodos',
    s4: 'Archivos del periodo',
    s5: 'Estado de carga',
    s7: 'Configurar reporte',
    s8: 'Generar reporte',
    s9: 'Vista previa',
    s11: 'Reportes generados',
    s14: 'Comparativo mes vs mes',
};

/** Clases de una píldora seleccionada / sin seleccionar dentro de la ilustración. */
const pillOn =
    'rounded-md bg-primary px-2.5 py-1 text-[11px] font-semibold text-primary-foreground';
const pillOff =
    'rounded-md bg-card px-2.5 py-1 text-[11px] font-medium text-muted-foreground ring-1 ring-border';
</script>

<template>
    <GuideMockup :title="TITLES[step] ?? 'Pantalla'">
        <!-- Alta de periodo -->
        <template v-if="step === 's3'">
            <div class="flex items-center justify-between">
                <span class="text-xs font-semibold text-foreground"
                    >Periodos</span
                >
                <span :class="pillOn">+ Crear periodo</span>
            </div>
            <div class="mt-3 flex gap-1.5">
                <span :class="pillOn">Mensual</span>
                <span :class="pillOff">Bimestral</span>
                <span :class="pillOff">Trimestral</span>
            </div>
            <div class="mt-3 space-y-1.5">
                <div
                    v-for="m in ['Junio 2026', 'Mayo 2026', 'Abril 2026']"
                    :key="m"
                    class="flex items-center justify-between rounded-md border border-border bg-card px-3 py-2"
                >
                    <span class="text-[11px] font-semibold text-foreground">{{
                        m
                    }}</span>
                    <span
                        class="rounded-sm bg-selected px-2 py-0.5 text-[11px] font-semibold text-primary"
                        >Creado</span
                    >
                </div>
            </div>
        </template>

        <!-- Carga de archivos -->
        <template v-else-if="step === 's4'">
            <div class="grid grid-cols-2 gap-2">
                <div
                    v-for="f in ['Nómina', 'Cobranza', 'Colocación', 'Cartera']"
                    :key="f"
                    class="rounded-md border border-dashed border-border bg-card p-3 text-center"
                >
                    <FileCheck2
                        v-if="f === 'Nómina' || f === 'Colocación'"
                        class="mx-auto size-4 text-primary"
                    />
                    <Upload
                        v-else
                        class="mx-auto size-4 text-muted-foreground"
                    />
                    <p class="mt-1 text-[11px] font-semibold text-foreground">
                        {{ f }}
                    </p>
                    <p class="text-[11px] text-muted-foreground">
                        {{
                            f === 'Nómina' || f === 'Colocación'
                                ? 'Cargado'
                                : 'Pendiente'
                        }}
                    </p>
                </div>
            </div>
        </template>

        <!-- Carga de registros -->
        <template v-else-if="step === 's5'">
            <div class="space-y-1.5">
                <div
                    class="flex items-center gap-2 rounded-md border border-border bg-card px-3 py-2"
                >
                    <Clock class="size-4 text-warning" />
                    <span
                        class="text-[11px] font-semibold text-muted-foreground"
                        >Pendiente</span
                    >
                </div>
                <div
                    class="flex items-center gap-2 rounded-md border border-border bg-card px-3 py-2"
                >
                    <RefreshCw class="size-4 text-primary" />
                    <span
                        class="text-[11px] font-semibold text-muted-foreground"
                        >Procesando…</span
                    >
                </div>
                <div
                    class="flex items-center gap-2 rounded-md border border-border bg-card px-3 py-2"
                >
                    <CheckCircle2 class="size-4 text-primary" />
                    <span class="text-[11px] font-semibold text-foreground"
                        >Completado</span
                    >
                </div>
            </div>
        </template>

        <!-- Configurar reporte -->
        <template v-else-if="step === 's7'">
            <p class="text-[11px] font-medium text-muted-foreground">
                Tipo de reporte
            </p>
            <div class="mt-1.5 flex flex-wrap gap-1.5">
                <span :class="pillOn">Radiografía simple</span>
                <span :class="pillOff">Comparativo mes vs mes</span>
            </div>
            <p class="mt-3 text-[11px] font-medium text-muted-foreground">
                Alcance
            </p>
            <div class="mt-1.5 flex flex-wrap gap-1.5">
                <span :class="pillOn">General</span>
                <span :class="pillOff">Por sucursal</span>
                <span :class="pillOff">Por empleado / gestor</span>
            </div>
        </template>

        <!-- Generar reporte -->
        <template v-else-if="step === 's8'">
            <div
                class="flex items-center gap-2 rounded-md bg-selected px-3 py-2.5"
            >
                <CheckCircle2 class="size-4 text-primary" />
                <span class="text-[11px] font-semibold text-primary"
                    >Reporte generado</span
                >
            </div>
            <div class="mt-2 flex gap-1.5">
                <span
                    class="flex-1 rounded-md bg-foreground px-2 py-1.5 text-center text-[11px] font-semibold text-background"
                    >Ver resultado</span
                >
                <span :class="[pillOff, 'flex-1 text-center']">Excel</span>
                <span :class="[pillOff, 'flex-1 text-center']">PDF</span>
            </div>
        </template>

        <!-- Vista previa -->
        <template v-else-if="step === 's9'">
            <div class="flex gap-1.5 overflow-hidden">
                <span :class="pillOn">Resumen</span>
                <span :class="pillOff">Sucursales</span>
                <span :class="pillOff">Nómina</span>
                <span :class="pillOff">Mora</span>
                <span :class="pillOff">Rotación</span>
            </div>
            <div class="mt-3 grid grid-cols-3 gap-1.5">
                <div
                    v-for="k in ['Recuperación', 'Colocación', 'EBITDA']"
                    :key="k"
                    class="rounded-md border border-border bg-card p-2"
                >
                    <p class="truncate text-[11px] text-muted-foreground">
                        {{ k }}
                    </p>
                    <p class="text-[11px] font-semibold text-foreground">
                        $ · · ·
                    </p>
                </div>
            </div>
        </template>

        <!-- Reportes generados -->
        <template v-else-if="step === 's11'">
            <div class="flex items-center gap-2">
                <div
                    class="flex flex-1 items-center gap-1.5 rounded-md bg-card px-2.5 py-1.5 ring-1 ring-border"
                >
                    <Search class="size-3 text-muted-foreground" />
                    <span class="text-[11px] text-muted-foreground"
                        >Buscar reporte…</span
                    >
                </div>
                <Filter class="size-3.5 text-muted-foreground" />
            </div>
            <div class="mt-2 space-y-1.5">
                <div
                    v-for="m in ['Junio 2026', 'Mayo 2026']"
                    :key="m"
                    class="flex items-center justify-between rounded-md border border-border bg-card px-2.5 py-1.5"
                >
                    <span class="text-[11px] font-semibold text-foreground"
                        >Radiografía {{ m }}</span
                    >
                    <span
                        class="rounded-sm bg-selected px-2 py-0.5 text-[11px] font-semibold text-primary"
                        >Generado</span
                    >
                </div>
            </div>
        </template>

        <!-- Comparativos -->
        <template v-else-if="step === 's14'">
            <div
                class="overflow-x-auto rounded-md border border-border bg-card"
            >
                <table class="w-full text-[11px] tabular-nums">
                    <thead class="bg-muted text-muted-foreground">
                        <tr>
                            <th class="px-2.5 py-1.5 text-left font-medium">
                                Métrica
                            </th>
                            <th class="px-2.5 py-1.5 text-right font-medium">
                                Mayo
                            </th>
                            <th class="px-2.5 py-1.5 text-right font-medium">
                                Junio
                            </th>
                            <th class="px-2.5 py-1.5 text-right font-medium">
                                Diferencia
                            </th>
                            <th class="px-2.5 py-1.5 text-right font-medium">
                                Variación
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-t border-border">
                            <td
                                class="px-2.5 py-1.5 font-semibold text-foreground"
                            >
                                Recuperación
                            </td>
                            <td
                                class="px-2.5 py-1.5 text-right whitespace-nowrap text-muted-foreground"
                            >
                                $17,697,872
                            </td>
                            <td
                                class="px-2.5 py-1.5 text-right whitespace-nowrap text-muted-foreground"
                            >
                                $17,888,527
                            </td>
                            <td
                                class="px-2.5 py-1.5 text-right whitespace-nowrap text-success"
                            >
                                +$190,655
                            </td>
                            <td
                                class="px-2.5 py-1.5 text-right font-semibold whitespace-nowrap text-success"
                            >
                                +1.08%
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </GuideMockup>
</template>
