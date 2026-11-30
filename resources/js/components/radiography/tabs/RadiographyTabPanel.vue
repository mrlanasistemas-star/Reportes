<script setup lang="ts">
/**
 * RadiographyTabPanel — panel (role=tabpanel) de una pestaña de la radiografía.
 *
 * Se usa en ReportesMensuales/Preview junto con RadiographyTabBar.
 *
 * Props:
 * - tabKey: clave de la pestaña a la que pertenece.
 * - idPrefix: prefijo de ids compartido con la barra de pestañas.
 * - active: si la pestaña está seleccionada.
 */
// Panel de pestaña con montaje diferido: el contenido (y sus gráficas) NO se
// monta hasta la primera vez que se abre la pestaña; después se conserva
// montado y solo se oculta (mismo efecto que <KeepAlive> para las ya
// visitadas) — volver a una pestaña es instantáneo y no pierde su estado.
// Al activarse, el panel entra con un fundido corto (Transition sobre v-show).
import { ref, watch } from 'vue';
import { tabDomId, tabPanelDomId } from './tabIds';

const props = defineProps<{
    tabKey: string;
    idPrefix: string;
    active: boolean;
}>();

/** true desde la primera vez que la pestaña se activa (a partir de ahí queda montada). */
const visited = ref(props.active);

/** Marca el panel como visitado cuando se activa. */
watch(
    () => props.active,
    (isActive) => {
        if (isActive) {
            visited.value = true;
        }
    },
);
</script>

<template>
    <!-- Cambio de pestaña: la nueva entra con fade + 6 px (solo opacity/transform);
         la anterior se oculta al instante para no encimar dos paneles. -->
    <Transition
        enter-active-class="transition-[opacity,transform] duration-(--duration-slow) ease-(--ease-out) motion-reduce:transition-none"
        enter-from-class="translate-y-1.5 opacity-0"
    >
        <div
            v-if="visited"
            v-show="active"
            :id="tabPanelDomId(idPrefix, tabKey)"
            role="tabpanel"
            :aria-labelledby="tabDomId(idPrefix, tabKey)"
            tabindex="0"
            class="focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring"
        >
            <slot />
        </div>
    </Transition>
</template>
