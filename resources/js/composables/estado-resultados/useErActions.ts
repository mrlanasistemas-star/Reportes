/**
 * Módulo: acciones de escritura del Estado de Resultados.
 *
 * Agrupa las operaciones que el usuario dispara desde la pantalla del ER y que
 * llaman a las rutas del periodo (`ctx.url(...)`, atendidas por
 * EstadoResultadosController): `/procesar` (en cola, vía runErTask),
 * `/cargas` y `/cargas/noi-corporativo`, `/cargas/{slot}/archivo/{part}`,
 * `/clasificar`, `/aceptar-sugerencias`, `/ajustes`, `/ajustes/historial` y
 * `/exportar/{excel|pdf}`. Expone también las banderas de "en curso" que usa la UI.
 */
import { ref } from 'vue';
import type { Ref } from 'vue';
import { apiJson, escapeHtml } from '@/components/estado-resultados/types';
import type {
    AdjustmentState,
    PayrollVariant,
    Permissions,
    UploadRules,
} from '@/components/estado-resultados/types';
import { useConfirm } from '@/composables/useConfirm';
import { useToast } from '@/composables/useToast';
import { downloadFile } from '@/lib/downloadOverlay';
import {
    busy,
    closeSwal,
    htmlList as list,
    showError,
    swal,
    updateBusy,
} from './erSwal';
import { runErTask } from './erTask';

/** Renglón del historial de cambios de un ajuste contable (estado/importe anterior y nuevo). */
export interface AdjustmentLog {
    label: string;
    old_state: string | null;
    old_amount: string | null;
    new_state: string;
    new_amount: string | null;
    notes: string | null;
    user: string | null;
    at: string;
}

/**
 * Cuerpo de /clasificar. Con «Ya considerado»: considered_reason y, en modo parcial,
 * considered_amount (la parte ya considerada; el resto toma 	reatment).
 */
export interface ClassifyPayload {
    treatment: string;
    notes: string;
    considered_reason?: string | null;
    considered_amount?: string | null;
    /** Tipo de gasto/ingreso (02-dic-2026): el tratamiento sale del tipo; null = directo. */
    concept_type_id?: number | null;
}

/**
 * Ranura del NOI de corporativo a partir del «archivo» de la tarjeta: 1 = «NOI fiscal»,
 * 2 = «NOI» (se suman; cada una se sustituye o quita por separado).
 * @param part número de archivo de la tarjeta.
 */
function payrollVariant(part: number): PayrollVariant {
    return part === 1 ? 'fiscal' : 'noi';
}

/** Contexto que la pantalla del ER inyecta a las acciones. */
interface Ctx {
    /** Arma la URL de una ruta del periodo mostrado a partir de su sufijo. */
    url: (path: string) => string;
    /** Alcance actual del reporte (p. ej. consolidado o sucursal). */
    scope: Ref<string>;
    /** Query string con el alcance, para historial y exportaciones. */
    scopeQuery: () => string;
    /** Recarga el dataset del periodo tras cualquier cambio confirmado. */
    loadDataset: () => Promise<void>;
    /** Permisos del usuario en el módulo. */
    can: Permissions;
    /** Días de tolerancia del cruce banco vs. ERP (sólo se muestra en la confirmación). */
    toleranceDays: number;
    /** Lo que falta para que el reporte sea definitivo (vacío = completo). */
    blockers: () => string[];
    /** Motivo por el que no se admiten cambios (versión aprobada o consulta histórica). */
    lockReason: () => string | null;
    /** Extensiones y tamaño máximo permitidos, para validar antes de subir. */
    uploadRules?: UploadRules | null;
}

/**
 * Acciones del módulo (cargar, procesar, clasificar, ajustes, exportar). Toda la
 * retroalimentación pasa por SweetAlert2: confirmación, carga en curso, éxito
 * real o error explicado. Nunca se anuncia éxito si el servidor no lo confirmó.
 * @param ctx Funciones y datos del periodo mostrado.
 * @returns Banderas reactivas de estado y las acciones del módulo.
 */
