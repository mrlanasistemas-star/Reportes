<script setup lang="ts">
/**
 * Layout simple de autenticación: marca arriba y una columna con
 * título/descripción y el formulario en el slot, sobre el lienzo (sin
 * tarjeta, igual que el inicio de sesión). Usado por AuthLayout para confirmar
 * contraseña, restablecer, verificar correo y código en dos pasos.
 */
import AuthBrand from '@/components/auth/AuthBrand.vue';

/** Props: título y descripción que encabezan el formulario. */
defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <main class="flex min-h-svh flex-col bg-background px-5 py-8 sm:px-10">
        <div class="app-enter">
            <AuthBrand size="sm" />
        </div>
        <div class="flex flex-1 items-center justify-center py-10">
            <div class="w-full max-w-sm">
                <div class="app-enter mb-8" style="--app-delay: 40ms">
                    <h1
                        class="text-2xl font-semibold tracking-[-0.02em] text-foreground"
                    >
                        {{ title }}
                    </h1>
                    <p
                        v-if="description"
                        class="mt-2 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{ description }}
                    </p>
                </div>
                <div class="app-enter" style="--app-delay: 80ms">
                    <slot />
                </div>
            </div>
        </div>
    </main>
</template>
