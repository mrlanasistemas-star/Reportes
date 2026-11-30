<script setup lang="ts">
/**
 * SelectorModalidad — grupo de opciones tipo radio para elegir la modalidad
 * del cálculo de efectividad (Diario, Acumulado, Semanal o Mensual).
 *
 * Usa radios nativos (ocultos visualmente): las flechas del teclado cambian de
 * opción y el lector de pantalla anuncia el grupo «Modalidad».
 *
 * Se usa en pages/EfectividadCobranza/Index.
 *
 * Props:
 * - disabled: bloquea el cambio de modalidad.
 *
 * v-model: modalidad seleccionada (Modo).
 */
import {
    CalendarCheck,
    CalendarDays,
    CalendarRange,
    Sun,
} from 'lucide-vue-next';
import type { Modo } from './types';

defineProps<{ disabled?: boolean }>();

/** Modalidad seleccionada (v-model del componente). */
const modo = defineModel<Modo>({ required: true });

/** Modalidades disponibles con título, explicación e icono. */
const MODOS: Array<{
    valor: Modo;
    titulo: string;
    texto: string;
    icono: typeof Sun;
}> = [
    {
        valor: 'DIARIO',
        titulo: 'Diario',
        texto: 'Cobranza de un solo día. Usa la cartera del día anterior como base y la cartera de ese día.',
        icono: Sun,
    },
    {
        valor: 'ACUMULADO',
        titulo: 'Acumulado',
        texto: 'Del lunes de la semana hasta el día elegido.',
        icono: CalendarCheck,
    },
    {
        valor: 'SEMANAL',
        titulo: 'Semanal',
        texto: 'Lunes a domingo. Requiere las 8 carteras (domingo base a domingo de corte).',
        icono: CalendarDays,
    },
    {
        valor: 'MENSUAL',
        titulo: 'Mensual',
        texto: 'Suma las semanas completas del mes. Los saldos de atraso/vencido son los del último corte.',
        icono: CalendarRange,
    },
];
</script>

<template>
    <fieldset :disabled="disabled" class="min-w-0">
        <legend class="sr-only">Modalidad</legend>
        <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
            <label
                v-for="m in MODOS"
                :key="m.valor"
                class="relative flex cursor-pointer gap-3 rounded-lg border p-3.5 transition-colors duration-150 has-[input:disabled]:cursor-not-allowed has-[input:disabled]:opacity-50 has-[input:focus-visible]:ring-2 has-[input:focus-visible]:ring-ring has-[input:focus-visible]:ring-offset-2 has-[input:focus-visible]:ring-offset-card"
                :class="
                    modo === m.valor
                        ? 'border-primary/50 bg-selected'
                        : 'border-border hover:border-foreground/15 hover:bg-hover'
                "
            >
                <input
                    v-model="modo"
                    type="radio"
                    name="modalidad-efectividad"
                    :value="m.valor"
                    class="sr-only"
                />
                <component
                    :is="m.icono"
                    class="mt-0.5 size-4 shrink-0"
                    :class="
                        modo === m.valor
                            ? 'text-primary'
                            : 'text-muted-foreground'
                    "
                    aria-hidden="true"
                />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium text-foreground">{{
                        m.titulo
                    }}</span>
                    <span
                        class="mt-0.5 block text-xs leading-relaxed text-muted-foreground"
                        >{{ m.texto }}</span
                    >
                </span>
                <!-- Indicador de radio -->
                <span
                    class="mt-0.5 grid size-4 shrink-0 place-items-center rounded-full border transition-colors duration-150"
                    :class="
                        modo === m.valor
                            ? 'border-primary bg-primary'
                            : 'border-input bg-card'
                    "
                    aria-hidden="true"
                >
                    <span
                        v-if="modo === m.valor"
                        class="size-1.5 rounded-full bg-primary-foreground"
                    />
                </span>
            </label>
        </div>
    </fieldset>
</template>
