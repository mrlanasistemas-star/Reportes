<script setup lang="ts">
/**
 * GuideOutside — bloque «No va dentro del Estado de Resultados».
 *
 * Se usa en Pages/EstadoResultados/Guia. CAPEX, pago de capital de deuda,
 * gastos personales de socios/CEO (aquí: retiros después de la utilidad) y
 * lo que se controla en flujo y balance.
 */
import { CircleX } from 'lucide-vue-next';
import { OUTSIDE } from './guideData';
</script>

<template>
    <section
        class="rounded-2xl border border-rose-200 bg-rose-50/60 p-4 shadow-sm sm:p-5 dark:border-rose-900/50 dark:bg-rose-950/20"
        aria-labelledby="guide-outside-title"
    >
        <h2
            id="guide-outside-title"
            class="mb-4 flex items-center gap-2 text-base font-extrabold tracking-tight uppercase sm:text-lg"
        >
            <CircleX
                class="size-7 shrink-0 fill-rose-500 text-white dark:text-rose-950"
            />
            No va dentro del Estado de Resultados
        </h2>
        <ul class="grid gap-3 sm:grid-cols-2">
            <li
                v-for="item in OUTSIDE"
                :key="item.title"
                class="rounded-xl bg-card p-3 shadow-xs ring-1 ring-rose-100 dark:ring-rose-900/40"
            >
                <div class="flex items-center gap-2">
                    <component
                        :is="item.icon"
                        class="size-5 shrink-0 text-slate-700 dark:text-slate-300"
                        aria-hidden="true"
                    />
                    <p class="text-sm font-bold">{{ item.title }}</p>
                </div>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ item.text }}
                </p>
            </li>
        </ul>
    </section>
</template>
