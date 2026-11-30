<script setup lang="ts">
/**
 * AppDataTableShell — envoltura visual para tablas (barra superior + contenido + pie).
 *
 * Componente genérico de la librería interna. Dentro va una <table
 * class="app-table"> (encabezados en tipo de oración, cifras tabulares).
 *
 * Props:
 * - title: título de la tabla (opcional).
 * - subtitle: texto secundario bajo el título (opcional).
 *
 * Slots: default (la tabla), toolbar (filtros/acciones a la derecha), footer (pie, p. ej. paginación).
 */
defineProps<{
    title?: string;
    subtitle?: string;
}>();
</script>

<template>
    <div class="app-table-wrap">
        <div
            v-if="title || subtitle || $slots.toolbar"
            class="app-table-toolbar"
        >
            <div v-if="title || subtitle">
                <h3 v-if="title" class="app-section-title">
                    {{ title }}
                </h3>
                <p
                    v-if="subtitle"
                    class="mt-0.5 text-[13px] text-muted-foreground"
                >
                    {{ subtitle }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <slot name="toolbar" />
            </div>
        </div>

        <div class="app-table-content">
            <slot />
        </div>

        <div v-if="$slots.footer" class="border-t border-border px-4 py-3">
            <slot name="footer" />
        </div>
    </div>
</template>
