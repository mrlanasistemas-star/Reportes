/**
 * Módulo: tipos de gasto e ingreso del Estado de Resultados (02-dic-2026).
 *
 * Rutas `{base}/estado-resultados/tipos-concepto` (EstadoResultadosConceptTypeController).
 * El estado es COMPARTIDO por módulo: la pestaña Catálogo, el diálogo de reglas y el de
 * clasificación leen la misma lista (se pide una sola vez; `load(true)` la refresca).
 */
import { usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import type {
    ConceptType,
    ConceptTypeDraft,
    ConceptTypeOptions,
} from '@/components/estado-resultados/conceptTypes';
import { apiJson } from '@/components/estado-resultados/types';
import { useConfirm } from '@/composables/useConfirm';
import { showError, swal } from './erSwal';

const types = ref<ConceptType[]>([]);
const options = ref<ConceptTypeOptions | null>(null);
const loading = ref(false);
const loaded = ref(false);
const loadError = ref<string | null>(null);
const saving = ref(false);
const busyId = ref<number | null>(null);
/** Petición en vuelo (varios componentes pueden pedir la lista a la vez). */
let inFlight: Promise<void> | null = null;

/**
 * Tipos de gasto e ingreso: lista compartida y acciones (alta, edición, activar, borrar).
 * Toda la retroalimentación pasa por SweetAlert2.
 */
export function useConceptTypes() {
    const { confirm } = useConfirm();
    const base = (usePage().props as { base?: string }).base ?? '';
    const root = `${base}/estado-resultados/tipos-concepto`;

    /**
     * Lee los tipos (una vez por sesión de página, salvo `force`).
     * @param force vuelve a pedirlos aunque ya estén cargados.
     */
    async function load(force = false): Promise<void> {
        if (loaded.value && !force) {
            return;
        }

        if (inFlight) {
            return inFlight;
        }

        loading.value = true;
        loadError.value = null;
        inFlight = (async () => {
            try {
                const res = await apiJson<{
                    types: ConceptType[];
                    options: ConceptTypeOptions;
                }>(root);
                types.value = res.types;
                options.value = res.options;
                loaded.value = true;
            } catch (e) {
                loadError.value =
                    e instanceof Error
                        ? e.message
                        : 'No se pudieron leer los tipos de gasto e ingreso.';
            } finally {
                loading.value = false;
                inFlight = null;
            }
        })();

        return inFlight;
    }

    /**
     * Crea (POST) o edita (PUT) un tipo y recarga la lista.
     * @param draft datos del formulario.
     * @param id tipo a editar, o null para crear.
     * @returns true si se guardó.
     */
    async function save(
        draft: ConceptTypeDraft,
        id: number | null,
    ): Promise<boolean> {
        saving.value = true;

        try {
            const res = await apiJson<{ message: string }>(
                id ? `${root}/${id}` : root,
                {
                    method: id ? 'PUT' : 'POST',
                    body: JSON.stringify({
                        ...draft,
                        name: draft.name.trim(),
                        description: draft.description.trim() || null,
                        sort: Math.max(
                            0,
                            Math.min(
                                10000,
                                Math.round(Number(draft.sort) || 0),
                            ),
                        ),
                    }),
                },
            );
            await load(true);
            saving.value = false;
            await swal.fire({
                icon: 'success',
                title: id ? 'Tipo actualizado' : 'Tipo creado',
                text: res.message,
                confirmButtonText: 'Entendido',
            });

            return true;
        } catch (e) {
            await showError(e, 'No se guardó el tipo');

            return false;
        } finally {
            saving.value = false;
        }
    }

    /** Activa o desactiva un tipo (PATCH `/estado`). */
    async function toggle(t: ConceptType): Promise<void> {
        busyId.value = t.id;

        try {
            const res = await apiJson<{ message: string }>(
                `${root}/${t.id}/estado`,
                {
                    method: 'PATCH',
                    body: JSON.stringify({ active: !t.active }),
                },
            );
            await load(true);
            busyId.value = null;
            await swal.fire({
                icon: 'success',
                title: res.message,
                confirmButtonText: 'Entendido',
            });
        } catch (e) {
            await showError(e, 'No se cambió el tipo');
        } finally {
            busyId.value = null;
        }
    }

    /** Borra un tipo que nadie usa, tras confirmación (si está en uso el servidor lo explica). */
    async function remove(t: ConceptType): Promise<void> {
        const ok = await confirm({
            title: `¿Borrar el tipo «${t.name}»?`,
            text: 'Sólo se puede borrar si ninguna regla ni clasificación lo usa. Si ya se usó, mejor desactívalo.',
            icon: 'warning',
            confirmText: 'Sí, borrar',
        });

        if (!ok.isConfirmed) {
            return;
        }

        busyId.value = t.id;

        try {
            const res = await apiJson<{ message: string }>(`${root}/${t.id}`, {
                method: 'DELETE',
            });
            await load(true);
            busyId.value = null;
            await swal.fire({
                icon: 'success',
                title: res.message,
                confirmButtonText: 'Entendido',
            });
        } catch (e) {
            await showError(e, 'No se borró el tipo');
        } finally {
            busyId.value = null;
        }
    }

    return {
        types,
        options,
        loading,
        loaded,
        loadError,
        saving,
        busyId,
        load,
        save,
        toggle,
        remove,
    };
}
