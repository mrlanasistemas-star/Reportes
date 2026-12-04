<script setup lang="ts">
/**
 * FilterPill — un filtro como píldora: «Sucursal ▾» vacío, «Sucursal TULA ✕»
 * con valor. Abre una lista corta (con buscador si es larga); un toque elige,
 * la ✕ quita. Sustituye a los select genéricos en Mesa de Control.
 */
import { Check, ChevronDown, Search, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import type { Component } from 'vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';

type Option = { value: string | number; label: string };

const props = defineProps<{
    label: string;
    icon?: Component;
    options: Option[];
    value: string | number | undefined;
}>();

const emit = defineEmits<{ change: [value: string | number | undefined] }>();

const open = ref(false);
const search = ref('');

watch(open, (isOpen) => {
    if (!isOpen) {
        search.value = '';
    }
});

const normalize = (text: string): string =>
    text
        .toLowerCase()
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '');

const selected = computed(
    () => props.options.find((o) => o.value === props.value)?.label,
);

const filtered = computed(() => {
    const term = normalize(search.value.trim());

    return term === ''
        ? props.options
        : props.options.filter((o) => normalize(o.label).includes(term));
});

function pick(option: Option): void {
    emit('change', option.value === props.value ? undefined : option.value);
    open.value = false;
}
</script>

<template>
    <Popover v-model:open="open">
        <div
            class="inline-flex h-9 shrink-0 items-center rounded-full border text-sm transition"
            :class="
                value !== undefined
                    ? 'border-[#1E6672] bg-[#1E6672] text-white shadow-sm'
                    : 'border-border bg-card text-foreground hover:border-[#1E6672]/50'
            "
        >
            <PopoverTrigger as-child>
                <button
                    type="button"
                    class="inline-flex h-full items-center gap-1.5 rounded-full pr-2 pl-3 font-semibold focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:outline-none disabled:opacity-50"
                    :disabled="options.length === 0"
                >
                    <component
                        :is="icon"
                        v-if="icon"
                        class="size-4"
                        :class="
                            value !== undefined
                                ? 'text-[#9BDD4F]'
                                : 'text-muted-foreground'
                        "
                        aria-hidden="true"
                    />
                    <span :class="value !== undefined ? 'text-white/75' : ''">{{
                        label
                    }}</span>
                    <span
                        v-if="value !== undefined"
                        class="max-w-40 truncate font-bold"
                        >{{ selected ?? value }}</span
                    >
                    <ChevronDown
                        v-else
                        class="size-4 text-muted-foreground"
                        aria-hidden="true"
                    />
                </button>
            </PopoverTrigger>
            <button
                v-if="value !== undefined"
                type="button"
                class="mr-1 grid size-7 place-items-center rounded-full hover:bg-white/15"
                :aria-label="`Quitar ${label}`"
                @click="emit('change', undefined)"
            >
                <X class="size-3.5" />
            </button>
        </div>

        <PopoverContent align="start" class="w-64 p-1.5">
            <label
                v-if="options.length > 6"
                class="mb-1 flex items-center gap-2 rounded-lg bg-muted px-2.5"
            >
                <Search
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                <input
                    v-model="search"
                    type="text"
                    class="h-8 min-w-0 flex-1 bg-transparent text-sm focus:outline-none"
                    :placeholder="`Buscar ${label.toLowerCase()}`"
                />
            </label>
            <ul
                class="max-h-72 overflow-y-auto"
                role="listbox"
                :aria-label="label"
            >
                <li v-for="option in filtered" :key="option.value">
                    <button
                        type="button"
                        role="option"
                        :aria-selected="option.value === value"
                        class="flex w-full items-center gap-2 rounded-md px-2.5 py-1.5 text-left text-sm transition hover:bg-cyan-50 dark:hover:bg-cyan-500/10"
                        :class="
                            option.value === value
                                ? 'font-bold text-[#1E6672]'
                                : 'text-foreground'
                        "
                        @click="pick(option)"
                    >
                        <span class="min-w-0 flex-1 truncate">{{
                            option.label
                        }}</span>
                        <Check
                            v-if="option.value === value"
                            class="size-4 text-[#7CC23A]"
                            aria-hidden="true"
                        />
                    </button>
                </li>
                <li
                    v-if="filtered.length === 0"
                    class="px-2.5 py-3 text-center text-sm text-muted-foreground"
                >
                    Sin resultados
                </li>
            </ul>
        </PopoverContent>
    </Popover>
</template>
