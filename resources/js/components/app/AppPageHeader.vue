<script setup lang="ts">
/**
 * AppPageHeader — encabezado común de las páginas de módulo.
 *
 * Se usa en Estado de Resultados, Efectividad de Cobranza, Reportes mensuales,
 * OKR, Usuarios, Roles, etc.
 *
 * Sistema visual 30-nov-2026 (DESIGN.md → «Encabezado de página»): título de
 * 20–22 px (no un rótulo gigante: el breadcrumb del layout ya dice dónde
 * estás), subtítulo de una o dos líneas y acciones a la derecha.
 *
 * Props:
 * - title: título principal (h1).
 * - subtitle: descripción bajo el título (opcional).
 * - kicker: contexto corto sobre el título (opcional; en código nuevo no hace
 *   falta, el breadcrumb ya lo da). Se muestra discreto, sin MAYÚSCULAS.
 * - divided: línea fina bajo el encabezado (opcional, por defecto false).
 *
 * Slots: icon (icono a la izquierda), actions (botones alineados a la derecha),
 * meta (línea extra bajo el subtítulo: periodo, fecha de cálculo, estado).
 */
withDefaults(
    defineProps<{
        title: string;
        subtitle?: string | null;
        kicker?: string | null;
        divided?: boolean;
    }>(),
    {
        subtitle: null,
        kicker: null,
        divided: false,
    },
);
</script>

<template>
    <header
        class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between sm:gap-6"
        :class="divided ? 'border-b border-border pb-4' : ''"
    >
        <div class="flex min-w-0 items-start gap-3">
            <div
                v-if="$slots.icon"
                class="mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-lg border bg-card text-primary [&_svg]:size-[18px]"
                aria-hidden="true"
            >
                <slot name="icon" />
            </div>
            <div class="min-w-0">
                <p v-if="kicker" class="app-kicker mb-0.5">
                    {{ kicker }}
                </p>
                <h1 class="app-title">
                    {{ title }}
                </h1>
                <p v-if="subtitle" class="app-subtitle mt-1 max-w-3xl">
                    {{ subtitle }}
                </p>
                <div
                    v-if="$slots.meta"
                    class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground"
                >
                    <slot name="meta" />
                </div>
            </div>
        </div>

        <div
            v-if="$slots.actions"
            class="flex shrink-0 flex-wrap items-center gap-2"
        >
            <slot name="actions" />
        </div>
    </header>
</template>
