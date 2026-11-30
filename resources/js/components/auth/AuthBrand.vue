<script setup lang="ts">
/**
 * AuthBrand — logo y nombre "MR LANA / Reportes financieros" para las
 * pantallas de acceso.
 *
 * Lo usan AuthAsidePanel, AuthFormPanel y AuthSimpleLayout.
 *
 * Props:
 * - inverted: sobre fondo oscuro (placa sin sombra, anillo tenue).
 * - size: 'sm' o 'md' (por defecto) para el tamaño de la placa del logo.
 */
// El logo oficial es negro con fondo transparente: siempre va sobre una placa
// blanca para leerse en claro y oscuro (igual que AppLogo).
withDefaults(defineProps<{ inverted?: boolean; size?: 'sm' | 'md' }>(), {
    inverted: false,
    size: 'md',
});
</script>

<template>
    <div class="flex items-center gap-3">
        <span
            :class="[
                'flex shrink-0 items-center justify-center rounded-lg bg-white ring-1',
                size === 'sm' ? 'size-9 p-1.5' : 'size-11 p-1.5',
                inverted ? 'ring-white/15' : 'shadow-soft-xs ring-border',
            ]"
        >
            <img
                src="/logoMrLana.png"
                alt="Logo Mr Lana"
                width="256"
                height="256"
                decoding="async"
                draggable="false"
                class="size-full object-contain"
            />
        </span>
        <span class="leading-tight">
            <span
                class="block text-[0.9375rem] font-semibold tracking-[-0.01em] text-foreground"
                >MR LANA</span
            >
            <span class="block text-xs text-muted-foreground"
                >Reportes financieros</span
            >
        </span>
    </div>
</template>
