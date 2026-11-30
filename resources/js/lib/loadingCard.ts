/**
 * Tarjeta de marca que comparten las pantallas de carga globales
 * (lib/routeLoadingOverlay.ts y lib/downloadOverlay.ts). Estilos en app.css
 * (`.fv-route-loading-*`): anillo que gira alrededor del logo, logo que
 * respira, onda en el punto turquesa del logo, barra indeterminada y una línea
 * de estado que rota. Con movimiento reducido todo queda estático.
 */

/** Textos de la tarjeta. */
type LoadingCardTexts = {
    title: string;
    text: string;
    /** Primera línea de estado (las siguientes las pone rotateLoadingHint). */
    hint: string;
    /** Texto del botón secundario. */
    action: string;
    /** El botón empieza oculto. */
    actionHidden?: boolean;
};

/** Cada cuánto cambia la línea de estado. */
const HINT_EVERY_MS = 2600;

/** HTML interno del overlay (sin datos del usuario: solo textos fijos). */
export function loadingCardMarkup(t: LoadingCardTexts): string {
    return `
        <div class="fv-route-loading-card">
            <div class="fv-route-loading-mark" aria-hidden="true">
                <span class="fv-route-loading-orbit"></span>
                <span class="fv-route-loading-logo-wrap">
                    <img src="/logoMrLana.png" alt="" class="fv-route-loading-logo" />
                    <span class="fv-route-loading-dot"></span>
                </span>
            </div>
            <p class="fv-route-loading-eyebrow" aria-hidden="true">MR LANA · Reportería</p>
            <p class="fv-route-loading-title">${t.title}</p>
            <p class="fv-route-loading-text">${t.text}</p>
            <div class="fv-route-loading-bar" aria-hidden="true">
                <span class="fv-route-loading-bar-fill"></span>
            </div>
            <p class="fv-route-loading-hint" aria-hidden="true">
                <span class="fv-route-loading-hint-text">${t.hint}</span>
            </p>
            <button type="button" class="fv-route-loading-action"${t.actionHidden ? ' hidden' : ''}>${t.action}</button>
        </div>
    `;
}

/**
 * Cambia la línea de estado según el tiempo transcurrido (decorativa: no es
 * avance real). Solo toca el DOM cuando el texto cambia, y entonces reinicia
 * la animación de entrada (.is-swapping).
 */
export function rotateLoadingHint(
    root: HTMLElement,
    hints: readonly string[],
    elapsedMs: number,
): void {
    const el = root.querySelector<HTMLElement>('.fv-route-loading-hint-text');

    if (!el || hints.length === 0) {
        return;
    }

    const next = hints[Math.floor(elapsedMs / HINT_EVERY_MS) % hints.length];

    if (el.textContent === next) {
        return;
    }

    el.textContent = next;
    el.classList.remove('is-swapping');
    // Fuerza un reflow para que la animación vuelva a empezar.
    void el.offsetWidth;
    el.classList.add('is-swapping');
}
