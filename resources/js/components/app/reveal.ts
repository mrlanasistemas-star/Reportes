/**
 * v-reveal — aparición de una sección al entrar en pantalla (DESIGN.md §10).
 *
 * Uso (script setup):
 *   import { vReveal } from '@/components/app/reveal';
 *   <AppSectionCard v-reveal>…</AppSectionCard>
 *   <div v-reveal="120">…</div>   ← retraso opcional en ms
 *
 * Una sola vez por elemento: al cruzar el 10 % inferior de la ventana recibe
 * data-revealed="true" (fade + 12 px, clase .app-reveal) y deja de
 * observarse. Lo que ya está en pantalla al cargar entra de inmediato. Sin
 * IntersectionObserver o con movimiento reducido no oculta nada.
 *
 * Úsalo en secciones BAJO el primer pliegue (gráficas, tablas largas); lo que
 * se ve al abrir la página ya entra con la transición de página.
 */
import type { Directive } from 'vue';

let observer: IntersectionObserver | null = null;

function sharedObserver(): IntersectionObserver {
    observer ??= new IntersectionObserver(
        (entries) => {
            for (const entry of entries) {
                if (entry.isIntersecting) {
                    (entry.target as HTMLElement).dataset.revealed = 'true';
                    observer?.unobserve(entry.target);
                }
            }
        },
        { rootMargin: '0px 0px -10% 0px', threshold: 0.01 },
    );

    return observer;
}

function canAnimate(): boolean {
    return (
        typeof window !== 'undefined' &&
        'IntersectionObserver' in window &&
        !window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    );
}

export const vReveal: Directive<HTMLElement, number | undefined> = {
    mounted(el, binding) {
        if (!canAnimate()) {
            return;
        }

        if (binding.value) {
            el.style.setProperty('--app-delay', `${binding.value}ms`);
        }

        el.classList.add('app-reveal');
        sharedObserver().observe(el);
    },
    beforeUnmount(el) {
        observer?.unobserve(el);
    },
};
