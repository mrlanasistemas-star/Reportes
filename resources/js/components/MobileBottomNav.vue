<script setup lang="ts">
/**
 * MobileBottomNav — barra de navegación inferior para móvil (oculta desde md).
 *
 * La usa AppSidebarLayout. Muestra hasta 4 accesos directos (los preferidos que
 * el usuario pueda ver, completando con otros módulos visibles) y un botón
 * "Más" que abre el menú lateral deslizable. Sin props ni emits.
 */
import { Link, usePage } from '@inertiajs/vue3';
import { Menu } from 'lucide-vue-next';
import { computed } from 'vue';
import { useSidebar } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { visibleMainNavItems } from '@/config/mainNav';

const { setOpenMobile, openMobile } = useSidebar();
const { isCurrentOrParentUrl } = useCurrentUrl();
const page = usePage();

// Solo 4 accesos directos abajo — el resto del menú vive detrás de "Más",
// que abre el mismo panel deslizable que ya arma AppSidebar.vue en modo
// móvil. Cierre 04-oct-2026 (Parte 1): la curaduría ya no asume índices
// fijos — un colaborador no ve Dashboard/Carga/Reportes (son
// Reportería financiero global, roles admin/gerencial), así que se rellena
// con lo que SÍ le queda visible (OKR, Guía, Configuración) en vez de dejar
// huecos o enlaces a algo que el backend le rechazaría.
/** Accesos directos de la barra (máximo 4), según la regla descrita arriba. */
const quickItems = computed(() => {
    const visible = visibleMainNavItems(page.props.auth);
    const preferredTitles = [
        'Dashboard',
        // Consulta rápida desde el teléfono (26-nov-2026); la carga se hace en escritorio.
        'Rentabilidad individual',
        'Reportes mensuales',
        'OKR',
    ];
    const preferred = preferredTitles
        .map((t) => visible.find((i) => i.title === t))
        .filter((i) => !!i);
    const rest = visible.filter((i) => !preferred.includes(i));

    return [...preferred, ...rest].slice(0, 4);
});

// El número de columnas se adapta a los accesos visibles (+1 para "Más"): así
// un rol con pocos módulos no deja huecos y "Más" siempre queda a la derecha.
/** Número de columnas de la cuadrícula: accesos visibles + 1 para "Más". */
const columns = computed(() => quickItems.value.length + 1);
</script>

<template>
    <nav
        class="fixed inset-x-0 bottom-0 z-40 border-t border-border bg-card/95 pb-[env(safe-area-inset-bottom)] backdrop-blur-md md:hidden"
        role="navigation"
        aria-label="Navegación principal"
    >
        <div
            class="grid"
            :style="{
                gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`,
            }"
        >
            <Link
                v-for="item in quickItems"
                :key="item.title"
                :href="item.href"
                class="group relative flex min-h-[3.5rem] flex-col items-center justify-center gap-0.5 py-1.5 text-[11px] font-medium transition-[color,transform] duration-150 active:scale-[0.97]"
                :class="
                    isCurrentOrParentUrl(item.href)
                        ? 'text-foreground'
                        : 'text-muted-foreground hover:text-foreground'
                "
                :aria-current="
                    isCurrentOrParentUrl(item.href) ? 'page' : undefined
                "
            >
                <span
                    class="flex h-8 w-12 items-center justify-center rounded-lg transition-colors duration-150"
                    :class="
                        isCurrentOrParentUrl(item.href)
                            ? 'bg-selected text-primary'
                            : 'group-hover:bg-hover'
                    "
                >
                    <component :is="item.icon" class="size-5" />
                </span>
                <span class="max-w-[5rem] truncate">{{
                    item.shortTitle ?? item.title
                }}</span>
            </Link>

            <button
                type="button"
                class="group relative flex min-h-[3.5rem] flex-col items-center justify-center gap-0.5 py-1.5 text-[11px] font-medium transition-[color,transform] duration-150 active:scale-[0.97]"
                :class="
                    openMobile
                        ? 'text-foreground'
                        : 'text-muted-foreground hover:text-foreground'
                "
                aria-label="Ver todo el menú"
                :aria-expanded="openMobile"
                @click="setOpenMobile(true)"
            >
                <span
                    class="flex h-8 w-12 items-center justify-center rounded-lg transition-colors duration-150"
                    :class="
                        openMobile
                            ? 'bg-selected text-primary'
                            : 'group-hover:bg-hover'
                    "
                >
                    <Menu class="size-5" />
                </span>
                <span>Más</span>
            </button>
        </div>
    </nav>
</template>
