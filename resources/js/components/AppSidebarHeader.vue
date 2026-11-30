<script setup lang="ts">
/**
 * AppSidebarHeader — barra superior del layout con menú lateral.
 *
 * Lo usa AppSidebarLayout. Muestra el botón para plegar el menú (solo desde md),
 * el logo con enlace al inicio en móvil, las migas de pan (que son el TÍTULO de
 * la vista, DESIGN.md §13), la ayuda «?» de la vista, el botón para instalar la
 * app (PWA) y la campana de actividad en segundo plano.
 *
 * Migas de pan:
 * - Si la página define las suyas, se usan; si el módulo del menú
 *   (config/mainNav.ts) no está ya al inicio, se antepone.
 * - Si no define ninguna, se derivan del menú por la URL actual (coincidencia
 *   de href más larga) y, si su AppPageHeader publica un título distinto, se
 *   agrega como último nivel (p. ej. «OKR › Histórico de OKR»).
 *
 * Props:
 * - breadcrumbs: migas de pan de la página actual (vacío por defecto).
 */
import { Link, usePage } from '@inertiajs/vue3';
import { CircleHelp } from 'lucide-vue-next';
import { computed } from 'vue';
import { injectPageHeading } from '@/components/app/pageHeading';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import BackgroundActivityBell from '@/components/BackgroundActivityBell.vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import InstallAppButton from '@/components/InstallAppButton.vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { mainNavItems } from '@/config/mainNav';
import { toUrl } from '@/lib/utils';
import { dashboard } from '@/routes';
import type { BreadcrumbItem } from '@/types';

const props = withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

const page = usePage();
const heading = injectPageHeading();

/** Pathname de una URL (string o ruta Wayfinder), sin query ni barra final. */
function pathOf(href: BreadcrumbItem['href']): string {
    const raw = toUrl(href);
    const path = new URL(raw, 'http://localhost').pathname;

    return path.length > 1 ? path.replace(/\/+$/, '') : path;
}

const currentPath = computed(() => pathOf(page.url));

/** Módulo del menú que corresponde a la URL actual (href más largo). */
const navCrumb = computed<BreadcrumbItem | null>(() => {
    const path = currentPath.value;
    const firstSegment = path.split('/')[1] ?? '';
    let best: { item: BreadcrumbItem; length: number } | null = null;

    for (const item of mainNavItems) {
        const href = pathOf(item.href);
        const exact = path === href || path.startsWith(`${href}/`);
        // /settings/security pertenece a «Configuración» (/settings/profile).
        const sameSection =
            firstSegment !== '' && href.split('/')[1] === firstSegment;

        if (!exact && !sameSection) {
            continue;
        }

        const length = exact ? href.length + 1000 : href.length;

        if (!best || length > best.length) {
            best = { item: { title: item.title, href: item.href }, length };
        }
    }

    return best?.item ?? null;
});

const sameTitle = (a: string, b: string) =>
    a.trim().toLocaleLowerCase('es-MX') === b.trim().toLocaleLowerCase('es-MX');

const crumbs = computed<BreadcrumbItem[]>(() => {
    const own = props.breadcrumbs;
    const result = [...own];
    const nav = navCrumb.value;

    if (nav && !result.some((c) => sameTitle(c.title, nav.title))) {
        result.unshift(nav);
    }

    const title = heading.value?.title;

    if (
        own.length === 0 &&
        title &&
        !result.some((c) => sameTitle(c.title, title))
    ) {
        result.push({ title, href: page.url });
    }

    return result;
});

const help = computed(() => heading.value?.description ?? null);
</script>

<template>
    <header
        class="flex h-12 shrink-0 items-center gap-2 border-b border-border/70 px-4 sm:px-6 md:px-4"
    >
        <div class="flex min-w-0 flex-1 items-center gap-2">
            <!-- En móvil el menú vive abajo (MobileBottomNav); este trigger solo aplica a partir de md -->
            <SidebarTrigger
                class="-ml-1 hidden text-muted-foreground hover:text-foreground md:inline-flex"
                aria-label="Mostrar u ocultar el menú"
            />
            <!-- Fase 8.4: en móvil no hay menú lateral visible; la marca da contexto y lleva al inicio. -->
            <Link
                :href="dashboard()"
                class="flex shrink-0 items-center gap-2 md:hidden"
                aria-label="MR LANA — ir al inicio"
            >
                <span
                    class="flex size-8 items-center justify-center rounded-md bg-white p-1 ring-1 ring-border"
                >
                    <AppLogoIcon class="size-full object-contain" alt="" />
                </span>
                <span
                    v-if="!crumbs.length"
                    class="text-sm font-semibold tracking-tight"
                    >MR LANA</span
                >
            </Link>
            <Breadcrumbs v-if="crumbs.length" :breadcrumbs="crumbs" />
            <!-- Descripción de la vista: antes era un párrafo bajo el título. -->
            <Popover v-if="help">
                <PopoverTrigger
                    class="inline-flex size-7 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-[background-color,color,transform] duration-150 hover:bg-hover hover:text-foreground active:scale-[0.94]"
                    aria-label="Acerca de esta vista"
                >
                    <CircleHelp class="size-4" aria-hidden="true" />
                </PopoverTrigger>
                <PopoverContent
                    align="start"
                    class="w-80 p-3 text-sm leading-relaxed text-muted-foreground"
                >
                    {{ help }}
                </PopoverContent>
            </Popover>
        </div>

        <div class="ml-auto flex items-center gap-1">
            <InstallAppButton />
            <BackgroundActivityBell />
        </div>
    </header>
</template>
