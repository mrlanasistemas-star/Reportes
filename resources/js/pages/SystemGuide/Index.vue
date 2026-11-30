<script setup lang="ts">
/**
 * Pantalla: GUÍA DEL SISTEMA / Centro de ayuda (/guia-sistema).
 *
 * Para qué sirve: buscador de módulos/temas, el módulo enfocado cuando se
 * llega desde el botón flotante (?modulo=okr&desde=/ruta), una rejilla de
 * tarjetas por módulo (cada una abre su detalle y lanza su recorrido guiado
 * sobre la pantalla real) y el manual paso a paso (GuideManual.vue).
 * El título de la página lo da el breadcrumb del layout.
 *
 * Origen de los datos: `App\Http\Controllers\SystemGuideController@index`
 * renderiza `SystemGuide/Index` SIN props propias; todo sale de las props
 * compartidas de Inertia (`auth.modules`, para filtrar por rol) y de la URL.
 * El catálogo de módulos vive en `@/tour/modules`.
 *
 * Rutas que usa: `/guia-sistema/pdf` (descarga de la guía en PDF) y
 * `/guia-sistema` (para limpiar el módulo enfocado del historial).
 */
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowUpRight,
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
import GuideManual from '@/components/guide/GuideManual.vue';
import GuideModuleCard from '@/components/guide/GuideModuleCard.vue';
import GuideModuleDetail from '@/components/guide/GuideModuleDetail.vue';
import GuideModuleDialog from '@/components/guide/GuideModuleDialog.vue';
import { Button } from '@/components/ui/button';
import { useTour } from '@/composables/useTour';
import AppLayout from '@/layouts/AppLayout.vue';
import type { GuideModule } from '@/tour/modules';
import { guideModulesFor, moduleById, welcomeTourFor } from '@/tour/modules';

defineOptions({ layout: AppLayout });

const page = usePage();
// Lanza un recorrido guiado (driver) por id, opcionalmente volviendo a una ruta.
const { startTour } = useTour();
/** Texto del buscador de módulos/temas. */
const search = ref('');
/**
 * La entrada escalonada de las tarjetas solo se ve al llegar a la página; al
 * buscar se apaga para que filtrar no vuelva a "animar" la rejilla.
 */
const animateGrid = ref(true);
/** Paso del manual que debe abrirse/resaltarse (null = ninguno). */
const manualFocus = ref<string | null>(null);
/** Módulo cuyo detalle está abierto (null = diálogo cerrado). */
const detail = ref<GuideModule | null>(null);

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
 * El manual explica el ciclo de cierre (periodos → carga → reporte): solo
 * tiene sentido para quien puede usar alguno de esos módulos.
 */
const showManual = computed(() =>
    ['carga', 'periodos', 'reportes', 'dashboard'].some((key) =>
        (page.props.auth?.modules ?? []).includes(key),
    ),
);

/**
 * Tarjetas de módulos a mostrar: los permitidos menos el enfocado, filtrados
 * por la búsqueda (nombre, descripción, temas y textos de ayuda, sin
 * distinguir mayúsculas ni acentos).
 */
const visibleModules = computed(() => {
    const q = normalize(search.value.trim());
    const list = allowedModules.value
        .filter((m) => m.id !== focused.value?.id)
        .map((m) => (showManual.value ? m : { ...m, manualStep: undefined }));

    return q === ''
        ? list
        : list.filter((m) =>
              normalize(
                  [
                      m.label,
                      m.description,
                      ...m.topics,
                      ...m.uses,
                      ...m.missing,
                  ].join(' '),
              ).includes(q),
          );
});

/** Minúsculas y sin acentos, para que «nomina» encuentre «Nómina». */
function normalize(text: string): string {
    return text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
}

/** Apaga la entrada escalonada en cuanto el usuario empieza a buscar. */
function onSearch(): void {
    animateGrid.value = false;
}

/** Enfoca un paso del manual y desplaza la vista hasta el manual. */
function openManual(step: string): void {
    detail.value = null;
    manualFocus.value = step;
    nextTick(() =>
        document
            .getElementById('guide-manual')
            ?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
    );
}

