<script setup lang="ts">
/**
 * AssetsPanel — pestaña «Activos (D&A)» del Estado de Resultados (02-dic-2026).
 *
 * Se usa en pages/EstadoResultados/Index (sólo consolidado). Orquesta: resumen del periodo
 * (AssetsSummary), compras CAPEX «Por registrar» (PendingCapexList), activos con su avance
 * (AssetList), diálogo de alta/edición (AssetDialog) y calendario mes a mes (AssetScheduleSheet).
 * La cuota de cada activo alimenta automáticamente depreciación/amortización en Ajustes (origen
 * «Desde Activos») mientras no haya captura manual; el pago bancario sigue fuera del ER (CAPEX).
 *
 * Props:
 * - base, periodId, consolidated, rev, reloadDataset: como TaxesPanel.
 * - canEdit: permiso estado_resultados,ajustes (los activos son globales: no dependen del
 *   bloqueo del periodo; un periodo aprobado conserva su cifra congelada).
 */
import { Loader2, RefreshCw } from 'lucide-vue-next';
import { computed, ref, toRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { swal } from '@/composables/estado-resultados/erSwal';
import { useAssets } from '@/composables/estado-resultados/useAssets';
import { escapeHtml, mxn } from '../types';
import AssetDialog from './AssetDialog.vue';
import AssetList from './AssetList.vue';
import { movementText } from './assets';
import type { AssetForm, AssetRow, RegisterMode } from './assets';
import AssetScheduleSheet from './AssetScheduleSheet.vue';
import AssetsSummary from './AssetsSummary.vue';
import PendingCapexList from './PendingCapexList.vue';

const props = defineProps<{
    base: string;
    periodId: number;
    consolidated: boolean;
    canEdit: boolean;
    rev: string | null;
    reloadDataset: () => Promise<void>;
}>();

const assets = useAssets({
    base: props.base,
    periodId: toRef(props, 'periodId'),
    reloadDataset: props.reloadDataset,
});
const data = computed(() => assets.data.value);

/** Diálogo de alta/edición. */
const dialogOpen = ref(false);
const dialogMode = ref<RegisterMode | 'editar'>('uno');
const dialogFps = ref<string[]>([]);
const editingId = ref<number | null>(null);
const emptyForm = (): AssetForm => ({
    name: '',
    kind: '',
    category: '',
    cost: '',
    residual_value: '',
    start_month: data.value?.period.default_start ?? '',
    years: '',
    months: '',
    notes: '',
});
const dialogInitial = ref<AssetForm>(emptyForm());
/** Calendario abierto. */
const scheduleOpen = ref(false);

watch(
    () => [props.periodId, props.rev, props.consolidated] as const,
    () => {
        if (props.consolidated) {
            void assets.load();
        }
    },
    { immediate: true },
);

const highlight = computed(
    () => data.value?.period.months.map((m) => m.month) ?? [],
);

const dialogTitle = computed(() => {
    if (dialogMode.value === 'editar') {
        return 'Editar activo';
    }

    if (dialogMode.value === 'cada') {
        return `Registrar ${dialogFps.value.length} activos (uno por movimiento)`;
    }

    return dialogFps.value.length > 1
        ? `Registrar ${dialogFps.value.length} pagos como un activo`
        : dialogFps.value.length
          ? 'Registrar activo'
          : 'Alta manual de activo';
});
const dialogDescription = computed(() =>
    dialogMode.value === 'editar'
        ? 'Los cambios recalculan la cuota de los periodos no aprobados.'
        : dialogFps.value.length
          ? 'La compra sigue fuera del ER (CAPEX); sólo la cuota mensual baja el EBIT.'
          : 'Para compras sin movimiento en estas cuentas (p. ej. a meses sin intereses desde otra cuenta).',
);

/**
 * Abre el diálogo para registrar los movimientos elegidos, prellenado con la sugerencia y la suma.
 * @param fps Movimientos seleccionados.
 * @param mode uno (agrupa) o cada (uno por movimiento).
 */
function openRegister(fps: string[], mode: RegisterMode): void {
    const list = (data.value?.pending ?? []).filter((m) =>
        fps.includes(m.fingerprint),
    );
    const s = list.find((m) => m.suggestion)?.suggestion ?? null;
    const total = list.reduce((t, m) => t + Number(m.amount), 0);
    dialogMode.value = mode;
    dialogFps.value = fps;
    editingId.value = null;
    dialogInitial.value = {
        ...emptyForm(),
        name:
            mode === 'uno' && list.length === 1
                ? movementText(list[0]).slice(0, 160)
                : '',
        kind: s?.kind ?? '',
        category: s?.category ?? '',
        years: s ? String(s.years) : '',
        cost: total > 0 ? total.toFixed(2) : '',
    };
    dialogOpen.value = true;
}

/** Alta manual sin movimientos. */
function openManual(): void {
    dialogMode.value = 'uno';
    dialogFps.value = [];
    editingId.value = null;
    dialogInitial.value = emptyForm();
    dialogOpen.value = true;
}

/**
 * Abre el diálogo con los datos de un activo.
 * @param a Activo a editar.
 */
function openEdit(a: AssetRow): void {
    dialogMode.value = 'editar';
    dialogFps.value = [];
    editingId.value = a.id;
    dialogInitial.value = {
        name: a.name,
        kind: a.kind,
        category: a.category,
        cost: a.cost,
        residual_value: Number(a.residual_value) ? a.residual_value : '',
        start_month: a.start_month,
        years: String(Math.floor(a.useful_life_months / 12)),
        months:
            a.useful_life_months % 12 ? String(a.useful_life_months % 12) : '',
        notes: a.notes ?? '',
    };
    dialogOpen.value = true;
}

/** Guarda el diálogo según el modo. */
async function onSubmit(form: AssetForm): Promise<void> {
    const ok =
        dialogMode.value === 'editar' && editingId.value !== null
            ? await assets.update(editingId.value, form)
            : await assets.register(
                  form,
                  dialogFps.value,
                  dialogMode.value === 'cada' ? 'cada' : 'uno',
              );

    if (ok) {
        dialogOpen.value = false;
    }
}

/**
 * Liga los movimientos elegidos a un activo existente (elige activo y si suma al costo).
 * @param fps Movimientos seleccionados.
 */
async function openLink(fps: string[]): Promise<void> {
    const options = Object.fromEntries(
        (data.value?.assets ?? [])
            .filter((a) => a.status === 'activo')
            .map((a) => [String(a.id), `${a.name} · ${mxn(a.cost)}`]),
    );
    const pick = await swal.fire({
        icon: 'question',
        title: 'Ligar a un activo existente',
        html: '<p style="font-size:13px">Úsalo para otra mensualidad de una compra ya registrada (p. ej. a meses sin intereses).</p>',
        input: 'select',
        inputOptions: options,
        inputPlaceholder: 'Elige el activo',
        showCancelButton: true,
        confirmButtonText: 'Continuar',
        cancelButtonText: 'Cancelar',
        inputValidator: (v) => (v ? null : 'Elige un activo.'),
    });

    if (!pick.isConfirmed) {
        return;
    }

    const name = options[String(pick.value)] ?? '';
    const cost = await swal.fire({
        icon: 'question',
        title: '¿Sumar al costo?',
        html: `<p style="font-size:13px">Activo: <b>${escapeHtml(name)}</b>.<br>Si el costo registrado ya era el precio total (compra a MSI), elige «No, sólo ligar».</p>`,
        showDenyButton: true,
        showCancelButton: true,
        confirmButtonText: 'Sí, sumar al costo',
        denyButtonText: 'No, sólo ligar',
        cancelButtonText: 'Cancelar',
    });

    if (cost.isDismissed) {
        return;
    }

    await assets.link(Number(pick.value), fps, cost.isConfirmed);
}

/** Abre el calendario de un activo. */
function openSchedule(id: number): void {
    assets.schedule.value = null;
    scheduleOpen.value = true;
    void assets.openSchedule(id);
}
</script>

<template>
    <div class="space-y-4">
        <p
            v-if="!consolidated"
            class="rounded-2xl border bg-muted/50 p-4 text-sm"
        >
            Los activos (depreciación y amortización) sólo existen en el
            <b>consolidado</b>. Cambia el alcance a Consolidado para verlos.
        </p>

        <template v-else>
            <div
                v-if="assets.loading.value && !data"
                class="flex items-center gap-2 rounded-2xl border p-6 text-sm text-muted-foreground"
            >
                <Loader2 class="size-4 animate-spin" /> Cargando activos…
            </div>
            <div
                v-else-if="assets.error.value && !data"
                class="flex flex-wrap items-center gap-3 rounded-2xl border border-danger/40 p-4 text-sm"
            >
                {{ assets.error.value }}
                <Button size="sm" variant="outline" @click="assets.load()">
                    <RefreshCw class="size-3.5" /> Reintentar
                </Button>
            </div>

            <template v-else-if="data">
                <AssetsSummary
                    :summary="data.summary"
                    :period-label="data.period.label"
                />
                <p
                    v-if="data.period.locked"
                    class="rounded-2xl border bg-muted/50 p-3 text-xs"
                >
                    Este periodo está aprobado: su D&amp;A quedó congelada en la
                    versión. Lo que registres o cambies aquí aplica a los
                    periodos no aprobados.
                </p>
                <PendingCapexList
                    :items="data.pending"
                    :can-edit="canEdit"
                    :has-assets="data.assets.some((a) => a.status === 'activo')"
                    @register="openRegister"
                    @link="openLink"
                />
                <AssetList
                    :assets="data.assets"
                    :can-edit="canEdit"
                    @create="openManual"
                    @schedule="openSchedule"
                    @edit="openEdit"
                    @dispose="
                        (a) =>
                            assets.dispose(
                                a.id,
                                a.name,
                                data?.period.default_start ?? a.start_month,
                            )
                    "
                    @reactivate="assets.reactivate"
                    @remove="(a) => assets.remove(a.id, a.name)"
                />

                <AssetDialog
                    v-model:open="dialogOpen"
                    :title="dialogTitle"
                    :description="dialogDescription"
                    :catalog="data.catalog"
                    :initial="dialogInitial"
                    :per-movement="dialogMode === 'cada'"
                    :movements="dialogFps.length"
                    :saving="assets.saving.value"
                    @submit="onSubmit"
                />
                <AssetScheduleSheet
                    v-model:open="scheduleOpen"
                    :data="assets.schedule.value"
                    :loading="assets.scheduleLoading.value"
                    :highlight="highlight"
                />
            </template>
        </template>
    </div>
</template>
