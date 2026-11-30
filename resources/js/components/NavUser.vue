<script setup lang="ts">
/**
 * NavUser — botón del usuario al pie del menú lateral.
 *
 * Lo usa AppSidebar. Muestra avatar y nombre (UserInfo) y abre un menú
 * desplegable con UserMenuContent; el menú se abre a la derecha cuando la
 * barra está colapsada en escritorio y hacia arriba en los demás casos.
 * Sin props ni emits.
 */
import { usePage } from '@inertiajs/vue3';
import { ChevronsUpDown } from 'lucide-vue-next';
import { computed } from 'vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import UserInfo from '@/components/UserInfo.vue';
import UserMenuContent from '@/components/UserMenuContent.vue';

const page = usePage();
/** Usuario autenticado compartido por Inertia. */
const user = computed(() => page.props.auth.user);
const { isMobile, state } = useSidebar();
</script>

<template>
    <SidebarMenu>
        <SidebarMenuItem>
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <SidebarMenuButton
                        size="lg"
                        class="text-sidebar-foreground"
                        data-test="sidebar-menu-button"
                    >
                        <UserInfo :user="user" :show-email="true" />
                        <ChevronsUpDown class="ml-auto" aria-hidden="true" />
                    </SidebarMenuButton>
                </DropdownMenuTrigger>
                <!-- Colapsado se abre a la derecha de la barra; expandido, hacia
                     arriba con el ancho del botón. -->
                <DropdownMenuContent
                    class="w-(--reka-dropdown-menu-trigger-width) min-w-56"
                    :side="!isMobile && state === 'collapsed' ? 'right' : 'top'"
                    align="end"
                    :side-offset="!isMobile && state === 'collapsed' ? 12 : 6"
                >
                    <UserMenuContent :user="user" />
                </DropdownMenuContent>
            </DropdownMenu>
        </SidebarMenuItem>
    </SidebarMenu>
</template>
