<script setup lang="ts">
/**
 * CollaboratorSheet — ficha completa de un colaborador en el periodo, en una
 * ventana flotante centrada (no lateral), con ‹ › para recorrer la lista sin
 * cerrarla (también con las flechas del teclado). Contiene: KPIs,
 * EBITDA (ingreso base − gastos), recuperación por componente, cartera por
 * antigüedad, colocación por producto, nómina por concepto, OPEX atribuible y
 * evolución contra otros periodos. Todo sale de la fila ya cargada (sin
 * llamadas extra), salvo la evolución.
 */
import {
    BriefcaseBusiness,
    Building2,
    ChevronLeft,
    ChevronRight,
    IdCard,
    MapPin,
    UserCheck,
} from 'lucide-vue-next';
import { computed } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { moneyCompact, money, num, percent } from '@/lib/format';
import {
    BUCKET_COLORS,
    BUCKET_LABELS,
    PAYROLL_LABELS,
    RECOVERY_LABELS,
    moraTone,
} from '@/lib/hardData';
import type { HardDataPeriod, HardDataRow } from '@/types/hardData';
import AnimatedValue from './AnimatedValue.vue';
import BreakdownList from './BreakdownList.vue';
import CategoryBadge from './CategoryBadge.vue';
import CollaboratorAvatar from './CollaboratorAvatar.vue';
import CollaboratorProfile from './CollaboratorProfile.vue';
import HistoryTrend from './HistoryTrend.vue';
import ProfitSplitBar from './ProfitSplitBar.vue';

const props = defineProps<{
    row: HardDataRow | null;
    period: HardDataPeriod | null;
    /** Posición en la lista visible (para «3 de 79») y si hay anterior/siguiente. */
    position?: number;
    total?: number;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ step: [dir: -1 | 1] }>();

const hasPrev = computed(() => (props.position ?? 0) > 1);
const hasNext = computed(
    () => !!props.total && (props.position ?? 0) < props.total,
);

/** ← → recorren la lista con la ventana abierta (no al escribir). */
function onKey(e: KeyboardEvent): void {
    if ((e.target as HTMLElement | null)?.closest('input, textarea, select')) {
        return;
    }

    if (e.key === 'ArrowLeft' && hasPrev.value) {
        e.preventDefault();
        emit('step', -1);
    } else if (e.key === 'ArrowRight' && hasNext.value) {
        e.preventDefault();
        emit('step', 1);
    }
}

const r = computed(() => props.row);

/** Gestor con nómina y sin ningún ingreso: probable nombre distinto en Lendus. */
const looksSplit = computed(() => {
    const row = r.value;

    return (
        !!row &&
        /GESTOR/i.test(row.position ?? '') &&
        row.payroll > 0 &&
        row.income_base <= 0 &&
        row.recovery <= 0 &&
        row.placement <= 0 &&
        row.portfolio <= 0
    );
});
/** Por qué está en su categoría: «Esquema General · EBITDA ≥ $100,000». */
const categoryReason = computed(() =>
    [
        r.value?.category_scheme ? `Esquema ${r.value.category_scheme}` : null,
        r.value?.category_detail,
    ]
        .filter(Boolean)
        .join(' · '),
);
const TONE_TEXT = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;

const kpis = computed(() => {
    const x = r.value;

    if (!x) {
        return [];
    }

    return [
        {
            label: 'Colocación',
            value: moneyCompact(x.placement),
            full: money(x.placement),
            hint: `${num(x.operations)} operaciones`,
        },
        {
            label: 'Recuperación',
            value: moneyCompact(x.recovery),
            full: money(x.recovery),
            hint: 'Cobranza del periodo',
        },
        {
            label: 'Cartera',
            value: moneyCompact(x.portfolio),
            full: money(x.portfolio),
            hint: `Al corriente ${moneyCompact(x.current)}`,
        },
        {
            label: 'Mora',
            value: percent(x.mora_pct),
            full: `Vencida ${money(x.overdue)}`,
            hint: `Vencida ${moneyCompact(x.overdue)}`,
            tone: moraTone(x.mora_pct),
        },
        {
            label: 'Nómina',
            value: moneyCompact(x.payroll),
            full: money(x.payroll),
            hint: `Comisiones ${moneyCompact(x.commissions)}`,
        },
        {
            label: 'OPEX',
            value: moneyCompact(x.opex),
            full: money(x.opex),
            hint: `${x.opex_items.length} concepto(s)`,
        },
    ];
});

