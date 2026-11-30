<script setup lang="ts">
/**
 * Layout de las páginas de Configuración (settings/*). app.ts lo anida dentro
 * de AppLayout. Muestra encabezado, menú de secciones (lateral en escritorio,
 * pestañas horizontales en móvil) y el contenido de la sección en el slot.
 */
import { Link } from '@inertiajs/vue3';
import { BellRing, Palette, ShieldCheck, UserRound } from 'lucide-vue-next';
import type { Component } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editNotifications } from '@/routes/notification-settings';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';

import type { NavItem } from '@/types';
// Encabezado de página (AppPageHeader), menú lateral de secciones (pestañas
// horizontales en móvil) y el contenido directo, sin tarjetas anidadas.
/** Elemento del menú de configuración: NavItem + descripción y componente de icono. */
type SettingsNavItem = NavItem & { description: string; iconCmp: Component };

/** Secciones de configuración con sus rutas Wayfinder (perfil, seguridad, apariencia, notificaciones). */
const sidebarNavItems: SettingsNavItem[] = [
    {
        title: 'Perfil',
        description: 'Nombre y correo',
        href: editProfile(),
        iconCmp: UserRound,
    },
    {
        title: 'Seguridad',
        description: 'Contraseña y verificación en dos pasos',
        href: editSecurity(),
        iconCmp: ShieldCheck,
    },
    {
        title: 'Apariencia',
        description: 'Tema claro u oscuro',
        href: editAppearance(),
        iconCmp: Palette,
    },
    {
        title: 'Notificaciones',
        description: 'Avisos en el teléfono y por correo',
        href: editNotifications(),
        iconCmp: BellRing,
    },
];

/** Marca como activa la sección cuya URL coincide (o es padre) de la actual. */
const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <div class="w-full space-y-5 px-4 py-5 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Configuración"
            subtitle="Tu información, la seguridad de tu acceso y cómo se ve el sistema. Estos cambios solo afectan a tu usuario."
        />

        <div
            class="grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[232px_minmax(0,1fr)] lg:items-start lg:gap-10"
        >
            <!-- Menú de secciones: lateral en escritorio, pestañas en móvil -->
            <nav
                aria-label="Secciones de configuración"
                class="min-w-0 border-b border-border lg:sticky lg:top-6 lg:border-b-0"
            >
                <ul
                    class="scrollbar-none -mx-4 flex gap-1 overflow-x-auto px-4 lg:mx-0 lg:flex-col lg:gap-0.5 lg:overflow-visible lg:px-0"
                >
                    <li
                        v-for="item in sidebarNavItems"
                        :key="toUrl(item.href)"
                        class="shrink-0"
                    >
                        <Link
                            :href="item.href"
                            :aria-current="
                                isCurrentOrParentUrl(item.href)
                                    ? 'page'
                                    : undefined
                            "
                            :class="[
                                'group -mb-px flex items-start gap-2.5 border-b-2 px-3 py-2.5 text-sm transition-colors duration-150 lg:mb-0 lg:rounded-md lg:border-b-0 lg:py-2',
                                isCurrentOrParentUrl(item.href)
                                    ? 'border-primary text-foreground lg:bg-selected'
                                    : 'border-transparent text-muted-foreground hover:text-foreground lg:hover:bg-hover',
                            ]"
                        >
                            <component
                                :is="item.iconCmp"
                                :class="[
                                    'mt-0.5 size-4 shrink-0',
                                    isCurrentOrParentUrl(item.href)
                                        ? 'text-primary'
                                        : '',
                                ]"
                                aria-hidden="true"
                            />
                            <span class="min-w-0">
                                <span
                                    class="block font-medium whitespace-nowrap"
                                    >{{ item.title }}</span
                                >
                                <span
                                    class="hidden text-xs text-muted-foreground lg:block"
                                    >{{ item.description }}</span
                                >
                            </span>
                        </Link>
                    </li>
                </ul>
            </nav>

            <main class="max-w-4xl min-w-0 space-y-6">
                <slot />
            </main>
        </div>
    </div>
</template>
