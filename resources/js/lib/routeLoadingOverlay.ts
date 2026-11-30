import { router } from '@inertiajs/vue3';
import { toast } from '@/components/feedback/Toast';
import { loadingCardMarkup, rotateLoadingHint } from '@/lib/loadingCard';

// Pantalla de carga global (cierre 17-sep-2026, ronda 6 — "tarda muchísimo entrar,
// no sé si está haciendo algo"). Dos disparadores distintos comparten el mismo
// overlay singleton (creado una sola vez en el DOM, fuera del árbol de Inertia):
//   1) attachInertiaRouteLoading() — cualquier navegación Inertia (login → dashboard,
//      <Link>, router.visit, useForm().post()).
//   2) showRouteLoading()/hideRouteLoading() — llamado a mano donde el "cambio de
//      pantalla" no es una navegación Inertia sino un fetch() propio (p. ej.
//      Dashboard.vue al cambiar de periodo).
// refCount evita que una llamada termine oculte el overlay mientras otra sigue en
// curso (p. ej. si ambos disparadores coincidieran).
//
// SHOW_DELAY_MS (ronda 7 — "me sale hasta cambiando de módulo, hay módulos que no
// tardan, quítalo ahí"): el timer de showRouteLoading() ya se cancelaba solo si
// 'finish' llegaba antes del delay (nunca se agrega la clase is-visible) — el
// overlay JAMÁS debería aparecer en una navegación rápida. El bug real era el
// propio delay: 150ms es más corto que casi cualquier ida y vuelta al servidor,
// así que en la práctica SIEMPRE alcanzaba a mostrarse, hasta en módulos livianos.
// 600ms es el umbral clásico de "esto se siente lento, hace falta feedback" — por
// debajo de eso una navegación se percibe instantánea y no debe interrumpirse con
// pantalla completa.
/** Id del overlay en el DOM. */
const OVERLAY_ID = 'fv-route-loading';
/** Retraso antes de mostrarlo (ver explicación arriba). */
const SHOW_DELAY_MS = 600;
/**
 * Una vez visible, el overlay se queda al menos este tiempo: si la carga
 * termina 50 ms después de aparecer, cerrarlo de golpe se ve como un parpadeo.
 */
const MIN_VISIBLE_MS = 450;
/** Línea de estado que rota bajo la barra (decorativa: no es avance real). */
const ROUTE_HINTS = [
    'Reuniendo la información del periodo',
    'Ordenando cifras por sucursal',
    'Preparando tablas y gráficas',
    'Ya casi está listo',
];

// Cierre 18-sep-2026 — "Generar reporte"/"Cargar registros" solo encolan un Job
// (GenerateRadiographyJob/UpdatePeriodDatabaseJob) y el backend responde de inmediato;
// el resto lo hace el worker en segundo plano y avisa por correo. Antes, este mismo
// router.post (Inertia) disparaba el overlay global de pantalla completa como si fuera
// una navegación pesada, dando la sensación de que el navegador se quedaba bloqueado
// esperando terminar TODA la generación. Estas rutas solo confirman "job encolado" —
// el feedback correcto es el spinner local del botón (ya implementado en
// Historico-General/index.vue vía isGeneratingReport/isSubmitting) + el toast/alert de
// "en cola", nunca el overlay de página completa. NO incluye incidencias (fuera de
// alcance de este fix) ni procesar-ahora (ese sí bloquea la pestaña a propósito, y ya
// tiene su propio SweetAlert de "Procesando…").
const BACKGROUND_ENQUEUE_PATH_PATTERNS: RegExp[] = [
    /\/generar-radiografia$/,
    /\/generar-reporte\/cancelar$/,
    /\/actualizar-bd$/,
    /\/actualizacion-bd\/cancelar$/,
    /\/actualizacion-bd\/reencolar$/,
    /\/actualizacion-bd\/limpiar$/,
    /\/procesar-fuentes-pendientes$/,
    /\/reprocesar-fuentes-con-error$/,
];

