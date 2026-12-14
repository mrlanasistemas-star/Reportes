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
    PersonOption,
} from './types';

/** Persona con la que se une un registro (sugerencia o buscador). */
export type MergeTarget = IdentitySuggestion | PersonOption;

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
     * «Es la misma persona»: junta dos registros (con o sin nómina) en todos los
     * periodos. Se elige el nombre correcto y, opcional, la sucursal.
     * @param item registro de la tarjeta
     * @param target persona elegida (sugerencia o buscador)
     */
    async function merge(item: IdentityPerson, target: MergeTarget) {
        if (sending.value) {
            return;
        }

        // Quien conserva la identidad: el que tiene registro (de preferencia la elegida).
        const keepTarget = target.employee_id !== null;
        const keep = keepTarget ? target : item;
        const other = keepTarget ? item : target;

        if (keep.employee_id === null) {
            await errorDialog({
                text: 'Ninguno de los dos tiene registro de colaborador todavía. Une a uno de ellos con alguien que sí lo tenga.',
            });

            return;
        }

        const hint = (p: { kind?: string; without_record?: boolean }) =>
            p.kind === 'payroll'
                ? 'Con nómina'
                : p.kind === 'lendus' || p.without_record
                  ? 'Como viene en Lendus'
                  : 'Sin nómina';
        const suggested =
            branches.value.find((b) => norm(b.name) === norm(item.branch)) ??
            branches.value.find((b) => norm(b.name) === norm(target.branch));
        const chip = (value: string, label: string, checked: boolean) =>
            `<label class="identity-chip"><input type="radio" name="identity-branch" value="${value}"${checked ? ' checked' : ''}><span>${esc(label)}</span></label>`;
        const nameOption = (value: string, sub: string, checked: boolean) =>
            `<label class="identity-option"><input type="radio" name="identity-correct-name" value="${esc(value)}"${checked ? ' checked' : ''}><span><strong>${esc(value)}</strong><small>${esc(sub)}</small></span></label>`;

        const result = await Swal.fire({
            title: '¿Es la misma persona?',
            html: `<div class="identity-dialog">
                    <p>Se juntan colocación, recuperación, cartera, gastos y nómina de los dos registros en <strong>todos los periodos</strong>. Se puede deshacer.</p>
                    <p class="identity-legend">¿Cuál es el nombre correcto?</p>
                    ${nameOption(target.name, hint(target as never), true)}
                    ${nameOption(item.name, hint(item), false)}
                    <p class="identity-legend">Sucursal en todos sus periodos</p>
                    <div class="identity-chips">
                        ${chip('', 'No cambiar', !suggested)}
                        ${branches.value.map((b) => chip(String(b.id), b.name, suggested?.id === b.id)).join('')}
                    </div>
                </div>`,
            width: 640,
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
                    popup?.querySelector<HTMLInputElement>(
                        'input[name="identity-branch"]:checked',
                    )?.value ?? '';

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
            employee_id: keep.employee_id,
            other_employee_id: other.employee_id ?? undefined,
            alias_name: other.employee_id ? undefined : other.name,
            branch_id: choice.branch ? Number(choice.branch) : null,
            correct_name: choice.name,
        });
    }

    /**
     * «Fue vacante» (con coberturas opcionales).
     * @param name nombre del usuario vacante
     * @param branch sucursal
     * @param payload nota y coberturas
     */
    async function markVacancy(
        name: string,
        branch: string | null,
        payload: { note: string; coverages: unknown[] },
    ) {
        return send(`${BASE}/vacantes`, 'POST', {
            name,
            branch,
            note: payload.note || null,
            coverages: payload.coverages,
        });
    }

    /**
     * Agrega coberturas a una vacante registrada.
     * @param vacancyId vacante
     * @param coverages coberturas
     */
    async function addCoverages(
        vacancyId: number,
        coverages: {
            employee_id: number;
            starts_on: string;
            ends_on: string;
        }[],
    ) {
        sending.value = true;

        for (const c of coverages) {
            const res = await okrRequest(
                `${BASE}/vacantes/${vacancyId}/coberturas`,
                {
                    method: 'POST',
                    json: c,
                },
            );

            if (!res.ok) {
                sending.value = false;
                await errorDialog({ text: res.message });
                await reload();

                return false;
            }
        }

        sending.value = false;
        await successDialog({
            title: 'Listo',
            text: 'En esas fechas los datos de la vacante cuentan para quien la cubrió.',
        });
        await reload();

        return true;
    }

    /**
     * Confirma y quita algo con DELETE (cobertura o marca de vacante).
     * @param url destino
     * @param title título del diálogo
     * @param text explicación
     */
    async function removeWithConfirm(url: string, title: string, text: string) {
        if (sending.value) {
            return;
        }

        const result = await Swal.fire({
            title,
            text,
            icon: 'warning',
            showCancelButton: true,
            reverseButtons: true,
            focusCancel: true,
            confirmButtonText: 'Sí, quitar',
            cancelButtonText: 'Cancelar',
            buttonsStyling: false,
            background: 'var(--card)',
            color: 'var(--card-foreground)',
            customClass: dialogClasses(true),
        });

        if (result.isConfirmed) {
            await send(url, 'DELETE');
        }
    }

    const removeCoverage = (id: number, label: string) =>
        removeWithConfirm(
            `${BASE}/coberturas/${id}`,
            'Quitar cobertura',
            `${label}: en esas fechas los datos vuelven a contarse como «Vacante».`,
        );

    const unmarkVacancy = (id: number, name: string) =>
        removeWithConfirm(
            `${BASE}/vacantes/${id}`,
            'Ya no es vacante',
            `${name} vuelve a contarse como una persona (y se quitan sus coberturas).`,
        );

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
        markVacancy,
        addCoverages,
        removeCoverage,
        unmarkVacancy,
    };
}
