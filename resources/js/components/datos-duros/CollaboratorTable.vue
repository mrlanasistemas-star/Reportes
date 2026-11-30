<script setup lang="ts">
/**
 * CollaboratorTable — lista principal: una fila por colaborador con EBITDA,
 * margen y el reparto de su ingreso, más la operación. Encabezados ordenables;
 * clic (o Enter) en la fila abre la ficha. En la vista de una sucursal se
 * oculta la columna de sucursal y se muestra la ruta.
 */
import { ArrowDown, ArrowUp } from 'lucide-vue-next';
import { useInitials } from '@/composables/useInitials';
import { money, moneyCompact, percent } from '@/lib/format';
import { categoryMeta, moraTone } from '@/lib/hardData';
import type { HardDataRow, HardDataSortKey } from '@/types/hardData';
import HighlightText from './HighlightText.vue';
import ProfitSplitBar from './ProfitSplitBar.vue';

const props = defineProps<{
    rows: HardDataRow[];
    tokens: string[];
    sortKey: HardDataSortKey;
    sortDir: 'asc' | 'desc';
    showBranch?: boolean;
}>();
const emit = defineEmits<{
    open: [row: HardDataRow];
    sort: [key: HardDataSortKey];
}>();
const { getInitials } = useInitials();

const NUMERIC: { key: HardDataSortKey; label: string }[] = [
    { key: 'placement', label: 'Colocación' },
    { key: 'recovery', label: 'Recuperación' },
    { key: 'portfolio', label: 'Cartera' },
    { key: 'mora_pct', label: 'Mora' },
    { key: 'payroll', label: 'Nómina' },
];
const MORA = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;

const isBaja = (r: HardDataRow) => (r.status ?? '').toUpperCase() === 'BAJA';
const place = (r: HardDataRow) =>
    (props.showBranch
        ? [r.branch ?? 'Sin sucursal', ...r.routes]
        : r.routes
    ).join(', ');
const ariaSort = (key: HardDataSortKey) =>
    key === props.sortKey
        ? props.sortDir === 'asc'
            ? 'ascending'
            : 'descending'
        : undefined;
const cell = (r: HardDataRow, key: HardDataSortKey) =>
    key === 'mora_pct'
        ? r.mora_pct === null
            ? '—'
            : percent(r.mora_pct)
        : moneyCompact(Number(r[key] ?? 0));
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-border bg-card">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[980px] text-sm">
                <thead>
                    <tr
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <th
                            scope="col"
                            class="w-12 py-2.5 pl-4 text-left font-medium"
                        >
                            #
                        </th>
                        <th
                            scope="col"
                            class="py-2.5 pr-4 text-left font-medium"
                            :aria-sort="ariaSort('name')"
                        >
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 hover:text-foreground"
                                @click="emit('sort', 'name')"
                            >
                                Colaborador
                                <component
                                    :is="
                                        sortDir === 'asc' ? ArrowUp : ArrowDown
                                    "
                                    v-if="sortKey === 'name'"
                                    class="size-3"
                                />
                            </button>
                        </th>
                        <th
                            scope="col"
                            class="w-[22%] py-2.5 pr-4 text-left font-medium"
                            :aria-sort="ariaSort('ebitda')"
                        >
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 hover:text-foreground"
                                @click="emit('sort', 'ebitda')"
                            >
                                EBITDA y reparto del ingreso
                                <component
                                    :is="
                                        sortDir === 'asc' ? ArrowUp : ArrowDown
                                    "
                                    v-if="sortKey === 'ebitda'"
                                    class="size-3"
                                />
                            </button>
                        </th>
                        <th
                            v-for="c in NUMERIC"
                            :key="c.key"
                            scope="col"
                            class="py-2.5 pr-4 text-right font-medium"
                            :aria-sort="ariaSort(c.key)"
                        >
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 hover:text-foreground"
                                @click="emit('sort', c.key)"
                            >
                                <component
                                    :is="
                                        sortDir === 'asc' ? ArrowUp : ArrowDown
                                    "
                                    v-if="sortKey === c.key"
                                    class="size-3"
                                />
                                {{ c.label }}
                            </button>
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    <tr
                        v-for="(r, i) in rows"
                        :key="r.id"
                        tabindex="0"
                        class="cursor-pointer transition-colors hover:bg-muted/50 focus-visible:bg-muted/50 focus-visible:outline-none"
                        @click="emit('open', r)"
                        @keydown.enter="emit('open', r)"
                    >
                        <td
                            class="py-3 pl-4 text-xs text-muted-foreground tabular-nums"
                        >
                            {{ i + 1 }}
                        </td>
                        <td class="py-3 pr-4">
                            <div class="flex items-center gap-3">
                                <span
                                    :class="[
                                        'relative flex size-8 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold',
                                        isBaja(r)
                                            ? 'bg-muted text-muted-foreground'
                                            : 'bg-primary/10 text-primary',
                                    ]"
                                    >{{ getInitials(r.name) }}
                                    <span
                                        :class="[
                                            'absolute -right-0.5 -bottom-0.5 size-2.5 rounded-full ring-2 ring-card',
                                            categoryMeta(r.category).dot,
                                        ]"
                                        :title="categoryMeta(r.category).label"
                                    />
                                </span>
                                <div class="min-w-0">
                                    <p
                                        class="truncate font-medium text-foreground"
                                    >
                                        <HighlightText
                                            :text="r.name"
                                            :tokens="tokens"
                                        />
                                        <span
                                            v-if="isBaja(r)"
                                            class="ml-1.5 rounded bg-danger-soft px-1.5 py-px text-[10px] font-semibold text-danger"
                                            >Baja</span
                                        >
                                    </p>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        <template v-if="r.position"
                                            ><HighlightText
                                                :text="r.position"
                                                :tokens="tokens"
                                            />
                                            en
                                        </template>
                                        <HighlightText
                                            :text="
                                                place(r) ||
                                                (r.branch ?? 'Sin sucursal')
                                            "
                                            :tokens="tokens"
                                        />
                                    </p>
                                </div>
                            </div>
                        </td>
                        <td class="py-3 pr-4">
                            <div
                                class="flex items-baseline justify-between gap-2"
                            >
                                <span
                                    :class="[
                                        'font-semibold tabular-nums',
                                        r.ebitda < 0
                                            ? 'text-danger'
                                            : 'text-foreground',
                                    ]"
                                    :title="money(r.ebitda)"
                                    >{{ moneyCompact(r.ebitda) }}</span
                                >
                                <span
                                    class="text-xs text-muted-foreground tabular-nums"
                                    >{{
                                        r.margin_pct === null
                                            ? ''
                                            : `${percent(r.margin_pct)} margen`
                                    }}</span
                                >
                            </div>
                            <ProfitSplitBar
                                class="mt-1.5"
                                :income="r.income_base"
                                :payroll="r.payroll"
                                :opex="r.opex"
                                :total-expenses="r.total_expenses"
                                :ebitda="r.ebitda"
                            />
                        </td>
                        <td
                            v-for="c in NUMERIC"
                            :key="c.key"
                            :class="[
                                'py-3 pr-4 text-right tabular-nums',
                                c.key === 'mora_pct'
                                    ? `font-medium ${MORA[moraTone(r.mora_pct)]}`
                                    : 'text-foreground',
                            ]"
                            :title="
                                c.key === 'mora_pct'
                                    ? `Vencida ${money(r.overdue)}`
                                    : money(Number(r[c.key] ?? 0))
                            "
                        >
                            {{ cell(r, c.key) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