// Corrección (oct-2026) — "sube un Excel en Histórico General, la pantalla morada
// 'Espera un momento' se queda trabada y bloquea todo el sitio". POST /historico-general
// (ReportUploadController::store) GUARDA el archivo y responde de inmediato — no es una
// navegación pesada ni un proceso en segundo plano: es exactamente el mismo caso que la
// lista de arriba (confirmación rápida, nunca debe tomar la pantalla completa). El
// feedback real ya existe de forma local: el diálogo "Subiendo archivo" de
// Historico-General/index.vue (con el progreso real de subida, ver onProgress) y el
// estado de cada SourceUploadCard. Solo aplica al MÉTODO POST — la carga normal de la
// página (`GET /historico-general`) sí debe mostrar el overlay si tarda, como cualquier
// otra navegación.
const UPLOAD_SAVE_PATH_PATTERNS: RegExp[] = [/^\/historico-general\/?$/];

// Corrección 15-oct-2026 — "al activar un OKR incompleto aparece el error y además
// el modal morado, que se queda abierto". El módulo OKR NUNCA usa la pantalla
// completa: cada acción (activar, guardar KR, filtros, check-in, evidencias,
// documentos) tiene su propio indicador local (spinner en el botón + mensaje al
// terminar). La pantalla completa queda solo para los procesos extensos ya
// autorizados (Reportería / Histórico General).
const LOCAL_FEEDBACK_MODULE_PATTERNS: RegExp[] = [/^\/okr(\/|$)/];

