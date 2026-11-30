<script setup lang="ts">
/**
 * PasoCalculadora — sección numerada de un paso del asistente de la calculadora
 * de efectividad (número discreto o palomita, título y descripción).
 *
 * Se usa en pages/EfectividadCobranza/Index para cada paso del flujo.
 *
 * Props:
 * - numero: número del paso (también forma el id del título para accesibilidad).
 * - titulo: título del paso.
 * - descripcion: texto de apoyo bajo el título (opcional).
 * - estado: completo, activo (resaltado) o pendiente.
 *
 * Slots:
 * - default: contenido del paso.
 * - acciones: botones a la derecha del encabezado (opcional).
 * - pie: franja inferior con la acción del paso (opcional).
 */
import { Check } from 'lucide-vue-next';

defineProps<{
    numero: number;
    titulo: string;
    descripcion?: string;
    /** completo = paso resuelto · activo = paso actual · pendiente = aún no disponible. */
    estado: 'completo' | 'activo' | 'pendiente';
}>();
</script>

<template>
    <section
        class="app-section overflow-hidden"
        :aria-labelledby="`paso-${numero}`"
    >
        <!-- Encabezado: indicador del paso, título, descripción y acciones -->
        <header
            class="flex flex-col gap-3 border-b border-border px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between"
        >
            <div class="flex min-w-0 items-start gap-3">
                <span
                    class="mt-px grid size-6 shrink-0 place-items-center rounded-sm border text-xs font-semibold tabular-nums transition-colors duration-150"
                    :class="{
                        'border-transparent bg-selected text-primary':
                            estado === 'completo',
                        'border-primary text-primary': estado === 'activo',
                        'border-border text-muted-foreground':
                            estado === 'pendiente',
                    }"
                    aria-hidden="true"
                >
                    <Check
                        v-if="estado === 'completo'"
                        class="size-3.5"
                        stroke-width="2.5"
                    />
                    <template v-else>{{ numero }}</template>
                </span>
                <div class="min-w-0">
                    <h2
                        :id="`paso-${numero}`"
                        class="app-section-title"
                        :class="
                            estado === 'pendiente'
                                ? 'text-muted-foreground'
                                : ''
                        "
                    >
                        <span class="sr-only">Paso {{ numero }}: </span
                        >{{ titulo }}
                        <span v-if="estado === 'completo'" class="sr-only">
                            (completado)</span
                        >
                    </h2>
                    <p
                        v-if="descripcion"
                        class="mt-0.5 text-[13px] leading-relaxed text-muted-foreground"
                    >
                        {{ descripcion }}
                    </p>
                </div>
            </div>
            <div
                v-if="$slots.acciones"
                class="flex shrink-0 flex-wrap gap-2 pl-9 sm:pl-0"
            >
                <slot name="acciones" />
            </div>
        </header>

        <!-- Contenido del paso -->
        <div class="space-y-5 p-5">
            <slot />
        </div>

        <!-- Pie con la acción del paso -->
        <div
            v-if="$slots.pie"
            class="border-t border-border bg-muted/40 px-5 py-3.5"
        >
            <slot name="pie" />
        </div>
    </section>
</template>
