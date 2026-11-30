<script setup lang="ts">
/**
 * Layout con sidebar lateral, encabezado con migas de pan, contenido de la
 * página y barra de navegación inferior en móvil. Usado por AppLayout.
 */
import { usePage } from '@inertiajs/vue3';
import { providePageHeading } from '@/components/app/pageHeading';
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import MobileBottomNav from '@/components/MobileBottomNav.vue';
import type { BreadcrumbItem } from '@/types';

/** Props: migas de pan que recibe AppSidebarHeader. */
type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

// Transición entre páginas (27-oct-2026): solo el CONTENIDO entra con un fade
// + slide sutil (.app-page-enter); sidebar, header y barra inferior quedan
// fuera del wrapper y nunca parpadean. La key es el componente de la página:
// cambiar de módulo vuelve a montar la página (Inertia ya lo hacía), pero un
// filtro/paginación con preserveState/preserveScroll sobre el MISMO componente
// no cambia la key, así que no se anima ni se pierde estado ni scroll.
//
// Scroll (30-nov-2026): quien desplaza es la ventana, no AppContent. Antes
// AppContent tenía overflow-y-auto sin alto fijo: era un contenedor de scroll
// que nunca desplazaba y por eso `position: sticky` no funcionaba en ninguna
// página. Ahora solo recorta en horizontal (overflow-x: clip NO crea
// contenedor de scroll), así que sticky se pega al viewport en todo el sitio.
const page = usePage();

// Título de la página (DESIGN.md §13): AppPageHeader lo publica aquí y el
// encabezado lo muestra como último nivel del breadcrumb.
providePageHeading();
</script>

<template>
    <AppShell variant="sidebar">
        <!-- Menú lateral -->
        <AppSidebar />
        <!-- Contenido: encabezado + página (con transición de entrada) -->
        <AppContent
            variant="sidebar"
            class="min-h-screen min-w-0 overflow-x-clip pb-24 md:pb-0"
        >
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <div
                :key="page.component"
                class="app-page-enter flex min-w-0 flex-1 flex-col"
            >
                <slot />
            </div>
        </AppContent>
        <MobileBottomNav />
    </AppShell>
</template>
