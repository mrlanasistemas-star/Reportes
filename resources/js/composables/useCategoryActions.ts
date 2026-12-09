import { router, usePage } from '@inertiajs/vue3';
import { okrRequest } from '@/lib/okrHttp';
import type {
    SchemeErrors,
    SchemePayload,
    SchemePreviewResult,
} from '@/types/categorias';

/**
 * Peticiones del módulo «Categorías» (/categorias). Guardar, restablecer y
 * eliminar van por Inertia (la página se refresca con los datos nuevos); la
 * vista previa es una consulta JSON que no guarda nada.
 *
 * Cada acción devuelve una promesa que SIEMPRE se resuelve: `ok` con el aviso
 * del servidor, o los errores de validación por campo (vacío si falló otra cosa).
 */
export type ActionResult =
    | { ok: true; message: string | null }
    | { ok: false; errors: SchemeErrors };

export type PreviewResult =
    | { ok: true; data: SchemePreviewResult }
    | { ok: false; message: string; errors: SchemeErrors };

type Method = 'post' | 'put' | 'delete';

export function useCategoryActions() {
    const base = (usePage().props as { base?: string }).base ?? '';
    const root = `${base}/categorias`;

    function send(
        method: Method,
        url: string,
        data: Record<string, unknown> = {},
    ): Promise<ActionResult> {
        return new Promise((resolve) => {
            let settled = false;
            const settle = (result: ActionResult) => {
                if (!settled) {
                    settled = true;
                    resolve(result);
                }
            };

            router.visit(url, {
                method,
                data: data as never,
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) =>
                    settle({
                        ok: true,
                        message:
                            (
                                page.props as {
                                    flash?: { success?: string | null };
                                }
                            ).flash?.success ?? null,
                    }),
                onError: (errors) =>
                    settle({ ok: false, errors: errors as SchemeErrors }),
                // Sin respuesta útil (red, sesión vencida, error del servidor).
                onFinish: () => settle({ ok: false, errors: {} }),
            });
        });
    }

    /** Guarda los mínimos de EBITDA de las categorías de sucursal. */
    const saveBranch = (thresholds: Record<string, number | null>) =>
        send('put', `${root}/sucursales`, { thresholds });

    /** Regresa las categorías de sucursal a sus valores predeterminados. */
    const restoreBranch = () => send('post', `${root}/sucursales/restablecer`);

    /** Crea (sin id) o guarda un esquema de colaboradores. */
    const saveScheme = (payload: SchemePayload, id: number | null) =>
        id === null
            ? send('post', `${root}/colaboradores`, payload)
            : send('put', `${root}/colaboradores/${id}`, payload);

    const deleteScheme = (id: number) =>
        send('delete', `${root}/colaboradores/${id}`);

    /** Cómo quedaría repartida la gente de un mes con el esquema (no guarda). */
    async function previewScheme(
        payload: SchemePayload,
        periodId: number,
        schemeId: number | null,
    ): Promise<PreviewResult> {
        const res = await okrRequest<SchemePreviewResult>(
            `${root}/vista-previa`,
            {
                method: 'POST',
                credentials: 'same-origin',
                json: {
                    ...payload,
                    period_id: periodId,
                    ...(schemeId !== null ? { scheme_id: schemeId } : {}),
                },
            },
        );

        if (res.ok) {
            return { ok: true, data: res.data };
        }

        const errors: SchemeErrors = {};
        const raw = (res.data?.errors ?? {}) as Record<
            string,
            string[] | string
        >;

        for (const [key, value] of Object.entries(raw)) {
            errors[key] = Array.isArray(value) ? (value[0] ?? '') : value;
        }

        return { ok: false, message: res.message, errors };
    }

    return {
        saveBranch,
        restoreBranch,
        saveScheme,
        deleteScheme,
        previewScheme,
    };
}
