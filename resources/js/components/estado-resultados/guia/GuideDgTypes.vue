<script setup lang="ts">
/**
 * GuideDgTypes — bloque «Los 3 tipos de retiro de Dirección General».
 *
 * Se usa en Pages/EstadoResultados/Guia. Los tres se restan después de la
 * Utilidad neta en la misma línea «Retiros de Dirección General y socios»;
 * ninguno toca el EBITDA. La diferencia solo sirve para saber QUÉ se llevó
 * Dirección General.
 */
import { HandCoins, Info } from 'lucide-vue-next';
import { DG_TYPES } from './guideData';
</script>

<template>
    <section
        class="rounded-2xl border bg-card p-4 shadow-sm sm:p-5"
        aria-labelledby="guide-dg-title"
    >
        <h2
            id="guide-dg-title"
            class="flex items-center gap-2 text-base font-extrabold tracking-tight uppercase sm:text-lg"
        >
            <span
                class="grid size-8 place-items-center rounded-xl bg-gradient-to-br from-emerald-500 to-cyan-500 text-white"
            >
                <HandCoins class="size-4" />
            </span>
            Los 3 tipos de retiro de Dirección General
        </h2>
        <p
            class="mt-3 flex gap-2 rounded-xl bg-teal-50 px-3 py-2 text-sm text-teal-900 dark:bg-teal-950/30 dark:text-teal-100"
        >
            <Info class="mt-0.5 size-4 shrink-0" />
            <span>
                Los tres <strong>no tocan el EBITDA</strong> y se restan
                <strong>después de la Utilidad neta</strong>, en la misma línea
                «Retiros de Dirección General y socios». La diferencia solo
                sirve para saber <strong>qué</strong> se llevó Dirección
                General.
            </span>
        </p>
        <ul class="mt-4 grid gap-3 md:grid-cols-3">
            <li
                v-for="(type, i) in DG_TYPES"
                :key="type.key"
                class="flex flex-col rounded-xl border border-emerald-100 bg-gradient-to-b from-emerald-50/70 to-transparent p-4 dark:border-emerald-900/40 dark:from-emerald-950/30"
            >
                <span
                    class="mb-2 grid size-7 place-items-center rounded-full bg-gradient-to-br from-green-500 to-emerald-600 text-xs font-bold text-white"
                    aria-hidden="true"
                    >{{ i + 1 }}</span
                >
                <p class="text-sm font-bold">{{ type.title }}</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ type.text }}
                </p>
                <p class="mt-2 text-xs text-muted-foreground italic">
                    {{ type.examples }}
                </p>
            </li>
        </ul>
    </section>
</template>
