<script setup lang="ts">
/**
 * FiltrosResultado — barra de filtros del resultado de efectividad en cascada
 * Sucursal → Ruta → Promotor (AppToolbar fija al hacer scroll), con las
 * acciones de exportar a la derecha y, debajo, los filtros activos.
 *
 * Se usa en pages/EfectividadCobranza/Index. Las opciones de cada selector y
 * la lista de filtros activos las calcula la página. La raíz son dos nodos
 * (barra + filtros activos) para que la barra quede fija respecto a toda la
 * sección del resultado.
 *
 * Props:
 * - opcionesSucursal / opcionesOficina / opcionesPromotor: opciones de cada selector.
 * - activos: filtros aplicados (clave, título y valor) para mostrar como chips.
 * - disabled: deshabilita selectores y chips (p. ej. mientras se recalcula).
 *
 * v-model: sucursal, oficina (ruta) y promotor.
 *
 * Emits:
 * - quitar: se pidió quitar un filtro concreto (clave).
 * - limpiar: se pidió quitar todos los filtros.
 *
 * Slots:
 * - acciones: botones a la derecha de los selectores (opcional).
 */
import { X } from 'lucide-vue-next';
import AppToolbar from '@/components/app/AppToolbar.vue';
import { Button } from '@/components/ui/button';

/** Opción de un selector. */
type Opcion = { value: string; label: string };
/** Nivel de filtro. */
type Clave = 'sucursal' | 'oficina' | 'promotor';

defineProps<{
    opcionesSucursal: Opcion[];
    opcionesOficina: Opcion[];
    opcionesPromotor: Opcion[];
    activos: Array<{ clave: Clave; titulo: string; valor: string }>;
    disabled?: boolean;
}>();

defineEmits<{ quitar: [Clave]; limpiar: [] }>();

/** Sucursal seleccionada ('' = todas). */
const sucursal = defineModel<string>('sucursal', { required: true });
/** Ruta (oficina de Lendus) seleccionada ('' = todas). */
const oficina = defineModel<string>('oficina', { required: true });
/** Promotor seleccionado ('' = todos). */
const promotor = defineModel<string>('promotor', { required: true });
</script>

<template>
    <AppToolbar sticky label="Filtrar y exportar el resultado">
        <!-- Selectores en cascada: Sucursal → Ruta → Promotor -->
        <select
            v-model="sucursal"
            class="app-select h-9 w-full sm:w-44"
            aria-label="Filtrar por sucursal"
            :disabled="disabled"
        >
            <option
                v-for="o in opcionesSucursal"
                :key="o.value"
                :value="o.value"
            >
                {{ o.label }}
            </option>
        </select>
        <select
            v-model="oficina"
            class="app-select h-9 w-[calc(50%-0.25rem)] sm:w-44"
            aria-label="Filtrar por ruta"
            :disabled="disabled"
        >
            <option
                v-for="o in opcionesOficina"
                :key="o.value"
                :value="o.value"
            >
                {{ o.label }}
            </option>
        </select>
        <select
            v-model="promotor"
            class="app-select h-9 w-[calc(50%-0.25rem)] sm:w-56"
            aria-label="Filtrar por promotor"
            :disabled="disabled"
        >
            <option
                v-for="(o, i) in opcionesPromotor"
                :key="`${i}-${o.value}`"
                :value="o.value"
            >
                {{ o.label }}
            </option>
        </select>

        <!-- Acciones opcionales del slot (exportar) -->
        <template v-if="$slots.acciones" #actions>
            <slot name="acciones" />
        </template>
    </AppToolbar>

    <!-- Filtros activos (chips) y botón para quitarlos -->
    <div
        v-if="activos.length"
        class="flex flex-wrap items-center gap-2 text-xs"
        aria-label="Filtros activos"
    >
        <span class="text-muted-foreground">Vista filtrada:</span>
        <Button
            v-for="f in activos"
            :key="f.clave"
            variant="soft"
            size="sm"
            class="h-7 gap-1 px-2 text-xs"
            :disabled="disabled"
            :aria-label="`Quitar filtro ${f.titulo} ${f.valor}`"
            @click="$emit('quitar', f.clave)"
        >
            <span class="text-muted-foreground">{{ f.titulo }}:</span>
            <span class="max-w-48 truncate font-medium">{{ f.valor }}</span>
            <X class="size-3.5" aria-hidden="true" />
        </Button>
        <Button
            variant="ghost"
            size="sm"
            class="h-7 px-2 text-xs"
            :disabled="disabled"
            @click="$emit('limpiar')"
        >
            Quitar filtros
        </Button>
        <span class="text-muted-foreground">
            Las descargas respetan estos filtros.
        </span>
    </div>
</template>
