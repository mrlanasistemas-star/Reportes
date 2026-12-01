/**
 * Módulo: pestaña «Impuestos» del Estado de Resultados (01-dic-2026).
 *
 * Rutas usadas (EstadoResultadosTaxesController, routes/web.php):
 * - GET  `{base}/estado-resultados/{periodo}/impuestos` (panel)
 * - POST `{base}/estado-resultados/{periodo}/impuestos/vista-previa` (valida, no importa)
 * - POST `{base}/estado-resultados/{periodo}/impuestos/confirmar` (importa lo previsualizado)
 * - POST `{base}/estado-resultados/{periodo}/impuestos/periodo-fiscal` (fija el mes fiscal)
 * - POST `{base}/estado-resultados/{periodo}/impuestos/clasificar` (lo que no tiene regla)
 */
import { ref } from 'vue';
import type { Ref } from 'vue';
import type {
    TaxCategoryKey,
    TaxPanel,
    TaxPreview,
} from '@/components/estado-resultados/taxes';
import { apiJson, escapeHtml } from '@/components/estado-resultados/types';
import { toastNotice } from '@/components/feedback/ConfirmDialog';
import { busy, closeSwal, showError, swal } from './erSwal';

/** Contexto que la pantalla del ER inyecta a la pestaña. */
interface Ctx {
    base: string;
    periodId: Ref<number>;
    /** Recarga el dataset del ER (el ISR puede cambiar). */
    reloadDataset: () => Promise<void>;
}

/**
 * Estado y acciones de la pestaña Impuestos. Todo aviso pasa por SweetAlert2 (erSwal) y nunca
 * se anuncia éxito sin respuesta del servidor.
 * @param ctx Base de la app, periodo mostrado y recarga del dataset.
 */
export function useTaxes(ctx: Ctx) {
    const data = ref<TaxPanel | null>(null);
    const loading = ref(false);
    const error = ref<string | null>(null);
    /** Vista previa abierta (null = cerrada). */
    const preview = ref<TaxPreview | null>(null);
    const previewing = ref(false);
    const confirming = ref(false);
    const saving = ref(false);

    const root = () =>
        `${ctx.base}/estado-resultados/${ctx.periodId.value}/impuestos`;
    let loadRequest = 0;

    /** Lee el panel del periodo (descarta respuestas viejas). */
    async function load(): Promise<void> {
        const id = ++loadRequest;
        loading.value = true;
        error.value = null;

        try {
            const res = await apiJson<TaxPanel>(root());

            if (id === loadRequest) {
                data.value = res;
            }
        } catch (e) {
            if (id === loadRequest) {
                error.value =
                    e instanceof Error
                        ? e.message
                        : 'No se pudo leer la información de impuestos.';
            }
        } finally {
            if (id === loadRequest) {
                loading.value = false;
            }
        }
    }

    /**
     * Sube el archivo para validarlo y abre la vista previa (no importa nada).
     * @param file Archivo elegido.
     */
    async function upload(file: File): Promise<void> {
        const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
        const allowed = data.value?.upload_rules.extensions ?? ['xlsx'];

        if (!allowed.includes(ext)) {
            await swal.fire({
                icon: 'warning',
                title: 'Formato no admitido',
                text: `Sube el resumen de impuestos en Excel (${allowed.map((x) => '.' + x).join(', ')}).`,
                confirmButtonText: 'Entendido',
            });

            return;
        }

        previewing.value = true;
        busy(
            'Validando archivo…',
            `Revisamos encabezados y que impuesto + actualización + recargos = total en "${file.name}".`,
        );

        try {
            const form = new FormData();
            form.append('file', file);
            const res = await apiJson<TaxPreview>(`${root()}/vista-previa`, {
                method: 'POST',
                body: form,
            });
            res.file.name = file.name;
            closeSwal();
            preview.value = res;
        } catch (e) {
            await showError(e, 'El archivo no se pudo validar');
        } finally {
            previewing.value = false;
        }
    }

    /**
     * Importa el archivo de la vista previa.
     * @param mode sustituir (archivo completo) o agregar (sólo lo nuevo).
     */
    async function confirmImport(mode: 'sustituir' | 'agregar'): Promise<void> {
        const p = preview.value;

        if (!p || !p.valid) {
            return;
        }

        confirming.value = true;

        try {
            const res = await apiJson<{ message: string; idempotent: boolean }>(
                `${root()}/confirmar`,
                {
                    method: 'POST',
                    body: JSON.stringify({
                        token: p.token,
                        mode,
                        name: p.file.name,
                    }),
                },
            );
            preview.value = null;
            await Promise.all([load(), ctx.reloadDataset()]);
            await swal.fire({
                icon: res.idempotent ? 'info' : 'success',
                title: res.idempotent
                    ? 'Ya estaba cargado'
                    : 'Impuestos cargados',
                html: `<p>${escapeHtml(res.message)}</p>`,
                confirmButtonText: 'Entendido',
            });
        } catch (e) {
            await showError(e, 'No se importó el archivo');
        } finally {
            confirming.value = false;
        }
    }

    /**
     * Fija (o borra) el mes fiscal de varios pagos.
     * @param rows ids de los pagos.
     * @param fiscalPeriod AAAA-MM o null (= desconocido).
     */
    async function setFiscal(
        rows: number[],
        fiscalPeriod: string | null,
    ): Promise<boolean> {
        saving.value = true;

        try {
            const res = await apiJson<{ message: string }>(
                `${root()}/periodo-fiscal`,
                {
                    method: 'POST',
                    body: JSON.stringify({
                        rows,
                        fiscal_period: fiscalPeriod,
                    }),
                },
            );
            await Promise.all([load(), ctx.reloadDataset()]);
            void toastNotice('success', res.message);

            return true;
        } catch (e) {
            await showError(e, 'No se guardó el mes fiscal');

            return false;
        } finally {
            saving.value = false;
        }
    }

    /**
     * Clasifica pagos que ninguna regla reconoce.
     * @param rows ids de los pagos.
     * @param category categoría elegida.
     * @param remember guardar la regla en el catálogo.
     */
    async function classify(
        rows: number[],
        category: TaxCategoryKey,
        remember: boolean,
    ): Promise<boolean> {
        saving.value = true;

        try {
            const res = await apiJson<{ message: string }>(
                `${root()}/clasificar`,
                {
                    method: 'POST',
                    body: JSON.stringify({ rows, category, remember }),
                },
            );
            await Promise.all([load(), ctx.reloadDataset()]);
            void toastNotice('success', res.message);

            return true;
        } catch (e) {
            await showError(e, 'No se guardó la clasificación');

            return false;
        } finally {
            saving.value = false;
        }
    }

    return {
        data,
        loading,
        error,
        preview,
        previewing,
        confirming,
        saving,
        load,
        upload,
        confirmImport,
        setFiscal,
        classify,
    };
}
