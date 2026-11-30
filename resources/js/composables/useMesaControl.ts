/**
 * Mesa de Control — estado de la pantalla: periodo y filtros sincronizados con
 * la URL (compartibles, sobreviven a F5), carga de los tableros desde los
 * endpoints JSON de Reportes (que hacen de proxy a Chat Manager) y apertura del
 * detalle de solicitudes (drill-down) desde cualquier cifra.
 */
import type { InjectionKey, Ref } from 'vue';
import { inject, onBeforeUnmount, provide, ref, shallowRef, watch } from 'vue';
import { todayIso, toSearch } from '@/lib/mesaControl';
import type {
    McDetailMetric,
    McError,
    McOutcome,
    McPageProps,
    McPeriodType,
    McQuery,
} from '@/types/mesaControl';

const PERIODS: McPeriodType[] = ['day', 'week', 'month', 'range'];
const OUTCOMES: McOutcome[] = ['approved', 'rejected', 'cancelled'];

/** Filtros iniciales desde las props (ya validadas por el backend). */
export function initialQuery(raw: McPageProps['query']): McQuery {
    const period = PERIODS.includes(raw.period as McPeriodType)
        ? (raw.period as McPeriodType)
        : 'week';
    const str = (v: unknown) =>
        typeof v === 'string' && v !== '' ? v : undefined;
    const int = (v: unknown) => (Number(v) > 0 ? Number(v) : undefined);

    return {
        period,
        date: period === 'range' ? undefined : (str(raw.date) ?? todayIso()),
        from: period === 'range' ? str(raw.from) : undefined,
        to: period === 'range' ? str(raw.to) : undefined,
        analyst: int(raw.analyst),
        department: int(raw.department),
        branch: str(raw.branch),
        product: str(raw.product),
        type: str(raw.type),
        outcome: OUTCOMES.includes(raw.outcome as McOutcome)
            ? (raw.outcome as McOutcome)
            : undefined,
    };
}

/** Refleja los filtros en la URL sin recargar (replaceState). */
export function useQueryInUrl(query: Ref<McQuery>): void {
    if (typeof window === 'undefined') {
        return;
    }

    watch(
        query,
        (q) => {
            const qs = toSearch(q);
            window.history.replaceState(
                window.history.state,
                '',
                `${window.location.pathname}${qs ? `?${qs}` : ''}`,
            );
        },
        { deep: true },
    );
}

/** GET JSON a un endpoint de Reportes; los errores ya vienen en español. */
export async function getJson<T>(
    url: string,
    signal?: AbortSignal,
): Promise<T> {
    let resp: Response;

    try {
        resp = await fetch(url, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal,
        });
    } catch (e) {
        if ((e as Error)?.name === 'AbortError') {
            throw e;
        }

        throw {
            message:
                'Sin conexión con el servidor de Reportes. Revisa tu red e intenta de nuevo.',
            code: 'network',
            status: 0,
        } satisfies McError;
    }

    const body = await resp.json().catch(() => null);

    if (!resp.ok) {
        throw {
            message:
                (body && typeof body.message === 'string' && body.message) ||
                (resp.status === 403
                    ? 'Tu rol no tiene acceso a Mesa de Control.'
                    : `El servidor respondió ${resp.status}. Intenta de nuevo.`),
            code: (body && body.code) || 'error',
            status: resp.status,
            requestId: body?.request_id ?? null,
            retryAfter: body?.retry_after ?? null,
        } satisfies McError;
    }

    return body as T;
}

/**
 * Carga reactiva de un tablero: vuelve a pedir cuando cambia la URL. Conserva
 * los últimos datos mientras carga y si falla (la pantalla no se vacía).
 * @param url función que arma la URL o null para no cargar (p. ej. sin conexión).
 */
export function useMesaResource<T>(url: () => string | null) {
    const data = shallowRef<T | null>(null);
    const loading = ref(false);
    const error = ref<McError | null>(null);
    let controller: AbortController | null = null;

    async function load(): Promise<void> {
        const target = url();

        if (!target) {
            return;
        }

        controller?.abort();
        const current = new AbortController();
        controller = current;
        loading.value = true;

        try {
            const body = await getJson<{ data: T }>(target, current.signal);
            data.value = body.data;
            error.value = null;
        } catch (e) {
            if ((e as Error)?.name !== 'AbortError') {
                error.value = e as McError;
            }
        } finally {
            if (controller === current) {
                loading.value = false;
                controller = null;
            }
        }
    }

    watch(url, load, { immediate: true });
    onBeforeUnmount(() => controller?.abort());

    return { data, loading, error, reload: load };
}

// ── Drill-down: cualquier cifra pide la lista de solicitudes detrás de ella ──

export type McDrillRequest = {
    metric: McDetailMetric;
    title: string;
    /** Acota los filtros del tablero para esta lista (p. ej. un resultado). */
    extra?: Partial<McQuery>;
};

export type McDrillOpener = (request: McDrillRequest) => void;

const drillKey: InjectionKey<McDrillOpener> = Symbol('mesa-control-drill');

export function provideDrill(opener: McDrillOpener): void {
    provide(drillKey, opener);
}

export function useDrill(): McDrillOpener | null {
    return inject(drillKey, null);
}
