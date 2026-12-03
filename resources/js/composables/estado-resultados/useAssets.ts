/**
 * Módulo: pestaña «Activos (D&A)» del Estado de Resultados (02-dic-2026).
 *
 * Rutas usadas (EstadoResultadosAssetsController, routes/web.php):
 * - GET    `{base}/estado-resultados/{periodo}/activos` (panel del periodo)
 * - POST   `{base}/estado-resultados/{periodo}/activos` (registrar: uno o uno por movimiento)
 * - POST   `{base}/estado-resultados/{periodo}/activos/{activo}/ligar` (ligar movimientos)
 * - GET    `{base}/estado-resultados/activos/{activo}/calendario` (calendario + bitácora)
 * - PUT    `{base}/estado-resultados/activos/{activo}` (editar)
 * - POST   `{base}/estado-resultados/activos/{activo}/baja` | `/reactivar`
 * - DELETE `{base}/estado-resultados/activos/{activo}` (eliminar)
 */
import { ref } from 'vue';
import type { Ref } from 'vue';
import type {
    AssetForm,
    AssetSchedule,
    AssetsPanelData,
    RegisterMode,
} from '@/components/estado-resultados/activos/assets';
import { lifeMonths } from '@/components/estado-resultados/activos/assets';
import { apiJson, escapeHtml } from '@/components/estado-resultados/types';
import { toastNotice } from '@/components/feedback/ConfirmDialog';
import { showError, swal } from './erSwal';

/** Contexto que la pantalla del ER inyecta a la pestaña. */
interface Ctx {
    base: string;
    periodId: Ref<number>;
    /** Recarga el dataset del ER (la D&A del periodo puede cambiar). */
    reloadDataset: () => Promise<void>;
}

/** Respuesta de una escritura. */
interface WriteResult {
    message: string;
    ids?: number[];
}

/**
 * Estado y acciones de la pestaña Activos. Todo aviso pasa por SweetAlert2 (erSwal) y nunca se
 * anuncia éxito sin respuesta del servidor.
 * @param ctx Base de la app, periodo mostrado y recarga del dataset.
 */
