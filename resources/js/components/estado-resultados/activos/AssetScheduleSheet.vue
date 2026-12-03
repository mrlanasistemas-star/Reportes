<script setup lang="ts">
/**
 * AssetScheduleSheet — hoja lateral con el calendario mes a mes de un activo.
 *
 * La usa AssetsPanel. Tabla Mes / Cuota / Acumulado / Valor en libros (el mes actual del ER
 * resaltado, el último mes con el ajuste de centavos y la baja marcada), movimientos que lo
 * pagaron y la bitácora de cambios.
 *
 * Props:
 * - open (v-model:open).
 * - data: calendario (AssetSchedule) o null mientras carga.
 * - loading: cargando.
 * - highlight: meses del periodo mostrado (Y-m) para resaltarlos.
 */
import { Loader2 } from 'lucide-vue-next';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { mxn } from '../types';
import type { AssetSchedule } from './assets';

defineProps<{
    open: boolean;
    data: AssetSchedule | null;
    loading: boolean;
    highlight: string[];
}>();

const emit = defineEmits<{ 'update:open': [v: boolean] }>();

/** Nombre visible de cada acción de la bitácora. */
const ACTION: Record<string, string> = {
    alta: 'Alta',
    edicion: 'Edición',
    baja: 'Baja',
    reactivacion: 'Reactivación',
    eliminacion: 'Eliminación',
    ligar: 'Movimientos ligados',
};
</script>

<template>
    <Sheet :open="open" @update:open="(v: boolean) => emit('update:open', v)">
        <SheetContent class="w-full overflow-y-auto sm:max-w-xl">
            <SheetHeader>
                <SheetTitle>{{
                    data?.asset.name ?? 'Calendario del activo'
                }}</SheetTitle>
                <SheetDescription>
                    <template v-if="data">
                        {{ data.asset.kind_label }} ·
                        {{ data.asset.category_label }} ·
                        {{ mxn(data.schedule.base) }} ÷
                        {{ data.asset.useful_life_months }} meses =
                        {{ mxn(data.schedule.quota) }} por mes
                    </template>
                    <template v-else>Cuota mes a mes en línea recta.</template>
                </SheetDescription>
            </SheetHeader>

            <div
                v-if="loading && !data"
                class="flex items-center gap-2 p-4 text-sm text-muted-foreground"
            >
                <Loader2 class="size-4 animate-spin" /> Cargando calendario…
            </div>

            <div v-else-if="data" class="space-y-4 px-4 pb-6">
                <p
                    v-if="data.schedule.pending_at_disposal"
                    class="rounded-2xl border border-warning-border bg-warning-soft p-3 text-xs text-warning"
                >
                    Dado de baja en {{ data.asset.disposed_label }}: quedaron
                    {{ mxn(data.schedule.pending_at_disposal) }} sin reconocer
                    (no entran a D&amp;A).
                </p>

                <div class="overflow-hidden rounded-2xl border">
                    <table class="w-full text-xs">
                        <thead class="bg-muted/60 text-left">
                            <tr>
                                <th class="px-3 py-2 font-semibold">Mes</th>
                                <th class="px-3 py-2 text-right font-semibold">
                                    Cuota
                                </th>
                                <th class="px-3 py-2 text-right font-semibold">
                                    Acumulado
                                </th>
                                <th class="px-3 py-2 text-right font-semibold">
                                    Valor en libros
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y tabular-nums">
                            <tr
                                v-for="(r, i) in data.schedule.rows"
                                :key="r.month"
                                :class="
                                    highlight.includes(r.month)
                                        ? 'bg-success-soft font-semibold'
                                        : ''
                                "
                            >
                                <td class="px-3 py-1.5">
                                    {{ i + 1 }}. {{ r.label }}
                                    <span
                                        v-if="r.last"
                                        class="text-[10px] text-muted-foreground"
                                        >(último, ajusta centavos)</span
                                    >
                                    <span
                                        v-if="r.disposed"
                                        class="text-[10px] text-warning"
                                        >(baja)</span
                                    >
                                </td>
                                <td class="px-3 py-1.5 text-right">
                                    {{ mxn(r.amount) }}
                                </td>
                                <td class="px-3 py-1.5 text-right">
                                    {{ mxn(r.accumulated) }}
                                </td>
                                <td class="px-3 py-1.5 text-right">
                                    {{ mxn(r.book_value) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <section v-if="data.asset.sources.length" class="space-y-1.5">
                    <h4 class="text-xs font-semibold">Pagado con</h4>
                    <ul class="divide-y rounded-2xl border text-xs">
                        <li
                            v-for="s in data.asset.sources"
                            :key="s.fingerprint"
                            class="flex justify-between gap-2 px-3 py-2"
                        >
                            <span class="min-w-0 truncate"
                                >{{ s.date }} ·
                                {{ s.description ?? 'Movimiento' }}</span
                            >
                            <span class="shrink-0 tabular-nums">{{
                                mxn(s.amount)
                            }}</span>
                        </li>
                    </ul>
                </section>

                <section v-if="data.logs.length" class="space-y-1.5">
                    <h4 class="text-xs font-semibold">Bitácora</h4>
                    <ul class="space-y-1 text-xs">
                        <li
                            v-for="(l, i) in data.logs"
                            :key="i"
                            class="rounded-xl bg-muted/40 px-3 py-2"
                        >
                            <b>{{ ACTION[l.action] ?? l.action }}</b> ·
                            {{ l.user ?? 'Sistema' }} · {{ l.at }}
                            <span v-if="l.notes" class="block opacity-80">{{
                                l.notes
                            }}</span>
                        </li>
                    </ul>
                </section>
            </div>
        </SheetContent>
    </Sheet>
</template>