/** Cierra el detalle (si está abierto) e inicia el recorrido guiado. */
function runTour(id: string, from: string | null = null): void {
    detail.value = null;
    startTour(id, from);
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
        <AppPageHeader title="Guía del sistema">
            <template #actions>
                <Button
                    v-if="welcomeTour"
                    type="button"
                    variant="outline"
                    @click="runTour(welcomeTour)"
                >
                    <Compass aria-hidden="true" /> Repetir bienvenida
                </Button>
                <Button as-child>
                    <a href="/guia-sistema/pdf">
                        <Download aria-hidden="true" /> Descargar PDF
                    </a>
                </Button>
            </template>
        </AppPageHeader>

        <!-- Módulo enfocado (desde el botón de ayuda) -->
        <section
            v-if="focused"
            class="app-enter rounded-xl border border-success-border bg-selected"
            aria-labelledby="guide-focused-title"
        >
            <div class="flex items-start gap-4 p-5 pb-4 sm:p-6 sm:pb-5">
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-lg bg-card text-primary"
                    aria-hidden="true"
                >
                    <component :is="focused.icon" class="size-5" />
                </span>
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
                    <p
                        class="mt-1 max-w-[68ch] text-[15px] leading-6 text-muted-foreground"
                    >
                        {{ focused.description }}
                    </p>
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
            <div class="border-t border-success-border px-5 py-5 sm:px-6">
                <GuideModuleDetail class="max-w-4xl" :module="focused" />
                <div class="mt-5 flex flex-wrap gap-2">
                    <Button
                        v-if="focused.tourId"
                        type="button"
                        :data-guide-tour="focused.id"
                        @click="runTour(focused.tourId, fromPath)"
                    >
                        <PlayCircle aria-hidden="true" /> Iniciar recorrido
                        guiado
                    </Button>
                    <Button
                        v-if="focused.manualStep && showManual"
                        type="button"
                        variant="outline"
                        @click="openManual(focused.manualStep)"
                    >
                        <BookOpen aria-hidden="true" /> Ver en el manual
                    </Button>
                    <Button
                        v-if="fromPath"
                        variant="ghost"
                        class="text-muted-foreground"
                        as-child
                    >
                        <Link :href="fromPath">
                            Volver al módulo <ArrowUpRight aria-hidden="true" />
                        </Link>
                    </Button>
                </div>
            </div>
        </section>

        <!-- Módulos -->
        <section class="space-y-5" aria-labelledby="guide-modules-title">
            <div class="flex flex-col gap-3">
                <h2 id="guide-modules-title" class="app-section-title">
                    {{
                        focused ? 'Otros módulos' : '¿Con qué necesitas ayuda?'
                    }}
                </h2>
                <label class="relative block max-w-2xl">
                    <span class="sr-only">Buscar en la guía</span>
                    <Search
                        class="pointer-events-none absolute top-1/2 left-4 size-5 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <input
                        v-model="search"
                        type="search"
                        autocomplete="off"
                        placeholder="Busca un módulo o tema: OKR, nómina…"
                        class="app-input h-12 pr-4 pl-12 text-[15px] sm:pr-28"
                        @input="onSearch"
                    />
                    <span
                        class="pointer-events-none absolute top-1/2 right-4 -translate-y-1/2 text-xs text-muted-foreground tabular-nums max-sm:sr-only"
                        aria-live="polite"
                        >{{ visibleModules.length }}
                        {{
                            visibleModules.length === 1 ? 'módulo' : 'módulos'
                        }}</span
                    >
                </label>
            </div>

            <ul
                v-if="visibleModules.length"
                class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3"
                :class="{ 'app-stagger': animateGrid }"
            >
                <li v-for="m in visibleModules" :key="m.id" class="flex">
                    <GuideModuleCard
                        class="w-full"
                        :module="m"
                        @detail="detail = m"
                        @tour="runTour"
                    />
                </li>
            </ul>
            <div v-else class="rounded-xl border border-border bg-card">
                <AppEmptyState
                    bare
                    title="Sin coincidencias"
                    :message="`Ningún módulo coincide con «${search}». Prueba con otra palabra o borra la búsqueda.`"
                >
                    <template #icon><Search /></template>
                    <Button variant="outline" size="sm" @click="search = ''">
                        Borrar búsqueda
                    </Button>
                </AppEmptyState>
            </div>
        </section>

        <!-- Manual paso a paso -->
        <section
            v-if="showManual"
            class="space-y-4"
            aria-labelledby="guide-manual-title"
        >
            <h2 id="guide-manual-title" class="app-section-title">
                Manual paso a paso
            </h2>
            <GuideManual :focus="manualFocus" />
        </section>
    </div>

    <GuideModuleDialog
        :module="detail"
        @close="detail = null"
        @tour="runTour"
        @manual="openManual"
    />
</template>