export function useErActions(ctx: Ctx) {
    const toast = useToast();
    const { confirm } = useConfirm();

    /** Hay un procesamiento de conciliación en curso. */
    const processing = ref(false);
    /** Cuenta/fuente (slot) cuyo archivo se está subiendo o quitando. */
    const uploadingSlot = ref<string | null>(null);
    /** Archivo de la cuenta en curso: 1 (obligatorio) o 2 (opcional). */
    const uploadingPart = ref<number | null>(null);
    /** Sube con cada intento de carga (éxito o rechazo) para refrescar la bitácora. */
    const uploadSeq = ref(0);
    /** Se está guardando una clasificación manual. */
    const classifying = ref(false);
    /** Se están aceptando sugerencias. */
    const accepting = ref(false);
    /** Concepto del ajuste que se está guardando (null si ninguno). */
    const savingAdjustment = ref<string | null>(null);
    /** Historial de ajustes cargado bajo demanda (se vacía al guardar un ajuste). */
    const adjustmentLogs = ref<AdjustmentLog[]>([]);
    const logsLoading = ref(false);

    /**
     * Ninguna escritura sale si la versión mostrada es de solo lectura.
     * @returns true si se puede escribir; si no, avisa el motivo y devuelve false.
     */
    async function guard(): Promise<boolean> {
        const reason = ctx.lockReason();

        if (!reason) {
            return true;
        }

        await swal.fire({
            icon: 'info',
            title: 'Esta versión es de solo lectura',
            text: reason,
            confirmButtonText: 'Entendido',
        });

        return false;
    }

    /**
     * Procesa la conciliación del periodo (cruce banco vs. ERP + reglas de
     * clasificación) y recarga el dataset al terminar.
     * @param ask false para omitir la confirmación (cuando ya se preguntó en otro aviso).
     */
    async function process(ask = true): Promise<void> {
        if (!(await guard())) {
            return;
        }

        if (ask) {
            const ok = await confirm({
                title: '¿Procesar la conciliación?',
                text: `Cruzaremos cada cargo del banco contra el ERP (tolerancia de ${ctx.toleranceDays} día(s)) y aplicaremos las reglas de clasificación. Puedes repetirlo sin miedo: no duplica movimientos ni borra lo que clasificaste a mano.`,
                icon: 'question',
                confirmText: 'Procesar ahora',
            });

            if (!ok.isConfirmed) {
                return;
            }
        }

        processing.value = true;
        busy(
            'Procesando conciliación…',
            'Cruzando banco contra ERP y aplicando reglas. Puede tardar unos segundos.',
        );

        try {
            // Se procesa en cola: si el servidor responde «en proceso» se consulta la
            // tarea cada 3 s y el aviso muestra la etapa; al terminar se recarga el reporte.
            const res = await runErTask<{ message: string }>(
                ctx.url('/procesar'),
                ctx.url('/tareas'),
                { method: 'POST' },
                (t) =>
                    updateBusy(
                        'Procesando conciliación en segundo plano…',
                        `${t.current_step ?? 'En cola'} La pantalla se actualizará sola al terminar.`,
                    ),
            );
            await ctx.loadDataset();
            closeSwal();
            toast.success(res.message);
        } catch (e) {
            await showError(e, 'No se pudo procesar la conciliación');
        } finally {
            processing.value = false;
        }
    }

    /**
     * Sube un archivo de fuente. Valida extensión y tamaño en el navegador y luego:
     * - `noi_corporativo`: POST `/cargas/noi-corporativo` (no requiere procesar). `part` elige la
     *   ranura: 1 = «NOI fiscal», 2 = «NOI» (se suman).
     * - resto (estados de cuenta): POST `/cargas` y ofrece procesar la conciliación.
     * Siempre incrementa `uploadSeq` para refrescar la bitácora de intentos.
     * @param slot Identificador de la cuenta/fuente.
     * @param file Archivo elegido.
     * @param part 1 (obligatorio) o 2 (opcional) para cuentas con dos archivos.
     */
    async function upload(slot: string, file: File, part = 1): Promise<void> {
        if (!(await guard())) {
            return;
        }

        // Revisión previa en el navegador (el servidor vuelve a validar todo).
        const rules = ctx.uploadRules;
        const ext = file.name.split('.').pop()?.toLowerCase() ?? '';

        if (rules && !rules.extensions.includes(ext)) {
            await swal.fire({
                icon: 'warning',
                title: 'Formato no admitido',
                text: `"${file.name}" no es un Excel válido. Sube un archivo ${rules.extensions.map((x) => '.' + x).join(', ')}.`,
                confirmButtonText: 'Entendido',
            });

            return;
        }

        if (rules && file.size > rules.max_mb * 1024 * 1024) {
            await swal.fire({
                icon: 'warning',
                title: 'El archivo es demasiado grande',
                text: `"${file.name}" pesa ${(file.size / 1048576).toFixed(1)} MB; el máximo es ${rules.max_mb} MB.`,
                confirmButtonText: 'Entendido',
            });

            return;
        }

        uploadingSlot.value = slot;
        uploadingPart.value = part;

        if (slot === 'noi_corporativo') {
            // NOI de corporativo: fuente propia del ER. Sólo inserta ESTE archivo; no hay que procesar la conciliación.
            const variant = payrollVariant(part);
            const label = variant === 'fiscal' ? 'NOI fiscal' : 'NOI';
            busy(
                `Validando ${label} de corporativo…`,
                `Revisamos "${file.name}" completo: colaboradores, conceptos e importes.`,
            );

            try {
                const form = new FormData();
                form.append('variant', variant);
                form.append('file', file);
                const res = await apiJson<{
                    message: string;
                    idempotent?: boolean;
                    upload: { warnings: string[] };
                }>(ctx.url('/cargas/noi-corporativo'), {
                    method: 'POST',
                    body: form,
                });
                await ctx.loadDataset();
                const warn = res.upload.warnings ?? [];
                await swal.fire({
                    icon: res.idempotent
                        ? 'info'
                        : warn.length
                          ? 'warning'
                          : 'success',
                    title: res.idempotent
                        ? `Ese ${label} ya estaba cargado`
                        : `${label} de corporativo cargado`,
                    html: `<p>${escapeHtml(res.message)}</p>${list(warn)}`,
                    confirmButtonText: 'Entendido',
                });
            } catch (e) {
                await showError(e, `El ${label} de corporativo no se cargó`);
            } finally {
                uploadingSlot.value = null;
                uploadingPart.value = null;
                uploadSeq.value++;
            }

            return;
        }

        busy(
            part === 2 ? 'Validando archivo 2…' : 'Validando archivo…',
            `Revisamos "${file.name}" completo antes de guardarlo: columnas, fechas y totales de control.`,
        );

        try {
            const form = new FormData();
            form.append('slot', slot);
            form.append('part', String(part));
            form.append('file', file);
            const res = await apiJson<{
                message: string;
                idempotent?: boolean;
                upload: { warnings: string[]; control_ok?: boolean | null };
            }>(ctx.url('/cargas'), { method: 'POST', body: form });
            await ctx.loadDataset();

            if (res.idempotent) {
                // Mismo archivo, misma cuenta: no se duplicó nada.
                await swal.fire({
                    icon: 'info',
                    title: 'Ese archivo ya estaba cargado',
                    html: `<p>${escapeHtml(res.message)}</p><p style="margin-top:8px;font-size:13px">No se duplicó ningún movimiento.</p>`,
                    confirmButtonText: 'Entendido',
                });

                return;
            }

            const warn = res.upload.warnings ?? [];
            const go = await swal.fire({
                icon: warn.length ? 'warning' : 'success',
                title: warn.length
                    ? 'Archivo cargado con observaciones'
                    : 'Archivo validado y cargado',
                html: `<p>${escapeHtml(res.message)}</p>${list(warn)}<p style="margin-top:10px;font-size:13px">Aún no cuenta en el reporte: falta procesar la conciliación.</p>`,
                showCancelButton: ctx.can.procesar,
                confirmButtonText: ctx.can.procesar
                    ? 'Procesar conciliación ahora'
                    : 'Entendido',
                cancelButtonText: 'Después',
            });

            if (go.isConfirmed && ctx.can.procesar) {
                await process(false);
            }
        } catch (e) {
            await showError(e, 'El archivo no se cargó');
        } finally {
            uploadingSlot.value = null;
            uploadingPart.value = null;
            uploadSeq.value++;
        }
    }

    /**
     * Quita un archivo (en la práctica el 2, opcional) de una cuenta; la
     * confirmación la pide la tarjeta. Los textos usan el número real de `part`.
     */
    async function removePart(slot: string, part: number): Promise<void> {
        if (!(await guard())) {
            return;
        }

        if (slot === 'noi_corporativo') {
            await removePayroll(part);

            return;
        }

        const other = part === 1 ? 2 : 1;

        uploadingSlot.value = slot;
        uploadingPart.value = part;
        busy(
            `Quitando archivo ${part}…`,
            `Retiramos sus movimientos del reporte. Lo repetido con el archivo ${other} se sigue contando una vez.`,
        );

        try {
            const res = await apiJson<{ message: string }>(
                ctx.url(`/cargas/${encodeURIComponent(slot)}/archivo/${part}`),
                { method: 'DELETE' },
            );
            await ctx.loadDataset();
            const go = await swal.fire({
                icon: 'success',
                title: `Archivo ${part} quitado`,
                html: `<p>${escapeHtml(res.message)}</p>`,
                showCancelButton: ctx.can.procesar,
                confirmButtonText: ctx.can.procesar
                    ? 'Procesar conciliación ahora'
                    : 'Entendido',
                cancelButtonText: 'Después',
            });

            if (go.isConfirmed && ctx.can.procesar) {
                await process(false);
            }
        } catch (e) {
            await showError(e, `No se pudo quitar el archivo ${part}`);
        } finally {
            uploadingSlot.value = null;
            uploadingPart.value = null;
            uploadSeq.value++;
        }
    }

    /**
     * Quita el archivo de una ranura del NOI de corporativo (DELETE
     * `/cargas/noi-corporativo/{variant}`). La otra ranura no se toca y no hay
     * que procesar la conciliación.
     * @param part 1 = «NOI fiscal», 2 = «NOI».
     */
    async function removePayroll(part: number): Promise<void> {
        const variant = payrollVariant(part);
        const label = variant === 'fiscal' ? 'NOI fiscal' : 'NOI';

        uploadingSlot.value = 'noi_corporativo';
        uploadingPart.value = part;
        busy(
            `Quitando ${label} de corporativo…`,
            'Sólo se retira este archivo; el otro se sigue sumando.',
        );

        try {
            const res = await apiJson<{ message: string }>(
                ctx.url(`/cargas/noi-corporativo/${variant}`),
                { method: 'DELETE' },
            );
            await ctx.loadDataset();
            await swal.fire({
                icon: 'success',
                title: `${label} quitado`,
                html: `<p>${escapeHtml(res.message)}</p>`,
                confirmButtonText: 'Entendido',
            });
        } catch (e) {
            await showError(e, `No se pudo quitar el ${label} de corporativo`);
        } finally {
            uploadingSlot.value = null;
            uploadingPart.value = null;
            uploadSeq.value++;
        }
    }

    /**
     * Clasifica manualmente movimientos del banco (POST `/clasificar`).
     * @param fingerprints Huellas de los movimientos elegidos.
     * @param payload Tratamiento asignado y notas.
     * @returns true si el servidor lo guardó.
     */
    async function classify(
        fingerprints: string[],
        payload: ClassifyPayload,
    ): Promise<boolean> {
        if (!(await guard())) {
            return false;
        }

        classifying.value = true;

        try {
            const res = await apiJson<{ message: string }>(
                ctx.url('/clasificar'),
                {
                    method: 'POST',
                    body: JSON.stringify({ fingerprints, ...payload }),
                },
            );
            await ctx.loadDataset();
            toast.success(res.message);

            return true;
        } catch (e) {
            await showError(e, 'No se guardó la clasificación');

            return false;
        } finally {
            classifying.value = false;
        }
    }

    /**
     * Deshace la clasificación manual (vuelve a la regla automática y quita un «Ya considerado»
     * parcial) con motivo en la bitácora (POST `/control-movimientos/deshacer`).
     * @param fingerprints Huellas de los movimientos.
     * @param notes Motivo (mínimo 3 caracteres).
     * @returns true si se deshizo algo.
     */
    async function revert(
        fingerprints: string[],
        notes: string,
    ): Promise<boolean> {
        if (!(await guard())) {
            return false;
        }

        classifying.value = true;

        try {
            const res = await apiJson<{ message: string; count: number }>(
                ctx.url('/control-movimientos/deshacer'),
                {
                    method: 'POST',
                    body: JSON.stringify({ fingerprints, notes }),
                },
            );
            await ctx.loadDataset();
            toast.success(res.message);

            return res.count > 0;
        } catch (e) {
            await showError(e, 'No se pudo deshacer la clasificación');

            return false;
        } finally {
            classifying.value = false;
        }
    }

    /**
     * Acepta el tratamiento sugerido por el sistema para los movimientos dados
     * (POST `/aceptar-sugerencias`).
     * `ask=false` sólo para la cola guiada (un movimiento, acción explícita).
     * @param fingerprints Huellas de movimientos con sugerencia.
     * @param ask Pedir confirmación antes de aplicar.
     * @returns true si se aplicaron.
     */
    async function acceptSuggestions(
        fingerprints: string[],
        ask = true,
    ): Promise<boolean> {
        if (!(await guard())) {
            return false;
        }

        if (!fingerprints.length) {
            await swal.fire({
                icon: 'info',
                title: 'No hay sugerencias que aceptar',
                text: 'Los movimientos elegidos no tienen un tratamiento sugerido. Clasifícalos manualmente.',
                confirmButtonText: 'Entendido',
            });

            return false;
        }

        if (ask) {
            const ok = await confirm({
                title: `¿Aceptar ${fingerprints.length} sugerencia(s)?`,
                text: 'Cada movimiento quedará clasificado con el tratamiento que propone el sistema. Se registra con tu usuario y puedes corregirlo después.',
                icon: 'question',
                confirmText: 'Aceptar sugerencias',
            });

            if (!ok.isConfirmed) {
                return false;
            }
        }

        accepting.value = true;

        if (fingerprints.length > 1) {
            busy(
                'Aplicando sugerencias…',
                `Clasificando ${fingerprints.length} movimientos y recalculando el reporte.`,
            );
        }

        try {
            const res = await apiJson<{ message: string }>(
                ctx.url('/aceptar-sugerencias'),
                { method: 'POST', body: JSON.stringify({ fingerprints }) },
            );
            await ctx.loadDataset();
            closeSwal();
            toast.success(res.message);

            return true;
        } catch (e) {
            await showError(e, 'No se pudieron aceptar las sugerencias');

            return false;
        } finally {
            accepting.value = false;
        }
    }

    /**
     * Guarda el estado/importe de un ajuste contable del alcance actual (PUT `/ajustes`).
     * Vacía el historial cargado para que se vuelva a leer actualizado.
     */
    async function saveAdjustment(p: {
        concept: string;
        state: AdjustmentState;
        amount: string | null;
        notes: string | null;
    }): Promise<void> {
        if (!(await guard())) {
            return;
        }

        savingAdjustment.value = p.concept;

        try {
            const res = await apiJson<{ message: string }>(
                ctx.url('/ajustes'),
                {
                    method: 'PUT',
                    body: JSON.stringify({ scope: ctx.scope.value, ...p }),
                },
            );
            await ctx.loadDataset();
            adjustmentLogs.value = [];
            toast.success(res.message);
        } catch (e) {
            await showError(e, 'No se guardó el ajuste');
        } finally {
            savingAdjustment.value = null;
        }
    }

    /** Lee el historial de cambios de ajustes del alcance actual (GET `/ajustes/historial`). */
    async function loadLogs(): Promise<void> {
        logsLoading.value = true;

        try {
            const res = await apiJson<{ logs: AdjustmentLog[] }>(
                ctx.url(`/ajustes/historial?${ctx.scopeQuery()}`),
            );
            adjustmentLogs.value = res.logs;
        } catch (e) {
            adjustmentLogs.value = [];
            await showError(e, 'No se pudo leer el historial de ajustes');
        } finally {
            logsLoading.value = false;
        }
    }

    /**
     * Descarga el reporte en Excel o PDF (GET `/exportar/{kind}`).
     * Exportar un reporte preliminar exige confirmación explícita.
     * @param kind Formato de salida.
     */
    async function exportFile(kind: 'excel' | 'pdf'): Promise<void> {
        const blockers = ctx.blockers();

        if (blockers.length) {
            const ok = await swal.fire({
                icon: 'warning',
                title: 'El reporte todavía es preliminar',
                html: `<p>El ${kind === 'pdf' ? 'PDF' : 'Excel'} tendrá las cifras de hoy, que aún pueden cambiar porque falta:</p>${list(blockers)}`,
                showCancelButton: true,
                reverseButtons: true,
                confirmButtonText: 'Exportar como preliminar',
                cancelButtonText: 'Cancelar',
            });

            if (!ok.isConfirmed) {
                return;
            }
        }

        await downloadFile(ctx.url(`/exportar/${kind}?${ctx.scopeQuery()}`));
    }

    return {
        processing,
        uploadingSlot,
        uploadingPart,
        uploadSeq,
        classifying,
        accepting,
        savingAdjustment,
        adjustmentLogs,
        logsLoading,
        showError,
        process,
        upload,
        removePart,
        classify,
        revert,
        acceptSuggestions,
        saveAdjustment,
        loadLogs,
        exportFile,
    };
}
