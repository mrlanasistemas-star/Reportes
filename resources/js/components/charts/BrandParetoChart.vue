<script setup lang="ts">
import { onClickOutside, useElementSize } from '@vueuse/core';
import { computed, ref, useTemplateRef } from 'vue';
import ChartTooltip from './BrandChartTooltip.vue';
import type { ChartTooltipRow } from './BrandChartTooltip.vue';

const numberFormatter = new Intl.NumberFormat('es-MX', {
    maximumFractionDigits: 2,
});
const compactFormatter = new Intl.NumberFormat('es-MX', {
    notation: 'compact',
    maximumFractionDigits: 1,
});

function formatNumber(value: number): string {
    return numberFormatter.format(value);
}

function formatCompact(value: number): string {
    return Math.abs(value) < 1000
        ? numberFormatter.format(value)
        : compactFormatter.format(value);
}

/**
 * (Copied from Chat Manager, same look as Mesa de Control there.)
 * Classic Pareto chart in SVG (no chart library): bars in descending order
 * on the left axis, the cumulative share as a line with markers on the
 * right axis (0–100 %), a dashed 80 % reference, and a dashed vertical
 * line at the cut category (the first one whose cumulative share reaches
 * 80 %) with its marker and percentage. The group up to the cut is painted
 * lime over a light band; the rest, cyan (the palette of the official sheets).
 *
 * The values come computed from the server (share and cumulative with full
 * precision); the chart only draws them. With many categories it keeps a
 * readable width per bar and scrolls inside its card; long labels rotate.
 * Pointer and keyboard (←/→, Inicio/Fin) show the value, the share and
 * the cumulative share of each category.
 */
export type ParetoChartItem = {
    key: string;
    label: string;
    value: number;
    share: number;
    cumulative: number;
    in_group: boolean;
};

const props = withDefaults(
    defineProps<{
        items: ParetoChartItem[];
        /** 1-based position of the cut category (null: no cut). */
        cutPosition: number | null;
        /** Title of the left axis («Solicitudes procesadas»). */
        valueLabel: string;
        /** Accessible summary of the chart. */
        description: string;
        /** Formats a value for labels and the readout. */
        format?: (value: number) => string;
        /** Reference line of the cut (80 by default). */
        threshold?: number;
        /** Height of the plot area in px (labels aside). */
        plotHeight?: number;
    }>(),
    { format: undefined, threshold: 80, plotHeight: 250 },
);

const root = useTemplateRef<HTMLElement>('root');
const scroller = useTemplateRef<HTMLElement>('scroller');
const { width: measured } = useElementSize(root);

function value(amount: number): string {
    return props.format ? props.format(amount) : formatNumber(amount);
}

function pct(amount: number): string {
    return `${new Intl.NumberFormat('es-MX', { maximumFractionDigits: 2 }).format(amount)}%`;
}

const compact = computed(() => (measured.value || 800) < 560);
const minBand = computed(() => (compact.value ? 24 : 56));

function shortLabel(label: string): string {
    return label.length > 18 ? `${label.slice(0, 17)}…` : label;
}

const longestLabel = computed(() =>
    Math.max(0, ...props.items.map((item) => shortLabel(item.label).length)),
);

const pad = computed(() => ({
    top: 40,
    right: compact.value ? 38 : 64,
    left: compact.value ? 36 : 64,
    bottom: 0,
}));

const width = computed(() =>
    Math.max(
        Math.round(measured.value || 800),
        pad.value.left + pad.value.right + props.items.length * minBand.value,
    ),
);

const band = computed(
    () =>
        (width.value - pad.value.left - pad.value.right) /
        Math.max(1, props.items.length),
);

/** Labels rotate when they do not fit their band. */
const rotate = computed(() => longestLabel.value * 6.4 + 10 > band.value);

const labelSpace = computed(() =>
    rotate.value ? Math.min(110, longestLabel.value * 6.4 * 0.7 + 24) : 30,
);

const plotHeight = computed(() =>
    compact.value ? Math.min(210, props.plotHeight) : props.plotHeight,
);
const height = computed(
    () => pad.value.top + plotHeight.value + labelSpace.value,
);
const baseline = computed(() => pad.value.top + plotHeight.value);

const step = computed(() => {
    const top = Math.max(1, ...props.items.map((item) => item.value));
    const raw = top / 4;
    const magnitude = 10 ** Math.floor(Math.log10(raw));
    const nice =
        [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10].find(
            (factor) => factor * magnitude >= raw,
        ) ?? 10;

    return nice * magnitude;
});
const leftMax = computed(() => step.value * 4);
const leftTicks = computed(() => [0, 1, 2, 3, 4].map((i) => i * step.value));
const rightTicks = [0, 20, 40, 60, 80, 100];

