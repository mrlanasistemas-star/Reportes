import type { Ref } from 'vue';
import { ref, shallowRef } from 'vue';
import {
    appSwal as Swal,
    errorDialog,
    successDialog,
} from '@/components/feedback/ConfirmDialog';
import { okrRequest } from '@/lib/okrHttp';
import type { Branch } from '@/types/asignaciones';
import type {
    IdentityPerson,
    IdentityReview,
    IdentitySuggestion,
    PayrollPerson,
} from './types';

const BASE = '/asignaciones-empleado-sucursal/identidades';

/** Escapa texto para el HTML del diálogo. */
function esc(value: string | null | undefined): string {
    return String(value ?? '').replace(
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

/** Clases del sistema visual para diálogos con campo. */
const dialogClasses = (danger = false) => ({
    popup: 'app-swal-popup',
    title: 'app-swal-title',
    htmlContainer: 'app-swal-text',
    actions: 'app-swal-actions',
    input: danger ? 'app-textarea' : 'app-select',
    confirmButton: danger
        ? 'app-btn app-btn-danger'
        : 'app-btn app-btn-primary',
    cancelButton: 'app-btn app-btn-secondary',
});

/**
 * Normaliza un nombre de sucursal para compararlo con la lista de sucursales.
 * @param value nombre de sucursal
 */
const norm = (value: string | null | undefined) =>
    String(value ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .trim()
        .toUpperCase();

/**
 * Identidades del periodo en Colaboradores: carga quién tiene ingresos sin
 * nómina / nómina sin ingresos y envía las decisiones «es la misma persona»,
 * «son distintos» y «deshacer», siempre con confirmación SweetAlert2.
 *
 * @param branches sucursales asignables (para fijar la sucursal al unir)
 */
export function useIdentityReview(branches: Ref<Branch[]>) {
    const data = shallowRef<IdentityReview | null>(null);
    const loading = ref(false);
    const sending = ref(false);
    const error = ref<string | null>(null);
    let lastPeriod: number | null = null;

    /**
     * Carga la revisión de un periodo.
     * @param periodId periodo mensual
     */
    async function load(periodId: number | null) {
        if (!periodId) {
            return;
        }

        lastPeriod = periodId;
        loading.value = true;
        error.value = null;
        const res = await okrRequest<IdentityReview>(`${BASE}/${periodId}`);
        loading.value = false;

        if (lastPeriod !== periodId) {
            return;
        }

        if (res.ok) {
            data.value = res.data;
        } else {
            error.value = res.message;
        }
    }

    /** Vuelve a cargar el último periodo consultado. */
    const reload = () => load(lastPeriod);

    /**
     * Envía una decisión y muestra el resultado.
     * @param url destino
     * @param method POST o DELETE
     * @param json cuerpo
     */
    async function send(
        url: string,
        method: 'POST' | 'DELETE',
        json?: unknown,
    ) {
        sending.value = true;
        const res = await okrRequest<{ message?: string }>(url, {
            method,
            json,
        });
        sending.value = false;

        if (!res.ok) {
            await errorDialog({ text: res.message });

            return false;
        }

        await successDialog({
            title: 'Listo',
            text: res.data?.message ?? 'Se guardó la decisión.',
        });
        await reload();

        return true;
    }

    /**
     * «Es la misma persona»: la persona con nómina conserva la identidad y se le
     * juntan los datos del registro con ingresos. Pide la sucursal a usar.
     * @param item registro con ingresos sin nómina
     * @param target persona con nómina
     */
    async function merge(
        item: IdentityPerson,
        target: IdentitySuggestion | PayrollPerson,
    ) {
        if (sending.value) {
            return;
        }

        const suggested =
            branches.value.find((b) => norm(b.name) === norm(item.branch)) ??
            branches.value.find((b) => norm(b.name) === norm(target.branch));
        const branchOptions = [
            `<option value="">No cambiar sucursal</option>`,
            ...branches.value.map(
                (b) =>
                    `<option value="${b.id}"${suggested?.id === b.id ? ' selected' : ''}>${esc(b.name)}</option>`,
            ),
        ].join('');
        const nameOption = (value: string, hint: string, checked: boolean) =>
            `<label class="flex items-start gap-2 rounded-md border border-border p-2 text-left cursor-pointer">
                <input type="radio" name="identity-correct-name" value="${esc(value)}"${checked ? ' checked' : ''} class="mt-1">
                <span><strong>${esc(value)}</strong><br><span class="text-xs text-muted-foreground">${esc(hint)}</span></span>
            </label>`;

        const result = await Swal.fire({
            title: '¿Es la misma persona?',
            html: `<div class="space-y-3 text-sm text-left">
                    <p>Se juntan colocación, recuperación, cartera, gastos y nómina de los dos registros en <strong>todos los periodos</strong>. Se puede deshacer.</p>
                    <fieldset class="space-y-2">
                        <legend class="mb-1 font-medium">¿Cuál es el nombre correcto?</legend>
                        ${nameOption(target.name, 'Registro con nómina', true)}
                        ${nameOption(item.name, item.without_record ? 'Como viene en Lendus' : 'Registro con ingresos', false)}
                    </fieldset>
                    <label class="block font-medium" for="identity-branch">Sucursal en todos sus periodos</label>
                    <select id="identity-branch" class="app-select w-full">${branchOptions}</select>
                </div>`,
            focusConfirm: false,
            icon: 'question',
            showCancelButton: true,
            reverseButtons: true,
            confirmButtonText: 'Sí, es la misma persona',
            cancelButtonText: 'Cancelar',
            buttonsStyling: false,
            background: 'var(--card)',
            color: 'var(--card-foreground)',
            customClass: dialogClasses(),
            preConfirm: () => {
                const popup = Swal.getPopup();
                const name = popup?.querySelector<HTMLInputElement>(
                    'input[name="identity-correct-name"]:checked',
                )?.value;
                const branch =
                    popup?.querySelector<HTMLSelectElement>('#identity-branch')
                        ?.value ?? '';

                if (!name) {
                    Swal.showValidationMessage('Elige el nombre correcto.');

                    return false;
                }

                return { name, branch };
            },
        });

        if (!result.isConfirmed || !result.value) {
            return;
        }

        const choice = result.value as { name: string; branch: string };
        await send(`${BASE}/unir`, 'POST', {
            employee_id: target.employee_id,
            other_employee_id: item.employee_id ?? undefined,
            alias_name: item.employee_id ? undefined : item.name,
            branch_id: choice.branch ? Number(choice.branch) : null,
            correct_name: choice.name,
        });
    }

    /**
     * «Son personas distintas»: ya no se sugiere ni se junta automáticamente.
     * @param item registro con ingresos
     * @param target persona sugerida
     */
    async function separate(item: IdentityPerson, target: IdentitySuggestion) {
        if (sending.value || !item.employee_id) {
            return;
        }

        const result = await Swal.fire({
            title: 'Son personas distintas',
            html: `<p class="text-sm text-left"><strong>${esc(item.name)}</strong> y <strong>${esc(target.name)}</strong> quedan como personas distintas: el sistema ya no los sugerirá ni los juntará.</p>`,
            input: 'textarea',
            inputLabel: 'Motivo (opcional)',
            inputPlaceholder:
                'Ej. Son hermanos; cada uno tiene su propia cartera.',
            icon: 'warning',
            showCancelButton: true,
            reverseButtons: true,
            confirmButtonText: 'Son distintas',
            cancelButtonText: 'Cancelar',
            buttonsStyling: false,
            background: 'var(--card)',
            color: 'var(--card-foreground)',
            customClass: dialogClasses(true),
        });

        if (!result.isConfirmed) {
            return;
        }

        await send(`${BASE}/separar`, 'POST', {
            employee_id: item.employee_id,
            other_employee_id: target.employee_id,
            reason: result.value || null,
        });
    }

    /**
     * Deshace una unión registrada.
     * @param id alias
     * @param label texto para el diálogo
     */
    async function undo(id: number, label: string) {
        if (sending.value) {
            return;
        }

        const result = await Swal.fire({
            title: 'Deshacer unión',
            html: `<p class="text-sm text-left">${esc(label)} vuelven a contarse por separado en todos los periodos. Las sucursales que se fijaron al unir no cambian.</p>`,
            icon: 'warning',
            showCancelButton: true,
            reverseButtons: true,
            focusCancel: true,
            confirmButtonText: 'Deshacer',
            cancelButtonText: 'Cancelar',
            buttonsStyling: false,
            background: 'var(--card)',
            color: 'var(--card-foreground)',
            customClass: dialogClasses(true),
        });

        if (result.isConfirmed) {
            await send(`${BASE}/unir/${id}`, 'DELETE');
        }
    }

    return {
        data,
        loading,
        sending,
        error,
        load,
        reload,
        merge,
        separate,
        undo,
    };
}