const recovery = computed(() =>
    Object.entries(r.value?.recovery_components ?? {}).map(([k, v]) => ({
        label: RECOVERY_LABELS[k] ?? k,
        value: Number(v),
    })),
);

const buckets = computed(() => {
    const entries = Object.entries(r.value?.buckets ?? {});
    const total = entries.reduce((a, [, b]) => a + Number(b.amount ?? 0), 0);

    return {
        total,
        items: entries.map(([k, b]) => ({
            key: k,
            label: BUCKET_LABELS[k] ?? k,
            contracts: b.contracts,
            amount: Number(b.amount ?? 0),
            pct: total > 0 ? (Number(b.amount ?? 0) / total) * 100 : 0,
            color: BUCKET_COLORS[k] ?? 'bg-muted-foreground',
        })),
    };
});

const products = computed(() =>
    [...(r.value?.placement_by_product ?? [])]
        .sort((a, b) => b.amount - a.amount)
        .map((p) => ({
            label: (p.product ?? 'Sin producto').toUpperCase(),
            value: p.amount,
            hint: `${num(p.operations)} ops`,
        })),
);

const payroll = computed(() =>
    Object.entries(r.value?.payroll_concepts ?? {}).map(([k, v]) => ({
        label: PAYROLL_LABELS[k] ?? k,
        value: Number(v),
    })),
);

const opex = computed(() =>
    (r.value?.opex_items ?? []).map((i) => ({
        label: i.concept,
        value: i.amount,
        hint: i.type === 'nomina_empleado' ? 'Nómina del empleado' : i.category,
        color: i.type === 'nomina_empleado' ? 'bg-info/70' : 'bg-warning/70',
    })),
);

