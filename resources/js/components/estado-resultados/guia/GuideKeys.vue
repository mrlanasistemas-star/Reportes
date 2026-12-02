<script setup lang="ts">
/**
 * GuideKeys — bloque «Claves de clasificación» (las 5 claves de la infografía).
 *
 * Se usa en Pages/EstadoResultados/Guia.
 */
import { CircleCheck } from 'lucide-vue-next';
import { KEYS } from './guideData';
</script>

<template>
    <section
        class="rounded-2xl border border-emerald-200 bg-emerald-50/60 p-4 shadow-sm sm:p-5 dark:border-emerald-900/50 dark:bg-emerald-950/20"
        aria-labelledby="guide-keys-title"
    >
        <h2
            id="guide-keys-title"
            class="mb-4 flex items-center gap-2 text-base font-extrabold tracking-tight uppercase sm:text-lg"
        >
            <CircleCheck
                class="size-7 shrink-0 fill-emerald-500 text-white dark:text-emerald-950"
            />
            Claves de clasificación
        </h2>
        <ol class="space-y-2">
            <li
                v-for="(key, i) in KEYS"
                :key="key.strong"
                class="flex items-center gap-3 rounded-xl bg-card px-3 py-2 text-sm shadow-xs ring-1 ring-emerald-100 dark:ring-emerald-900/40"
            >
                <span
                    class="grid size-7 shrink-0 place-items-center rounded-full bg-gradient-to-br from-green-500 to-emerald-600 text-xs font-bold text-white"
                    aria-hidden="true"
                    >{{ i + 1 }}</span
                >
                <span
                    ><strong class="font-bold">{{ key.strong }}</strong>
                    {{ key.rest }}</span
                >
            </li>
        </ol>
    </section>
</template>
