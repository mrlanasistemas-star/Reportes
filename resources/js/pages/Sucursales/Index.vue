<script setup lang="ts">
/**
 * Pantalla: SUCURSALES (/sucursales) — 14-dic-2026.
 *
 * Define cuáles sucursales son OFICIALES (hoja propia en el reporte financiero:
 * cartera, colocación, recuperación y mora) y desde / hasta qué periodo operan.
 * Al cerrar una sucursal, su cartera residual deja de sumar en los periodos
 * siguientes (Dashboard, Reportes mensuales, Rentabilidad, Identidades…).
 *
 * «No guardar datos» (Aguascalientes): antes de excluir o borrar se muestra
 * cuántos registros se borrarán (GET /sucursales/{id}/datos) y se confirma.
 *
 * Datos: BranchSettingsController@index. Guardar: PUT /sucursales/{id}.
 * Borrar lo que quede: POST /sucursales/{id}/borrar-datos.
 */
import { Head, router } from '@inertiajs/vue3';
import { Building2, Info } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import {
    dangerDialog,
    errorDialog,
    successDialog,
} from '@/components/feedback/ConfirmDialog';
import BranchLifecycleCard from '@/components/sucursales/BranchLifecycleCard.vue';
import type {
    BranchDataPreview,
    BranchPeriod,
    BranchSetting,
} from '@/components/sucursales/types';
import { okrRequest } from '@/lib/okrHttp';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Sucursales', href: '/sucursales' }],
    },
});

const props = defineProps<{
    branches: BranchSetting[];
    periods: BranchPeriod[];
    can_edit: boolean;
}>();

const savingId = ref<number | null>(null);

const official = computed(() => props.branches.filter((b) => b.is_official));
const others = computed(() => props.branches.filter((b) => !b.is_official));

