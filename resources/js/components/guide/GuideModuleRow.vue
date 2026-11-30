<script setup lang="ts">
/**
 * GuideModuleRow — fila de un módulo en el Centro de ayuda
 * (pages/SystemGuide/Index), dentro de una lista con divisores.
 *
 * Muestra el icono, el nombre, la descripción, qué datos usa y qué hacer si
 * falta información (GuideModuleFacts), sus temas y los botones para iniciar
 * el recorrido en pantalla o abrir su paso del manual.
 *
 * Props:
 * - module: definición del módulo (tour/modules.ts).
 *
 * Emits:
 * - tour(id): iniciar el recorrido con ese id.
 * - manual(step): abrir el manual en ese paso.
 */
import { BookOpen, PlayCircle } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import type { GuideModule } from '@/tour/modules';
import GuideModuleFacts from './GuideModuleFacts.vue';

defineProps<{ module: GuideModule }>();
const emit = defineEmits<{ tour: [id: string]; manual: [step: string] }>();
</script>

<template>
    <article
        class="grid gap-4 px-4 py-5 sm:px-5 md:grid-cols-[minmax(0,1fr)_auto] md:gap-8"
    >
        <div class="flex min-w-0 gap-3">
            <component
                :is="module.icon"
                class="mt-0.5 size-[18px] shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
            <div class="min-w-0">
                <h3 class="text-sm font-semibold text-foreground">
                    {{ module.label }}
                </h3>
                <p
                    class="mt-0.5 max-w-prose text-sm leading-relaxed text-muted-foreground"
                >
                    {{ module.description }}
                </p>
                <GuideModuleFacts class="mt-3 max-w-prose" :module="module" />
                <div
                    v-if="module.topics.length"
                    class="mt-3 flex flex-wrap gap-1.5"
                >
                    <span
                        v-for="t in module.topics"
                        :key="t"
                        class="app-pill app-pill-muted"
                        >{{ t }}</span
                    >
                </div>
            </div>
        </div>
        <div
            v-if="module.tourId || module.manualStep"
            class="flex flex-wrap items-start gap-2 pl-[30px] md:flex-col md:items-stretch md:pl-0"
        >
            <Button
                v-if="module.tourId"
                type="button"
                variant="outline"
                size="sm"
                @click="emit('tour', module.tourId)"
            >
                <PlayCircle aria-hidden="true" /> Recorrido en pantalla
            </Button>
            <Button
                v-if="module.manualStep"
                type="button"
                variant="ghost"
                size="sm"
                @click="emit('manual', module.manualStep)"
            >
                <BookOpen aria-hidden="true" /> Ver en el manual
            </Button>
        </div>
    </article>
</template>
