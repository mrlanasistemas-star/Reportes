<script setup lang="ts">
/**
 * Breadcrumbs — migas de pan de la página actual.
 *
 * Lo usan AppSidebarHeader y AppHeader. El último elemento es el TÍTULO de la
 * vista (DESIGN.md §13: ya no hay h1 grande en el contenido): peso medio,
 * color de texto principal y una entrada suave cuando cambia. Los anteriores
 * son enlaces de Inertia; en móvil se ocultan para que el título quepa.
 *
 * Props:
 * - breadcrumbs: lista de { title, href } en orden de navegación.
 */
import { Link } from '@inertiajs/vue3';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

type Props = {
    breadcrumbs: BreadcrumbItemType[];
};

defineProps<Props>();
</script>

<template>
    <Breadcrumb class="min-w-0">
        <BreadcrumbList class="flex-nowrap gap-1.5 sm:gap-2">
            <template v-for="(item, index) in breadcrumbs" :key="index">
                <BreadcrumbItem
                    :class="
                        index === breadcrumbs.length - 1
                            ? 'min-w-0'
                            : 'shrink-0 max-sm:hidden'
                    "
                >
                    <template v-if="index === breadcrumbs.length - 1">
                        <BreadcrumbPage
                            :key="item.title"
                            class="app-crumb-enter block truncate font-medium text-foreground"
                            :title="item.title"
                        >
                            {{ item.title }}
                        </BreadcrumbPage>
                    </template>
                    <template v-else>
                        <BreadcrumbLink as-child>
                            <Link :href="item.href">{{ item.title }}</Link>
                        </BreadcrumbLink>
                    </template>
                </BreadcrumbItem>
                <BreadcrumbSeparator
                    v-if="index !== breadcrumbs.length - 1"
                    class="shrink-0 max-sm:hidden"
                />
            </template>
        </BreadcrumbList>
    </Breadcrumb>
</template>
