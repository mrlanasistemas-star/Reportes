<script setup lang="ts">
/**
 * Pantalla: SUCURSALES (/sucursales) — 14-dic-2026.
 *
 * Define cuáles sucursales son OFICIALES (hoja propia en el reporte financiero:
 * cartera, colocación, recuperación y mora) y desde / hasta qué periodo operan.
 * Al cerrar una sucursal, su cartera residual deja de sumar en los periodos
 * siguientes (Dashboard, Reportes mensuales, Rentabilidad, Identidades…).
 *
 * Datos: BranchSettingsController@index. Guardar: PUT /sucursales/{id}.
 */
import { Head, router } from '@inertiajs/vue3';
import { Building2, Info } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import {
    errorDialog,
    successDialog,
} from '@/components/feedback/ConfirmDialog';
import BranchLifecycleCard from '@/components/sucursales/BranchLifecycleCard.vue';
import type {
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
    },
) {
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
                Márcalas como oficiales si deben contar.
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
                />
            </div>
        </section>
    </div>
</template>
