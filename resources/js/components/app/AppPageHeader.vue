<script setup lang="ts">
/**
 * AppPageHeader — encabezado común de las páginas de módulo.
 *
 * Se usa en Dashboard, Estado de Resultados, Efectividad de Cobranza,
 * Reportes mensuales, OKR, Usuarios, Roles, Configuración, etc.
 *
 * DESIGN.md §13 (30-nov-2026, «títulos en el breadcrumb»): ya NO pinta un
 * título grande ni un párrafo de descripción. El título se publica al
 * breadcrumb del encabezado del layout (pageHeading.ts) y queda aquí como
 * `<h1 class="sr-only">` para lectores de pantalla; la descripción se ve como
 * ayuda «?» junto al breadcrumb. Visualmente solo queda UNA fila compacta con
 * `meta` (izquierda, texto pequeño) y `actions` (derecha); si no hay ninguno
 * de los dos, el componente no ocupa espacio.
 *
 * Props (todas se siguen aceptando por compatibilidad):
 * - title: título de la vista (h1 accesible + último nivel del breadcrumb).
 * - subtitle / description: qué es la vista; se muestra como ayuda «?».
 * - kicker: ya no se muestra (el breadcrumb da el contexto).
 * - divided: línea fina bajo la fila de meta/acciones.
 *
 * Slots: meta (periodo, fecha de cálculo, estado), actions (botones a la
 * derecha), icon (solo se muestra si es interactivo, p. ej. un enlace
 * «Volver»; un icono decorativo se omite).
 */
import type { VNode } from 'vue';
import { Comment, Fragment, Text, computed, useSlots } from 'vue';
import { usePageHeadingRegistration } from '@/components/app/pageHeading';

const props = withDefaults(
    defineProps<{
        title: string;
        subtitle?: string | null;
        description?: string | null;
        kicker?: string | null;
        divided?: boolean;
    }>(),
    {
        subtitle: null,
        description: null,
        kicker: null,
        divided: false,
    },
);

const slots = useSlots();

usePageHeadingRegistration(() => ({
    title: props.title,
    description: props.description ?? props.subtitle ?? null,
}));

/** ¿El árbol de vnodes contiene un enlace o botón? (icono «Volver» sí; decorativo no). */
function hasInteractive(nodes: VNode[]): boolean {
    return nodes.some((node) => {
        if (node.type === Comment || node.type === Text) {
            return false;
        }

        if (node.type === Fragment && Array.isArray(node.children)) {
            return hasInteractive(node.children as VNode[]);
        }

        const p = node.props ?? {};

        return (
            node.type === 'a' ||
            node.type === 'button' ||
            'href' in p ||
            'onClick' in p
        );
    });
}

const showIcon = computed(() =>
    slots.icon ? hasInteractive(slots.icon()) : false,
);
const visible = computed(
    () => showIcon.value || !!slots.meta || !!slots.actions,
);
</script>

<template>
    <header
        v-if="visible"
        class="flex min-h-9 flex-wrap items-center gap-x-3 gap-y-2"
        :class="divided ? 'border-b border-border pb-3' : ''"
    >
        <h1 class="sr-only">{{ title }}</h1>
        <div
            v-if="showIcon"
            class="-ml-1 flex size-8 shrink-0 items-center justify-center rounded-md transition-colors duration-150 hover:bg-hover [&_svg]:size-[18px]"
        >
            <slot name="icon" />
        </div>
        <div
            v-if="$slots.meta"
            class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground"
        >
            <slot name="meta" />
        </div>
        <div
            v-if="$slots.actions"
            class="ml-auto flex shrink-0 flex-wrap items-center justify-end gap-2"
        >
            <slot name="actions" />
        </div>
    </header>
    <h1 v-else class="sr-only">{{ title }}</h1>
</template>
