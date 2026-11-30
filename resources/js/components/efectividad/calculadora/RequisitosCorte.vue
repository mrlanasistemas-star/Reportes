<script setup lang="ts">
/**
 * RequisitosCorte — archivos que necesita el corte elegido (carteras e
 * ingresos) y cuáles ya están disponibles o faltan.
 *
 * Se usa en pages/EfectividadCobranza/Index, dentro del paso 3. Si todavía no
 * hay un corte que mostrar, enseña la guía de qué cargar para la modalidad.
 *
 * Props:
 * - modo: modalidad seleccionada (diario, acumulado, semanal o mensual).
 * - opcion: corte elegido con sus requisitos; null si aún no hay corte.
 */
import {
    CheckCircle2,
    CircleDashed,
    Info,
    Receipt,
    Wallet,
} from 'lucide-vue-next';
import { Badge } from '@/components/ui/badge';
import type { Modo, OpcionCorte } from './types';

defineProps<{ modo: Modo; opcion: OpcionCorte | null }>();

/** Qué pide cada modalidad cuando aún no hay un corte que mostrar. */
const GUIA: Record<Modo, string> = {
    DIARIO: 'Carga la cartera del domingo base, las carteras hasta el día que quieres calcular y un Ingresos Cobranza que incluya ese día.',
    ACUMULADO:
        'Carga las carteras del domingo base hasta el día elegido y un Ingresos Cobranza que cubra del lunes a ese día.',
    SEMANAL:
        'Carga las 8 carteras (domingo base, lunes a sábado y domingo de cierre) y el Ingresos Cobranza de lunes a domingo.',
    MENSUAL:
        'Carga las semanas completas del mes (8 carteras por semana) y sus Ingresos Cobranza.',
};
</script>

<template>
    <div aria-live="polite">
        <template v-if="opcion">
            <!-- Corte con su estado (listo / faltan ingresos / faltan carteras) -->
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm font-medium text-foreground">
                    {{ opcion.titulo }}
                </p>
                <Badge :variant="opcion.listo ? 'success' : 'warning'">
                    {{
                        opcion.listo
                            ? 'Listo para calcular'
                            : opcion.estado === 'faltan_ingresos'
                              ? 'Faltan ingresos'
                              : 'Faltan carteras'
                    }}
                </Badge>
            </div>

            <!-- Requisitos con palomita (disponible) o círculo punteado (faltante) -->
            <ul
                class="mt-3 grid gap-x-6 gap-y-2.5 border-t border-border pt-3 sm:grid-cols-2 lg:grid-cols-3"
            >
                <li
                    v-for="r in opcion.requisitos"
                    :key="r.tipo + r.etiqueta"
                    class="flex min-w-0 items-start gap-2"
                >
                    <CheckCircle2
                        v-if="r.disponible"
                        class="mt-0.5 size-4 shrink-0 text-success"
                        aria-label="Disponible"
                    />
                    <CircleDashed
                        v-else
                        class="mt-0.5 size-4 shrink-0 text-warning"
                        aria-label="Faltante"
                    />
                    <div class="min-w-0">
                        <p
                            class="flex items-center gap-1.5 text-[13px] font-medium text-foreground"
                        >
                            <Receipt
                                v-if="r.tipo === 'ingresos'"
                                class="size-3.5 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Wallet
                                v-else-if="r.tipo === 'cartera'"
                                class="size-3.5 text-muted-foreground"
                                aria-hidden="true"
                            />
                            {{ r.etiqueta }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{
                                r.detalle ??
                                (r.disponible ? 'Disponible' : 'Faltante')
                            }}
                        </p>
                    </div>
                </li>
            </ul>

            <!-- Mensaje final: todo listo o qué falta -->
            <p
                class="mt-3 text-[13px]"
                :class="
                    opcion.listo ? 'text-success' : 'font-medium text-warning'
                "
            >
                {{
                    opcion.listo
                        ? 'Tienes todos los archivos que necesita este corte.'
                        : opcion.falta
                }}
            </p>
        </template>
        <p v-else class="flex items-start gap-2 text-sm text-muted-foreground">
            <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            {{ GUIA[modo] }}
        </p>
    </div>
</template>
