<script setup lang="ts">
/**
 * PersonSearch — buscador de personas para «es la misma persona». Se escribe
 * parte del nombre o la sucursal (sin importar acentos ni mayúsculas) y se
 * elige de la lista; cada opción dice si tiene nómina, si no la tiene o si
 * solo existe en Lendus.
 *
 * Accesible: role="combobox" + listbox, ↑ ↓ para moverse, Enter elige, Esc
 * cierra. Emite `select` con la persona elegida.
 */
import { Check, Search, X } from 'lucide-vue-next';
import { computed, nextTick, ref, useId } from 'vue';
import type { PersonOption } from './types';

const props = withDefaults(
    defineProps<{
        options: PersonOption[];
        placeholder?: string;
        label?: string;
    }>(),
    {
        placeholder: 'Busca por nombre o sucursal…',
        label: '¿Es otra persona? Búscala',
    },
);

const emit = defineEmits<{ select: [person: PersonOption] }>();

const uid = useId();
const inputId = `person-search-${uid}`;
const listId = `person-list-${uid}`;
const query = ref('');
const open = ref(false);
const active = ref(0);
const chosen = ref<PersonOption | null>(null);
const inputEl = ref<HTMLInputElement | null>(null);

/** Texto comparable: sin acentos, minúsculas, espacios simples. */
const plain = (v: string | null | undefined) =>
    String(v ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();

/** Coincidencias: todas las palabras escritas deben aparecer (nombre o sucursal). */
const results = computed(() => {
    const words = plain(query.value).split(' ').filter(Boolean);
    const list = words.length
        ? props.options.filter((o) => {
              const hay = plain(`${o.name} ${o.branch ?? ''}`);

              return words.every((w) => hay.includes(w));
          })
        : props.options;

    return list.slice(0, 40);
});

const tagClass: Record<PersonOption['kind'], string> = {
    payroll: 'bg-success-soft text-success',
    income: 'bg-warning-soft text-warning',
    lendus: 'bg-muted text-muted-foreground',
};
const tagLabel: Record<PersonOption['kind'], string> = {
    payroll: 'Con nómina',
    income: 'Sin nómina',
    lendus: 'Solo Lendus',
};

function openList() {
    open.value = true;
    active.value = 0;
}

/** Elige una persona y cierra la lista. */
function pick(person: PersonOption) {
    chosen.value = person;
    query.value = '';
    open.value = false;
    emit('select', person);
}

/** Quita la selección y vuelve a enfocar el buscador. */
async function clear() {
    chosen.value = null;
    await nextTick();
    inputEl.value?.focus();
    openList();
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        open.value = true;
        active.value = Math.min(active.value + 1, results.value.length - 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (e.key === 'Enter' && open.value && results.value[active.value]) {
        e.preventDefault();
        pick(results.value[active.value]);
    } else if (e.key === 'Escape') {
        open.value = false;
    }
}

/** Cierra al salir del campo (deja terminar el clic en una opción). */
function onBlur() {
    window.setTimeout(() => (open.value = false), 120);
}

defineExpose({ clear: () => (chosen.value = null) });
</script>

<template>
    <div class="relative">
        <label
            :for="inputId"
            class="mb-1 block text-xs font-medium text-muted-foreground"
            >{{ label }}</label
        >

        <!-- Persona elegida -->
        <div
            v-if="chosen"
            class="flex items-center gap-2 rounded-lg border border-primary/40 bg-primary/5 px-3 py-2"
        >
            <Check class="size-4 shrink-0 text-primary" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate text-sm">
                <span class="font-medium">{{ chosen.name }}</span>
                <span class="text-muted-foreground">
                    · {{ chosen.branch || 'Sin sucursal' }}</span
                >
            </span>
            <button
                type="button"
                class="rounded-md p-1 text-muted-foreground transition hover:bg-muted hover:text-foreground"
                aria-label="Quitar selección"
                @click="clear"
            >
                <X class="size-4" aria-hidden="true" />
            </button>
        </div>

        <!-- Buscador -->
        <div v-else class="group relative">
            <Search
                class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground transition group-focus-within:text-primary"
                aria-hidden="true"
            />
            <input
                :id="inputId"
                ref="inputEl"
                v-model="query"
                type="text"
                role="combobox"
                autocomplete="off"
                :aria-expanded="open"
                :aria-controls="listId"
                :aria-activedescendant="
                    open && results[active] ? `${listId}-${active}` : undefined
                "
                :placeholder="placeholder"
                class="h-10 w-full rounded-lg border border-input bg-background pr-3 pl-9 text-sm shadow-xs transition outline-none placeholder:text-muted-foreground focus:border-primary focus:ring-3 focus:ring-primary/15"
                @focus="openList"
                @input="openList"
                @keydown="onKey"
                @blur="onBlur"
            />

            <ul
                v-show="open"
                :id="listId"
                role="listbox"
                class="absolute z-30 mt-1.5 max-h-72 w-full overflow-y-auto rounded-xl border border-border bg-popover p-1 shadow-lg"
            >
                <li
                    v-for="(o, i) in results"
                    :id="`${listId}-${i}`"
                    :key="`${o.kind}-${o.employee_id ?? o.name}`"
                    role="option"
                    :aria-selected="i === active"
                    :class="[
                        'flex cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-sm transition',
                        i === active ? 'bg-accent' : 'hover:bg-accent/60',
                    ]"
                    @mousedown.prevent="pick(o)"
                    @mouseenter="active = i"
                >
                    <span
                        class="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-[11px] font-semibold text-muted-foreground"
                        aria-hidden="true"
                        >{{
                            o.name
                                .split(' ')
                                .slice(0, 2)
                                .map((w) => w[0])
                                .join('')
                        }}</span
                    >
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-medium">{{
                            o.name
                        }}</span>
                        <span
                            class="block truncate text-xs text-muted-foreground"
                            >{{ o.branch || 'Sin sucursal'
                            }}<template v-if="o.position">
                                · {{ o.position }}</template
                            ></span
                        >
                    </span>
                    <span
                        :class="[
                            'shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium',
                            tagClass[o.kind],
                        ]"
                        >{{ tagLabel[o.kind] }}</span
                    >
                </li>
                <li
                    v-if="!results.length"
                    class="px-3 py-6 text-center text-sm text-muted-foreground"
                >
                    Nadie coincide con «{{ query }}».
                </li>
            </ul>
        </div>
    </div>
</template>
