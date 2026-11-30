<script setup lang="ts">
/**
 * CalendarWeeksList — semanas calendario (semanas base) como un calendario
 * compacto: una fila por mes con sus semanas en chips. Cada chip dice a qué mes
 * operativo pertenece (P06) o si sigue libre, para ver de un vistazo qué falta
 * agrupar.
 *
 * Se usa en pages/Periodos/Index (dentro de una sección colapsable).
 *
 * Props:
 * - groups: semanas agrupadas por mes calendario, ya ordenadas.
 * - assignedCode: id de semana → código del mes operativo que la usa.
 */
import { formatDayMonth } from '@/components/periodos/periodFormat';
import type { PeriodGroup } from '@/components/periodos/periodFormat';

defineProps<{
    groups: PeriodGroup[];
    assignedCode: Record<number, string>;
}>();

/**
 * Rango corto de una semana: «1–7 jun» o «29 jun – 5 jul» si cruza de mes.
 *
 * @param start Fecha inicial ISO.
 * @param end   Fecha final ISO.
 */
function weekRange(start?: string | null, end?: string | null) {
    const a = formatDayMonth(start);
    const b = formatDayMonth(end);
    const [dayA, monthA] = a.split(' ');
    const [dayB, monthB] = b.split(' ');

    if (monthA && monthA === monthB) {
        return `${dayA}–${dayB} ${monthB}`;
    }

    return `${a} – ${b}`;
}
</script>

<template>
    <div>
        <div
            class="flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-border px-4 py-2.5 text-xs text-muted-foreground sm:px-5"
        >
            <span class="inline-flex items-center gap-1.5">
                <span
                    class="size-3 rounded-[3px] border border-primary/25 bg-selected"
                    aria-hidden="true"
                />
                En un mes operativo
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span
                    class="size-3 rounded-[3px] border border-dashed border-muted-foreground/50 bg-card"
                    aria-hidden="true"
                />
                Libre
            </span>
        </div>

        <ul class="divide-y divide-border">
            <li
                v-for="group in groups"
                :key="group.key"
                class="grid gap-2 px-4 py-3 sm:px-5 lg:grid-cols-[8rem_minmax(0,1fr)] lg:items-start lg:gap-6"
            >
                <p class="pt-1 text-sm font-semibold text-foreground">
                    {{ group.title }}
                </p>
                <ul class="flex flex-wrap gap-1.5">
                    <li
                        v-for="week in group.periods"
                        :key="week.id"
                        class="flex w-[9.5rem] items-baseline gap-1.5 rounded-md border px-2 py-1 text-xs tabular-nums"
                        :class="
                            assignedCode[week.id]
                                ? 'border-primary/20 bg-selected'
                                : 'border-dashed border-muted-foreground/40 bg-card'
                        "
                        :title="
                            assignedCode[week.id]
                                ? `Semana ${week.sequence} · en ${assignedCode[week.id]}`
                                : `Semana ${week.sequence} · libre`
                        "
                    >
                        <span class="font-semibold text-foreground"
                            >S{{ week.sequence }}</span
                        >
                        <span class="text-muted-foreground">{{
                            weekRange(week.start_date, week.end_date)
                        }}</span>
                        <span
                            v-if="assignedCode[week.id]"
                            class="ml-auto text-[11px] font-semibold text-primary"
                            >{{ assignedCode[week.id] }}</span
                        >
                    </li>
                </ul>
            </li>
        </ul>
    </div>
</template>
