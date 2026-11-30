<script setup lang="ts">
/**
 * SettingsCard — tarjeta de sección de las páginas de Configuración.
 *
 * Se usa en settings/Profile, Security, Appearance y Notifications.
 *
 * Props:
 * - title: título de la sección.
 * - description: texto secundario (opcional).
 * - tone: 'default' o 'danger' (borde rojo para zonas de riesgo).
 *
 * Slots: default (contenido), badge (a la derecha del título), footer (acción principal).
 */
// Tarjeta de sección de Configuración: encabezado (título + descripción),
// cuerpo y pie opcional para la acción principal (alineada a la derecha).
withDefaults(
    defineProps<{
        title: string;
        description?: string;
        tone?: 'default' | 'danger';
    }>(),
    { description: undefined, tone: 'default' },
);
</script>

<template>
    <section
        :class="[
            'overflow-hidden rounded-xl border bg-card text-card-foreground',
            tone === 'danger' ? 'border-danger-border' : '',
        ]"
    >
        <header class="flex items-start gap-3 border-b px-5 py-3.5">
            <div class="min-w-0 flex-1">
                <h2 class="app-section-title">{{ title }}</h2>
                <p
                    v-if="description"
                    class="mt-0.5 max-w-2xl text-[13px] leading-relaxed text-muted-foreground"
                >
                    {{ description }}
                </p>
            </div>
            <slot name="badge" />
        </header>

        <div class="p-5">
            <slot />
        </div>

        <footer
            v-if="$slots.footer"
            class="flex flex-wrap items-center justify-end gap-3 border-t bg-muted/40 px-5 py-3"
        >
            <slot name="footer" />
        </footer>
    </section>
</template>
