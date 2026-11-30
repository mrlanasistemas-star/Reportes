/**
 * Título de la página actual para el breadcrumb del encabezado.
 *
 * DESIGN.md §13: el título de la vista vive en el breadcrumb, no en un h1
 * grande dentro del contenido. AppPageHeader registra aquí su `title` y su
 * descripción; AppSidebarHeader los lee para completar las migas de pan
 * (cuando la página no define las suyas) y para mostrar la ayuda «?».
 *
 * Se comparte por provide/inject desde AppSidebarLayout (no hay estado de
 * módulo global): si un AppPageHeader se monta fuera de ese layout, el
 * registro simplemente no hace nada.
 */
import type { InjectionKey, Ref } from 'vue';
import { inject, onBeforeUnmount, provide, ref, toRaw, watchEffect } from 'vue';

/** Lo que una página publica para el encabezado del layout. */
export type PageHeading = {
    title: string;
    description: string | null;
};

const PAGE_HEADING_KEY: InjectionKey<Ref<PageHeading | null>> =
    Symbol('page-heading');

/** Lo llama el layout: crea y comparte el título de la página actual. */
export function providePageHeading(): Ref<PageHeading | null> {
    const heading = ref<PageHeading | null>(null);
    provide(PAGE_HEADING_KEY, heading);

    return heading;
}

/** Lo llama el encabezado del layout para leer el título publicado. */
export function injectPageHeading(): Ref<PageHeading | null> {
    return inject(PAGE_HEADING_KEY, ref(null));
}

/**
 * Lo llama AppPageHeader: publica su título mientras está montado. Al
 * desmontarse solo limpia si nadie más lo reemplazó (la página siguiente ya
 * pudo haber publicado el suyo).
 */
export function usePageHeadingRegistration(source: () => PageHeading): void {
    const heading = inject(PAGE_HEADING_KEY, null);

    if (!heading) {
        return;
    }

    let mine: PageHeading | null = null;

    watchEffect(() => {
        mine = source();
        heading.value = mine;
    });

    onBeforeUnmount(() => {
        if (heading.value && toRaw(heading.value) === mine) {
            heading.value = null;
        }
    });
}
