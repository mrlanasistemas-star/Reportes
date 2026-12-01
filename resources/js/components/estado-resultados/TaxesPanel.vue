<script setup lang="ts">
/**
 * TaxesPanel — pestaña «Impuestos» del Estado de Resultados (01-dic-2026).
 *
 * Se usa en pages/EstadoResultados/Index (sólo consolidado). Muestra el ISR propio (lo único
 * que afecta la utilidad neta), el total pagado (no es gasto), retenciones, IVA y accesorios;
 * permite subir el resumen de impuestos (vista previa → confirmar), fijar el mes fiscal y
 * clasificar SÓLO lo que ninguna regla reconoce. En un periodo aprobado muestra la diferencia
 * contra la versión.
 *
 * Props:
 * - base, periodId, consolidated, rev, reloadDataset: como FinancialExpensesPanel.
 * - canUpload (cargar), canEdit (ajustes), canCatalog (catalogo).
 */
import {
    CircleAlert,
    FileSpreadsheet,
    History,
    Loader2,
    Lock,
    Receipt,
    RefreshCw,
    Upload,
} from 'lucide-vue-next';
import { computed, ref, toRef, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { useTaxes } from '@/composables/estado-resultados/useTaxes';
import { dmy } from './financialExpenses';
import FinInfoTip from './FinInfoTip.vue';
import { CATEGORY_TONE, FISCAL_LABEL, monthLabel } from './taxes';
import type { TaxCategoryKey, TaxRow } from './taxes';
import TaxPreviewDialog from './TaxPreviewDialog.vue';
import { mxn } from './types';

const props = defineProps<{
    base: string;
    periodId: number;
    consolidated: boolean;
    canUpload: boolean;
    canEdit: boolean;
    canCatalog: boolean;
    rev: string | null;
    reloadDataset: () => Promise<void>;
}>();

const tx = useTaxes({
    base: props.base,
    periodId: toRef(props, 'periodId'),
    reloadDataset: props.reloadDataset,
});

watch(
    () => [props.periodId, props.rev, props.consolidated] as const,
    () => {
        if (props.consolidated) {
            void tx.load();
        }
    },
    { immediate: true },
);

const data = computed(() => tx.data.value);
const s = computed(() => data.value?.summary ?? null);
const input = ref<HTMLInputElement | null>(null);

/** Qué renglones ver: los del periodo o todo el archivo. */
const view = ref<'periodo' | 'todo'>('periodo');
const rows = computed<TaxRow[]>(() =>
    view.value === 'periodo'
        ? (s.value?.rows ?? [])
        : (data.value?.all_rows ?? []),
);

/** Selección para acciones en lote. */
const selected = ref<number[]>([]);
watch([view, () => props.periodId, () => tx.data.value], () => {
    selected.value = [];
});
const allSelected = computed(
    () => rows.value.length > 0 && selected.value.length === rows.value.length,
);

/** Alterna seleccionar todo / nada. */
function toggleAll(): void {
    selected.value = allSelected.value ? [] : rows.value.map((r) => r.id);
}

const selectedRows = computed(() =>
    rows.value.filter((r) => selected.value.includes(r.id)),
);
const selectedPending = computed(() =>
    selectedRows.value.filter((r) => r.can_classify),
);

const fiscalMonth = ref('');
const category = ref<TaxCategoryKey | ''>('');
const remember = ref(true);

/** Fija el mes fiscal elegido a los renglones seleccionados. */
async function applyFiscal(): Promise<void> {
    if (await tx.setFiscal(selected.value, fiscalMonth.value || null)) {
        fiscalMonth.value = '';
    }
}

/** Clasifica los seleccionados que no tienen regla. */
async function applyCategory(): Promise<void> {
    if (!category.value) {
        return;
    }

    if (
        await tx.classify(
            selectedPending.value.map((r) => r.id),
            category.value,
            props.canCatalog && remember.value,
        )
    ) {
        category.value = '';
    }
}

/** Abre el selector de archivo. */
function pick(): void {
    input.value?.click();
}

/** Archivo elegido ⇒ vista previa. */
function onFile(e: Event): void {
    const el = e.target as HTMLInputElement;
    const f = el.files?.[0];
    el.value = '';

    if (f) {
        void tx.upload(f);
    }
}

/** KPI de la cabecera. */
const tiles = computed(() => {
    const k = s.value?.kpis;
    const isr = s.value?.isr;

    if (!s.value || !k || !isr) {
        return [];
    }

    return [
        {
            key: 'isr',
            label: 'ISR propio',
            value: isr.recognized === null ? 'Pendiente' : mxn(isr.recognized),
            sub: isr.label,
            main: true,
            pending: isr.recognized === null,
        },
        {
            key: 'total',
            label: 'Total pagado',
            value: mxn(k.total_paid),
            sub: 'No es gasto',
        },
        {
            key: 'ret',
            label: 'Retenciones',
            value: mxn(k.retenciones),
            sub: `ISR ${mxn(k.isr_retenido)} · IVA ${mxn(k.iva_retenido)}`,
        },
        {
            key: 'iva',
            label: 'IVA propio',
            value: mxn(k.iva_propio),
            sub: 'Flujo de IVA',
        },
        {
            key: 'acc',
            label: 'Actualiz. + recargos',
            value: mxn(Number(k.actualizaciones) + Number(k.recargos)),
            sub: `${mxn(k.actualizaciones)} + ${mxn(k.recargos)}`,
        },
    ];
});

const HELP =
    'Sólo el ISR propio afecta la utilidad neta (Utilidad = EBT − ISR) y sólo con el criterio aprobado.\n' +
    'Las retenciones son dinero de terceros: el gasto ya está bruto en nómina, honorarios o renta.\n' +
    'Actualizaciones y recargos van aparte. Cada pago cae en el periodo de su fecha de pago.';
</script>

<template>
    <div class="space-y-4">
        <div
            v-if="!consolidated"
            class="flex flex-col items-center gap-2 rounded-xl border border-dashed bg-muted/30 p-8 text-center text-sm"
        >
            <Receipt class="size-8 text-muted-foreground" />
            <p class="font-semibold">Sólo en el consolidado</p>
            <p class="text-xs text-muted-foreground">
                Cambia el alcance a «Consolidado MR LANA».
            </p>
        </div>

        <template v-else>
            <div
                v-if="tx.loading.value && !data"
                class="flex items-center gap-2 p-6 text-sm text-muted-foreground"
            >
                <Loader2 class="size-4 animate-spin text-success" />
                Cargando impuestos…
            </div>
            <div
                v-else-if="tx.error.value && !data"
                class="flex flex-wrap items-center gap-3 rounded-xl border border-danger-border bg-danger-soft p-4 text-sm text-danger"
            >
                <CircleAlert class="size-5 shrink-0" />
                <p class="flex-1">{{ tx.error.value }}</p>
                <Button size="sm" variant="outline" @click="tx.load()">
                    <RefreshCw class="size-3.5" /> Reintentar
                </Button>
            </div>

            <template v-if="data && s">
                <!-- Encabezado: periodo, criterio, avisos y carga -->
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="font-semibold"
                        >{{ dmy(data.period.start) }} –
                        {{ dmy(data.period.end) }}</span
                    >
                    <FinInfoTip :text="HELP" label="Cómo se calcula" />
                    <span
                        v-if="!s.criterion.approved"
                        class="rounded-sm bg-warning-soft px-2 py-0.5 font-semibold text-warning"
                        :title="s.criterion.note ?? ''"
                        >Criterio ISR por aprobar</span
                    >
                    <span
                        v-if="data.locked"
                        class="inline-flex items-center gap-1 rounded-sm bg-muted px-2 py-0.5 font-semibold"
                        ><Lock class="size-3" /> Aprobado v{{
                            data.locked.version
                        }}</span
                    >
                    <span
                        v-if="s.pending_classification"
                        class="rounded-sm bg-danger-soft px-2 py-0.5 font-semibold text-danger"
                        >{{ s.pending_classification }} sin clasificar</span
                    >
                    <span
                        v-if="s.double_recognition.count"
                        class="rounded-sm bg-warning-soft px-2 py-0.5 font-semibold text-warning"
                        :title="'Ya están como gasto en bancos/ERP: no se reconocen otra vez'"
                        >{{ s.double_recognition.count }} ya como gasto ·
                        {{ mxn(s.double_recognition.amount) }}</span
                    >
                    <span class="ml-auto flex items-center gap-2">
                        <span
                            v-if="s.upload"
                            class="hidden items-center gap-1 text-muted-foreground sm:inline-flex"
                            ><FileSpreadsheet class="size-3.5" />
                            {{ s.upload.name }} ·
                            {{ s.upload.uploaded_at }}</span
                        >
                        <input
                            ref="input"
                            type="file"
                            class="hidden"
                            :accept="data.upload_rules.accept"
                            @change="onFile"
                        />
                        <Button
                            v-if="canUpload"
                            size="sm"
                            :disabled="tx.previewing.value"
                            @click="pick"
                        >
                            <Loader2
                                v-if="tx.previewing.value"
                                class="size-3.5 animate-spin"
                            />
                            <Upload v-else class="size-3.5" />
                            {{
                                s.has_file
                                    ? 'Actualizar archivo'
                                    : 'Subir archivo'
                            }}
                        </Button>
                    </span>
                </div>

                <!-- Periodo aprobado: diferencia contra la versión -->
                <div
                    v-if="data.approved && data.approved.differences.length"
                    class="rounded-xl border border-warning-border bg-warning-soft p-3 text-sm text-warning"
                >
                    <p class="font-semibold">{{ data.approved.note }}</p>
                    <ul class="mt-1 text-xs">
                        <li v-for="d in data.approved.differences" :key="d.key">
                            {{ d.label }}: aprobado {{ mxn(d.approved) }} →
                            vigente {{ mxn(d.current) }}
                        </li>
                    </ul>
                </div>

                <!-- Sin archivo -->
                <div
                    v-if="!s.has_file"
                    class="flex flex-col items-center gap-2 rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground"
                >
                    <Receipt class="size-8" />
                    <p class="font-semibold text-foreground">
                        Sin archivo de impuestos
                    </p>
                    <p>El ISR queda pendiente (nunca $0.00).</p>
                </div>

                <template v-else>
                    <!-- KPI -->
                    <div class="grid gap-2 sm:grid-cols-3 xl:grid-cols-5">
                        <div
                            v-for="t in tiles"
                            :key="t.key"
                            class="rounded-xl border bg-card p-3"
                            :class="
                                t.main ? 'border-primary/40 bg-primary/5' : ''
                            "
                        >
                            <p
                                class="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase"
                            >
                                {{ t.label }}
                            </p>
                            <p
                                class="mt-0.5 text-lg font-bold tabular-nums"
                                :class="t.pending ? 'text-warning' : ''"
                            >
                                {{ t.value }}
                            </p>
                            <p
                                class="truncate text-xs text-muted-foreground"
                                :title="t.sub"
                            >
                                {{ t.sub }}
                            </p>
                        </div>
                    </div>

                    <!-- Renglones -->
                    <div class="rounded-xl border bg-card">
                        <div
                            class="flex flex-wrap items-center gap-2 border-b p-2 text-xs"
                        >
                            <div class="inline-flex rounded-lg border p-0.5">
                                <button
                                    v-for="v in ['periodo', 'todo'] as const"
                                    :key="v"
                                    type="button"
                                    class="rounded-md px-2.5 py-1 font-medium"
                                    :class="
                                        view === v
                                            ? 'bg-primary/10 text-primary'
                                            : 'text-muted-foreground hover:text-foreground'
                                    "
                                    @click="view = v"
                                >
                                    {{
                                        v === 'periodo'
                                            ? `Este periodo (${s.rows.length})`
                                            : `Todo el archivo (${data.all_totals.count})`
                                    }}
                                </button>
                            </div>
                            <template v-if="canEdit && selected.length">
                                <span class="font-semibold"
                                    >{{ selected.length }} seleccionados</span
                                >
                                <span class="flex items-center gap-1">
                                    <Input
                                        v-model="fiscalMonth"
                                        type="month"
                                        class="h-8 w-36 text-xs"
                                        aria-label="Mes fiscal"
                                    />
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        :disabled="tx.saving.value"
                                        @click="applyFiscal"
                                    >
                                        {{
                                            fiscalMonth
                                                ? 'Fijar mes fiscal'
                                                : 'Marcar desconocido'
                                        }}
                                    </Button>
                                </span>
                                <span
                                    v-if="selectedPending.length"
                                    class="flex items-center gap-1"
                                >
                                    <select
                                        v-model="category"
                                        class="h-8 rounded-md border bg-background px-2 text-xs"
                                        aria-label="Categoría fiscal"
                                    >
                                        <option value="" disabled>
                                            Clasificar
                                            {{ selectedPending.length }} sin
                                            regla…
                                        </option>
                                        <option
                                            v-for="c in data.categories.filter(
                                                (x) =>
                                                    data!.assignable.includes(
                                                        x.key,
                                                    ),
                                            )"
                                            :key="c.key"
                                            :value="c.key"
                                        >
                                            {{ c.label }}
                                        </option>
                                    </select>
                                    <label
                                        v-if="canCatalog"
                                        class="flex items-center gap-1 text-muted-foreground"
                                    >
                                        <input
                                            v-model="remember"
                                            type="checkbox"
                                            class="size-3.5 accent-primary"
                                        />
                                        Recordar
                                    </label>
                                    <Button
                                        size="sm"
                                        :disabled="!category || tx.saving.value"
                                        @click="applyCategory"
                                        >Aplicar</Button
                                    >
                                </span>
                            </template>
                            <span v-else class="ml-auto text-muted-foreground">
                                Total
                                {{
                                    mxn(
                                        view === 'periodo'
                                            ? s.totals.total
                                            : data.all_totals.total,
                                    )
                                }}
                            </span>
                        </div>
                        <div class="max-h-[28rem] overflow-auto">
                            <table class="w-full text-xs">
                                <thead
                                    class="sticky top-0 bg-muted text-left text-muted-foreground"
                                >
                                    <tr>
                                        <th
                                            v-if="canEdit"
                                            class="w-8 px-2 py-1.5"
                                        >
                                            <input
                                                type="checkbox"
                                                class="size-3.5 accent-primary"
                                                :checked="allSelected"
                                                aria-label="Seleccionar todo"
                                                @change="toggleAll"
                                            />
                                        </th>
                                        <th class="px-2 py-1.5 font-medium">
                                            Impuesto
                                        </th>
                                        <th class="px-2 py-1.5 font-medium">
                                            Pago
                                        </th>
                                        <th class="px-2 py-1.5 font-medium">
                                            Mes fiscal
                                        </th>
                                        <th
                                            class="px-2 py-1.5 text-right font-medium"
                                        >
                                            Impuesto
                                        </th>
                                        <th
                                            class="px-2 py-1.5 text-right font-medium"
                                        >
                                            Act. + rec.
                                        </th>
                                        <th
                                            class="px-2 py-1.5 text-right font-medium"
                                        >
                                            Total
                                        </th>
                                        <th class="px-2 py-1.5 font-medium">
                                            Bancos / ERP
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="r in rows"
                                        :key="r.id"
                                        class="border-t hover:bg-hover"
                                    >
                                        <td v-if="canEdit" class="px-2 py-1">
                                            <input
                                                v-model="selected"
                                                type="checkbox"
                                                :value="r.id"
                                                class="size-3.5 accent-primary"
                                                :aria-label="`Seleccionar ${r.concept}`"
                                            />
                                        </td>
                                        <td class="px-2 py-1">
                                            <span
                                                class="block max-w-xs truncate font-medium"
                                                :title="r.concept"
                                                >{{ r.concept }}</span
                                            >
                                            <span
                                                class="rounded px-1 text-[10px] font-semibold"
                                                :class="
                                                    CATEGORY_TONE[r.category]
                                                "
                                                :title="
                                                    r.rule ??
                                                    (r.category_source ===
                                                    'manual'
                                                        ? 'Clasificado a mano'
                                                        : 'Sin regla')
                                                "
                                                >{{ r.category_label }}</span
                                            >
                                        </td>
                                        <td class="px-2 py-1 whitespace-nowrap">
                                            {{ dmy(r.payment_date) }}
                                            <span
                                                v-if="view === 'todo'"
                                                class="block text-[10px] text-muted-foreground"
                                                >{{
                                                    r.er_period?.label ??
                                                    'Sin periodo del ER'
                                                }}</span
                                            >
                                        </td>
                                        <td class="px-2 py-1 whitespace-nowrap">
                                            {{ monthLabel(r.fiscal_period) }}
                                            <span
                                                class="block text-[10px]"
                                                :class="
                                                    r.fiscal_status ===
                                                    'desconocido'
                                                        ? 'text-warning'
                                                        : 'text-muted-foreground'
                                                "
                                                >{{
                                                    FISCAL_LABEL[
                                                        r.fiscal_status
                                                    ]
                                                }}</span
                                            >
                                        </td>
                                        <td
                                            class="px-2 py-1 text-right tabular-nums"
                                        >
                                            {{ mxn(r.principal) }}
                                        </td>
                                        <td
                                            class="px-2 py-1 text-right tabular-nums"
                                        >
                                            {{
                                                mxn(
                                                    Number(r.update) +
                                                        Number(r.surcharge),
                                                )
                                            }}
                                        </td>
                                        <td
                                            class="px-2 py-1 text-right font-semibold tabular-nums"
                                        >
                                            {{ mxn(r.total) }}
                                        </td>
                                        <td
                                            class="px-2 py-1"
                                            :class="
                                                r.evidence_status ===
                                                'doble_reconocimiento'
                                                    ? 'text-warning'
                                                    : 'text-muted-foreground'
                                            "
                                        >
                                            <span
                                                :title="
                                                    r.evidence
                                                        ? `${r.evidence.source} ${r.evidence.date} ${r.evidence.concept ?? ''} · ${r.evidence.treatment_label ?? ''}`
                                                        : ''
                                                "
                                                >{{ r.evidence_label }}</span
                                            >
                                        </td>
                                    </tr>
                                    <tr v-if="!rows.length">
                                        <td
                                            :colspan="canEdit ? 8 : 7"
                                            class="p-6 text-center text-muted-foreground"
                                        >
                                            Sin pagos de impuestos con fecha en
                                            este periodo.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <p class="text-xs text-muted-foreground">
                        {{ s.not_expense_note }}
                    </p>
                </template>

                <!-- Historial de cargas -->
                <Collapsible v-if="data.uploads.length">
                    <CollapsibleTrigger
                        class="flex items-center gap-1.5 text-xs font-semibold text-muted-foreground hover:text-foreground"
                    >
                        <History class="size-3.5" /> Historial de archivos ({{
                            data.uploads.length
                        }})
                    </CollapsibleTrigger>
                    <CollapsibleContent>
                        <ul class="mt-2 space-y-1 text-xs">
                            <li
                                v-for="u in data.uploads"
                                :key="u.id"
                                class="flex flex-wrap gap-x-3 rounded-lg border px-3 py-1.5"
                                :class="
                                    u.status === 'vigente'
                                        ? ''
                                        : 'text-muted-foreground'
                                "
                            >
                                <span class="font-medium">{{ u.name }}</span>
                                <span
                                    >{{
                                        u.status === 'vigente'
                                            ? 'Vigente'
                                            : 'Sustituido'
                                    }}
                                    · {{ u.mode }}</span
                                >
                                <span
                                    >{{ u.rows }} pagos<template
                                        v-if="u.duplicates"
                                    >
                                        ({{ u.duplicates }} ya
                                        cargados)</template
                                    ></span
                                >
                                <span>{{ mxn(u.total_paid) }}</span>
                                <span
                                    >{{ u.uploaded_by ?? '—' }} ·
                                    {{ u.uploaded_at }}</span
                                >
                            </li>
                        </ul>
                    </CollapsibleContent>
                </Collapsible>
            </template>
        </template>

        <TaxPreviewDialog
            :preview="tx.preview.value"
            :confirming="tx.confirming.value"
            @confirm="tx.confirmImport"
            @close="tx.preview.value = null"
        />
    </div>
</template>