function yLeft(amount: number): number {
    return baseline.value - (amount / leftMax.value) * plotHeight.value;
}

function yRight(percent: number): number {
    return baseline.value - (Math.min(100, percent) / 100) * plotHeight.value;
}

function cx(index: number): number {
    return pad.value.left + band.value * index + band.value / 2;
}

const barWidth = computed(() => Math.min(64, band.value * 0.62));

const cutIndex = computed(() =>
    props.cutPosition === null ? -1 : props.cutPosition - 1,
);

const groupBand = computed(() => {
    const count = props.items.filter((item) => item.in_group).length;

    return count === 0
        ? null
        : { x: pad.value.left, width: band.value * count };
});

const linePath = computed(() =>
    props.items
        .map(
            (item, index) =>
                `${index === 0 ? 'M' : 'L'}${cx(index).toFixed(1)},${yRight(item.cumulative).toFixed(1)}`,
        )
        .join(' '),
);

const cut = computed(() => {
    const item = props.items[cutIndex.value];

    return item
        ? {
              item,
              x: cx(cutIndex.value),
              y: yRight(item.cumulative),
              text: pct(item.cumulative),
          }
        : null;
});

const thresholdY = computed(() => yRight(props.threshold));

/* ---------- Readout (pointer and keyboard) */

const active = ref<number | null>(null);
const fromKeyboard = ref(false);

function show(index: number, keyboard = false): void {
    fromKeyboard.value = keyboard;
    active.value = index;

    if (keyboard && scroller.value) {
        const x = cx(index);
        const view = scroller.value;

        if (
            x < view.scrollLeft + 40 ||
            x > view.scrollLeft + view.clientWidth - 40
        ) {
            view.scrollTo({ left: Math.max(0, x - view.clientWidth / 2) });
        }
    }
}

function onKeydown(event: KeyboardEvent): void {
    const last = props.items.length - 1;
    const current = active.value ?? -1;
    let next: number | undefined;

    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        next = Math.min(last, current + 1);
    } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        next = Math.max(0, current - 1);
    } else if (event.key === 'Home') {
        next = 0;
    } else if (event.key === 'End') {
        next = last;
    }

    if (next === undefined || last < 0) {
        return;
    }

    event.preventDefault();
    show(next, true);
}

onClickOutside(root, () => (active.value = null));

const anchor = computed(() => {
    if (active.value === null) {
        return { x: 0, y: 0 };
    }

    const item = props.items[active.value];
    const offset = scroller.value?.scrollLeft ?? 0;

    return {
        x: cx(active.value) - offset,
        y: Math.max(
            0,
            Math.min(yLeft(item?.value ?? 0), yRight(item?.cumulative ?? 0)) -
                112,
        ),
    };
});

const readout = computed<{ title: string; rows: ChartTooltipRow[] } | null>(
    () => {
        const item = active.value === null ? null : props.items[active.value];

        if (!item) {
            return null;
        }

        return {
            title: `${active.value! + 1}. ${item.label}`,
            rows: [
                {
                    key: 'value',
                    name: item.in_group ? 'grupo hasta el corte' : 'resto',
                    value: value(item.value),
                    color: item.in_group
                        ? 'var(--pareto-group)'
                        : 'var(--pareto-rest)',
                    shape: 'square',
                },
                {
                    key: 'share',
                    name: 'participación',
                    value: pct(item.share),
                    color: 'transparent',
                    shape: 'square',
                },
                {
                    key: 'cumulative',
                    name: 'acumulado',
                    value: pct(item.cumulative),
                    color: 'var(--pareto-line)',
                    shape: 'line',
                },
            ],
        };
    },
);

const announcement = computed(() =>
    readout.value && fromKeyboard.value
        ? `${readout.value.title}: ${readout.value.rows.map((row) => `${row.value} ${row.name}`).join(', ')}`
        : '',
);
</script>

