<script setup lang="ts">
/**
 * ErSectionNav — navegación de dos niveles del Estado de Resultados (fija al hacer scroll).
 *
 * Se usa en pages/EstadoResultados/Index. Arriba, las cuatro secciones («Resultado»,
 * «Movimientos», «Cierre del mes», «Configuración») como control segmentado con la
 * suma de pendientes de cada una; abajo, las pestañas de la sección activa (ErTabs).
 * En móvil ambas filas se desplazan en horizontal.
 *
 * Props:
 * - sections: secciones con sus pestañas e insignias (useErSections).
 * - activeSection: clave de la sección activa.
 *
 * v-model: clave de la pestaña activa.
 *
 * Emits:
 * - section(key): el usuario eligió otra sección.
 */
import { computed } from 'vue';
import type {
    ErSection,
    ErSectionKey,
} from '@/composables/estado-resultados/useErSections';
import ErTabs from './ErTabs.vue';

const props = defineProps<{
    sections: ErSection[];
    activeSection: ErSectionKey;
}>();
const tab = defineModel<string>({ required: true });
defineEmits<{ section: [key: ErSectionKey] }>();

/** Sección activa completa (sus pestañas forman la fila inferior). */
const current = computed(
    () =>
        props.sections.find((s) => s.key === props.activeSection) ??
        props.sections[0],
);
</script>

<template>
    <div
        class="sticky top-0 z-(--z-sticky) -mx-4 border-b bg-background/90 px-4 pt-2 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8"
    >
        <!-- Nivel 1: secciones -->
        <div class="flex items-center gap-3">
            <nav
                aria-label="Secciones del Estado de Resultados"
                class="-mx-1 flex min-w-0 gap-1 overflow-x-auto px-1 py-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
            >
                <div class="flex shrink-0 gap-1 rounded-xl bg-muted/70 p-1">
                    <button
                        v-for="s in sections"
                        :id="`er-section-${s.key}`"
                        :key="s.key"
                        type="button"
                        class="flex h-9 shrink-0 items-center gap-2 rounded-lg px-3 text-sm font-medium whitespace-nowrap transition-[color,background-color,box-shadow] duration-150 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        :class="
                            s.key === activeSection
                                ? 'bg-card text-foreground shadow-soft-xs'
                                : 'text-muted-foreground hover:bg-card/60 hover:text-foreground'
                        "
                        :aria-current="
                            s.key === activeSection ? 'page' : undefined
                        "
                        :title="s.hint"
                        @click="$emit('section', s.key)"
                    >
                        <component
                            :is="s.icon"
                            class="size-4"
                            :class="
                                s.key === activeSection ? 'text-primary' : ''
                            "
                            aria-hidden="true"
                        />
                        {{ s.label }}
                        <span
                            v-if="s.badge"
                            class="min-w-5 rounded-sm px-1.5 py-px text-center text-[11px] font-semibold tabular-nums"
                            :class="
                                s.tone === 'bad'
                                    ? 'bg-danger-soft text-danger'
                                    : 'bg-warning-soft text-warning'
                            "
                            aria-hidden="true"
                            >{{ s.badge > 99 ? '99+' : s.badge }}</span
                        >
                        <span v-if="s.badge" class="sr-only"
                            >(pendientes: {{ s.badgeLabel }})</span
                        >
                    </button>
                </div>
            </nav>
            <p
                class="hidden min-w-0 truncate text-xs text-muted-foreground lg:block"
            >
                {{ current?.hint }}
            </p>
        </div>

        <!-- Nivel 2: pestañas de la sección activa -->
        <ErTabs
            v-if="current"
            v-model="tab"
            :tabs="current.tabs"
            :label="`Pestañas de ${current.label}`"
        />
    </div>
</template>
