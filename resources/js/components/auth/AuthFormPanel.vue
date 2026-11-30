<script setup lang="ts">
/**
 * AuthFormPanel — columna del formulario en las pantallas de acceso.
 *
 * Se usa en pages/auth/Login y pages/auth/ForgotPassword. Muestra la marca en
 * móvil/tableta, el título y subtítulo (distintos para móvil y escritorio), un
 * aviso de estado opcional y el formulario recibido por slot. El formulario va
 * directo sobre el lienzo (sin tarjeta): una sola columna tranquila.
 *
 * Props:
 * - mobileTitle / desktopTitle: título para pantallas chicas / desde lg.
 * - mobileSubtitle: subtítulo para móvil (si falta se usa desktopSubtitle).
 * - desktopSubtitle: subtítulo desde lg.
 * - status: mensaje de éxito a mostrar sobre el formulario (p. ej. "enlace enviado").
 *
 * Slots: default (formulario), footer (enlaces bajo el formulario).
 */
import { ShieldCheck } from 'lucide-vue-next';
import AuthBrand from '@/components/auth/AuthBrand.vue';

withDefaults(
    defineProps<{
        mobileTitle: string;
        mobileSubtitle?: string;
        desktopTitle: string;
        desktopSubtitle: string;
        status?: string;
    }>(),
    { mobileSubtitle: undefined, status: undefined },
);

/** Año actual para el aviso de derechos reservados. */
const year = new Date().getFullYear();
</script>

<template>
    <main
        class="flex min-h-svh flex-col bg-background px-5 py-8 sm:px-10 lg:py-12"
    >
        <!-- Marca visible en móvil/tableta (en escritorio vive en el panel izquierdo) -->
        <div class="app-enter lg:hidden">
            <AuthBrand size="sm" />
        </div>

        <div class="flex flex-1 items-center justify-center py-10">
            <div class="w-full max-w-sm">
                <div class="app-enter mb-8" style="--app-delay: 40ms">
                    <h1
                        class="text-2xl font-semibold tracking-[-0.02em] text-foreground"
                    >
                        <span class="lg:hidden">{{ mobileTitle }}</span>
                        <span class="hidden lg:inline">{{ desktopTitle }}</span>
                    </h1>
                    <p
                        class="mt-2 text-sm leading-relaxed text-muted-foreground"
                    >
                        <span class="lg:hidden">{{
                            mobileSubtitle ?? desktopSubtitle
                        }}</span>
                        <span class="hidden lg:inline">{{
                            desktopSubtitle
                        }}</span>
                    </p>
                </div>

                <div
                    v-if="status"
                    role="status"
                    class="app-banner app-banner-success mb-6"
                >
                    <ShieldCheck aria-hidden="true" />
                    <p class="font-medium">{{ status }}</p>
                </div>

                <div class="app-enter" style="--app-delay: 80ms">
                    <slot />
                </div>

                <slot name="footer" />
            </div>
        </div>

        <p class="text-center text-xs text-muted-foreground lg:hidden">
            © {{ year }} MR LANA. Todos los derechos reservados.
        </p>
    </main>
</template>
