<script setup lang="ts">
/**
 * PendingCapexList — «Por registrar»: compras del periodo clasificadas como CAPEX que aún no
 * están ligadas a un activo.
 *
 * La usa AssetsPanel. Selección múltiple; con lo seleccionado se puede registrar UN activo
 * (individual o agrupando varios pagos: el costo es la suma), UN ACTIVO POR MOVIMIENTO (misma
 * vida útil) o ligarlo a un activo existente (p. ej. otra mensualidad a MSI). Cada fila muestra
 * la sugerencia del sistema por palabras clave.
 *
 * Props:
 * - items: movimientos CAPEX sin activo.
 * - canEdit: permiso de ajustes.
 * - hasAssets: hay activos a los cuales ligar.
 *
 * Emits:
 * - register(fingerprints, mode): abrir el diálogo de alta.
 * - link(fingerprints): ligar a un activo existente.
 */
import { Layers, Link2, PackagePlus } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { mxn } from '../types';
import { movementText } from './assets';
import type { CapexMovement, RegisterMode } from './assets';

const props = defineProps<{
    items: CapexMovement[];
    canEdit: boolean;
    hasAssets: boolean;
}>();

const emit = defineEmits<{
    register: [fingerprints: string[], mode: RegisterMode];
    link: [fingerprints: string[]];
}>();

/** Huellas seleccionadas. */
const selected = ref<string[]>([]);
watch(
    () => props.items,
    (items) => {
        const fps = new Set(items.map((i) => i.fingerprint));
        selected.value = selected.value.filter((f) => fps.has(f));
    },
);

const allSelected = computed(
    () =>
        props.items.length > 0 && selected.value.length === props.items.length,
);
const selectedTotal = computed(() =>
    props.items
        .filter((i) => selected.value.includes(i.fingerprint))
        .reduce((t, i) => t + Number(i.amount), 0),
);

/** Alterna seleccionar todo / nada. */
function toggleAll(): void {
    selected.value = allSelected.value
        ? []
        : props.items.map((i) => i.fingerprint);
}

/** Alterna un movimiento. */
function toggle(fp: string): void {
    selected.value = selected.value.includes(fp)
        ? selected.value.filter((f) => f !== fp)
        : [...selected.value, fp];
}
</script>

<template>
    <section class="space-y-3 rounded-2xl border bg-card p-4 shadow-soft-xs">
        <header class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h3 class="text-sm font-semibold">Por registrar</h3>
                <p class="text-xs text-muted-foreground">
                    Compras del periodo clasificadas como CAPEX (fuera del ER).
                    Regístralas como activo para que su costo se reconozca mes a
                    mes.
                </p>
            </div>
            <label
                v-if="items.length && canEdit"
                class="flex items-center gap-2 text-xs font-semibold"
            >
                <input
                    type="checkbox"
                    class="size-4 rounded accent-success"
                    :checked="allSelected"
                    @change="toggleAll"
                />
                Seleccionar todo
            </label>
        </header>

        <p
            v-if="!items.length"
            class="rounded-2xl border border-dashed p-4 text-center text-xs text-muted-foreground"
        >
            No hay compras CAPEX pendientes de registrar en este periodo.
        </p>

        <ul v-else class="divide-y rounded-2xl border">
            <li
                v-for="m in items"
                :key="m.fingerprint"
                class="flex items-start gap-3 p-3 text-sm"
            >
                <input
                    v-if="canEdit"
                    type="checkbox"
                    class="mt-1 size-4 shrink-0 rounded accent-success"
                    :checked="selected.includes(m.fingerprint)"
                    :aria-label="`Seleccionar ${movementText(m)}`"
                    @change="toggle(m.fingerprint)"
                />
                <div class="min-w-0 flex-1">
                    <p class="truncate font-medium" :title="movementText(m)">
                        {{ movementText(m) }}
                    </p>
                    <p class="text-[11px] text-muted-foreground">
                        {{ m.date }} · {{ m.account_label ?? m.account_slot }}
                        <template v-if="m.branch_name">
                            · {{ m.branch_name }}</template
                        >
                    </p>
                    <p
                        v-if="m.suggestion"
                        class="mt-1 inline-flex rounded-full bg-info-soft px-2 py-0.5 text-[11px] font-semibold text-info"
                    >
                        Sugerencia: {{ m.suggestion.category_label }} ·
                        {{ m.suggestion.years }} años (por «{{
                            m.suggestion.keyword
                        }}»)
                    </p>
                </div>
                <p class="shrink-0 font-semibold tabular-nums">
                    {{ mxn(m.amount) }}
                </p>
            </li>
        </ul>

        <div
            v-if="canEdit && selected.length"
            class="flex flex-wrap items-center gap-2 rounded-2xl bg-muted/50 p-3"
        >
            <p class="mr-auto text-xs font-semibold">
                {{ selected.length }} seleccionado(s) ·
                {{ mxn(selectedTotal) }}
            </p>
            <Button size="sm" @click="emit('register', [...selected], 'uno')">
                <PackagePlus class="size-3.5" />
                {{
                    selected.length > 1
                        ? 'Registrar como un activo'
                        : 'Registrar activo'
                }}
            </Button>
            <Button
                v-if="selected.length > 1"
                size="sm"
                variant="outline"
                @click="emit('register', [...selected], 'cada')"
            >
                <Layers class="size-3.5" />
                Un activo por movimiento
            </Button>
            <Button
                v-if="hasAssets"
                size="sm"
                variant="outline"
                @click="emit('link', [...selected])"
            >
                <Link2 class="size-3.5" />
                Ligar a un activo existente
            </Button>
        </div>
    </section>
</template>