<template>
    <div ref="root" class="pareto relative" data-pareto-chart>
        <div
            ref="scroller"
            class="overflow-x-auto overscroll-x-contain rounded-lg pb-1 outline-none focus-visible:ring-2 focus-visible:ring-ring"
            tabindex="0"
            role="img"
            :aria-label="description"
            @keydown="onKeydown"
            @focus="active === null && items.length > 0 && show(0, true)"
            @blur="active = null"
        >
            <svg
                :viewBox="`0 0 ${width} ${height}`"
                :width="width"
                :height="height"
                class="block"
                aria-hidden="true"
                @pointerleave="active = null"
            >
                <!-- Light band behind the group up to the cut. -->
                <rect
                    v-if="groupBand"
                    :x="groupBand.x"
                    :y="pad.top - 8"
                    :width="groupBand.width"
                    :height="plotHeight + 8"
                    fill="var(--pareto-band)"
                    rx="4"
                />

                <!-- Grid and left axis (count). -->
                <g>
                    <template v-for="tick in leftTicks" :key="`l${tick}`">
                        <line
                            :x1="pad.left"
                            :x2="width - pad.right"
                            :y1="yLeft(tick)"
                            :y2="yLeft(tick)"
                            :stroke="
                                tick === 0
                                    ? 'var(--chart-axis)'
                                    : 'var(--chart-grid)'
                            "
                            :stroke-opacity="tick === 0 ? 0.6 : 1"
                        />
                        <text
                            :x="pad.left - 8"
                            :y="yLeft(tick)"
                            text-anchor="end"
                            dominant-baseline="middle"
                            class="fill-muted-foreground text-[11px] tabular-nums"
                        >
                            {{ formatCompact(tick) }}
                        </text>
                    </template>
                    <text
                        v-if="!compact"
                        :transform="`translate(14 ${pad.top + plotHeight / 2}) rotate(-90)`"
                        text-anchor="middle"
                        class="fill-foreground text-[11px] font-semibold"
                    >
                        {{ valueLabel }}
                    </text>
                </g>

                <!-- Right axis (cumulative %). -->
                <g>
                    <text
                        v-for="tick in rightTicks"
                        :key="`r${tick}`"
                        :x="width - pad.right + 8"
                        :y="yRight(tick)"
                        dominant-baseline="middle"
                        class="text-[11px] tabular-nums"
                        :class="
                            tick === threshold
                                ? 'font-semibold'
                                : 'fill-muted-foreground'
                        "
                        :fill="
                            tick === threshold ? 'var(--pareto-cut)' : undefined
                        "
                    >
                        {{ tick }}%
                    </text>
                    <text
                        v-if="!compact"
                        :transform="`translate(${width - 12} ${pad.top + plotHeight / 2}) rotate(-90)`"
                        text-anchor="middle"
                        class="text-[11px] font-semibold"
                        fill="var(--pareto-line)"
                    >
                        % acumulado
                    </text>
                </g>

                <!-- Bars with their values. -->
                <g
                    v-for="(item, index) in items"
                    :key="item.key"
                    @pointerenter="show(index)"
                    @pointerdown="show(index)"
                >
                    <rect
                        :x="cx(index) - band / 2"
                        :y="pad.top - 8"
                        :width="band"
                        :height="plotHeight + 8 + labelSpace"
                        :fill="
                            active === index
                                ? 'color-mix(in oklch, var(--muted) 55%, transparent)'
                                : 'transparent'
                        "
                    />
                    <rect
                        class="pareto-bar"
                        :style="{ '--i': Math.min(index, 12) }"
                        :x="cx(index) - barWidth / 2"
                        :y="yLeft(item.value)"
                        :width="barWidth"
                        :height="
                            Math.max(
                                item.value > 0 ? 2 : 0,
                                baseline - yLeft(item.value),
                            )
                        "
                        rx="3"
                        :fill="
                            item.in_group
                                ? 'var(--pareto-group)'
                                : 'var(--pareto-rest)'
                        "
                        :stroke="
                            item.in_group
                                ? 'var(--pareto-group-edge)'
                                : 'var(--pareto-rest-edge)'
                        "
                        stroke-width="1"
                    />
                    <text
                        v-if="!rotate"
                        :x="cx(index)"
                        :y="baseline + 18"
                        text-anchor="middle"
                        class="fill-foreground text-[11px] font-medium"
                    >
                        {{ shortLabel(item.label) }}
                    </text>
                    <text
                        v-else
                        :transform="`translate(${cx(index) + 4} ${baseline + 12}) rotate(-40)`"
                        text-anchor="end"
                        class="fill-foreground text-[11px] font-medium"
                    >
                        {{ shortLabel(item.label) }}
                    </text>
                </g>

                <!-- 80 % reference. -->
                <line
                    :x1="pad.left"
                    :x2="width - pad.right"
                    :y1="thresholdY"
                    :y2="thresholdY"
                    stroke="var(--pareto-cut)"
                    stroke-width="1.5"
                    stroke-dasharray="6 4"
                />

                <!-- Vertical line at the cut category. -->
                <line
                    v-if="cut"
                    :x1="cut.x"
                    :x2="cut.x"
                    :y1="cut.y"
                    :y2="baseline"
                    stroke="var(--pareto-cut)"
                    stroke-width="1.5"
                    stroke-dasharray="5 4"
                />

                <!-- Cumulative line with markers. -->
                <path
                    v-if="items.length > 1"
                    class="pareto-line"
                    :d="linePath"
                    fill="none"
                    stroke="var(--pareto-line)"
                    stroke-width="2.5"
                    stroke-linejoin="round"
                    stroke-linecap="round"
                    pathLength="1"
                />
                <circle
                    v-for="(item, index) in items"
                    :key="`p${item.key}`"
                    :cx="cx(index)"
                    :cy="yRight(item.cumulative)"
                    :r="active === index ? 5 : 3.75"
                    fill="var(--card)"
                    stroke="var(--pareto-line)"
                    stroke-width="2"
                    class="pointer-events-none"
                />
                <text
                    v-if="
                        items.length > 1 &&
                        cutIndex !== items.length - 1 &&
                        items[items.length - 1]!.cumulative < 99.995
                    "
                    :x="cx(items.length - 1)"
                    :y="yRight(items[items.length - 1]!.cumulative) + 18"
                    text-anchor="middle"
                    class="text-[11px] font-semibold tabular-nums"
                    fill="var(--pareto-line)"
                >
                    {{ pct(items[items.length - 1]!.cumulative) }}
                </text>

                <!-- Cut marker and its label. -->
                <g v-if="cut" class="pointer-events-none">
                    <circle
                        :cx="cut.x"
                        :cy="cut.y"
                        r="7"
                        fill="var(--card)"
                        stroke="var(--pareto-cut)"
                        stroke-width="3"
                    />
                    <rect
                        :x="cut.x - (cut.text.length * 7.6 + 14) / 2"
                        :y="Math.max(2, cut.y - 38)"
                        :width="cut.text.length * 7.6 + 14"
                        height="22"
                        rx="5"
                        fill="var(--card)"
                        stroke="color-mix(in oklch, var(--pareto-cut) 40%, transparent)"
                    />
                    <text
                        :x="cut.x"
                        :y="Math.max(2, cut.y - 38) + 15"
                        text-anchor="middle"
                        class="text-[13px] font-bold tabular-nums"
                        fill="var(--pareto-cut)"
                    >
                        {{ cut.text }}
                    </text>
                </g>
                <!-- Value labels on top of every line (the cut one beside its dashed line). -->
                <text
                    v-for="(item, index) in items"
                    :key="`v${item.key}`"
                    :x="index === cutIndex ? cx(index) + 5 : cx(index)"
                    :y="
                        index === cutIndex
                            ? Math.min(
                                  baseline - 4,
                                  Math.max(
                                      yLeft(item.value) + 14,
                                      cut ? cut.y + 22 : 0,
                                  ),
                              )
                            : yLeft(item.value) - 6
                    "
                    :text-anchor="index === cutIndex ? 'start' : 'middle'"
                    class="pointer-events-none fill-foreground font-semibold tabular-nums"
                    :class="compact ? 'text-[10px]' : 'text-[12px]'"
                    paint-order="stroke"
                    stroke="var(--card)"
                    stroke-width="3"
                >
                    {{ value(item.value) }}
                </text>
            </svg>
        </div>

        <ChartTooltip
            v-if="readout && active !== null"
            :title="readout.title"
            :rows="readout.rows"
            :x="anchor.x"
            :y="anchor.y"
            :container-width="measured || width"
            side="center"
        />
        <p class="sr-only" aria-live="polite">{{ announcement }}</p>
    </div>
