<script setup lang="ts">
/**
 * LoadingOverlay — capa a pantalla completa con spinner y texto de "procesando".
 *
 * Componente genérico; actualmente no se importa en ninguna vista (la carga
 * entre páginas la resuelve lib/routeLoadingOverlay).
 *
 * Usa el spinner de marca (.app-spinner, app.css).
 *
 * Props:
 * - show: muestra u oculta la capa (con transición de opacidad).
 * - text: mensaje junto al spinner (por defecto "Procesando...").
 */
withDefaults(
    defineProps<{
        show: boolean;
        text?: string;
    }>(),
    {
        text: 'Procesando...',
    },
);
</script>

<template>
    <Transition
        enter-active-class="transition duration-200"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition duration-150"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div
            v-if="show"
            role="status"
            aria-live="polite"
            class="fixed inset-0 z-(--z-loading) flex items-center justify-center bg-foreground/25 backdrop-blur-[3px] dark:bg-black/55"
        >
            <div
                class="app-pop flex items-center gap-3 rounded-xl border border-border bg-card px-5 py-4 text-card-foreground shadow-soft-lg"
            >
                <span
                    class="app-spinner size-5 text-primary"
                    aria-hidden="true"
                />
                <span class="text-sm font-medium">{{ text }}</span>
            </div>
        </div>
    </Transition>
</template>
