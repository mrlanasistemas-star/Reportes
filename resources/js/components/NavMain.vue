<script setup lang="ts">
/**
 * NavMain — lista de módulos del menú lateral agrupada por sección.
 *
 * La usa AppSidebar. Agrupa los módulos por su campo `group` en el orden
 * Análisis, Gerencial, Operación, Administración, Ayuda y cuenta (los grupos no previstos
 * van al final) y marca como activo el módulo de la sección actual.
 *
 * Props:
 * - items: módulos ya filtrados por permisos (visibleMainNavItems).
 */
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

const props = defineProps<{
    items: NavItem[];
}>();

const { currentUrl } = useCurrentUrl();

// Activo = misma sección (primer segmento de la ruta): así "Configuración"
// sigue marcada en /settings/security y "Reportes mensuales" en la vista previa.
/** Devuelve el primer segmento de una ruta o URL (p. ej. "settings" de "/settings/security"). */
const firstSegment = (path: string): string => {
    try {
        path = new URL(path, 'http://x').pathname;
    } catch {
        // ruta relativa: se usa tal cual
    }

    return path.split('/').filter(Boolean)[0] ?? '';
};

/** Ruta (pathname) sin barra final de un href o URL. */
const pathOf = (href: string): string => {
    try {
        href = new URL(href, 'http://x').pathname;
    } catch {
        // ruta relativa: se usa tal cual
    }

    return href.replace(/\/+$/, '') || '/';
};

/** ¿La ruta actual es `path` o cuelga de ella (`path/...`)? */
const isUnder = (current: string, path: string): boolean =>
    current === path || current.startsWith(`${path}/`);

/**
 * Indica si el módulo pertenece a la misma sección que la URL actual. Si dos
 * módulos comparten sección (p. ej. «Estado de Resultados» y «Cómo se calcula
 * el ER»), solo se marca el de ruta más específica que contenga la URL actual.
 */
const isActive = (href: NavItem['href']): boolean => {
    const path = pathOf(toUrl(href));
    const current = pathOf(currentUrl.value);

    if (firstSegment(path) !== firstSegment(current)) {
        return false;
    }

    const longer = props.items
        .map((item) => pathOf(toUrl(item.href)))
        .filter((p) => p.length > path.length && p.startsWith(`${path}/`));

    return !longer.some((p) => isUnder(current, p));
};

// Fase 8.4 (15-oct-2026): los módulos se agrupan por sección (solo los que el
// rol ya puede ver — el filtrado sigue en visibleMainNavItems). Un grupo sin
// módulos visibles no se pinta.
const GROUP_ORDER: NonNullable<NavItem['group']>[] = [
    'Análisis',
    'Gerencial',
    'Operación',
    'Administración',
    'Ayuda y cuenta',
];

/** Grupos a pintar, en orden, cada uno con sus módulos; omite grupos vacíos. */
const groups = computed(() => {
    const byGroup = new Map<string, NavItem[]>();

    for (const item of props.items) {
        const key = item.group ?? 'Módulos';
        byGroup.set(key, [...(byGroup.get(key) ?? []), item]);
    }

    const ordered = [
        ...GROUP_ORDER,
        ...[...byGroup.keys()].filter((k) => !GROUP_ORDER.includes(k as never)),
    ];

    return ordered
        .filter((key) => byGroup.has(key))
        .map((key) => ({ label: key, items: byGroup.get(key)! }));
});
</script>

<template>
    <SidebarGroup
        v-for="(group, index) in groups"
        :key="group.label"
        class="px-2 py-1.5"
    >
        <!-- Colapsado (solo iconos) la etiqueta se oculta: una línea corta
             separa los grupos para conservar la jerarquía. -->
        <div
            v-if="index > 0"
            aria-hidden="true"
            class="mx-auto mb-2 hidden h-px w-4 bg-sidebar-border group-data-[collapsible=icon]:block"
        />
        <!-- Etiqueta de grupo en tipo de oración (sin MAYÚSCULAS con tracking). -->
        <SidebarGroupLabel
            class="h-7 px-2 text-xs font-medium text-sidebar-foreground/60"
        >
            {{ group.label }}
        </SidebarGroupLabel>
        <SidebarMenu class="gap-0.5">
            <SidebarMenuItem
                v-for="item in group.items"
                :key="item.title"
                :data-tour="`nav-${item.title.toLowerCase()}`"
            >
                <!-- Estilos de fila, hover y activo: sidebarMenuButtonVariants. -->
                <SidebarMenuButton
                    as-child
                    :is-active="isActive(item.href)"
                    :tooltip="item.title"
                >
                    <Link
                        :href="item.href"
                        :aria-current="isActive(item.href) ? 'page' : undefined"
                    >
                        <component :is="item.icon" aria-hidden="true" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
