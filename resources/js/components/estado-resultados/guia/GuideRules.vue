<script setup lang="ts">
/**
 * GuideRules — bloque corto «Reglas automáticas».
 *
 * Se usa en Pages/EstadoResultados/Guia. Explica el Catálogo de conceptos y el
 * interruptor «Aplicar a los siguientes»: se define una vez a dónde va un
 * texto del estado de cuenta y el sistema lo aplica solo.
 */
import { ArrowRight, Percent, Wand2 } from 'lucide-vue-next';
</script>

<template>
    <section
        class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5"
        aria-labelledby="guide-rules-title"
    >
        <h2
            id="guide-rules-title"
            class="flex items-center gap-2 text-base font-extrabold tracking-tight uppercase sm:text-lg"
        >
            <span
                class="grid size-8 place-items-center rounded-xl bg-gradient-to-br from-emerald-500 to-cyan-500 text-white"
            >
                <Wand2 class="size-4" />
            </span>
            Reglas automáticas
        </h2>
        <div class="mt-4 grid gap-3 md:grid-cols-2">
            <div class="rounded-xl bg-muted/50 p-4 text-sm">
                <p class="font-semibold">Se define una sola vez</p>
                <p class="mt-1 text-muted-foreground">
                    En
                    <strong
                        >Estado de Resultados → Catálogo de conceptos</strong
                    >
                    (o con el interruptor
                    <strong>«Aplicar a los siguientes»</strong>
                    al clasificar un movimiento) dices que un texto del estado
                    de cuenta va a un destino.
                </p>
                <p
                    class="mt-3 flex flex-wrap items-center gap-2 text-xs font-medium"
                >
                    <span
                        class="rounded-md bg-card px-2 py-1 ring-1 ring-border"
                        >«PAGO CREDITO»</span
                    >
                    <ArrowRight class="size-3.5 text-emerald-600" />
                    <span
                        class="rounded-md bg-emerald-100 px-2 py-1 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-100"
                        >su destino</span
                    >
                </p>
                <p class="mt-3 text-muted-foreground">
                    El sistema lo aplica solo a todos los movimientos iguales en
                    este periodo y en los siguientes.
                </p>
            </div>
            <div class="rounded-xl bg-muted/50 p-4 text-sm">
                <p class="flex items-center gap-2 font-semibold">
                    <Percent class="size-4 text-teal-600 dark:text-teal-400" />
                    Pagos de crédito
                </p>
                <p class="mt-1 text-muted-foreground">
                    Se indica cuánto del pago es
                    <strong>interés o comisión</strong>
                    (porcentaje o monto fijo): esa parte entra al paso 4.
                </p>
                <p class="mt-2 text-muted-foreground">
                    El resto es <strong>capital</strong> y queda fuera del
                    Estado de Resultados.
                </p>
            </div>
        </div>
    </section>
</template>
