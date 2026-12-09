<script setup lang="ts">
/**
 * FilterPopover — todos los filtros detrás de un solo botón «Filtros»:
 * sucursal (solo con vista global), categoría, puesto y alertas. Cada opción
 * muestra cuántos colaboradores quedarían; los filtros activos se ven fuera,
 * como etiquetas que se quitan con un clic.
 */
import { Check, SlidersHorizontal } from 'lucide-vue-next';
import { computed } from 'vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { CategoryFacet } from '@/composables/useHardDataFilters';
import type { HardDataFlag } from '@/types/hardData';

const props = defineProps<{
    showBranches: boolean;
    branchFacets: { name: string; count: number }[];
    categoryFacets: CategoryFacet[];
    positionFacets: { name: string; count: number }[];
    flagFacets: { key: HardDataFlag; label: string; count: number }[];
    branches: Set<string>;
    categories: Set<string>;
    positions: Set<string>;
    flags: Set<HardDataFlag>;
    activeCount: number;
}>();

const emit = defineEmits<{
    'toggle-branch': [name: string];
    'toggle-category': [key: string];
    'toggle-position': [name: string];
    'toggle-flag': [key: HardDataFlag];
    clear: [];
}>();

type Option = {
    key: string;
    label: string;
    count: number;
    on: boolean;
    /** Color (hex) del punto de la categoría y su texto de ayuda. */
    color?: string;
    hint?: string;
    toggle: () => void;
};

const sections = computed(() => {
    const out: { title: string; options: Option[] }[] = [];

    if (props.showBranches) {
        out.push({
            title: 'Sucursal',
            options: props.branchFacets.map((b) => ({
                key: b.name,
                label: b.name,
                count: b.count,
                on: props.branches.has(b.name),
                toggle: () => emit('toggle-branch', b.name),
            })),
        });
    }

    out.push({
        title: 'Categoría',
        options: props.categoryFacets.map((c) => ({
            key: c.key,
            label: c.label,
            count: c.count,
            on: props.categories.has(c.key),
            color: c.color,
            hint: c.hint,
            toggle: () => emit('toggle-category', c.key),
        })),
    });

    if (props.positionFacets.length > 1) {
        out.push({
            title: 'Puesto',
            options: props.positionFacets.map((p) => ({
                key: p.name,
                label: p.name,
                count: p.count,
                on: props.positions.has(p.name),
                toggle: () => emit('toggle-position', p.name),
            })),
        });
    }

    out.push({
        title: 'Alertas',
        options: props.flagFacets.map((f) => ({
            key: f.key,
            label: f.label,
            count: f.count,
            on: props.flags.has(f.key),
            toggle: () => emit('toggle-flag', f.key),
        })),
    });

    return out;
});
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <button
                type="button"
                :class="[
                    'inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border px-3 text-sm font-medium transition-colors active:scale-[0.98]',
                    activeCount
                        ? 'border-foreground bg-foreground text-background'
                        : 'border-border bg-card text-foreground hover:bg-muted',
                ]"
            >
                <SlidersHorizontal class="size-4" />
                Filtros
                <span
                    v-if="activeCount"
                    class="flex h-5 min-w-5 items-center justify-center rounded-full bg-background px-1 text-[11px] font-semibold text-foreground tabular-nums"
                    >{{ activeCount }}</span
                >
            </button>
        </PopoverTrigger>
        <PopoverContent align="end" class="w-[min(92vw,40rem)] p-0">
            <div
                class="grid max-h-[65vh] gap-x-6 overflow-y-auto p-4 sm:grid-cols-2"
            >
                <section v-for="s in sections" :key="s.title" class="py-2">
                    <h3
                        class="mb-1.5 text-xs font-medium text-muted-foreground"
                    >
                        {{ s.title }}
                    </h3>
                    <ul class="space-y-px">
                        <li v-for="o in s.options" :key="o.key">
                            <button
                                type="button"
                                role="checkbox"
                                :aria-checked="o.on"
                                :disabled="o.count === 0 && !o.on"
                                class="flex w-full items-center gap-2.5 rounded-md px-2 py-1.5 text-left text-sm transition-colors hover:bg-muted disabled:pointer-events-none disabled:opacity-40"
                                :title="o.hint || undefined"
                                @click="o.toggle"
                            >
                                <span
                                    :class="[
                                        'flex size-4 shrink-0 items-center justify-center rounded border transition-colors',
                                        o.on
                                            ? 'border-foreground bg-foreground text-background'
                                            : 'border-border',
                                    ]"
                                >
                                    <Check v-if="o.on" class="size-3" />
                                </span>
                                <span
                                    v-if="o.color"
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{ backgroundColor: o.color }"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0 flex-1 truncate">{{
                                    o.label
                                }}</span>
                                <span
                                    class="text-xs text-muted-foreground tabular-nums"
                                    >{{ o.count }}</span
                                >
                            </button>
                        </li>
                    </ul>
                </section>
            </div>
            <div
                class="flex items-center justify-between border-t border-border px-4 py-2.5"
            >
                <span class="text-xs text-muted-foreground"
                    >Los números cambian según los demás filtros.</span
                >
                <button
                    type="button"
                    :disabled="!activeCount"
                    class="rounded-md px-2 py-1 text-sm font-medium text-foreground transition-colors hover:bg-muted disabled:opacity-40"
                    @click="emit('clear')"
                >
                    Quitar filtros
                </button>
            </div>
        </PopoverContent>
    </Popover>
</template>