// Fase 8.14 (15-oct-2026) — un envío de formulario (POST/PUT/PATCH/DELETE) no es
// un cambio de pantalla: el botón ya muestra su propio estado ("Guardando…",
// spinner, disabled) y, si hay 422/403/500, el error aparece junto al campo o en
// un aviso. Tapar toda la página ahí solo estorbaba (iniciar sesión, guardar un
// usuario, editar un rol, eliminar un periodo). La única excepción son los
// procesos largos de Histórico General (incidencias, procesar), que conservan la
// pantalla de espera que ya conocen los usuarios.
const LONG_PROCESS_MUTATION_PATTERNS: RegExp[] = [/^\/historico-general\//];

/** Subconjunto de la visita de Inertia que se usa para decidir si mostrar el overlay. */
type OverlayVisit = {
    url: URL;
    method?: string;
    only?: string[];
    async?: boolean;
    prefetch?: boolean;
};

/**
 * Decide si una visita Inertia NO debe mostrar el overlay de pantalla completa:
 * recargas parciales/asíncronas/precargas, encolado de jobs, módulo OKR, guardado
 * de archivos en Histórico General y cualquier mutación (POST/PUT/PATCH/DELETE)
 * que no sea un proceso largo de Histórico General.
 */
export function isExcludedFromGlobalOverlay(visit: OverlayVisit): boolean {
    // Recarga parcial de una tarjeta/consulta (only), petición asíncrona o precarga:
    // la página sigue usable y cada componente muestra su propio estado de carga.
    if (
        (visit.only?.length ?? 0) > 0 ||
        visit.async === true ||
        visit.prefetch === true
    ) {
        return true;
    }

    if (
        BACKGROUND_ENQUEUE_PATH_PATTERNS.some((pattern) =>
            pattern.test(visit.url.pathname),
        )
    ) {
        return true;
    }

    if (
        LOCAL_FEEDBACK_MODULE_PATTERNS.some((pattern) =>
            pattern.test(visit.url.pathname),
        )
    ) {
        return true;
    }

    const method = (visit.method ?? 'get').toLowerCase();

    if (
        method === 'post' &&
        UPLOAD_SAVE_PATH_PATTERNS.some((pattern) =>
            pattern.test(visit.url.pathname),
        )
    ) {
        return true;
    }

    return (
        method !== 'get' &&
        !LONG_PROCESS_MUTATION_PATTERNS.some((pattern) =>
            pattern.test(visit.url.pathname),
        )
    );
}

/** Elemento del overlay, timer de aparición y número de cargas activas. */
let overlayEl: HTMLDivElement | null = null;
let showTimer: ReturnType<typeof setTimeout> | undefined;
let hideTimer: ReturnType<typeof setTimeout> | undefined;
/** Momento en que el overlay se hizo visible (0 = oculto). */
let visibleSince = 0;
let refCount = 0;

// Corrección (oct-2026): un contador ciego puede desincronizarse si, por cualquier
// motivo (una versión futura de Inertia, un evento duplicado, dos triggers
// coincidiendo), 'start'/'finish' no llegan exactamente en pares para la MISMA
// visita. En vez de confiar solo en el conteo, cada visita de Inertia se identifica
// por el objeto `visit` que el propio router entrega (estable entre 'start' y
// 'finish' — ver @inertiajs/core RequestParams.all()): nunca se incrementa dos
// veces la misma visita, nunca se decrementa una que no se contó.
const activeInertiaVisits = new WeakSet<object>();

// 16-oct-2026 — "la pantalla de carga no aguanta: dice tiempo de espera, intenta
// de nuevo, pero si lo dejo sí carga". Antes un watchdog de 45 s cerraba el
// overlay con un aviso de reintento aunque la petición SEGUÍA viva (módulos con
// mucha información tardan más). Ahora la pantalla espera mientras la carga
// siga en curso: a los 12 s muestra un contador tranquilo, a los 60 s ofrece
// "Seguir usando la aplicación" (sin cancelar nada) y solo a los 10 min se
// libera sola, como red de seguridad ante un evento perdido de Inertia.
const SLOW_NOTICE_MS = 12_000;
const OFFER_DISMISS_MS = 60_000;
const HARD_SAFETY_MS = 600_000;
let watchdogTimer: ReturnType<typeof setTimeout> | undefined;
let tickTimer: ReturnType<typeof setInterval> | undefined;
let startedAt = 0;

/** Ajusta textos del overlay según el tiempo transcurrido y muestra el botón de "seguir usando" a los 60 s. */
function setSlowState(elapsedMs: number): void {
    const el = ensureOverlay();
    const title = el.querySelector<HTMLElement>('.fv-route-loading-title');
    const text = el.querySelector<HTMLElement>('.fv-route-loading-text');
    const action = el.querySelector<HTMLElement>('.fv-route-loading-action');
    rotateLoadingHint(el, ROUTE_HINTS, elapsedMs);

    if (elapsedMs < SLOW_NOTICE_MS) {
        if (title) {
            title.textContent = 'Espera un momento';
        }

        if (text) {
            text.textContent =
                'Estamos cargando toda la información que necesitas, esto puede tardar unos segundos.';
        }

        action?.setAttribute('hidden', '');

        return;
    }

    const seconds = Math.round(elapsedMs / 1000);

    if (title) {
        title.textContent = `Sigue cargando… ${seconds} s`;
    }

    if (text) {
        text.textContent =
            'Este módulo reúne mucha información y puede tardar un poco más. No cierres ni recargues la ventana: se abrirá en cuanto termine.';
    }

    if (elapsedMs >= OFFER_DISMISS_MS) {
        action?.removeAttribute('hidden');
    }
}

/** Reinicia el contador de segundos y la red de seguridad de 10 min que libera la pantalla. */
function armWatchdog(): void {
    clearTimeout(watchdogTimer);
    clearInterval(tickTimer);
    startedAt = Date.now();
    setSlowState(0);
    tickTimer = setInterval(() => setSlowState(Date.now() - startedAt), 1000);
    watchdogTimer = setTimeout(() => {
        if (refCount <= 0) {
            return;
        }

        console.warn(
            '[routeLoadingOverlay] 10 min sin confirmación de Inertia — se libera la pantalla por seguridad.',
        );
        refCount = 0;
        forceHideOverlay();
        void toast.fire({
            icon: 'warning',
            title: 'La carga no respondió después de 10 minutos. Revisa tu conexión y vuelve a intentarlo.',
        });
    }, HARD_SAFETY_MS);
}

/** Detiene el contador y la red de seguridad. */
function stopWatchdog(): void {
    clearTimeout(watchdogTimer);
    clearInterval(tickTimer);
}

/** Crea (una sola vez) el overlay en <body> y lo devuelve. */
function ensureOverlay(): HTMLDivElement {
    if (overlayEl) {
        return overlayEl;
    }

    const el = document.createElement('div');
    el.id = OVERLAY_ID;
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.innerHTML = loadingCardMarkup({
        title: 'Espera un momento',
        text: 'Estamos cargando toda la información que necesitas, esto puede tardar unos segundos.',
        hint: ROUTE_HINTS[0],
        action: 'Seguir usando la aplicación',
        actionHidden: true,
    });
    // Ocultar NO cancela la carga: Inertia abrirá la pantalla cuando termine.
    el.querySelector('.fv-route-loading-action')?.addEventListener(
        'click',
        () => {
            stopWatchdog();
            forceHideOverlay();
        },
    );
    document.body.appendChild(el);
    overlayEl = el;

    return el;
}

/** Oculta el overlay de inmediato sin tocar el contador. */
function forceHideOverlay(): void {
    clearTimeout(showTimer);
    clearTimeout(hideTimer);
    visibleSince = 0;
    ensureOverlay().classList.remove('is-visible');
}

/** Oculta el overlay respetando MIN_VISIBLE_MS si alcanzó a mostrarse. */
function hideWhenSettled(): void {
    clearTimeout(showTimer);
    clearTimeout(hideTimer);

    const shownFor = visibleSince ? Date.now() - visibleSince : Infinity;

    if (shownFor >= MIN_VISIBLE_MS) {
        forceHideOverlay();

        return;
    }

    hideTimer = setTimeout(() => {
        if (refCount <= 0) {
            forceHideOverlay();
        }
    }, MIN_VISIBLE_MS - shownFor);
}

/**
 * Registra una carga activa y muestra el overlay tras `delay` ms (si no termina antes).
 * Uso manual para cargas que no son navegación Inertia (fetch propio).
 */
export function showRouteLoading(delay = SHOW_DELAY_MS): void {
    refCount += 1;
    armWatchdog();
    const el = ensureOverlay();
    clearTimeout(hideTimer);

    // Ya visible (otra carga seguida): no se reinicia el retraso.
    if (el.classList.contains('is-visible')) {
        return;
    }

    clearTimeout(showTimer);
    showTimer = setTimeout(() => {
        visibleSince = Date.now();
        el.classList.add('is-visible');
    }, delay);
}

/** Termina una carga activa; oculta el overlay cuando ya no queda ninguna. */
export function hideRouteLoading(): void {
    refCount = Math.max(0, refCount - 1);

    if (refCount > 0) {
        return;
    }

    stopWatchdog();
    hideWhenSettled();
}

/**
 * Engancha el overlay a los eventos 'start'/'finish' del router de Inertia,
 * contando cada visita una sola vez. Se llama una vez desde app.ts.
 */
export function attachInertiaRouteLoading(): void {
    router.on('start', (event) => {
        const visit = event.detail.visit;

        if (isExcludedFromGlobalOverlay(visit)) {
            return;
        }

        // Nunca contar dos veces la MISMA visita (p. ej. si Inertia alguna vez
        // disparara 'start' más de una vez para el mismo objeto de visita).
        if (activeInertiaVisits.has(visit)) {
            return;
        }

        activeInertiaVisits.add(visit);
        showRouteLoading();
    });
    router.on('finish', (event) => {
        const visit = event.detail.visit;

        // Si esta visita nunca se contó (estaba excluida, o 'finish' llegó
        // duplicado), nunca se decrementa: eso es lo que de verdad desincroniza
        // el contador y deja el overlay sin forma de cerrarse.
        if (!activeInertiaVisits.has(visit)) {
            return;
        }

        activeInertiaVisits.delete(visit);
        hideRouteLoading();
    });
}