export function useAssets(ctx: Ctx) {
    const data = ref<AssetsPanelData | null>(null);
    const loading = ref(false);
    const error = ref<string | null>(null);
    const saving = ref(false);
    const schedule = ref<AssetSchedule | null>(null);
    const scheduleLoading = ref(false);

    const root = () => `${ctx.base}/estado-resultados`;
    const periodRoot = () => `${root()}/${ctx.periodId.value}/activos`;
    let loadRequest = 0;

    /** Lee el panel del periodo (descarta respuestas viejas). */
    async function load(): Promise<void> {
        const id = ++loadRequest;
        loading.value = true;
        error.value = null;

        try {
            const res = await apiJson<AssetsPanelData>(periodRoot());

            if (id === loadRequest) {
                data.value = res;
            }
        } catch (e) {
            if (id === loadRequest) {
                error.value =
                    e instanceof Error
                        ? e.message
                        : 'No se pudo leer la información de activos.';
            }
        } finally {
            if (id === loadRequest) {
                loading.value = false;
            }
        }
    }

    /** Cuerpo JSON con los datos del formulario (vida útil en meses). */
    function body(form: AssetForm): Record<string, unknown> {
        return {
            name: form.name.trim(),
            kind: form.kind,
            category: form.category,
            cost: form.cost === '' ? null : form.cost,
            residual_value:
                form.residual_value === '' ? 0 : form.residual_value,
            start_month: form.start_month,
            useful_life_months: lifeMonths(form),
            notes: form.notes.trim() || null,
        };
    }

    /**
     * Ejecuta una escritura, recarga panel y dataset y avisa el resultado.
     * @returns true si el servidor la aceptó.
     */
    async function write(
        url: string,
        init: RequestInit,
        title: string,
    ): Promise<boolean> {
        saving.value = true;

        try {
            const res = await apiJson<WriteResult>(url, init);
            await Promise.all([load(), ctx.reloadDataset()]);
            toastNotice('success', res.message);

            return true;
        } catch (e) {
            await showError(e, title);

            return false;
        } finally {
            saving.value = false;
        }
    }

    /**
     * Registra activos desde movimientos (o alta manual sin movimientos).
     * @param form Datos del activo.
     * @param fingerprints Movimientos CAPEX a ligar.
     * @param mode uno = un activo (agrupa) · cada = un activo por movimiento.
     */
    function register(
        form: AssetForm,
        fingerprints: string[],
        mode: RegisterMode,
    ): Promise<boolean> {
        return write(
            periodRoot(),
            {
                method: 'POST',
                body: JSON.stringify({ ...body(form), mode, fingerprints }),
            },
            'No se pudo registrar el activo',
        );
    }

    /**
     * Edita un activo existente.
     * @param id Activo.
     * @param form Datos nuevos.
     */
    function update(id: number, form: AssetForm): Promise<boolean> {
        return write(
            `${root()}/activos/${id}`,
            { method: 'PUT', body: JSON.stringify(body(form)) },
            'No se pudo guardar el activo',
        );
    }

    /**
     * Liga movimientos a un activo existente (p. ej. otra mensualidad a MSI).
     * @param assetId Activo destino.
     * @param fingerprints Movimientos CAPEX.
     * @param addToCost Sumar los importes al costo.
     */
    function link(
        assetId: number,
        fingerprints: string[],
        addToCost: boolean,
    ): Promise<boolean> {
        return write(
            `${periodRoot()}/${assetId}/ligar`,
            {
                method: 'POST',
                body: JSON.stringify({
                    fingerprints,
                    add_to_cost: addToCost,
                }),
            },
            'No se pudieron ligar los movimientos',
        );
    }

    /**
     * Pide el mes de baja y da de baja el activo.
     * @param id Activo.
     * @param name Nombre (para el aviso).
     * @param defaultMonth Mes propuesto (Y-m).
     */
    async function dispose(
        id: number,
        name: string,
        defaultMonth: string,
    ): Promise<boolean> {
        const r = await swal.fire({
            icon: 'question',
            title: `Dar de baja «${escapeHtml(name)}»`,
            html: '<p style="font-size:13px">Se reconoce hasta el mes de la baja (inclusive). Lo que falte por reconocer ya no entra a D&amp;A.</p>',
            input: 'month',
            inputValue: defaultMonth,
            inputLabel: 'Mes de la baja',
            showCancelButton: true,
            confirmButtonText: 'Dar de baja',
            cancelButtonText: 'Cancelar',
            inputValidator: (v) =>
                /^\d{4}-\d{2}$/.test(String(v ?? ''))
                    ? null
                    : 'Elige el mes de la baja.',
        });

        if (!r.isConfirmed) {
            return false;
        }

        return write(
            `${root()}/activos/${id}/baja`,
            { method: 'POST', body: JSON.stringify({ month: r.value }) },
            'No se pudo dar de baja',
        );
    }

    /** Revierte la baja de un activo. */
    function reactivate(id: number): Promise<boolean> {
        return write(
            `${root()}/activos/${id}/reactivar`,
            { method: 'POST' },
            'No se pudo reactivar el activo',
        );
    }

    /**
     * Confirma y elimina un activo registrado por error.
     * @param id Activo.
     * @param name Nombre (para la confirmación).
     */
    async function remove(id: number, name: string): Promise<boolean> {
        const r = await swal.fire({
            icon: 'warning',
            title: `¿Eliminar «${escapeHtml(name)}»?`,
            html: '<p style="font-size:13px">Úsalo sólo si se registró por error: deja de reconocerse en todos los periodos no aprobados y sus movimientos vuelven a «Por registrar». Si el activo se vendió o se dejó de usar, mejor dalo de baja.</p>',
            input: 'text',
            inputPlaceholder: 'Motivo (opcional)',
            showCancelButton: true,
            confirmButtonText: 'Sí, eliminar',
            cancelButtonText: 'Cancelar',
            focusCancel: true,
        });

        if (!r.isConfirmed) {
            return false;
        }

        return write(
            `${root()}/activos/${id}`,
            {
                method: 'DELETE',
                body: JSON.stringify({ notes: r.value || null }),
            },
            'No se pudo eliminar el activo',
        );
    }

    /** Abre el calendario mes a mes de un activo. */
    async function openSchedule(id: number): Promise<void> {
        scheduleLoading.value = true;

        try {
            schedule.value = await apiJson<AssetSchedule>(
                `${root()}/activos/${id}/calendario`,
            );
        } catch (e) {
            await showError(e, 'No se pudo leer el calendario');
        } finally {
            scheduleLoading.value = false;
        }
    }

    return {
        data,
        loading,
        error,
        saving,
        schedule,
        scheduleLoading,
        load,
        register,
        update,
        link,
        dispose,
        reactivate,
        remove,
        openSchedule,
    };
}
