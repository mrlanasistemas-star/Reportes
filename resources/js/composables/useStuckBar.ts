import type { Ref } from 'vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Barra que se queda fija arriba al hacer scroll, aunque un contenedor del
 * layout tenga `overflow` (ahí `position: sticky` no funciona).
 *
 * `host` es el hueco que ocupa la barra en la página. Cuando sale por arriba,
 * la barra pasa a `position: fixed` con el mismo ancho y posición del hueco, y
 * el hueco conserva su altura para que el contenido no salte.
 */
export function useStuckBar(
    host: Ref<HTMLElement | null>,
    bar: Ref<HTMLElement | null>,
) {
    const stuck = ref(false);
    const box = ref({ left: 0, width: 0, height: 0 });
    let io: IntersectionObserver | null = null;
    let ro: ResizeObserver | null = null;

    function measure(): void {
        const h = host.value;

        if (!h) {
            return;
        }

        const r = h.getBoundingClientRect();
        box.value = {
            left: r.left,
            width: r.width,
            height: bar.value?.offsetHeight ?? box.value.height,
        };
    }

    onMounted(() => {
        if (!host.value) {
            return;
        }

        measure();
        io = new IntersectionObserver(
            ([entry]) => {
                measure();
                stuck.value =
                    !entry.isIntersecting && entry.boundingClientRect.top < 0;
            },
            { threshold: 0 },
        );
        io.observe(host.value);
        ro = new ResizeObserver(measure);
        ro.observe(host.value);
        window.addEventListener('resize', measure);
    });

    onBeforeUnmount(() => {
        io?.disconnect();
        ro?.disconnect();
        window.removeEventListener('resize', measure);
    });

    return { stuck, box };
}