</template>

<style scoped>
.pareto {
    /* The palette of the official sheets: lime group, cyan rest, teal line. */
    --pareto-group: #8fd147;
    --pareto-group-edge: color-mix(in oklch, #8fd147 80%, black);
    --pareto-band: color-mix(in oklch, #8fd147 10%, transparent);
    --pareto-rest: #6fd0e2;
    --pareto-rest-edge: color-mix(in oklch, #6fd0e2 80%, black);
    --pareto-line: #1f6170;
    --pareto-cut: #b03a3a;
    --chart-grid: color-mix(in oklch, var(--border) 70%, transparent);
    --chart-axis: var(--muted-foreground);
}

:global(.dark) .pareto {
    --pareto-band: color-mix(in oklch, #8fd147 12%, transparent);
    --pareto-line: #7fd3e3;
    --pareto-cut: #e06a6a;
}

.pareto-bar {
    transform-box: fill-box;
    transform-origin: bottom;
    animation: pareto-grow 240ms cubic-bezier(0.22, 1, 0.36, 1) backwards;
    animation-delay: calc(var(--i, 0) * 22ms);
}

.pareto-line {
    stroke-dasharray: 1;
    animation: pareto-draw 320ms cubic-bezier(0.22, 1, 0.36, 1) backwards;
    animation-delay: 120ms;
}

@keyframes pareto-grow {
    from {
        transform: scaleY(0);
    }
}

@keyframes pareto-draw {
    from {
        stroke-dashoffset: 1;
    }
}
</style>
