<script setup lang="ts">
/**
 * AuthAsidePanel — panel de marca de las pantallas de acceso (solo desde lg).
 *
 * Se usa en pages/auth/Login y pages/auth/ForgotPassword. Foto institucional
 * bajo un velo uniforme, logo, un mensaje principal, tres frases sobre lo que
 * hace el sistema y el aviso de derechos. Sin props ni emits.
 *
 * Siempre oscuro: la clase `dark` del contenedor activa los tokens del tema
 * oscuro solo dentro del panel (fondo del marco, texto y verde de marca), sin
 * colores sueltos. Sin animaciones constantes: solo la entrada de .app-enter.
 */
import {
    CalendarRange,
    ChartNoAxesCombined,
    ShieldCheck,
} from 'lucide-vue-next';
import AuthBrand from '@/components/auth/AuthBrand.vue';
import loginSide from '@/img/login-side.jpg';

/** Año actual para el aviso de derechos reservados. */
const year = new Date().getFullYear();

/** Las tres frases del panel (icono, título y texto). */
const highlights = [
    {
        icon: ChartNoAxesCombined,
        title: 'Radiografía financiera',
        text: 'EBITDA, colocación, recuperación, cartera y mora por sucursal.',
    },
    {
        icon: CalendarRange,
        title: 'Cierre mensual guiado',
        text: 'Carga de archivos, validación e incidencias en un solo flujo.',
    },
    {
        icon: ShieldCheck,
        title: 'Acceso por rol',
        text: 'Cada persona ve solo los módulos y sucursales que le corresponden.',
    },
];
</script>

<template>
    <aside
        class="dark relative hidden overflow-hidden bg-sidebar text-foreground lg:flex lg:flex-col lg:justify-between lg:p-12 xl:p-16"
    >
        <img
            :src="loginSide"
            alt=""
            draggable="false"
            loading="eager"
            decoding="async"
            fetchpriority="high"
            class="pointer-events-none absolute inset-0 size-full object-cover opacity-30 grayscale-[35%]"
        />
        <!-- Velo uniforme para que el texto se lea sobre cualquier zona de la foto -->
        <div
            class="pointer-events-none absolute inset-0 bg-sidebar/70"
            aria-hidden="true"
        ></div>

        <div class="app-enter relative">
            <AuthBrand inverted />
        </div>

        <div class="relative max-w-md">
            <h2
                class="app-enter text-3xl leading-[1.15] font-semibold tracking-[-0.02em] text-balance xl:text-[2.5rem]"
                style="--app-delay: 60ms"
            >
                La operación de cada sucursal, clara y en un solo lugar.
            </h2>

            <ul class="mt-10 space-y-0 divide-y divide-border border-y">
                <li
                    v-for="(item, i) in highlights"
                    :key="item.title"
                    class="app-enter flex gap-3.5 py-4"
                    :style="{ '--app-delay': `${120 + i * 50}ms` }"
                >
                    <component
                        :is="item.icon"
                        class="mt-0.5 size-4 shrink-0 text-primary"
                        aria-hidden="true"
                    />
                    <span>
                        <span class="block text-sm font-medium">{{
                            item.title
                        }}</span>
                        <span
                            class="mt-0.5 block text-sm text-muted-foreground"
                            >{{ item.text }}</span
                        >
                    </span>
                </li>
            </ul>
        </div>

        <p class="relative text-xs text-muted-foreground">
            © {{ year }} MR LANA. Todos los derechos reservados.
        </p>
    </aside>
</template>
