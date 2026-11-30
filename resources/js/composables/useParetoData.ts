import { ref, shallowRef } from 'vue';
import type { ParetoIndicatorKey, ParetoPayload } from '@/types/pareto';

/**
 * Carga el Análisis de Pareto (GET /analisis-pareto/datos) con:
 * - una sola petición viva (la anterior se cancela al cambiar un filtro);
 * - memoria por combinación periodo/indicador/sucursal durante la visita, así
 *   volver de una sucursal o regresar a un indicador ya visto es instantáneo;
 * - error legible para el banner con «Reintentar».
 *
 * La pantalla conserva el resultado anterior mientras llega el nuevo (no
 * parpadea a vacío); `loading` solo es true si no hay nada que mostrar.
 */
export type ParetoQuery = {
    periodId: number;
    indicator: ParetoIndicatorKey;
    branch: string | null;
};

export function paretoQueryString(q: ParetoQuery): string {
    const params = new URLSearchParams({
        periodo: String(q.periodId),
        indicador: q.indicator,
    });

    if (q.branch) {
        params.set('sucursal', q.branch);
    }

    return params.toString();
}

export function useParetoData() {
    const data = shallowRef<ParetoPayload | null>(null);
    const loading = ref(false);
    const refreshing = ref(false);
    const error = ref<string | null>(null);
    const memory = new Map<string, ParetoPayload>();
    let controller: AbortController | null = null;
    let seq = 0;

    async function load(q: ParetoQuery, force = false): Promise<void> {
        const qs = paretoQueryString(q);
        controller?.abort();
        error.value = null;

        const cached = force ? null : memory.get(qs);

        if (cached) {
            data.value = cached;
            loading.value = false;
            refreshing.value = false;

            return;
        }

        controller = new AbortController();
        const mySeq = ++seq;
        loading.value = data.value === null;
        refreshing.value = data.value !== null;

        try {
            const resp = await fetch(`/analisis-pareto/datos?${qs}`, {
                signal: controller.signal,
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!resp.ok) {
                const body = await resp.json().catch(() => null);

                throw new Error(
                    body?.message || `El servidor respondió ${resp.status}.`,
                );
            }

            const json = (await resp.json()) as ParetoPayload;

            if (mySeq !== seq) {
                return;
            }

            memory.set(qs, json);
            data.value = json;
        } catch (e: unknown) {
            if (
                (e as { name?: string })?.name === 'AbortError' ||
                mySeq !== seq
            ) {
                return;
            }

            error.value =
                e instanceof TypeError
                    ? 'Sin conexión con el servidor. Revisa tu red e intenta de nuevo.'
                    : (e as Error)?.message ||
                      'No se pudo calcular el Pareto del periodo.';
        } finally {
            if (mySeq === seq) {
                loading.value = false;
                refreshing.value = false;
            }
        }
    }

    return { data, loading, refreshing, error, load };
}
