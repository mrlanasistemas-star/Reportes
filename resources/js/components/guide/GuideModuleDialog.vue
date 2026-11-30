<script setup lang="ts">
/**
 * GuideModuleDialog — detalle de un módulo del Centro de ayuda
 * (pages/SystemGuide/Index): qué hace, qué necesita, qué hacer si algo falta,
 * temas y accesos (recorrido guiado, ir al módulo, ver en el manual).
 *
 * Props:
 * - module: módulo a mostrar (null = cerrado).
 *
 * Emits:
 * - close(): se cerró el diálogo.
 * - tour(id): iniciar el recorrido guiado con ese id.
 * - manual(step): abrir el manual en ese paso.
 */
import { Link } from '@inertiajs/vue3';
import { ArrowUpRight, BookOpen, PlayCircle } from 'lucide-vue-next';
import { ref, watch } from 'vue';
import GuideModuleDetail from '@/components/guide/GuideModuleDetail.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import type { GuideModule } from '@/tour/modules';

const props = defineProps<{ module: GuideModule | null }>();
const emit = defineEmits<{
    close: [];
    tour: [id: string];
    manual: [step: string];
}>();

/**
 * Último módulo mostrado: se conserva mientras el diálogo hace su animación
 * de salida, para que el contenido no desaparezca antes que la ventana.
 */
const shown = ref<GuideModule | null>(props.module);

watch(
    () => props.module,
    (m) => {
        if (m) {
            shown.value = m;
        }
    },
);
</script>

<template>
    <Dialog
        :open="module !== null"
        @update:open="(open) => !open && emit('close')"
    >
        <DialogContent
            v-if="shown"
            class="max-h-[90vh] gap-0 overflow-y-auto p-0 sm:max-w-2xl"
        >
            <div class="flex items-start gap-4 p-5 pr-12 sm:p-6 sm:pr-14">
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-selected text-primary"
                    aria-hidden="true"
                >
                    <component :is="shown.icon" class="size-5" />
                </span>
                <div class="min-w-0">
                    <DialogTitle
                        class="text-lg font-semibold tracking-[-0.015em] text-foreground"
                    >
                        {{ shown.label }}
                    </DialogTitle>
                    <DialogDescription
                        class="mt-1 max-w-[60ch] text-[15px] leading-6 text-muted-foreground"
                    >
                        {{ shown.description }}
                    </DialogDescription>
                    <ul
                        v-if="shown.topics.length"
                        class="mt-3 flex flex-wrap gap-1.5"
                        aria-label="Temas"
                    >
                        <li
                            v-for="t in shown.topics"
                            :key="t"
                            class="app-pill app-pill-muted"
                        >
                            {{ t }}
                        </li>
                    </ul>
                </div>
            </div>

            <div class="border-t border-border p-5 sm:p-6">
                <GuideModuleDetail :module="shown" />
            </div>

            <div
                v-if="shown.tourId || shown.paths.length || shown.manualStep"
                class="flex flex-col-reverse gap-2 border-t border-border bg-muted/40 px-5 py-4 sm:flex-row sm:items-center sm:justify-end sm:px-6"
            >
                <Button
                    v-if="shown.manualStep"
                    type="button"
                    variant="ghost"
                    @click="emit('manual', shown.manualStep)"
                >
                    <BookOpen aria-hidden="true" /> Ver en el manual
                </Button>
                <Button v-if="shown.paths.length" variant="outline" as-child>
                    <Link :href="shown.paths[0]">
                        Ir al módulo <ArrowUpRight aria-hidden="true" />
                    </Link>
                </Button>
                <Button
                    v-if="shown.tourId"
                    type="button"
                    @click="emit('tour', shown.tourId)"
                >
                    <PlayCircle aria-hidden="true" /> Recorrido guiado
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
