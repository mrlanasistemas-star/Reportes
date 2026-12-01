import { router } from '@inertiajs/vue3';
import type { Ref } from 'vue';
import { ref } from 'vue';
import {
    peopleBacksBaja,
    peopleBajaNote,
} from '@/components/asignaciones/people';
import {
    appSwal as Swal,
    errorDialog,
} from '@/components/feedback/ConfirmDialog';
import type { RosterMovementItem } from '@/types/asignaciones';

/** Decisión de conciliación que entiende el servidor. */
export type ReviewDecision = 'confirmar_baja' | 'descartar_baja';

/**
 * Escapa texto para insertarlo en el HTML del diálogo.
 * @param value texto a escapar
 */
function escapeHtml(value: string): string {
    return value.replace(
        /[&<>"']/g,
        (c) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[c] as string,
    );
}

/** Clases del diálogo con textarea (sistema app-swal-*). */
function dialogClasses(danger: boolean) {
    return {
        popup: 'app-swal-popup',
        title: 'app-swal-title',
        htmlContainer: 'app-swal-text',
        actions: 'app-swal-actions',
        input: 'app-textarea',
        confirmButton: danger
            ? 'app-btn app-btn-danger'
            : 'app-btn app-btn-primary',
        cancelButton: 'app-btn app-btn-secondary',
    };
}

/** Valida el motivo: mínimo 5 caracteres (igual que el servidor). */
const noteValidator = (value: string) =>
    !value || value.trim().length < 5
        ? 'Escribe al menos 5 caracteres.'
        : undefined;

/** Muestra el primer error de validación del servidor. */
function onServerError(errors: Record<string, string>) {
    const first = Object.values(errors)[0];
    void errorDialog({
        title: 'No se pudo registrar la decisión',
        text:
            typeof first === 'string' && first !== ''
                ? first
                : 'Revisa la información e intenta de nuevo.',
    });
}

/**
 * Conciliación de ausencias del periodo (confirmar baja / no es baja), una por
 * una o en lote. Siempre con motivo (queda en la bitácora) y con confirmación
 * SweetAlert2; nunca en un solo clic. Solo la baja confirmada cuenta en la
 * rotación: aquí no se calcula nada, solo se envía la decisión.
 *
 * @param periodId periodo mensual seleccionado
 * @returns acciones `review` y `reviewMany` y la bandera `sending`
 */
export function useMovementReview(periodId: Ref<number | null>) {
    /** Hay una decisión enviándose (deshabilita los botones). */
    const sending = ref(false);

    /**
     * Confirma o descarta la baja de una persona.
     * @param item persona por conciliar
     * @param decision confirmar o descartar
     */
    async function review(item: RosterMovementItem, decision: ReviewDecision) {
        const key = item.identity_key ?? item.nombre_normalizado;

        if (!periodId.value || !key || sending.value) {
            return;
        }

        const confirm = decision === 'confirmar_baja';
        const result = await Swal.fire({
            title: confirm ? 'Confirmar baja' : 'No es baja',
            html: confirm
                ? `<p class="text-sm"><strong>${escapeHtml(item.employee_name)}</strong> contará como baja del periodo y entrará a la rotación.</p>`
                : `<p class="text-sm"><strong>${escapeHtml(item.employee_name)}</strong> no contará como baja (vacaciones, incapacidad, mismo colaborador con otro nombre…).</p>`,
            input: 'textarea',
            inputLabel: 'Motivo (obligatorio, queda en la bitácora)',
            inputValue:
                confirm && peopleBacksBaja(item) ? peopleBajaNote(item) : '',
            inputPlaceholder: confirm
                ? 'Ej. RH confirma renuncia con fecha 30/09.'
                : 'Ej. Vacaciones del 1 al 15; sigue activo.',
            inputValidator: noteValidator,
            icon: confirm ? 'warning' : 'question',
            showCancelButton: true,
            confirmButtonText: confirm ? 'Confirmar baja' : 'No es baja',
            cancelButtonText: 'Cancelar',
            customClass: dialogClasses(confirm),
        });

        if (!result.isConfirmed) {
            return;
        }

        sending.value = true;
        router.post(
            `/asignaciones-empleado-sucursal/movimientos/${periodId.value}/conciliar`,
            {
                nombre_normalizado: key,
                decision,
                note: String(result.value).trim(),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onError: onServerError,
                onFinish: () => {
                    sending.value = false;
                },
            },
        );
    }

    /**
     * Confirma de una vez la baja de varias personas (p. ej. las que People ya
     * registra como baja). Muestra a quiénes afecta y pide un solo motivo.
     * @param items personas por conciliar
     */
    async function confirmMany(items: RosterMovementItem[]) {
        const keys = items
            .map((i) => i.identity_key ?? i.nombre_normalizado)
            .filter((k): k is string => !!k);

        if (!periodId.value || !keys.length || sending.value) {
            return;
        }

        const shown = items.slice(0, 8);
        const names = shown
            .map((i) => `<li>${escapeHtml(i.employee_name)}</li>`)
            .join('');
        const more =
            items.length > shown.length
                ? `<li>y ${items.length - shown.length} más</li>`
                : '';
        const result = await Swal.fire({
            title: `Confirmar ${keys.length} baja${keys.length === 1 ? '' : 's'}`,
            html:
                '<p class="text-sm">People ya las registra como baja. Contarán en la rotación del periodo.</p>' +
                `<ul class="mt-3 space-y-0.5 text-left text-xs">${names}${more}</ul>`,
            input: 'textarea',
            inputLabel: 'Motivo (obligatorio, queda en la bitácora)',
            inputValue: 'People registra la baja.',
            inputValidator: noteValidator,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: `Confirmar ${keys.length}`,
            cancelButtonText: 'Cancelar',
            customClass: dialogClasses(true),
        });

        if (!result.isConfirmed) {
            return;
        }

        sending.value = true;
        router.post(
            `/asignaciones-empleado-sucursal/movimientos/${periodId.value}/conciliar-lote`,
            {
                keys,
                decision: 'confirmar_baja',
                note: String(result.value).trim(),
            },
            {
                preserveScroll: true,
                preserveState: true,
                onError: onServerError,
                onFinish: () => {
                    sending.value = false;
                },
            },
        );
    }

    return { review, confirmMany, sending };
}
