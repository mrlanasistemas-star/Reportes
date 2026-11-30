<script setup lang="ts">
/**
 * AppSectionCard — sección con encabezado opcional y cuerpo.
 *
 * Se usa en los paneles de Asignaciones y en otras vistas. Es la ÚNICA
 * superficie de su bloque: dentro no van más tarjetas con borde (usa filas,
 * divisores o AppKpiStrip sin borde). Ver DESIGN.md → «Tarjetas».
 *
 * Props:
 * - title: título de la sección (opcional).
 * - subtitle: texto secundario (opcional).
 * - padded: si es true (por defecto) el cuerpo lleva relleno interno.
 * - headerDivider: línea bajo el encabezado (por defecto true).
 *
 * Slots: default (contenido), actions (botones en el encabezado), footer (pie
 * con línea superior, p. ej. paginación o totales).
 */
withDefaults(
    defineProps<{
        title?: string | null;
        subtitle?: string | null;
        padded?: boolean;
        headerDivider?: boolean;
    }>(),
    {
        title: null,
        subtitle: null,
        padded: true,
        headerDivider: true,
    },
);
</script>

<template>
    <section class="app-section">
        <div
            v-if="title || subtitle || $slots.actions"
            class="flex flex-col gap-2 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
            :class="headerDivider ? 'border-b border-border' : 'pb-0'"
        >
            <div class="min-w-0">
                <h2 v-if="title" class="app-section-title">
                    {{ title }}
                </h2>
                <p
                    v-if="subtitle"
                    class="mt-0.5 text-[13px] leading-relaxed text-muted-foreground"
                >
                    {{ subtitle }}
                </p>
            </div>
            <div
                v-if="$slots.actions"
                class="flex shrink-0 flex-wrap items-center gap-2"
            >
                <slot name="actions" />
            </div>
        </div>

        <div :class="padded ? 'p-5' : ''">
            <slot />
        </div>

        <div
            v-if="$slots.footer"
            class="border-t border-border px-5 py-3 text-sm"
        >
            <slot name="footer" />
        </div>
    </section>
</template>
