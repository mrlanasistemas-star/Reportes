<script setup lang="ts">
/**
 * BranchTable — vista GLOBAL: cada sucursal en una fila con su EBITDA (barra
 * proporcional a la sucursal con más EBITDA), margen, colaboradores,
 * colocación y mora. Clic en una fila = entrar a la vista de esa sucursal.
 */
import { ChevronRight } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import type { BranchSummary } from '@/composables/useHardDataFilters';
import { money, moneyCompact, num, percent } from '@/lib/format';
import { moraTone } from '@/lib/hardData';

const props = defineProps<{ branches: BranchSummary[] }>();
const emit = defineEmits<{ open: [name: string] }>();

const ready = ref(false);
onMounted(() => requestAnimationFrame(() => (ready.value = true)));

const maxAbs = computed(() =>
    Math.max(1, ...props.branches.map((b) => Math.abs(b.ebitda))),
);
const MORA = {
    success: 'text-success',
    warning: 'text-warning',
    danger: 'text-danger',
} as const;
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-border bg-card">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[720px] text-sm">
                <thead>
                    <tr
                        class="border-b border-border text-xs text-muted-foreground"
                    >
                        <th
                            scope="col"
                            class="w-10 py-2.5 pl-4 text-left font-medium"
                        >
                            #
                        </th>
                        <th
                            scope="col"
                            class="py-2.5 pr-4 text-left font-medium"
                        >
                            Sucursal
                        </th>
                        <th
                            scope="col"
                            class="w-[34%] py-2.5 pr-4 text-left font-medium"
                        >
                            EBITDA
                        </th>
                        <th
                            scope="col"
                            class="py-2.5 pr-4 text-right font-medium"
                        >
                            Margen
                        </th>
                        <th
                            scope="col"
                            class="py-2.5 pr-4 text-right font-medium"
                        >
                            Colaboradores
                        </th>
                        <th
                            scope="col"
                            class="py-2.5 pr-4 text-right font-medium"
                        >
                            Colocación
                        </th>
                        <th
                            scope="col"
                            class="py-2.5 pr-4 text-right font-medium"
                        >
                            Mora
                        </th>
                        <th scope="col" class="w-8">
                            <span class="sr-only">Abrir</span>
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    <tr
                        v-for="(b, i) in branches"
                        :key="b.name"
                        tabindex="0"
                        class="group cursor-pointer transition-colors hover:bg-muted/50 focus-visible:bg-muted/50 focus-visible:outline-none"
                        :title="`Ver solo ${b.name}`"
                        @click="emit('open', b.name)"
                        @keydown.enter="emit('open', b.name)"
                    >
                        <td
                            class="py-3 pl-4 text-xs text-muted-foreground tabular-nums"
                        >
                            {{ i + 1 }}
                        </td>
                        <td class="py-3 pr-4 font-semibold text-foreground">
                            {{ b.name }}
                        </td>
                        <td class="py-3 pr-4">
                            <div class="flex items-center gap-3">
                                <span
                                    :class="[
                                        'w-20 shrink-0 text-right font-semibold tabular-nums',
                                        b.ebitda < 0
                                            ? 'text-danger'
                                            : 'text-foreground',
                                    ]"
                                    :title="money(b.ebitda)"
                                    >{{ moneyCompact(b.ebitda) }}</span
                                >
                                <span
                                    class="h-2 flex-1 overflow-hidden rounded-full bg-muted"
                                >
                                    <span
                                        :class="[
                                            'dd-grow block h-full rounded-full',
                                            b.ebitda < 0
                                                ? 'bg-danger'
                                                : 'bg-success',
                                        ]"
                                        :style="{
                                            width: ready
                                                ? `${Math.max(1.5, (Math.abs(b.ebitda) / maxAbs) * 100)}%`
                                                : '0%',
                                            transitionDelay: `${Math.min(i, 12) * 35}ms`,
                                        }"
                                    />
                                </span>
                            </div>
                        </td>
                        <td
                            :class="[
                                'py-3 pr-4 text-right tabular-nums',
                                b.marginPct < 0
                                    ? 'text-danger'
                                    : 'text-foreground',
                            ]"
                        >
                            {{ percent(b.marginPct) }}
                        </td>
                        <td
                            class="py-3 pr-4 text-right text-foreground tabular-nums"
                        >
                            {{ num(b.count) }}
                        </td>
                        <td
                            class="py-3 pr-4 text-right text-foreground tabular-nums"
                            :title="money(b.placement)"
                        >
                            {{ moneyCompact(b.placement) }}
                        </td>
                        <td
                            :class="[
                                'py-3 pr-4 text-right font-medium tabular-nums',
                                MORA[moraTone(b.moraPct)],
                            ]"
                        >
                            {{ percent(b.moraPct) }}
                        </td>
                        <td class="pr-3 text-muted-foreground">
                            <ChevronRight
                                class="size-4 transition-transform group-hover:translate-x-0.5"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>

<style scoped>
.dd-grow {
    transition: width 650ms cubic-bezier(0.22, 1, 0.36, 1);
}

@media (prefers-reduced-motion: reduce) {
    .dd-grow {
        transition: none;
    }
}
</style>
