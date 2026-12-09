<script setup lang="ts">
/**
 * CollaboratorCard — un colaborador en el periodo: quién es y dónde trabaja,
 * su EBITDA con margen y el reparto de su ingreso (nómina, OPEX, lo que queda),
 * y su operación en cuatro cifras. Toda la tarjeta abre la ficha completa en
 * una ventana flotante («Ver detalle»).
 */
import { ChevronRight } from 'lucide-vue-next';
import { computed } from 'vue';
import { money, moneyCompact, percent } from '@/lib/format';
import { moraTone, resolveCategory, shortDate } from '@/lib/hardData';
import type { HardDataRow } from '@/types/hardData';
import CategoryBadge from './CategoryBadge.vue';
import CollaboratorAvatar from './CollaboratorAvatar.vue';
import HighlightText from './HighlightText.vue';
import ProfitSplitBar from './ProfitSplitBar.vue';

const props = defineProps<{
    row: HardDataRow;
    tokens: string[];
    rank?: number;
}>();
const emit = defineEmits<{ open: [row: HardDataRow] }>();

const isBaja = computed(
    () => (props.row.status ?? '').toUpperCase() === 'BAJA',
);
const MORA = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;

const category = computed(() =>
    resolveCategory(
        props.row.category,
        props.row.category_label,
        props.row.category_color,
    ),
);

/** «Alta 22 ene 2025 · Antigüedad 1 año 10 meses» (lo que People tenga). */
const tenure = computed(() =>
    [
        props.row.hire_date ? `Alta ${shortDate(props.row.hire_date)}` : null,
        props.row.seniority ? `Antigüedad ${props.row.seniority.label}` : null,
    ]
        .filter(Boolean)
        .join(' · '),
);
const place = computed(() =>
    [props.row.branch ?? 'Sin sucursal', ...props.row.routes].join(', '),
);

const metrics = computed(() => [
    {
        label: 'Colocación',
        value: moneyCompact(props.row.placement),
        title: `${money(props.row.placement)} en ${props.row.operations} créditos`,
        cls: 'text-foreground',
    },
    {
        label: 'Recuperado',
        value: moneyCompact(props.row.recovery),
        title: money(props.row.recovery),
        cls: 'text-foreground',
    },
    {
        label: 'Cartera',
        value: moneyCompact(props.row.portfolio),
        title: money(props.row.portfolio),
        cls: 'text-foreground',
    },
    {
        label: 'Mora',
        value: props.row.mora_pct === null ? '—' : percent(props.row.mora_pct),
        title: `Vencida ${money(props.row.overdue)}`,
        cls: MORA[moraTone(props.row.mora_pct)],
    },
]);
</script>

<template>
    <button
        type="button"
        class="group flex w-full flex-col rounded-xl border border-border bg-card p-4 text-left transition-[border-color,box-shadow,transform] duration-200 ease-out hover:-translate-y-0.5 hover:border-foreground/20 hover:shadow-soft-md focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none active:translate-y-0 active:scale-[0.99] motion-reduce:hover:translate-y-0"
        @click="emit('open', row)"
    >
        <div class="flex items-start gap-3">
            <CollaboratorAvatar
                :name="row.name"
                :photo-url="row.photo_url"
                :muted="isBaja"
                :dot-color="category.color"
                :dot-label="category.label"
            />
            <div class="min-w-0 flex-1">
                <p class="truncate text-sm font-semibold text-foreground">
                    <HighlightText :text="row.name" :tokens="tokens" />
                </p>
                <p
                    v-if="row.position"
                    class="mt-0.5 truncate text-xs text-muted-foreground"
                >
                    <HighlightText :text="row.position" :tokens="tokens" />
                </p>
                <p class="mt-0.5 truncate text-xs text-muted-foreground">
                    <HighlightText :text="place" :tokens="tokens" />
                </p>
                <p
                    v-if="tenure"
                    class="mt-0.5 truncate text-xs font-medium text-foreground/80"
                    :title="tenure"
                >
                    {{ tenure }}
                </p>
            </div>
            <span
                v-if="rank"
                class="shrink-0 rounded-md bg-muted px-1.5 py-0.5 text-[11px] font-medium text-muted-foreground tabular-nums"
                :title="`Lugar ${rank} en el orden actual`"
                >#{{ rank }}</span
            >
        </div>

        <div class="mt-4 flex items-end justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs text-muted-foreground">EBITDA</p>
                <p
                    :class="[
                        'text-2xl leading-tight font-bold tracking-tight tabular-nums',
                        row.ebitda < 0 ? 'text-danger' : 'text-foreground',
                    ]"
                    :title="money(row.ebitda)"
                >
                    {{ moneyCompact(row.ebitda) }}
                </p>
            </div>
            <div class="flex shrink-0 flex-col items-end gap-1">
                <span
                    v-if="isBaja"
                    class="rounded-sm bg-danger-soft px-1.5 py-0.5 text-[11px] font-semibold text-danger"
                    >Baja</span
                >
                <CategoryBadge
                    :category="row.category"
                    :label="row.category_label"
                    :color="row.category_color"
                    :scheme="row.category_scheme"
                    :detail="row.category_detail"
                />
            </div>
        </div>

        <ProfitSplitBar
            class="mt-3"
            :income="row.income_base"
            :payroll="row.payroll"
            :opex="row.opex"
            :total-expenses="row.total_expenses"
            :ebitda="row.ebitda"
        />
        <p class="mt-1.5 text-xs text-muted-foreground tabular-nums">
            <template v-if="row.margin_pct !== null"
                >Margen
                <span
                    :class="[
                        'font-semibold',
                        row.margin_pct < 0 ? 'text-danger' : 'text-foreground',
                    ]"
                    >{{ percent(row.margin_pct) }}</span
                >, nómina {{ moneyCompact(row.payroll) }}</template
            >
            <template v-else>Nómina {{ moneyCompact(row.payroll) }}</template>
        </p>

        <dl class="mt-3 grid grid-cols-2 gap-1.5">
            <div
                v-for="m in metrics"
                :key="m.label"
                class="rounded-lg bg-muted/50 px-2.5 py-2"
                :title="m.title"
            >
                <dt class="text-[11px] text-muted-foreground">
                    {{ m.label }}
                </dt>
                <dd :class="['text-sm font-semibold tabular-nums', m.cls]">
                    {{ m.value }}
                </dd>
            </div>
        </dl>

        <span
            class="mt-3 flex items-center justify-end gap-0.5 text-xs font-medium text-muted-foreground transition-colors group-hover:text-foreground"
        >
            Ver detalle
            <ChevronRight
                class="size-3.5 transition-transform duration-200 group-hover:translate-x-0.5"
            />
        </span>
    </button>
</template>
