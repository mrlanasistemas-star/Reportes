<script setup lang="ts">
/**
 * AppEmptyState — estado vacío con icono, título y mensaje.
 *
 * Se usa en listados sin resultados (UsersTable, UserAuditLog, páginas de OKR, etc.).
 * El mensaje debe decir QUÉ hacer (p. ej. «Quita filtros o elige otro
 * periodo»), no solo que no hay datos.
 *
 * Props:
 * - title: título (por defecto "Sin resultados").
 * - message: explicación (por defecto "No hay información disponible para mostrar.").
 * - bare: sin borde ni fondo, para usarlo DENTRO de una tarjeta o tabla
 *   (evita tarjeta-dentro-de-tarjeta). Por defecto false.
 *
 * Slots: icon (sustituye el icono por defecto), default (acciones opcionales
 * bajo el mensaje, p. ej. un botón).
 */
import { Inbox } from 'lucide-vue-next';

withDefaults(
    defineProps<{
        title?: string;
        message?: string;
        bare?: boolean;
    }>(),
    {
        title: 'Sin resultados',
        message: 'No hay información disponible para mostrar.',
        bare: false,
    },
);
</script>

<template>
    <div
        class="flex flex-col items-center justify-center px-6 text-center"
        :class="
            bare
                ? 'py-10'
                : 'rounded-xl border border-dashed border-border bg-card py-12'
        "
    >
        <!-- Ícono con flotación lenta (ambiental, .app-float) sobre un halo
             fijo; con movimiento reducido queda quieto. -->
        <div
            class="relative mb-3 grid size-14 place-items-center"
            aria-hidden="true"
        >
            <span
                class="absolute inset-0 rounded-full bg-muted/60 ring-1 ring-border/60"
            />
            <div
                class="app-float relative flex size-10 items-center justify-center rounded-lg border border-border bg-card text-muted-foreground shadow-soft-xs [&_svg]:size-5"
            >
                <slot name="icon">
                    <Inbox />
                </slot>
            </div>
        </div>

        <h3 class="text-sm font-semibold text-foreground">
            {{ title }}
        </h3>

        <p
            class="mt-1 max-w-sm text-[13px] leading-relaxed text-muted-foreground"
        >
            {{ message }}
        </p>

        <div
            v-if="$slots.default"
            class="mt-4 flex flex-wrap justify-center gap-2"
        >
            <slot />
        </div>
    </div>
</template>
