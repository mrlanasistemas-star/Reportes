<script setup lang="ts">
/**
 * CollaboratorCard — un colaborador en el periodo: EBITDA y margen arriba, el
 * reparto de su ingreso (nómina, OPEX, lo que queda) y su operación abajo.
 * Toda la tarjeta abre la ficha completa.
 */
import { computed } from 'vue';
import { useInitials } from '@/composables/useInitials';
import { money, moneyCompact, percent } from '@/lib/format';
import { categoryMeta, moraTone } from '@/lib/hardData';
import type { HardDataRow } from '@/types/hardData';
import CategoryBadge from './CategoryBadge.vue';
import HighlightText from './HighlightText.vue';
import ProfitSplitBar from './ProfitSplitBar.vue';

const props = defineProps<{
    row: HardDataRow;
    tokens: string[];
    rank?: number;
}>();
const emit = defineEmits<{ open: [row: HardDataRow] }>();
const { getInitials } = useInitials();

const isBaja = computed(
    () => (props.row.status ?? '').toUpperCase() === 'BAJA',
);
const MORA_TEXT = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;

const place = computed(() =>
    [props.row.branch ?? 'Sin sucursal', ...props.row.routes].join(', '),
);
</script>

<template>
    <button
        type="button"
        class="dd-card group relative flex w-full flex-col rounded-2xl border border-border bg-card text-left transition-[border-color,box-shadow,transform] duration-200 hover:border-foreground/20 hover:shadow-soft-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none active:scale-[0.99]"
        @click="emit('open', row)"
    >
        <div class="flex items-start gap-3 p-4 pb-3">
            <span
                :class="[
                    'relative flex size-10 shrink-0 items-center justify-center rounded-full text-[13px] font-semibold',
                    isBaja
                        ? 'bg-muted text-muted-foreground'
                        : 'bg-primary/10 text-primary',
                ]"
                >{{ getInitials(row.name) }}
                <span
                    :class="[
                        'absolute -right-0.5 -bottom-0.5 size-3 rounded-full ring-2 ring-card',
                        categoryMeta(row.category).dot,
                    ]"
                    aria-hidden="true"
                />
            </span>
            <div class="min-w-0 flex-1">
                <p class="truncate text-[15px] font-semibold text-foreground">
                    <HighlightText :text="row.name" :tokens="tokens" />
                </p>
                <p class="mt-0.5 truncate text-xs text-muted-foreground">
                    <template v-if="row.position"
                        ><HighlightText :text="row.position" :tokens="tokens" />
                        en
                    </template>
                    <HighlightText :text="place" :tokens="tokens" />
                </p>
            </div>
            <span
                v-if="rank"
                class="shrink-0 pt-0.5 text-xs font-medium text-muted-foreground tabular-nums"
                :title="`Lugar ${rank} en el orden actual`"
                >#{{ rank }}</span
            >
        </div>

        <div class="px-4">
            <div class="flex items-end justify-between gap-3">
                <p
                    :class="[
                        'text-2xl font-bold tracking-tight tabular-nums',
                        row.ebitda < 0 ? 'text-danger' : 'text-foreground',
                    ]"
                    :title="`EBITDA ${money(row.ebitda)}`"
                >
                    {{ moneyCompact(row.ebitda) }}
                </p>
                <div class="flex items-center gap-2 pb-1">
                    <span
                        v-if="isBaja"
                        class="rounded-full bg-danger-soft px-2 py-0.5 text-[11px] font-semibold text-danger"
                        >Baja</span
                    >
                    <CategoryBadge :category="row.category" />
                </div>
            </div>
            <p class="text-xs text-muted-foreground">
                EBITDA<template v-if="row.margin_pct !== null">
                    con margen de
                    <span
                        :class="[
                            'font-semibold tabular-nums',
                            row.margin_pct < 0
                                ? 'text-danger'
                                : 'text-foreground',
                        ]"
                        >{{ percent(row.margin_pct) }}</span
                    ></template
                >
            </p>
            <ProfitSplitBar
                class="mt-3"
                :income="row.income_base"
                :payroll="row.payroll"
                :opex="row.opex"
                :total-expenses="row.total_expenses"
                :ebitda="row.ebitda"
            />
        </div>

        <dl
            class="mt-4 grid grid-cols-4 border-t border-border text-xs [&>div+div]:border-l [&>div+div]:border-border"
        >
            <div class="px-2.5 py-2.5" :title="money(row.placement)">
                <dt class="text-muted-foreground">Colocación</dt>
                <dd class="mt-0.5 font-semibold text-foreground tabular-nums">
                    {{ moneyCompact(row.placement) }}
                </dd>
            </div>
            <div class="px-2.5 py-2.5" :title="money(row.recovery)">
                <dt class="truncate text-muted-foreground">Recuperado</dt>
                <dd class="mt-0.5 font-semibold text-foreground tabular-nums">
                    {{ moneyCompact(row.recovery) }}
                </dd>
            </div>
            <div class="px-2.5 py-2.5" :title="money(row.portfolio)">
                <dt class="text-muted-foreground">Cartera</dt>
                <dd class="mt-0.5 font-semibold text-foreground tabular-nums">
                    {{ moneyCompact(row.portfolio) }}
                </dd>
            </div>
            <div class="px-2.5 py-2.5" :title="`Vencida ${money(row.overdue)}`">
                <dt class="text-muted-foreground">Mora</dt>
                <dd
                    :class="[
                        'mt-0.5 font-semibold tabular-nums',
                        MORA_TEXT[moraTone(row.mora_pct)],
                    ]"
                >
                    {{ row.mora_pct === null ? '—' : percent(row.mora_pct) }}
                </dd>
            </div>
        </dl>
    </button>
</template>
