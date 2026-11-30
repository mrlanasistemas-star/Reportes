<script setup lang="ts">
/**
 * ParetoTable — tabla ordenada del Pareto: posición, nombre, valor,
 * participación, acumulado y marca de corte. El grupo que alcanza el 80 %
 * lleva el punto verde (mismo color que sus barras) y la fila del corte una
 * etiqueta «Corte». Con `clickable`, cada fila abre su desglose (nivel
 * sucursal → gestores).
 *
 * Props:
 * - items: categorías ya ordenadas (ParetoItem).
 * - cutPosition: posición del corte (null = sin corte).
 * - unit: formato de los valores.
 * - nameHeader: encabezado de la columna de nombre («Sucursal», «Colaborador»).
 * - details: metadatos opcionales por clave (puesto, categoría).
 * - clickable: filas navegables (emite `select`).
 * - shareHeader: encabezado de la participación (en pérdidas: «% de las pérdidas»).
 */
import { ChevronRight } from 'lucide-vue-next';
import { formatParetoValue, formatShare } from '@/lib/pareto';
import type { ParetoDetail, ParetoItem, ParetoUnit } from '@/types/pareto';

withDefaults(
    defineProps<{
        items: ParetoItem[];
        cutPosition: number | null;
        unit: ParetoUnit;
        nameHeader: string;
        details?: Record<string, ParetoDetail>;
        clickable?: boolean;
        shareHeader?: string;
        tone?: 'default' | 'loss';
    }>(),
    {
        details: () => ({}),
        clickable: false,
        shareHeader: 'Participación',
        tone: 'default',
    },
);

const emit = defineEmits<{ select: [key: string] }>();

function onKey(e: KeyboardEvent, key: string): void {
    if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        emit('select', key);
    }
}
</script>

<template>
    <div class="app-table-content">
        <table class="app-table min-w-[640px]">
            <thead>
                <tr>
                    <th class="w-14 text-right">#</th>
                    <th>{{ nameHeader }}</th>
                    <th class="text-right">Valor</th>
                    <th class="text-right">{{ shareHeader }}</th>
                    <th class="w-48 text-right">Acumulado</th>
                    <th class="w-24">Corte</th>
                    <th v-if="clickable" class="w-10">
                        <span class="sr-only">Abrir</span>
                    </th>
                </tr>
            </thead>
            <tbody class="app-stagger">
                <tr
                    v-for="item in items"
                    :key="item.key"
                    :class="[
                        clickable
                            ? 'cursor-pointer transition-colors duration-150 hover:bg-hover'
                            : '',
                        item.position === cutPosition
                            ? '[&>td]:border-b-2 [&>td]:border-b-foreground/20'
                            : '',
                    ]"
                    :tabindex="clickable ? 0 : undefined"
                    :aria-label="
                        clickable ? `Ver gestores de ${item.label}` : undefined
                    "
                    @click="clickable && emit('select', item.key)"
                    @keydown="clickable && onKey($event, item.key)"
                >
                    <td class="text-right text-muted-foreground">
                        <span class="inline-flex items-center gap-2">
                            <span
                                class="size-2 rounded-full"
                                :class="
                                    tone === 'loss'
                                        ? item.in_group
                                            ? 'bg-danger'
                                            : 'bg-danger/40'
                                        : item.in_group
                                          ? 'bg-(--chart-1)'
                                          : 'bg-(--chart-2)'
                                "
                                aria-hidden="true"
                            />{{ item.position }}
                        </span>
                    </td>
                    <td class="max-w-[16rem]">
                        <p class="truncate font-medium text-foreground">
                            {{ item.label }}
                        </p>
                        <p
                            v-if="details[item.key]?.position"
                            class="truncate text-xs text-muted-foreground"
                        >
                            {{ details[item.key]?.position
                            }}<template v-if="details[item.key]?.support">
                                · sin cartera</template
                            >
                        </p>
                    </td>
                    <td
                        class="text-right font-medium"
                        :class="
                            item.value < 0 ? 'text-danger' : 'text-foreground'
                        "
                    >
                        {{ formatParetoValue(unit, item.value) }}
                    </td>
                    <td class="text-right">{{ formatShare(item.share) }}</td>
                    <td class="text-right">
                        <div class="flex items-center justify-end gap-2.5">
                            <span
                                class="relative hidden h-1.5 w-20 overflow-hidden rounded-full bg-muted sm:block"
                                aria-hidden="true"
                            >
                                <span
                                    class="absolute inset-y-0 left-0 rounded-full"
                                    :class="
                                        tone === 'loss'
                                            ? 'bg-danger/70'
                                            : item.in_group
                                              ? 'bg-(--chart-1)'
                                              : 'bg-(--chart-2)'
                                    "
                                    :style="{
                                        width: `${Math.min(100, item.cumulative)}%`,
                                    }"
                                />
                            </span>
                            <span class="w-16">{{
                                formatShare(item.cumulative)
                            }}</span>
                        </div>
                    </td>
                    <td>
                        <span
                            v-if="item.position === cutPosition"
                            class="inline-flex items-center rounded-sm border border-border bg-selected px-1.5 py-0.5 text-xs font-medium text-foreground"
                            >Corte</span
                        >
                        <span
                            v-else-if="item.in_group"
                            class="text-xs text-muted-foreground"
                            >Grupo</span
                        >
                    </td>
                    <td v-if="clickable" class="text-muted-foreground">
                        <ChevronRight class="size-4" aria-hidden="true" />
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
