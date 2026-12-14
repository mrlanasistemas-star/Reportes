<script setup lang="ts">
/**
 * PeriodBoundPicker — elige el periodo de apertura o de cierre de una
 * sucursal. Botón con el valor actual («Siempre», «Sigue abierta», «Mayo 2026») que
 * abre una lista propia de periodos (no un select ni un calendario genérico).
 * Apertura = fecha inicial del periodo; cierre = fecha final.
 *
 * v-model: fecha YYYY-MM-DD o null (sin límite).
 */
import {
    CalendarCheck2,
    CalendarX2,
    Check,
    ChevronDown,
    Infinity as InfinityIcon,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { BranchPeriod } from './types';

const props = defineProps<{
    kind: 'from' | 'until';
    periods: BranchPeriod[];
    disabled?: boolean;
}>();

const model = defineModel<string | null>({ required: true });
const open = ref(false);

const dateOf = (p: BranchPeriod) =>
    props.kind === 'from' ? p.start_date : p.end_date;
const short = (label: string) => label.split(' (')[0];

/** Periodo cuya fecha coincide con el valor (o el que contiene la fecha). */
const current = computed(() =>
    model.value === null
        ? null
        : (props.periods.find((p) => dateOf(p) === model.value) ??
          props.periods.find(
              (p) => p.start_date <= model.value! && p.end_date >= model.value!,
          ) ??
          null),
);

const text = computed(() => {
    if (model.value === null) {
        return props.kind === 'from' ? 'Siempre' : 'Sigue abierta';
    }

    return current.value ? short(current.value.label) : model.value;
});

function choose(value: string | null) {
    model.value = value;
    open.value = false;
}
</script>

<template>
    <Popover v-model:open="open">
        <PopoverTrigger as-child>
            <button
                type="button"
                :disabled="disabled"
                :class="[
                    'group flex h-10 w-full items-center gap-2 rounded-lg border px-3 text-left text-sm transition disabled:cursor-not-allowed disabled:opacity-60',
                    model !== null && kind === 'until'
                        ? 'border-danger/40 bg-danger/5 text-danger'
                        : 'border-input bg-background hover:border-primary/50',
                ]"
            >
                <component
                    :is="kind === 'from' ? CalendarCheck2 : CalendarX2"
                    class="size-4 shrink-0 opacity-70"
                    aria-hidden="true"
                />
                <span class="min-w-0 flex-1 truncate font-medium">{{
                    text
                }}</span>
                <ChevronDown
                    class="size-4 shrink-0 opacity-50 transition group-data-[state=open]:rotate-180"
                    aria-hidden="true"
                />
            </button>
        </PopoverTrigger>
        <PopoverContent align="start" class="w-64 p-1">
            <p class="px-3 pt-2 pb-1 text-xs font-medium text-muted-foreground">
                {{
                    kind === 'from'
                        ? '¿Desde qué periodo opera?'
                        : '¿Cuál fue su último periodo?'
                }}
            </p>
            <button
                type="button"
                class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm hover:bg-accent"
                @click="choose(null)"
            >
                <InfinityIcon
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                <span class="flex-1 text-left">{{
                    kind === 'from' ? 'Desde siempre' : 'Sigue abierta'
                }}</span>
                <Check
                    v-if="model === null"
                    class="size-4 text-primary"
                    aria-hidden="true"
                />
            </button>
            <div class="my-1 h-px bg-border" />
            <div class="max-h-64 overflow-y-auto">
                <button
                    v-for="p in periods"
                    :key="p.id"
                    type="button"
                    class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-sm hover:bg-accent"
                    @click="choose(dateOf(p))"
                >
                    <span class="flex-1 text-left">
                        <span class="block font-medium">{{
                            short(p.label)
                        }}</span>
                        <span class="block text-xs text-muted-foreground">{{
                            p.label.split(' (')[1]?.replace(')', '')
                        }}</span>
                    </span>
                    <Check
                        v-if="current?.id === p.id"
                        class="size-4 text-primary"
                        aria-hidden="true"
                    />
                </button>
            </div>
        </PopoverContent>
    </Popover>
</template>
