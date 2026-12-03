<script setup lang="ts">
/**
 * AssetList — activos registrados con su avance de vida útil al cierre del periodo.
 *
 * La usa AssetsPanel. Cada activo muestra tipo y categoría, costo, cuota mensual, lo que
 * reconoce en el periodo («mes 3 de 24»), una barra de avance y su valor en libros. Acciones
 * (con permiso): ver calendario, editar, dar de baja / reactivar y eliminar.
 *
 * Props:
 * - assets: activos (AssetsPanelData['assets']).
 * - canEdit: permiso de ajustes.
 *
 * Emits: create, schedule(id), edit(asset), dispose(asset), reactivate(id), remove(asset).
 */
import {
    CalendarDays,
    Pencil,
    Plus,
    RotateCcw,
    Archive,
    Trash2,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { mxn } from '../types';
import type { AssetKind, AssetRow } from './assets';

const props = defineProps<{ assets: AssetRow[]; canEdit: boolean }>();

const emit = defineEmits<{
    create: [];
    schedule: [id: number];
    edit: [asset: AssetRow];
    dispose: [asset: AssetRow];
    reactivate: [id: number];
    remove: [asset: AssetRow];
}>();

/** Filtro por tipo. */
const filter = ref<AssetKind | 'todos'>('todos');
const FILTERS: Array<{ key: AssetKind | 'todos'; label: string }> = [
    { key: 'todos', label: 'Todos' },
    { key: 'depreciacion', label: 'Depreciación' },
    { key: 'amortizacion', label: 'Amortización' },
];
const shown = computed(() =>
    filter.value === 'todos'
        ? props.assets
        : props.assets.filter((a) => a.kind === filter.value),
);

/** Texto del estado del activo al cierre del periodo. */
function stateText(a: AssetRow): string {
    if (a.status === 'baja') {
        return `Baja en ${a.disposed_label}`;
    }

    if (!a.started) {
        return `Empieza en ${a.start_label}`;
    }

    return a.finished ? 'Completado' : `Termina en ${a.end_label}`;
}
</script>

<template>
    <section class="space-y-3 rounded-2xl border bg-card p-4 shadow-soft-xs">
        <header class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-sm font-semibold">Activos registrados</h3>
                <p class="text-xs text-muted-foreground">
                    Avance al cierre del periodo. Cada mes se reconoce su cuota
                    hasta completar el costo.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex rounded-xl border bg-muted/40 p-0.5">
                    <button
                        v-for="f in FILTERS"
                        :key="f.key"
                        type="button"
                        class="rounded-lg px-2.5 py-1 text-xs font-semibold transition"
                        :class="
                            filter === f.key
                                ? 'bg-background shadow'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="filter = f.key"
                    >
                        {{ f.label }}
                    </button>
                </div>
                <Button v-if="canEdit" size="sm" @click="emit('create')">
                    <Plus class="size-3.5" />
                    Alta manual
                </Button>
            </div>
        </header>

        <p
            v-if="!shown.length"
            class="rounded-2xl border border-dashed p-4 text-center text-xs text-muted-foreground"
        >
            {{
                assets.length
                    ? 'No hay activos de este tipo.'
                    : 'Aún no hay activos. Registra una compra de «Por registrar» o da de alta uno manual (por ejemplo, una compra a meses sin intereses pagada desde otra cuenta).'
            }}
        </p>

        <ul v-else class="space-y-2">
            <li
                v-for="a in shown"
                :key="a.id"
                class="rounded-2xl border p-3"
                :class="a.status === 'baja' ? 'opacity-70' : ''"
            >
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold">
                            {{ a.name }}
                        </p>
                        <p class="text-[11px] text-muted-foreground">
                            <span
                                class="font-semibold"
                                :class="
                                    a.kind === 'depreciacion'
                                        ? 'text-info'
                                        : 'text-success'
                                "
                                >{{ a.kind_label }}</span
                            >
                            · {{ a.category_label }} · costo {{ mxn(a.cost) }} ·
                            {{ a.useful_life_months }} meses ·
                            {{ mxn(a.quota) }}/mes
                            <template v-if="a.origin === 'manual'">
                                · alta manual</template
                            >
                        </p>
                    </div>
                    <div class="text-right">
                        <p class="text-sm font-semibold tabular-nums">
                            {{ mxn(a.period_amount) }}
                        </p>
                        <p class="text-[11px] text-muted-foreground">
                            {{
                                a.period_index
                                    ? `Este periodo · mes ${a.period_index} de ${a.useful_life_months}`
                                    : 'Nada en este periodo'
                            }}
                        </p>
                    </div>
                </div>

                <div class="mt-2 space-y-1">
                    <div
                        class="h-2 overflow-hidden rounded-full bg-muted"
                        role="progressbar"
                        :aria-valuenow="a.progress"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        :aria-label="`Avance de vida útil de ${a.name}`"
                    >
                        <div
                            class="h-full rounded-full transition-all"
                            :class="
                                a.kind === 'depreciacion'
                                    ? 'bg-info'
                                    : 'bg-success'
                            "
                            :style="{ width: `${a.progress}%` }"
                        />
                    </div>
                    <p
                        class="flex flex-wrap justify-between gap-x-3 text-[11px] text-muted-foreground"
                    >
                        <span
                            >{{ a.months_elapsed }} de
                            {{ a.useful_life_months }} meses ·
                            {{ stateText(a) }}</span
                        >
                        <span
                            >Acumulado {{ mxn(a.accumulated) }} · valor en
                            libros
                            <b class="text-foreground">{{
                                mxn(a.book_value)
                            }}</b></span
                        >
                    </p>
                </div>

                <div class="mt-2 flex flex-wrap gap-1.5">
                    <Button
                        size="sm"
                        variant="ghost"
                        class="h-7 text-xs"
                        @click="emit('schedule', a.id)"
                    >
                        <CalendarDays class="size-3.5" />
                        Calendario
                    </Button>
                    <template v-if="canEdit">
                        <Button
                            size="sm"
                            variant="ghost"
                            class="h-7 text-xs"
                            @click="emit('edit', a)"
                        >
                            <Pencil class="size-3.5" />
                            Editar
                        </Button>
                        <Button
                            v-if="a.status === 'activo'"
                            size="sm"
                            variant="ghost"
                            class="h-7 text-xs"
                            @click="emit('dispose', a)"
                        >
                            <Archive class="size-3.5" />
                            Dar de baja
                        </Button>
                        <Button
                            v-else
                            size="sm"
                            variant="ghost"
                            class="h-7 text-xs"
                            @click="emit('reactivate', a.id)"
                        >
                            <RotateCcw class="size-3.5" />
                            Reactivar
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            class="h-7 text-xs text-danger hover:text-danger"
                            @click="emit('remove', a)"
                        >
                            <Trash2 class="size-3.5" />
                            Eliminar
                        </Button>
                    </template>
                </div>
            </li>
        </ul>
    </section>
</template>
