<script setup lang="ts">
/**
 * GuideModuleCard — tarjeta de un módulo en el Centro de ayuda
 * (pages/SystemGuide/Index), dentro de una rejilla.
 *
 * Muestra el icono, el nombre y una línea de qué hace. Toda la tarjeta abre el
 * detalle del módulo (GuideModuleDialog); abajo, accesos directos para iniciar
 * el recorrido guiado o ir a la pantalla del módulo.
 *
 * Props:
 * - module: definición del módulo (tour/modules.ts).
 *
 * Emits:
 * - detail(): abrir el detalle del módulo.
 * - tour(id): iniciar el recorrido guiado con ese id.
 */
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight, ChevronRight, PlayCircle } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import type { GuideModule } from '@/tour/modules';

defineProps<{ module: GuideModule }>();
const emit = defineEmits<{ detail: []; tour: [id: string] }>();
</script>

<template>
    <article
        class="app-hover-lift relative flex flex-col rounded-xl border border-border bg-card transition-colors duration-150 hover:border-foreground/15"
    >
        <!-- Zona principal: abre el detalle. El ::after estira el clic a toda la tarjeta. -->
        <button
            type="button"
            class="group flex flex-1 items-start gap-3.5 rounded-xl p-4 text-left after:absolute after:inset-0 after:rounded-xl focus-visible:outline-none focus-visible:after:ring-2 focus-visible:after:ring-ring sm:p-5"
            :data-guide-detail="module.id"
            :aria-label="`Ver detalle de ${module.label}`"
            @click="emit('detail')"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-selected text-primary"
                aria-hidden="true"
            >
                <component :is="module.icon" class="size-5" />
            </span>
            <span class="min-w-0 flex-1">
                <span class="flex items-center gap-1">
                    <span
                        class="truncate text-[15px] font-semibold text-foreground"
                        >{{ module.label }}</span
                    >
                    <ChevronRight
                        class="size-4 shrink-0 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5"
                        aria-hidden="true"
                    />
                </span>
                <span
                    class="mt-1 line-clamp-2 text-sm leading-6 text-muted-foreground"
                    >{{ module.description }}</span
                >
            </span>
        </button>

        <!-- Accesos directos: por encima del área clicable de la tarjeta. -->
        <div
            v-if="module.tourId || module.paths.length"
            class="relative z-10 flex flex-wrap items-center gap-2 border-t border-border px-4 py-3 sm:px-5"
        >
            <Button
                v-if="module.tourId"
                type="button"
                variant="soft"
                size="sm"
                :data-guide-tour="module.id"
                @click="emit('tour', module.tourId)"
            >
                <PlayCircle aria-hidden="true" /> Recorrido guiado
            </Button>
            <Button
                v-if="module.paths.length"
                variant="ghost"
                size="sm"
                class="text-muted-foreground hover:text-foreground"
                as-child
            >
                <Link :href="module.paths[0]">
                    Ir al módulo <ArrowUpRight aria-hidden="true" />
                </Link>
            </Button>
        </div>
    </article>
</template>