const escapeHtml = (v: string) =>
    v.replace(
        /[&<>"']/g,
        (c) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[c]!,
    );

/**
 * Pregunta antes de borrar los datos de una sucursal, mostrando cuántos
 * registros hay por tipo. Devuelve true si el usuario confirma.
 * @param branch sucursal
 * @param afterwards la sucursal queda marcada como «No guardar datos»
 */
async function confirmPurge(branch: BranchSetting, afterwards: boolean) {
    savingId.value = branch.id;
    const res = await okrRequest<BranchDataPreview>(
        `/sucursales/${branch.id}/datos`,
    );
    savingId.value = null;

    if (!res.ok) {
        await errorDialog({ text: res.message });

        return false;
    }

    const { total, items } = res.data;
    const list = items
        .map(
            (i) =>
                `<li class="flex justify-between gap-6"><span>${escapeHtml(i.label)}</span><strong class="tabular-nums">${i.count.toLocaleString('es-MX')}</strong></li>`,
        )
        .join('');
    const name = escapeHtml(branch.name);
    const html =
        (total > 0
            ? `<p>Se borrarán <strong>${total.toLocaleString('es-MX')}</strong> registros de <strong>${name}</strong>:</p><ul class="mx-auto my-3 max-w-xs space-y-1 text-left text-sm">${list}</ul>`
            : `<p>No hay registros guardados de <strong>${name}</strong>.</p>`) +
        (afterwards
            ? '<p class="text-sm">Lo que llegue de esta sucursal en próximas cargas también se borrará al terminar la importación.</p>'
            : '') +
        (total > 0
            ? '<p class="text-sm text-muted-foreground">No se puede deshacer; para recuperarlo habría que volver a cargar los archivos.</p>'
            : '');

    const answer = await dangerDialog({
        title: afterwards
            ? `¿No guardar datos de ${branch.name}?`
            : '¿Borrar los datos guardados?',
        html,
        confirmText:
            total > 0
                ? `Sí, borrar ${total.toLocaleString('es-MX')} registros`
                : 'Sí, continuar',
    });

    return answer.isConfirmed;
}

/**
 * Borra lo que aún quede guardado de una sucursal excluida.
 * @param branch sucursal
 */
async function purge(branch: BranchSetting) {
    if (!(await confirmPurge(branch, false))) {
        return;
    }

    savingId.value = branch.id;
    const res = await okrRequest<{ message?: string }>(
        `/sucursales/${branch.id}/borrar-datos`,
        { method: 'POST' },
    );
    savingId.value = null;

    if (!res.ok) {
        await errorDialog({ text: res.message });

        return;
    }

    await successDialog({
        title: 'Listo',
        text: res.data?.message ?? 'Se borraron los datos.',
    });
    router.reload({ only: ['branches'] });
}

/**
 * Guarda una sucursal y recarga la lista.
 * @param branch sucursal
 * @param payload oficial, apertura y cierre
 */
async function save(
    branch: BranchSetting,
    payload: {
        is_official: boolean;
        operates_from: string | null;
        operates_until: string | null;
        excludes_data: boolean;
    },
) {
    if (
        payload.excludes_data &&
        !branch.excludes_data &&
        !(await confirmPurge(branch, true))
    ) {
        return;
    }

    savingId.value = branch.id;
    const res = await okrRequest<{ message?: string }>(
        `/sucursales/${branch.id}`,
        {
            method: 'PUT',
            json: payload,
        },
    );
    savingId.value = null;

    if (!res.ok) {
        await errorDialog({ text: res.message });

        return;
    }

    await successDialog({
        title: 'Listo',
        text: res.data?.message ?? 'Se guardó la sucursal.',
    });
    router.reload({ only: ['branches'] });
}
</script>

<template>
    <Head title="Sucursales" />

    <div class="space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Sucursales"
            description="Cuáles son oficiales en el reporte financiero y desde / hasta qué periodo operan."
        />

        <div
            class="app-banner app-banner-info flex-col sm:flex-row sm:items-center"
            role="note"
        >
            <Info aria-hidden="true" />
            <p class="min-w-0 flex-1">
                Una sucursal <strong>oficial</strong> tiene su hoja en el
                reporte y suma su cartera, colocación, recuperación y mora. Si
                le pones <strong>cierre</strong>, deja de sumar desde el periodo
                siguiente aunque en Lendus le quede cartera por cobrar. Usa el
                último cobro y la última colocación para decidir el periodo.
            </p>
        </div>

        <section class="space-y-3" aria-labelledby="branches-official">
            <h2
                id="branches-official"
                class="flex items-center gap-2 text-base font-semibold"
            >
                <Building2 class="size-4 text-primary" aria-hidden="true" />
                Oficiales
                <span class="text-muted-foreground tabular-nums"
                    >({{ official.length }})</span
                >
            </h2>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <BranchLifecycleCard
                    v-for="b in official"
                    :key="b.id"
                    :branch="b"
                    :periods="periods"
                    :can-edit="can_edit"
                    :saving="savingId === b.id"
                    @save="(p) => save(b, p)"
                    @purge="purge(b)"
                />
            </div>
        </section>

        <section
            v-if="others.length"
            class="space-y-3"
            aria-labelledby="branches-other"
        >
            <h2 id="branches-other" class="text-base font-semibold">
                Otras sucursales
                <span class="text-muted-foreground tabular-nums"
                    >({{ others.length }})</span
                >
            </h2>
            <p class="text-sm text-muted-foreground">
                No tienen hoja en el reporte financiero (p. ej. Corporativo).
                Márcalas como oficiales si deben contar, o como «No guardar sus
                datos» si no deben quedar en el sistema (p. ej. Aguascalientes).
            </p>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <BranchLifecycleCard
                    v-for="b in others"
                    :key="b.id"
                    :branch="b"
                    :periods="periods"
                    :can-edit="can_edit"
                    :saving="savingId === b.id"
                    @save="(p) => save(b, p)"
                    @purge="purge(b)"
                />
            </div>
        </section>
    </div>
</template>
