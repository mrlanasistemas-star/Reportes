<script setup lang="ts">
/**
 * Pantalla: GUÍA DEL SISTEMA / Centro de ayuda (/guia-sistema).
 *
 * Para qué sirve (rediseño 16-oct-2026): búsqueda de módulos/temas, un módulo
 * enfocado cuando se llega desde el botón flotante (?modulo=okr&desde=/ruta),
 * tarjetas por módulo con su recorrido guiado sobre la pantalla real y el
 * manual ilustrado paso a paso (GuideManual.vue — mismo contenido validado).
 *
 * Origen de los datos: `App\Http\Controllers\SystemGuideController@index`
 * renderiza `SystemGuide/Index` SIN props propias; todo sale de las props
 * compartidas de Inertia (`auth.modules`, para filtrar por rol) y de la URL.
 * El catálogo de módulos vive en `@/tour/modules`.
 *
 * Rutas que usa: `/guia-sistema/pdf` (descarga de la guía en PDF) y
 * `/guia-sistema` (para limpiar el módulo enfocado del historial).
 */
import { Head, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    BookOpen,
    Compass,
    Download,
    PlayCircle,
    Search,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import GuideManual from '@/components/guide/GuideManual.vue';
import GuideModuleFacts from '@/components/guide/GuideModuleFacts.vue';
import GuideModuleRow from '@/components/guide/GuideModuleRow.vue';
import { Button } from '@/components/ui/button';
import { useTour } from '@/composables/useTour';
import AppLayout from '@/layouts/AppLayout.vue';
import { guideModulesFor, moduleById, welcomeTourFor } from '@/tour/modules';

defineOptions({ layout: AppLayout });

const page = usePage();
// Lanza un recorrido guiado (driver) por id, opcionalmente volviendo a una ruta.
const { startTour } = useTour();
/** Texto del buscador de módulos/temas. */
const search = ref('');
/** Paso del manual que debe abrirse/resaltarse (null = ninguno). */
const manualFocus = ref<string | null>(null);

/** Id del módulo enfocado, leído del parámetro `?modulo=` de la URL. */
const focusedId = ref<string | null>(
    new URL(page.url, window.location.origin).searchParams.get('modulo'),
);
/**
 * Pantalla desde la que se abrió la ayuda (`?desde=`). Solo se aceptan rutas
 * internas ("/..." y no "//...") para evitar redirecciones abiertas.
 */
const fromPath = (() => {
    const raw = new URL(page.url, window.location.origin).searchParams.get(
        'desde',
    );

    return raw && raw.startsWith('/') && !raw.startsWith('//') ? raw : null;
})();
/** Fase 8.13: solo los módulos que el rol puede abrir (mismo criterio que el menú). */
const allowedModules = computed(() =>
    guideModulesFor(page.props.auth?.modules),
);
/** Módulo enfocado, solo si existe y el rol tiene acceso a él; si no, null. */
const focused = computed(() => {
    const found = moduleById(focusedId.value);

    return found && allowedModules.value.some((m) => m.id === found.id)
        ? found
        : null;
});
/** Recorrido de bienvenida adecuado a los módulos del rol (null si no hay). */
const welcomeTour = computed(() => welcomeTourFor(page.props.auth?.modules));
/**
 * El manual ilustrado explica el ciclo de cierre (periodos → carga → reporte):
 * solo tiene sentido para quien puede usar alguno de esos módulos.
 */
const showManual = computed(() =>
    ['carga', 'periodos', 'reportes', 'dashboard'].some((key) =>
        (page.props.auth?.modules ?? []).includes(key),
    ),
);

/**
 * Tarjetas de módulos a mostrar: los permitidos menos el enfocado, filtrados
 * por la búsqueda (etiqueta, descripción y temas, sin distinguir mayúsculas).
 */
const visibleModules = computed(() => {
    const q = search.value.trim().toLowerCase();
    const list = allowedModules.value.filter((m) => m.id !== focused.value?.id);

    return q === ''
        ? list
        : list.filter((m) =>
              [m.label, m.description, ...m.topics]
                  .join(' ')
                  .toLowerCase()
                  .includes(q),
          );
});

/** Enfoca un paso del manual y desplaza la vista hasta el manual. */
function openManual(step: string): void {
    manualFocus.value = step;
    nextTick(() =>
        document
            .getElementById('guide-manual')
            ?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
    );
}

/**
 * Quita el módulo enfocado y limpia la URL (sin recargar ni navegar con Inertia)
 * para volver a ver todos los módulos.
 */
function clearFocus(): void {
    focusedId.value = null;
    window.history.replaceState({}, '', '/guia-sistema');
}

/** Al montar: si el módulo enfocado tiene paso de manual, lo abre de inicio. */
onMounted(() => {
    if (focused.value?.manualStep) {
        manualFocus.value = focused.value.manualStep;
    }
});
</script>

<template>
    <Head title="Guía del sistema" />

    <div class="w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Guía del sistema"
            subtitle="Recorridos guiados sobre la pantalla real de los módulos que tienes habilitados y un manual paso a paso. La guía nunca bloquea: puedes salir en cualquier momento."
        >
            <template #actions>
                <Button
                    v-if="welcomeTour"
                    type="button"
                    variant="outline"
                    @click="startTour(welcomeTour)"
                >
                    <Compass aria-hidden="true" /> Repetir recorrido de
                    bienvenida
                </Button>
                <Button as-child>
                    <a href="/guia-sistema/pdf">
                        <Download aria-hidden="true" /> Descargar guía en PDF
                    </a>
                </Button>
            </template>
        </AppPageHeader>

        <!-- Módulo enfocado (desde el botón de ayuda) -->
        <section
            v-if="focused"
            class="rounded-xl border border-success-border bg-selected p-5"
            aria-labelledby="guide-focused-title"
        >
            <div class="flex items-start gap-4">
                <component
                    :is="focused.icon"
                    class="mt-1 size-5 shrink-0 text-primary"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-muted-foreground">
                        Estás en este módulo
                    </p>
                    <h2
                        id="guide-focused-title"
                        class="mt-0.5 text-lg font-semibold tracking-[-0.015em] text-foreground"
                    >
                        {{ focused.label }}
                    </h2>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        {{ focused.description }}
                    </p>
                    <GuideModuleFacts
                        class="mt-3 max-w-3xl"
                        :module="focused"
                    />
                    <div class="mt-4 flex flex-wrap gap-2">
                        <Button
                            v-if="focused.tourId"
                            type="button"
                            @click="startTour(focused.tourId, fromPath)"
                        >
                            <PlayCircle aria-hidden="true" /> Iniciar recorrido
                            <ArrowRight aria-hidden="true" />
                        </Button>
                        <Button
                            v-if="focused.manualStep && showManual"
                            type="button"
                            variant="outline"
                            @click="openManual(focused.manualStep)"
                        >
                            <BookOpen aria-hidden="true" /> Ver en el manual
                        </Button>
                    </div>
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    class="-mt-1 -mr-1 text-muted-foreground"
                    aria-label="Ver todos los módulos"
                    @click="clearFocus"
                >
                    <X />
                </Button>
            </div>
        </section>

        <!-- Módulos -->
        <section class="space-y-4" aria-labelledby="guide-modules-title">
            <AppToolbar label="Buscar en la guía">
                <label class="relative w-full sm:flex-1">
                    <span class="sr-only">Buscar en la guía</span>
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <input
                        v-model="search"
                        type="search"
                        autocomplete="off"
                        placeholder="Busca un módulo o tema: OKR, línea base, comparativos…"
                        class="app-input h-9 pl-9"
                    />
                </label>
                <template #actions>
                    <span
                        class="px-1 text-xs text-muted-foreground tabular-nums"
                        aria-live="polite"
                        >{{ visibleModules.length }}
                        {{
                            visibleModules.length === 1 ? 'módulo' : 'módulos'
                        }}</span
                    >
                </template>
            </AppToolbar>

            <AppSectionCard :padded="false">
                <template #default>
                    <h2 id="guide-modules-title" class="sr-only">
                        {{
                            focused
                                ? 'Otros módulos'
                                : 'Módulos disponibles para ti'
                        }}
                    </h2>
                    <ul
                        v-if="visibleModules.length"
                        class="divide-y divide-border"
                    >
                        <li v-for="m in visibleModules" :key="m.id">
                            <GuideModuleRow
                                :module="
                                    showManual
                                        ? m
                                        : { ...m, manualStep: undefined }
                                "
                                @tour="startTour"
                                @manual="openManual"
                            />
                        </li>
                    </ul>
                    <AppEmptyState
                        v-else
                        bare
                        title="Sin coincidencias"
                        :message="`Ningún módulo coincide con «${search}». Prueba con otra palabra o borra la búsqueda.`"
                    >
                        <template #icon><Search /></template>
                        <Button
                            variant="outline"
                            size="sm"
                            @click="search = ''"
                        >
                            Borrar búsqueda
                        </Button>
                    </AppEmptyState>
                </template>
            </AppSectionCard>
        </section>

        <!-- Manual ilustrado -->
        <section
            v-if="showManual"
            class="space-y-4"
            aria-labelledby="guide-manual-title"
        >
            <div>
                <h2 id="guide-manual-title" class="app-section-title">
                    Manual paso a paso
                </h2>
                <p class="mt-0.5 text-[13px] text-muted-foreground">
                    Del alta del periodo al reporte final, en orden.
                </p>
            </div>
            <GuideManual :focus="manualFocus" />
        </section>
    </div>
</template>
