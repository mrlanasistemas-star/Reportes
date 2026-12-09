<script setup lang="ts">
/**
 * PositionPicker — puestos a los que aplica un esquema: lista buscable con
 * cuántas personas tiene cada puesto. Un puesto solo puede estar en un esquema:
 * los que ya usa OTRO esquema se ven deshabilitados con «ya está en “X”».
 *
 * v-model: nombres de los puestos elegidos.
 */
import { Check, Search, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Input } from '@/components/ui/input';
import type { CategoryPosition } from '@/types/categorias';
import { normalizePosition } from './categorias';

const props = defineProps<{
    positions: CategoryPosition[];
    /** Esquema que se edita: sus propios puestos no cuentan como ocupados. */
    schemeId: number | null;
    error?: string | null;
}>();
const selected = defineModel<string[]>({ required: true });

const query = ref('');

const selectedKeys = computed(
    () => new Set(selected.value.map((p) => normalizePosition(p))),
);

const options = computed(() =>
    props.positions.map((p) => ({
        ...p,
        checked: selectedKeys.value.has(p.key),
        takenBy:
            p.scheme_id !== null && p.scheme_id !== props.schemeId
                ? p.scheme
                : null,
    })),
);

const filtered = computed(() => {
    const q = normalizePosition(query.value);

    return q ? options.value.filter((p) => p.key.includes(q)) : options.value;
});

const people = computed(() =>
    options.value.filter((p) => p.checked).reduce((n, p) => n + p.count, 0),
);

function toggle(position: CategoryPosition): void {
    selected.value = selectedKeys.value.has(position.key)
        ? selected.value.filter((p) => normalizePosition(p) !== position.key)
        : [...selected.value, position.label];
}

function remove(label: string): void {
    const key = normalizePosition(label);
    selected.value = selected.value.filter((p) => normalizePosition(p) !== key);
}

const persons = (n: number) => `${n} ${n === 1 ? 'persona' : 'personas'}`;
</script>

<template>
    <div class="flex flex-col gap-2">
        <!-- Elegidos -->
        <div v-if="selected.length" class="flex flex-wrap items-center gap-1.5">
            <button
                v-for="label in selected"
                :key="label"
                type="button"
                class="inline-flex max-w-full items-center gap-1 rounded-md border border-border bg-card py-1 pr-1.5 pl-2.5 text-xs font-medium text-foreground transition-colors hover:border-foreground/30"
                :title="`Quitar ${label}`"
                @click="remove(label)"
            >
                <span class="truncate">{{ label }}</span>
                <X
                    class="size-3.5 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
            </button>
            <span class="text-xs text-muted-foreground"
                >{{ persons(people) }} en total</span
            >
        </div>

        <div
            :class="[
                'overflow-hidden rounded-lg border bg-card',
                error ? 'border-danger' : 'border-border',
            ]"
        >
            <div class="relative border-b border-border">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    v-model="query"
                    type="search"
                    class="h-10 rounded-none border-0 bg-transparent pl-9 shadow-none focus-visible:ring-0 dark:bg-transparent"
                    placeholder="Buscar puesto…"
                    aria-label="Buscar puesto"
                />
            </div>

            <ul
                v-if="filtered.length"
                class="max-h-56 overflow-y-auto overscroll-contain p-1"
                role="listbox"
                aria-multiselectable="true"
                aria-label="Puestos"
            >
                <li v-for="p in filtered" :key="p.key">
                    <button
                        type="button"
                        role="option"
                        class="flex w-full items-center gap-2.5 rounded-md px-2 py-2 text-left text-sm transition-colors hover:bg-hover focus-visible:bg-hover focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-55 disabled:hover:bg-transparent"
                        :aria-selected="p.checked"
                        :disabled="!!p.takenBy"
                        @click="toggle(p)"
                    >
                        <span
                            :class="[
                                'flex size-4 shrink-0 items-center justify-center rounded-[4px] border transition-colors',
                                p.checked
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'border-input',
                            ]"
                            aria-hidden="true"
                        >
                            <Check v-if="p.checked" class="size-3" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-foreground">{{
                                p.label
                            }}</span>
                            <span
                                v-if="p.takenBy"
                                class="block truncate text-xs text-muted-foreground"
                                >ya está en “{{ p.takenBy }}”</span
                            >
                        </span>
                        <span
                            class="shrink-0 text-xs text-muted-foreground tabular-nums"
                            >{{ persons(p.count) }}</span
                        >
                    </button>
                </li>
            </ul>
            <p
                v-else
                class="px-3 py-6 text-center text-sm text-muted-foreground"
            >
                {{
                    positions.length
                        ? 'Ningún puesto coincide con la búsqueda.'
                        : 'Todavía no hay puestos registrados.'
                }}
            </p>
        </div>

        <p v-if="error" class="text-xs text-danger" role="alert">
            {{ error }}
        </p>
    </div>
</template>
