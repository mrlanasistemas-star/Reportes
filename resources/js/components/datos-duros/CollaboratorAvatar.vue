<script setup lang="ts">
/**
 * CollaboratorAvatar — foto redonda del colaborador (viene de MR LANA PEOPLE).
 * Si no tiene foto o la imagen no carga, muestra sus iniciales sobre un fondo
 * neutro. Puede llevar un punto con el color de su categoría.
 *
 * - photoUrl: ruta relativa al sitio; aquí se le antepone la base de la app.
 * - muted: tono apagado (colaborador dado de baja).
 * - dotColor / dotLabel: punto de categoría en la esquina y su texto de ayuda.
 */
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { getInitials } from '@/composables/useInitials';

const props = withDefaults(
    defineProps<{
        name: string;
        photoUrl?: string | null;
        size?: 'sm' | 'md' | 'lg';
        muted?: boolean;
        dotColor?: string | null;
        dotLabel?: string | null;
    }>(),
    {
        photoUrl: null,
        size: 'md',
        muted: false,
        dotColor: null,
        dotLabel: null,
    },
);

const SIZES = {
    sm: { box: 'size-8 text-[11px]', dot: 'size-2.5' },
    md: { box: 'size-10 text-[13px]', dot: 'size-3' },
    lg: { box: 'size-14 text-lg sm:size-16 sm:text-xl', dot: 'size-3.5' },
} as const;

const page = usePage<{ base?: string }>();
const failed = ref(false);
const src = computed(() =>
    props.photoUrl && !failed.value
        ? `${page.props.base ?? ''}${props.photoUrl}`
        : null,
);

// Al cambiar de persona (‹ › en la ficha) se vuelve a intentar con su foto.
watch(
    () => props.photoUrl,
    () => (failed.value = false),
);
</script>

<template>
    <span
        :class="[
            'relative flex shrink-0 items-center justify-center rounded-full font-semibold select-none',
            SIZES[size].box,
            muted || src
                ? 'bg-muted text-muted-foreground'
                : 'bg-primary/10 text-primary',
        ]"
    >
        <img
            v-if="src"
            :src="src"
            :alt="`Foto de ${name}`"
            loading="lazy"
            decoding="async"
            draggable="false"
            :class="[
                'size-full rounded-full object-cover',
                muted && 'opacity-70 grayscale',
            ]"
            @error="failed = true"
        />
        <span v-else aria-hidden="true">{{ getInitials(name) }}</span>
        <span
            v-if="dotColor"
            :class="[
                'absolute -right-0.5 -bottom-0.5 rounded-full ring-2 ring-card',
                SIZES[size].dot,
            ]"
            :style="{ backgroundColor: dotColor }"
            :title="dotLabel ?? undefined"
            aria-hidden="true"
        />
    </span>
</template>
