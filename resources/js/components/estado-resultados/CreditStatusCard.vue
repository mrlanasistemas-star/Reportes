<script setup lang="ts">
/**
 * CreditStatusCard — tarjeta visual de un crédito (LEROM, BBVA, futuros) en el periodo.
 *
 * La usa FinancialExpensesPanel. Cabecera con nombre, estado, política de reconocimiento
 * («Pendiente de aprobar» / «Preliminar»), «Simulación» y cobertura; anillo de cuotas PAGADAS
 * (conciliadas en banco) vs. previstas; cuadre «Previsto / Pagado conciliado / Sin pago» con
 * barra y, aparte, aportaciones y cobertura de fondos (indicador, nunca pago); costo
 * financiero programado / pagado / reconocido en EBT / pendiente; próximo pago y saldo según
 * tabla. Debajo, colapsables: pagos del periodo, aportaciones, tabla y carga del archivo.
 *
 * Props:
 * - credit: crédito del periodo.
 * - accept / canUpload / uploading: carga de la tabla (AmortizationUploadCard).
 *
 * Emits:
 * - upload(file, kind), template(), goAdjustments().
 */
import {
    AlertTriangle,
    CalendarClock,
    ChevronDown,
    FileSpreadsheet,
    HandCoins,
    ListChecks,
    Table2,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import type { Component } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import AmortizationScheduleTable from './AmortizationScheduleTable.vue';
import AmortizationUploadCard from './AmortizationUploadCard.vue';
import CreditorPaymentsList from './CreditorPaymentsList.vue';
import { PERIODICITY_LABEL, dmy } from './financialExpenses';
import type { CreditPeriod, DocumentKind } from './financialExpenses';
import FinInfoTip from './FinInfoTip.vue';
import { mxn, num } from './types';

const props = defineProps<{
    credit: CreditPeriod;
    accept: string;
    canUpload: boolean;
    uploading: boolean;
}>();

const emit = defineEmits<{
    upload: [file: File, kind: DocumentKind];
    template: [];
    goAdjustments: [];
}>();

/** Secciones colapsables abiertas. */
const open = ref<Record<string, boolean>>({});

/** Etiqueta y colores del estado derivado del crédito. */
const STATUS: Record<string, { label: string; cls: string }> = {
    vigente: {
        label: 'Vigente',
        cls: 'bg-success-soft text-success border-success-border',
    },
    por_iniciar: {
        label: 'Aún no inicia',
        cls: 'bg-info-soft text-info border-info-border',
    },
    sin_pagos_programados: {
        label: 'Sin pagos programados',
        cls: 'bg-muted text-foreground border-border',
    },
    pago_no_localizado: {
        label: 'Pago no localizado',
        cls: 'bg-danger-soft text-danger border-danger-border',
    },
    pago_incompleto: {
        label: 'Faltan pagos por cubrir',
        cls: 'bg-warning-soft text-warning border-warning-border',
    },
    posible_liquidacion: {
        label: 'Posible liquidación',
        cls: 'bg-info-soft text-info border-info-border',
    },
};

const status = computed(() => props.credit.status ?? null);
const statusMeta = computed(() =>
    status.value ? (STATUS[status.value.status] ?? null) : null,
);
/** Antes del primer pago de la tabla. */
const notStarted = computed(() => status.value?.status === 'por_iniciar');
const isSimulation = computed(
    () =>
        (status.value?.document_kind ?? props.credit.upload?.document_kind) ===
        'simulacion',
);

/** Chip de cobertura (sólo cuando no es completa). */
const coverageChip = computed(() => {
    const c = props.credit.coverage;

    if (!c || c.status === 'completo' || notStarted.value) {
        return null;
    }

    return (
        {
            parcial: {
                label: 'Cobertura parcial',
                cls: 'bg-info-soft text-info',
            },
            fuera_de_calendario: {
                label: 'Fuera de calendario',
                cls: 'bg-muted text-foreground',
            },
            sin_tabla: {
                label: 'Sin tabla',
                cls: 'bg-warning-soft text-warning',
            },
        }[c.status] ?? null
    );
});

/** Cobertura de FONDOS (aportaciones / pagos al acreedor, sin doble conteo): sólo indicador. */
const app = computed(() => props.credit.application ?? null);
/** Liquidación separada (pagado conciliado, costo programado/pagado/reconocido). */
const st = computed(() => props.credit.settlement ?? null);

/** Cuotas del periodo PAGADAS según el banco (y parciales) vs. previstas. */
const ring = computed(() => {
    const c = st.value?.counts;
    const expected = c?.expected ?? app.value?.expected_count ?? 0;
    const done = c?.paid ?? 0;
    const partial = c?.partial ?? 0;
    const r = 26;
    const len = 2 * Math.PI * r;
    const pct = expected ? done / expected : 0;
    const pctPartial = expected ? partial / expected : 0;

    return {
        expected,
        done,
        partial,
        r,
        len,
        dash: len * pct,
        dashPartial: len * pctPartial,
    };
});

/** Cuadre: % pagado (conciliado en banco) de lo previsto y lo que falta. */
const cuadre = computed(() => {
    const a = app.value;

    if (!a || num(a.expected) === 0) {
        return null;
    }

    const paid = num(st.value?.paid_reconciled ?? '0');
    const diff = paid - num(a.expected);

    return {
        paid,
        pct: Math.min(100, (paid / num(a.expected)) * 100),
        short: diff < 0,
        diff: Math.abs(diff),
    };
});

/** Ayuda corta de pagado vs. cobertura de fondos. */
const APPLIED_HELP =
    'Pagado = cargos al acreedor conciliados contra la tabla en el banco.\nLas aportaciones de sucursales sólo dan cobertura de fondos (lo mayor entre lo aportado y lo cargado al acreedor): no marcan una cuota como pagada.';

/** Política de reconocimiento (chip de cabecera). */
const policy = computed(() => props.credit.policy ?? null);
const preliminary = computed(() => !!props.credit.recognized?.preliminary);

/** Costo financiero por componente: programado · pagado · reconocido · pendiente. */
const costRows = computed(() => {
    const d = props.credit.recognized?.detail;

    if (!d) {
        return [];
    }

    const rows = [{ key: 'interest', label: 'Interés', r: d.interest }];

    if (props.credit.credit.commission_concept) {
        rows.push({ key: 'commission', label: 'Comisión', r: d.commission });
    }

    return rows.filter(
        (x) => num(x.r.scheduled) !== 0 || x.key === 'commission',
    );
});

/** Importes reconocidos (la captura manual gana). */
const recognized = computed(
    () =>
        props.credit.recognized ?? {
            interest: props.credit.totals.interest,
            commission: props.credit.totals.commission ?? '0.00',
            total: props.credit.totals.interest,
            commission_informative: null,
        },
);
const hasCommission = computed(
    () =>
        !!props.credit.credit.commission_concept ||
        num(recognized.value.commission) !== 0,
);

/** Diferencia de la captura manual contra la tabla (interés). */
const manualDiff = computed(() => {
    const a = props.credit.adjustment;

    return a?.origin === 'manual' && a.difference && num(a.difference) !== 0
        ? a.difference
        : null;
});

const contributions = computed(() => props.credit.contributions ?? null);

/** Secciones colapsables de detalle. */
const sections = computed(() => {
    const list: Array<{
        key: string;
        label: string;
        icon: Component;
        badge?: string;
    }> = [];

    const cp = props.credit.creditor_payments;

    if (
        cp &&
        !(notStarted.value && !cp.rows.length && !cp.unscheduled.length)
    ) {
        list.push({
            key: 'pagos',
            label: 'Pagos del periodo',
            icon: ListChecks,
            badge: `${ring.value.done}/${ring.value.expected}`,
        });
    }

    if (contributions.value?.count) {
        list.push({
            key: 'aportaciones',
            label: 'Aportaciones',
            icon: HandCoins,
            badge: String(contributions.value.count),
        });
    }

    if (props.credit.has_table) {
        list.push({
            key: 'tabla',
            label: 'Tabla de amortización',
            icon: Table2,
            badge: String(props.credit.rows.length),
        });
    }

    list.push({ key: 'archivo', label: 'Archivo', icon: FileSpreadsheet });

    return list;
});
</script>

<template>
    <article
        class="space-y-3 rounded-xl border bg-card p-4 shadow-soft-xs"
        :aria-label="credit.credit.name"
    >
        <!-- Cabecera -->
        <header class="flex flex-wrap items-center gap-2">
            <h3 class="text-base font-semibold">{{ credit.credit.name }}</h3>
            <span
                v-if="statusMeta"
                class="inline-flex items-center gap-1 rounded-sm border px-2 py-0.5 text-[11px] font-semibold"
                :class="statusMeta.cls"
                :title="status?.reason"
                >{{ statusMeta.label }}</span
            >
            <span
                v-if="preliminary"
                class="rounded-sm border border-warning-border bg-warning-soft px-2 py-0.5 text-[11px] font-semibold text-warning"
                :title="
                    policy?.status === 'aprobada'
                        ? 'Hay cuotas sin pago conciliado'
                        : 'Política de reconocimiento pendiente de aprobar'
                "
                >Preliminar</span
            >
            <span
                v-if="isSimulation"
                class="rounded-sm border border-dashed border-info-border bg-info-soft px-2 py-0.5 text-[11px] font-semibold text-info"
                title="Documento no vinculante del acreedor"
                >Simulación</span
            >
            <FinInfoTip
                v-if="coverageChip && credit.coverage"
                :text="credit.coverage.reason"
                label="Detalle de cobertura"
            >
                <span
                    class="rounded-sm px-2 py-0.5 text-[11px] font-semibold"
                    :class="coverageChip.cls"
                    >{{ coverageChip.label }}</span
                >
            </FinInfoTip>
            <span class="ml-auto text-[11px] text-muted-foreground">{{
                PERIODICITY_LABEL[credit.credit.periodicity] ??
                credit.credit.periodicity
            }}</span>
        </header>

        <!-- Sin tabla -->
        <div
            v-if="!credit.has_table"
            class="flex items-center gap-3 rounded-xl border border-dashed border-warning-border bg-warning-soft p-3 text-xs text-warning"
        >
            <FileSpreadsheet class="size-6 shrink-0" />
            <p class="flex-1">
                Sin tabla de amortización: el interés queda
                <b>sin información</b>.
            </p>
            <Button
                size="sm"
                variant="outline"
                class="h-7"
                @click="open.archivo = true"
                >Subir</Button
            >
        </div>

        <!-- Aún no inicia: primer pago y monto del crédito según la tabla -->
        <div
            v-else-if="notStarted && status"
            class="flex flex-wrap items-center gap-3 rounded-xl border border-info-border bg-info-soft p-3"
        >
            <CalendarClock class="size-7 shrink-0 text-info" />
            <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-info">Aún no inicia</p>
                <p
                    v-if="status.first_payment"
                    class="text-xs text-info tabular-nums"
                >
                    Primer pago <b>{{ dmy(status.first_payment.date) }}</b> ·
                    <b>{{ mxn(status.first_payment.payment) }}</b>
                </p>
            </div>
            <div class="text-right">
                <p
                    class="flex items-center justify-end gap-1 text-[11px] text-muted-foreground"
                >
                    Saldo según tabla
                    <FinInfoTip
                        :text="status.document_balance_note"
                        label="No es saldo bancario"
                    />
                </p>
                <p class="text-base font-semibold tabular-nums">
                    {{
                        status.document_balance
                            ? mxn(status.document_balance)
                            : '—'
                    }}
                </p>
            </div>
        </div>

        <!-- Indicadores -->
        <div v-else class="grid items-center gap-3 sm:grid-cols-[auto_1fr]">
            <div class="flex items-center gap-3">
                <svg
                    viewBox="0 0 64 64"
                    class="size-16 -rotate-90"
                    role="img"
                    :aria-label="`${ring.done} de ${ring.expected} cuotas pagadas`"
                >
                    <circle
                        cx="32"
                        cy="32"
                        :r="ring.r"
                        fill="none"
                        stroke-width="7"
                        class="stroke-muted"
                    />
                    <circle
                        v-if="ring.dash > 0"
                        cx="32"
                        cy="32"
                        :r="ring.r"
                        fill="none"
                        stroke-width="7"
                        stroke-linecap="round"
                        class="stroke-success transition-[stroke-dasharray] duration-700"
                        :stroke-dasharray="`${ring.dash} ${ring.len}`"
                    />
                    <circle
                        v-if="ring.dashPartial > 0"
                        cx="32"
                        cy="32"
                        :r="ring.r"
                        fill="none"
                        stroke-width="7"
                        class="stroke-warning"
                        :stroke-dasharray="`${ring.dashPartial} ${ring.len}`"
                        :stroke-dashoffset="-ring.dash"
                    />
                </svg>
                <div class="text-xs">
                    <p class="text-lg leading-none font-semibold tabular-nums">
                        {{ ring.done
                        }}<span class="text-muted-foreground"
                            >/{{ ring.expected }}</span
                        >
                    </p>
                    <p class="text-muted-foreground">cuotas pagadas</p>
                    <p
                        v-if="ring.partial"
                        class="text-[11px] font-semibold text-warning"
                    >
                        +{{ ring.partial }} parcial
                    </p>
                </div>
            </div>

            <dl
                class="grid grid-cols-2 gap-2 text-xs md:grid-cols-4 xl:grid-cols-2 2xl:grid-cols-4"
            >
                <div class="rounded-xl bg-danger-soft p-2">
                    <dt class="text-[11px] text-muted-foreground">Interés</dt>
                    <dd class="font-semibold text-danger tabular-nums">
                        {{ mxn(recognized.interest) }}
                    </dd>
                </div>
                <div v-if="hasCommission" class="rounded-xl bg-danger-soft p-2">
                    <dt
                        class="flex items-center gap-1 text-[11px] text-muted-foreground"
                    >
                        Comisión financiera
                        <FinInfoTip
                            :text="`Costo financiero del préstamo (no es interés); su IVA va separado.\nPolítica: ${policy?.commission_label ?? '—'} · ${policy?.status_label ?? ''}.`"
                            label="Política de la comisión"
                        />
                    </dt>
                    <dd class="font-semibold text-danger tabular-nums">
                        {{ mxn(recognized.commission) }}
                    </dd>
                </div>
                <div class="rounded-xl bg-muted/40 p-2">
                    <dt
                        class="flex items-center gap-1 text-[11px] text-muted-foreground"
                    >
                        <CalendarClock class="size-3" /> Próximo pago
                    </dt>
                    <dd class="font-semibold tabular-nums">
                        <template v-if="status?.next_payment">
                            {{ dmy(status.next_payment.date) }}
                            <span
                                class="block text-[11px] font-normal text-muted-foreground"
                            >
                                {{ mxn(status.next_payment.payment) }} ·
                                {{ status.remaining_payments }} restantes
                            </span>
                        </template>
                        <template v-else>—</template>
                    </dd>
                </div>
                <div class="rounded-xl bg-muted/40 p-2">
                    <dt
                        class="flex items-center gap-1 text-[11px] text-muted-foreground"
                    >
                        Saldo según tabla
                        <FinInfoTip
                            :text="
                                status?.document_balance_note ??
                                'Saldo según la tabla del acreedor: no es saldo bancario.'
                            "
                            label="No es saldo bancario"
                        />
                    </dt>
                    <dd class="font-semibold tabular-nums">
                        {{
                            status?.document_balance
                                ? mxn(status.document_balance)
                                : '—'
                        }}
                    </dd>
                </div>
            </dl>
        </div>

        <!-- Cuadre: debía pagar vs. aplicado -->
        <section
            v-if="app && cuadre"
            aria-label="Cuadre de pagos del periodo"
            class="space-y-2 rounded-xl border p-3"
        >
            <div class="grid grid-cols-3 gap-2">
                <div>
                    <p class="text-xs text-muted-foreground">Previsto</p>
                    <p class="text-base font-semibold tabular-nums sm:text-lg">
                        {{ mxn(app.expected) }}
                    </p>
                </div>
                <div>
                    <p
                        class="flex items-center gap-1 text-xs text-muted-foreground"
                    >
                        Pagado
                        <FinInfoTip
                            :text="APPLIED_HELP"
                            label="Pagado vs. cobertura de fondos"
                        />
                    </p>
                    <p
                        class="text-base font-semibold text-success tabular-nums sm:text-lg"
                    >
                        {{ mxn(cuadre.paid) }}
                    </p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ cuadre.short ? 'Sin pago' : 'Excedente' }}
                    </p>
                    <p
                        class="text-base font-semibold tabular-nums sm:text-lg"
                        :class="cuadre.short ? 'text-danger' : 'text-success'"
                    >
                        {{ mxn(cuadre.diff) }}
                    </p>
                </div>
            </div>
            <div
                class="h-2.5 w-full overflow-hidden rounded-full bg-danger-soft"
                role="img"
                :aria-label="`Pagado ${cuadre.pct.toFixed(0)}% de lo previsto`"
            >
                <span
                    class="block h-full rounded-full bg-success transition-[width] duration-700"
                    :style="{ width: `${cuadre.pct}%` }"
                />
            </div>
            <p
                class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-muted-foreground tabular-nums"
            >
                <span class="inline-flex items-center gap-1"
                    ><HandCoins class="size-3.5 text-info" />Aportaciones
                    <b>{{ mxn(app.contributed) }}</b></span
                >
                <span
                    >Fondos <b>{{ mxn(app.applied) }}</b></span
                >
                <span
                    >Observado al acreedor
                    <b>{{ mxn(app.paid_to_creditor) }}</b></span
                >
                <span class="ml-auto font-semibold"
                    >{{ cuadre.pct.toFixed(0) }}% pagado</span
                >
            </p>
        </section>

        <!-- Costo financiero: programado · pagado · reconocido en EBT · pendiente -->
        <table
            v-if="costRows.length && !notStarted"
            class="w-full text-xs tabular-nums"
            aria-label="Costo financiero del periodo"
        >
            <thead>
                <tr class="text-[11px] text-muted-foreground">
                    <th class="py-1 text-left font-medium">
                        <span class="inline-flex items-center gap-1"
                            >Costo
                            <FinInfoTip
                                :text="`Interés: ${policy?.interest_label ?? '—'} · Comisión: ${policy?.commission_label ?? '—'}\n${policy?.status_label ?? ''}. Sólo lo reconocido afecta el EBT.`"
                                label="Política de reconocimiento"
                        /></span>
                    </th>
                    <th class="py-1 text-right font-medium">Programado</th>
                    <th class="py-1 text-right font-medium">Pagado</th>
                    <th class="py-1 text-right font-medium">En EBT</th>
                    <th class="py-1 text-right font-medium">Pendiente</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="c in costRows" :key="c.key" class="border-t">
                    <td class="py-1">
                        {{ c.label }}
                        <span
                            v-if="!c.r.in_result"
                            class="text-[10px] text-muted-foreground"
                            >(informativa)</span
                        >
                    </td>
                    <td class="py-1 text-right">{{ mxn(c.r.scheduled) }}</td>
                    <td class="py-1 text-right">
                        {{ c.r.paid === null ? '—' : mxn(c.r.paid) }}
                    </td>
                    <td class="py-1 text-right font-semibold text-danger">
                        {{
                            mxn(
                                c.key === 'interest'
                                    ? (credit.recognized?.interest ?? '0')
                                    : (credit.recognized?.commission ?? '0'),
                            )
                        }}
                    </td>
                    <td
                        class="py-1 text-right"
                        :class="num(c.r.pending) > 0 ? 'text-warning' : ''"
                    >
                        {{ mxn(c.r.pending) }}
                    </td>
                </tr>
            </tbody>
        </table>

        <!-- Avisos breves -->
        <p
            v-if="manualDiff"
            class="flex items-center gap-1.5 text-[11px] font-medium text-warning"
        >
            <AlertTriangle class="size-3.5 shrink-0" />
            Captura manual en Ajustes: difiere {{ mxn(manualDiff) }} de la
            tabla.
            <button
                type="button"
                class="font-semibold underline"
                @click="emit('goAdjustments')"
            >
                Ver
            </button>
        </p>
        <p
            v-if="credit.frozen?.outdated"
            class="flex items-center gap-1.5 rounded-xl border border-warning-border bg-warning-soft p-2 text-[11px] font-medium text-warning"
        >
            <AlertTriangle class="size-3.5 shrink-0" />
            Versión {{ credit.frozen.version }} aprobada:
            {{
                credit.frozen.amount === null ? '—' : mxn(credit.frozen.amount)
            }}
            · con la tabla vigente:
            {{
                credit.frozen.live_amount === null
                    ? '—'
                    : mxn(credit.frozen.live_amount)
            }}
            <FinInfoTip
                text="Abre una nueva versión del periodo para aplicar la tabla vigente."
            />
        </p>

        <!-- Aportaciones por sucursal (chips) -->
        <div
            v-if="contributions?.by_branch.length"
            class="flex flex-wrap items-center gap-1.5"
        >
            <HandCoins class="size-3.5 text-info" />
            <span
                v-for="b in contributions.by_branch"
                :key="b.branch"
                class="rounded-sm bg-info-soft px-2 py-0.5 text-[11px] text-info tabular-nums"
                >{{ b.branch }} · {{ mxn(b.amount) }}</span
            >
            <span
                v-if="num(contributions.pending) !== 0"
                class="rounded-sm bg-warning-soft px-2 py-0.5 text-[11px] text-warning tabular-nums"
                >Pendiente · {{ mxn(contributions.pending) }}</span
            >
        </div>

        <!-- Detalle colapsable -->
        <div class="divide-y rounded-xl border">
            <Collapsible
                v-for="s in sections"
                :key="s.key"
                :open="!!open[s.key]"
                @update:open="(v: boolean) => (open[s.key] = v)"
            >
                <CollapsibleTrigger
                    class="group flex w-full items-center gap-2 px-3 py-2 text-xs font-semibold hover:bg-muted/40"
                >
                    <component
                        :is="s.icon"
                        class="size-3.5 text-muted-foreground"
                    />
                    {{ s.label }}
                    <span
                        v-if="s.badge"
                        class="rounded-sm bg-muted px-1.5 text-[10px] tabular-nums"
                        >{{ s.badge }}</span
                    >
                    <ChevronDown
                        class="ml-auto size-3.5 transition-transform group-data-[state=open]:rotate-180"
                    />
                </CollapsibleTrigger>
                <CollapsibleContent class="px-3 pb-3">
                    <CreditorPaymentsList
                        v-if="s.key === 'pagos' && credit.creditor_payments"
                        :payments="credit.creditor_payments"
                        :basis="app?.basis"
                    />
                    <ul
                        v-else-if="s.key === 'aportaciones' && contributions"
                        class="space-y-1 text-[11px]"
                    >
                        <li
                            v-for="c in contributions.items"
                            :key="c.fingerprint"
                            class="flex items-center gap-2 rounded-lg bg-muted/40 px-2 py-1"
                        >
                            <span
                                class="size-2 shrink-0 rounded-full"
                                :class="
                                    c.status === 'identificada'
                                        ? 'bg-success'
                                        : 'bg-warning'
                                "
                                :title="
                                    c.status === 'identificada'
                                        ? 'Identificada'
                                        : (c.reason ?? 'Pendiente')
                                "
                            />
                            <span class="tabular-nums">{{ dmy(c.date) }}</span>
                            <span class="min-w-0 flex-1 truncate">{{
                                c.branch ?? 'Sin sucursal'
                            }}</span>
                            <span class="font-semibold tabular-nums">{{
                                mxn(c.amount)
                            }}</span>
                        </li>
                    </ul>
                    <AmortizationScheduleTable
                        v-else-if="s.key === 'tabla'"
                        :credit="credit"
                    />
                    <AmortizationUploadCard
                        v-else-if="s.key === 'archivo'"
                        :credit="credit"
                        :accept="accept"
                        :can-upload="canUpload"
                        :uploading="uploading"
                        @upload="(f, k) => emit('upload', f, k)"
                        @template="emit('template')"
                    />
                </CollapsibleContent>
            </Collapsible>
        </div>
    </article>
</template>
