import { usePage } from '@inertiajs/vue3';
import { ref, shallowRef } from 'vue';
import type { HardDataDataset } from '@/types/hardData';

/**
 * Carga la rentabilidad individual de un periodo (GET /rentabilidad-individual/periodos/{id}) con caché
 * en memoria + sessionStorage: volver a un periodo ya visto es instantáneo y se
 * revalida en segundo plano (stale-while-revalidate). sessionStorage se borra al
 * cerrar la pestaña, así que las cifras nunca quedan guardadas en el equipo.
 */
// v4: las filas traen categoría configurable (nombre y color) y datos de People.
const STORAGE_PREFIX = 'rentabilidad:v4:';
// Llave por USUARIO + periodo: cada quien ve solo su alcance (p. ej. un gerente
// de sucursal), así que nunca se reutiliza lo cargado por otra sesión en la misma pestaña.
const memory = new Map<string, HardDataDataset>();
let userKey = 'anon';

const keyOf = (periodId: number) => `${userKey}:${periodId}`;

function readStored(periodId: number): HardDataDataset | null {
    const key = keyOf(periodId);

    if (memory.has(key)) {
        return memory.get(key)!;
    }

    try {
        const raw = sessionStorage.getItem(STORAGE_PREFIX + key);

        if (raw) {
            const parsed = JSON.parse(raw) as HardDataDataset;
            memory.set(key, parsed);

            return parsed;
        }
    } catch {
        // sessionStorage lleno o deshabilitado: solo memoria.
    }

    return null;
}

function store(periodId: number, data: HardDataDataset): void {
    memory.set(keyOf(periodId), data);

    try {
        sessionStorage.setItem(
            STORAGE_PREFIX + keyOf(periodId),
            JSON.stringify(data),
        );
    } catch {
        // Sin espacio: se queda solo en memoria.
    }
}

export function useHardDataset() {
    const page = usePage<{ auth?: { user?: { id?: number } | null } }>();
    userKey = String(page.props.auth?.user?.id ?? 'anon');
    const dataset = shallowRef<HardDataDataset | null>(null);
    const loading = ref(false);
    const revalidating = ref(false);
    const error = ref<string | null>(null);
    let controller: AbortController | null = null;
    let seq = 0;

    async function load(periodId: number): Promise<void> {
        controller?.abort();
        controller = new AbortController();
        const mySeq = ++seq;
        error.value = null;

        const cached = readStored(periodId);

        if (cached) {
            dataset.value = cached;
            revalidating.value = true;
        } else {
            loading.value = true;
        }

        try {
            const resp = await fetch(
                `/rentabilidad-individual/periodos/${periodId}`,
                {
                    signal: controller.signal,
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            );

            if (!resp.ok) {
                const body = await resp.json().catch(() => null);

                throw new Error(
                    body?.message || `El servidor respondió ${resp.status}.`,
                );
            }

            const json = (await resp.json()) as HardDataDataset;

            if (mySeq !== seq) {
                return;
            }

            store(periodId, json);
            dataset.value = json;
        } catch (e: unknown) {
            if (
                (e as { name?: string })?.name === 'AbortError' ||
                mySeq !== seq
            ) {
                return;
            }

            // Con datos en caché no se interrumpe la consulta: solo se avisa.
            error.value =
                e instanceof TypeError
                    ? 'Sin conexión con el servidor. Revisa tu red e intenta de nuevo.'
                    : (e as Error)?.message ||
                      'No se pudieron cargar los datos del periodo.';
        } finally {
            if (mySeq === seq) {
                loading.value = false;
                revalidating.value = false;
            }
        }
    }

    /**
     * Precarga silenciosa (sin tocar la pantalla) de un periodo vecino: así al
     * pulsar ‹ o › los datos ya están. Solo si aún no está en caché.
     */
    async function prefetch(periodId: number): Promise<void> {
        if (readStored(periodId)) {
            return;
        }

        try {
            const resp = await fetch(
                `/rentabilidad-individual/periodos/${periodId}`,
                {
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            );

            if (resp.ok) {
                store(periodId, (await resp.json()) as HardDataDataset);
            }
        } catch {
            // Precarga opcional: si falla, se carga normal al elegirlo.
        }
    }

    return { dataset, loading, revalidating, error, load, prefetch };
}