/** Gastos que se restan al ingreso base (mismos colores que la barra). */
const expenseLines = computed(() => {
    const x = r.value;

    if (!x) {
        return [];
    }

    const other = x.total_expenses - x.payroll - x.opex;

    return [
        { label: 'Nómina', value: x.payroll, dot: 'bg-slate-400' },
        { label: 'OPEX', value: x.opex, dot: 'bg-amber-400' },
        ...(other > 0.5
            ? [{ label: 'Otros gastos', value: other, dot: 'bg-slate-300' }]
            : []),
    ];
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="flex max-h-[min(92dvh,56rem)] w-full flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl"
            @keydown="onKey"
        >
            <template v-if="r">
                <DialogHeader
                    class="shrink-0 border-b border-border bg-card px-5 pt-5 pb-4 text-left sm:px-6"
                >
                    <div class="flex items-start gap-3 pr-6">
                        <CollaboratorAvatar
                            :key="r.id"
                            :name="r.name"
                            :photo-url="r.photo_url"
                            size="lg"
                            :muted="(r.status ?? '').toUpperCase() === 'BAJA'"
                        />
                        <div class="min-w-0 flex-1">
                            <Transition
                                mode="out-in"
                                enter-active-class="transition duration-200 ease-out"
                                enter-from-class="opacity-0 translate-y-1"
                                leave-active-class="transition duration-100 ease-in"
                                leave-to-class="opacity-0"
                            >
                                <DialogTitle
                                    :key="r.id"
                                    class="text-lg leading-tight font-semibold"
                                    >{{ r.name }}</DialogTitle
                                >
                            </Transition>
                            <DialogDescription
                                class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs"
                            >
                                <span
                                    v-if="r.position"
                                    class="inline-flex items-center gap-1 font-bold text-info"
                                    ><BriefcaseBusiness class="size-3.5" />
                                    {{ r.position }}</span
                                >
                                <span class="inline-flex items-center gap-1"
                                    ><Building2 class="size-3.5" />
                                    {{ r.branch ?? 'Sin sucursal' }}</span
                                >
                                <span
                                    v-if="
                                        r.people &&
                                        r.reportes_branch &&
                                        r.reportes_branch !== r.branch
                                    "
                                    class="text-muted-foreground"
                                    :title="`Reportería lo tenía en ${r.reportes_branch}; People dice ${r.branch}`"
                                    >(Reportería: {{ r.reportes_branch }})</span
                                >
                                <span
                                    v-if="r.people"
                                    :class="[
                                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-bold',
                                        r.people.is_baja
                                            ? 'bg-danger-soft text-danger'
                                            : 'bg-success-soft text-success',
                                    ]"
                                    :title="
                                        r.people.via === 'clave'
                                            ? 'Empatado con People por clave de empleado'
                                            : 'Empatado con People por nombre'
                                    "
                                    ><UserCheck class="size-3" />
                                    {{
                                        r.people.is_baja
                                            ? `Baja en People${r.people.baja_date ? ` el ${r.people.baja_date}` : ''}`
                                            : 'Activo en People'
                                    }}</span
                                >
                                <span
                                    v-if="r.routes.length"
                                    class="inline-flex items-center gap-1"
                                    ><MapPin class="size-3.5" />
                                    {{ r.routes.join(', ') }}</span
                                >
                                <span
                                    v-if="r.code || r.promoter_code"
                                    class="inline-flex items-center gap-1"
                                    ><IdCard class="size-3.5" />
                                    {{
                                        [r.code, r.promoter_code]
                                            .filter(Boolean)
                                            .join(', ')
                                    }}</span
                                >
                            </DialogDescription>
                            <div
                                class="mt-2 flex flex-wrap items-center gap-1.5"
                            >
                                <CategoryBadge
                                    :category="r.category"
                                    :label="r.category_label"
                                    :color="r.category_color"
                                    :scheme="r.category_scheme"
                                    :detail="r.category_detail"
                                    size="md"
                                />
                                <span
                                    :class="[
                                        'rounded-full px-2.5 py-1 text-xs font-semibold',
                                        (r.status ?? '').toUpperCase() ===
                                        'BAJA'
                                            ? 'bg-danger-soft text-danger'
                                            : 'bg-success-soft text-success',
                                    ]"
                                    >{{
                                        r.roster_label ??
                                        r.status ??
                                        'Sin estado'
                                    }}</span
                                >
                                <span
                                    v-if="period"
                                    class="rounded-full bg-muted px-2.5 py-1 text-xs font-semibold text-muted-foreground"
                                    >{{ period.name }}</span
                                >
                            </div>
                            <p
                                v-if="categoryReason"
                                class="mt-1.5 text-xs leading-relaxed text-muted-foreground"
                            >
                                {{ categoryReason }}
                            </p>
                            <div
                                class="mt-3 flex flex-wrap items-center justify-between gap-2"
                            >
                                <slot name="actions" />
                                <div
                                    v-if="total && total > 1"
                                    class="flex items-center gap-1 text-xs text-muted-foreground tabular-nums"
                                >
                                    <button
                                        type="button"
                                        :disabled="!hasPrev"
                                        aria-label="Colaborador anterior"
                                        title="Anterior (←)"
                                        class="flex size-8 items-center justify-center rounded-md border border-border transition-[background-color,transform] duration-150 hover:bg-muted active:scale-95 disabled:pointer-events-none disabled:opacity-35"
                                        @click="emit('step', -1)"
                                    >
                                        <ChevronLeft class="size-4" />
                                    </button>
                                    <span class="min-w-14 text-center"
                                        >{{ position }} de {{ total }}</span
                                    >
                                    <button
                                        type="button"
                                        :disabled="!hasNext"
                                        aria-label="Colaborador siguiente"
                                        title="Siguiente (→)"
                                        class="flex size-8 items-center justify-center rounded-md border border-border transition-[background-color,transform] duration-150 hover:bg-muted active:scale-95 disabled:pointer-events-none disabled:opacity-35"
                                        @click="emit('step', 1)"
                                    >
                                        <ChevronRight class="size-4" />
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </DialogHeader>

                <div
                    class="min-h-0 flex-1 space-y-6 overflow-y-auto p-5 sm:p-6"
                >
                    <CollaboratorProfile :row="r" />

                    <!-- Gestor con nómina y sin ingresos: casi siempre su cobranza
                         llega de Lendus con otro nombre (p. ej. MEZAS / MEZAZ). -->
                    <div
                        v-if="looksSplit"
                        class="app-banner app-banner-warning flex-col sm:flex-row sm:items-center"
                        role="note"
                    >
                        <p class="min-w-0 flex-1 text-sm">
                            Tiene nómina pero <strong>ningún ingreso</strong> en
                            el periodo. Si su cobranza llega de Lendus con el
                            nombre escrito distinto, únelo en Colaboradores →
                            Identidades y sus cifras aparecerán aquí.
                        </p>
                        <a
                            :href="`/asignaciones-empleado-sucursal?tab=identidades&period_id=${period?.id ?? ''}`"
                            class="app-btn app-btn-secondary shrink-0 text-sm"
                            >Revisar identidades</a
                        >
                    </div>

                    <!-- EBITDA -->
                    <section class="rounded-xl border border-border p-4">
                        <div class="flex items-end justify-between gap-3">
                            <div>
                                <p class="text-xs text-muted-foreground">
                                    EBITDA del colaborador
                                </p>
                                <p
                                    :class="[
                                        'text-3xl font-bold tracking-tight tabular-nums',
                                        r.ebitda < 0
                                            ? 'text-danger'
                                            : 'text-foreground',
                                    ]"
                                >
                                    <AnimatedValue
                                        :value="r.ebitda"
                                        :format="money"
                                    />
                                </p>
                            </div>
                            <div class="text-right">
                                <p class="text-xs text-muted-foreground">
                                    Margen
                                </p>
                                <p
                                    class="text-xl font-semibold text-foreground tabular-nums"
                                >
                                    {{
                                        r.margin_pct === null
                                            ? '—'
                                            : percent(r.margin_pct)
                                    }}
                                </p>
                            </div>
                        </div>
                        <ProfitSplitBar
                            :key="r.id"
                            class="mt-4"
                            size="lg"
                            :income="r.income_base"
                            :payroll="r.payroll"
                            :opex="r.opex"
                            :total-expenses="r.total_expenses"
                            :ebitda="r.ebitda"
                        />
                        <dl class="mt-4 space-y-1.5 text-sm">
                            <div class="flex justify-between">
                                <dt class="text-muted-foreground">
                                    Ingreso base
                                </dt>
                                <dd class="font-semibold tabular-nums">
                                    {{ money(r.income_base) }}
                                </dd>
                            </div>
                            <div
                                v-for="line in expenseLines"
                                :key="line.label"
                                class="flex justify-between"
                            >
                                <dt
                                    class="flex items-center gap-2 text-muted-foreground"
                                >
                                    <span
                                        :class="['size-2 rounded-sm', line.dot]"
                                        aria-hidden="true"
                                    />{{ line.label }}
                                </dt>
                                <dd class="tabular-nums">
                                    − {{ money(line.value) }}
                                </dd>
                            </div>
                            <div
                                class="flex justify-between border-t border-border pt-1.5 font-semibold"
                            >
                                <dt>EBITDA</dt>
                                <dd
                                    :class="[
                                        'tabular-nums',
                                        r.ebitda < 0 ? 'text-danger' : '',
                                    ]"
                                >
                                    {{ money(r.ebitda) }}
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <!-- KPIs -->
                    <section class="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                        <div
                            v-for="k in kpis"
                            :key="k.label"
                            class="rounded-xl border border-border bg-card p-3"
                            :title="k.full"
                        >
                            <p class="text-[11px] text-muted-foreground">
                                {{ k.label }}
                            </p>
                            <p
                                :class="[
                                    'text-base font-semibold tabular-nums',
                                    k.tone
                                        ? TONE_TEXT[k.tone]
                                        : 'text-foreground',
                                ]"
                            >
                                {{ k.value }}
                            </p>
                            <p
                                class="truncate text-[11px] text-muted-foreground"
                            >
                                {{ k.hint }}
                            </p>
                        </div>
                    </section>

                    <!-- Evolución -->
                    <section v-if="period">
                        <h3 class="mb-2 text-sm font-semibold text-foreground">
                            Evolución
                        </h3>
                        <HistoryTrend
                            :employee-id="r.id"
                            :period-id="period.id"
                            :period-type="period.type"
                        />
                    </section>

                    <!-- Cartera por antigüedad -->
                    <section>
                        <h3 class="mb-2 text-sm font-semibold text-foreground">
                            Cartera por antigüedad
                        </h3>
                        <template v-if="buckets.total > 0">
                            <div
                                class="flex h-3 overflow-hidden rounded-full bg-muted"
                            >
                                <div
                                    v-for="b in buckets.items"
                                    :key="b.key"
                                    :class="['h-full', b.color]"
                                    :style="{ width: `${b.pct}%` }"
                                    :title="`${b.label}: ${money(b.amount)}`"
                                />
                            </div>
                            <ul
                                class="mt-3 grid grid-cols-1 gap-1.5 sm:grid-cols-2"
                            >
                                <li
                                    v-for="b in buckets.items"
                                    :key="b.key"
                                    class="flex items-center justify-between gap-2 rounded-lg px-2 py-1 text-xs hover:bg-muted/50"
                                >
                                    <span class="flex items-center gap-2"
                                        ><span
                                            :class="[
                                                'size-2.5 rounded-sm',
                                                b.color,
                                            ]"
                                        />{{ b.label }}
                                        <span class="text-muted-foreground"
                                            >·
                                            {{ num(b.contracts) }} ctos.</span
                                        ></span
                                    >
                                    <span class="font-semibold tabular-nums">{{
                                        money(b.amount)
                                    }}</span>
                                </li>
                            </ul>
                        </template>
                        <p
                            v-else
                            class="rounded-xl border border-dashed border-border px-3 py-4 text-center text-xs text-muted-foreground"
                        >
                            Sin cartera en el periodo.
                        </p>
                    </section>

                    <section>
                        <h3 class="mb-2 text-sm font-semibold text-foreground">
                            Recuperación por componente
                        </h3>
                        <BreakdownList
                            :items="recovery"
                            bar-class="bg-success/70"
                            empty="Sin recuperación en el periodo."
                        />
                    </section>

                    <section>
                        <h3 class="mb-2 text-sm font-semibold text-foreground">
                            Colocación por producto
                        </h3>
                        <BreakdownList
                            :items="products"
                            bar-class="bg-info/70"
                            empty="Sin colocación en el periodo."
                        />
                    </section>

                    <section>
                        <h3 class="mb-2 text-sm font-semibold text-foreground">
                            Nómina por concepto
                        </h3>
                        <BreakdownList
                            :items="payroll"
                            empty="Sin percepciones NOI en el periodo."
                        />
                        <p
                            v-if="r.deductions"
                            class="mt-2 text-xs text-muted-foreground"
                        >
                            Percepciones NOI {{ money(r.perceptions) }} ·
                            deducciones {{ money(r.deductions) }}
                        </p>
                    </section>

                    <section>
                        <h3 class="mb-2 text-sm font-semibold text-foreground">
                            OPEX por concepto (su parte del gasto de la sucursal)
                        </h3>
                        <BreakdownList
                            :items="opex"
                            empty="Sin gastos atribuidos en el periodo."
                        />
                    </section>

                    <p
                        class="rounded-xl bg-muted/60 px-3 py-2.5 text-[11px] leading-relaxed text-muted-foreground"
                    >
                        Cifras oficiales de la radiografía vigente del periodo
                        (mismas fuentes que el Excel de colaboradores). No
                        incluyen ajustes manuales temporales del reporte.
                    </p>
                </div>
            </template>
        </DialogContent>
    </Dialog>
</template>
