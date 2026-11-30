<script setup lang="ts">
/**
 * InstallAppButton — botón "Descargar aplicación" para instalar la PWA.
 *
 * Se muestra en AppSidebarHeader (solo en pantallas grandes) únicamente cuando
 * el navegador ofreció la instalación y la app aún no está instalada.
 * Usa el composable usePwaInstall. Sin props ni emits.
 */
import { Download } from 'lucide-vue-next';
import { usePwaInstall } from '@/composables/usePwaInstall';

const { deferredPrompt, isInstalled, promptInstall } = usePwaInstall();
</script>

<template>
    <button
        v-if="deferredPrompt && !isInstalled"
        type="button"
        class="hidden h-8 items-center gap-1.5 rounded-md border border-border bg-card px-2.5 text-xs font-medium text-muted-foreground shadow-soft-xs transition-[background-color,color,transform] duration-150 hover:bg-hover hover:text-foreground active:scale-[0.97] lg:inline-flex"
        @click="promptInstall"
    >
        <Download class="size-3.5" />
        Descargar aplicación
    </button>
</template>
