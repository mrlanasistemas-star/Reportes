<script setup lang="ts">
/**
 * PeriodPicker — periodo actual en una sola pieza: ‹ anterior, el nombre (abre
 * la lista completa agrupada por tipo) y siguiente ›. Las flechas se mueven
 * dentro del mismo tipo de periodo. Teclado: ← → en cualquier parte de la
 * pantalla (salvo al escribir).
 */
import {
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    LoaderCircle,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { HardDataPeriod } from '@/types/hardData';

const props = defineProps<{
    periods: HardDataPeriod[];
    loading?: boolean;
}>();
const model = defineModel<number | null>({ required: true });

const TYPE_LABELS: Record<string, string> = {
    monthly: 'Mensuales',
    weekly: 'Semanales',
    bimonthly: 'Bimestrales',
    quarterly: 'Trimestrales',
};
const TYPE_ORDER = ['monthly', 'bimonthly', 'quarterly', 'weekly'];

const open = ref(false);
const current = computed(
    () => props.periods.find((p) => p.id === model.value) ?? null,
);

/** Mismo tipo que el actual, del más antiguo al más reciente. */
const line = computed(() =>
    props.periods
        .filter((p) => p.type === (current.value?.type ?? 'monthly'))
        .slice()
        .reverse(),
);
const index = computed(() => line.value.findIndex((p) => p.id === model.value));
const prev = computed(() =>
    index.value > 0 ? line.value[index.value - 1] : null,
);
const next = computed(() =>
    index.value >= 0 && index.value < line.value.length - 1
        ? line.value[index.value + 1]
        : null,
);

const groups = computed(() =>
    TYPE_ORDER.map((type) => ({
        type,
        label: TYPE_LABELS[type] ?? type,
        items: props.periods.filter((p) => p.type === type),
    })).filter((g) => g.items.length),
);

function pick(id: number): void {
    model.value = id;
    open.value = false;
}

function onKey(e: KeyboardEvent): void {
    const t = e.target as HTMLElement | null;

    if (
        e.altKey ||
        e.ctrlKey ||
        e.metaKey ||
        t?.closest(
            'input, textarea, select, [contenteditable="true"], [role="dialog"]',
        )
    ) {
        return;
    }

    if (e.key === 'ArrowLeft' && prev.value) {
        model.value = prev.value.id;
    } else if (e.key === 'ArrowRight' && next.value) {
        model.value = next.value.id;
    }
}

onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <div
        class="flex h-10 shrink-0 items-stretch rounded-lg border border-border bg-card"
    >
        <button
            type="button"
            :disabled="!prev"
            :aria-label="
                prev
                    ? `Periodo anterior: ${prev.name}`
                    : 'No hay periodo anterior'
            "
            :title="prev ? `${prev.name} (←)` : 'Es el periodo más antiguo'"
            class="flex w-9 items-center justify-center rounded-l-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground active:scale-95 disabled:pointer-events-none disabled:opacity-30"
            @click="prev && (model = prev.id)"
        >
            <ChevronLeft class="size-4" />
        </button>

        <Popover v-model:open="open">
            <PopoverTrigger as-child>
                <button
                    type="button"
                    class="flex min-w-0 items-center gap-2 border-x border-border px-3 text-left transition-colors hover:bg-muted"
                    aria-label="Elegir periodo"
                >
                    <span class="min-w-0">
                        <Transition
                            mode="out-in"
                            enter-active-class="transition duration-200 ease-out"
                            enter-from-class="opacity-0 translate-y-1"
                            leave-active-class="transition duration-100 ease-in"
                            leave-to-class="opacity-0 -translate-y-1"
                        >
                            <span :key="current?.id ?? 0" class="block">
                                <span
                                    class="block truncate text-sm leading-tight font-semibold text-foreground"
                                    >{{
                                        current?.name ?? 'Elige un periodo'
                                    }}</span
                                >
                                <span
                                    v-if="current?.range"
                                    class="block truncate text-[11px] leading-tight text-muted-foreground"
                                    >{{ current.range }}</span
                                >
                            </span>
                        </Transition>
                    </span>
                    <LoaderCircle
                        v-if="loading"
                        class="size-3.5 shrink-0 animate-spin text-muted-foreground"
                    />
                    <ChevronDown
                        v-else
                        class="size-3.5 shrink-0 text-muted-foreground"
                    />
                </button>
            </PopoverTrigger>
            <PopoverContent
                align="start"
                class="max-h-[60vh] w-64 overflow-y-auto p-1.5"
            >
                <div v-for="g in groups" :key="g.type" class="py-1">
                    <p
                        class="px-2 pb-1 text-xs font-medium text-muted-foreground"
                    >
                        {{ g.label }}
                    </p>
                    <button
                        v-for="p in g.items"
                        :key="p.id"
                        type="button"
                        :class="[
                            'flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm transition-colors',
                            p.id === model
                                ? 'bg-muted font-semibold text-foreground'
                                : 'text-foreground hover:bg-muted/60',
                        ]"
                        @click="pick(p.id)"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="block truncate">{{ p.name }}</span>
                            <span
                                v-if="p.range"
                                class="block truncate text-[11px] font-normal text-muted-foreground"
                                >{{ p.range }}</span
                            >
                        </span>
                        <Check
                            v-if="p.id === model"
                            class="size-3.5 shrink-0"
                        />
                    </button>
                </div>
            </PopoverContent>
        </Popover>

        <button
            type="button"
            :disabled="!next"
            :aria-label="
                next
                    ? `Periodo siguiente: ${next.name}`
                    : 'No hay periodo siguiente'
            "
            :title="next ? `${next.name} (→)` : 'Es el periodo más reciente'"
            class="flex w-9 items-center justify-center rounded-r-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground active:scale-95 disabled:pointer-events-none disabled:opacity-30"
            @click="next && (model = next.id)"
        >
            <ChevronRight class="size-4" />
        </button>
    </div>
</template>
