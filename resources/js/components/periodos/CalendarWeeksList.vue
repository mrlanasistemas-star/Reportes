<script setup lang="ts">
/**
 * CalendarWeeksList — bloque «Semanas calendario por mes» del listado de
 * Periodos: un renglón desplegable por mes con sus semanas base en una tabla.
 *
 * Se usa en pages/Periodos/Index. Las semanas son material de consulta: solo
 * el primer mes del listado empieza abierto para que la página no sea un muro
 * de filas.
 *
 * Props:
 * - groups: semanas agrupadas por mes calendario, ya ordenadas.
 */
import { ChevronRight } from 'lucide-vue-next';
import { ref } from 'vue';
import {
    formatRange,
    formatShortDate,
    getPeriodTitle,
} from '@/components/periodos/periodFormat';
import type { PeriodGroup } from '@/components/periodos/periodFormat';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    groups: PeriodGroup[];
}>();

/** Estado explícito de colapso por grupo de semanas (clave del grupo → colapsado). */
const collapsed = ref<Record<string, boolean>>({});

/**
 * Indica si un grupo de semanas está colapsado: usa el estado explícito si existe; si no,
 * solo el primer grupo del listado empieza abierto.
 *
 * @param key Clave del grupo.
 * @returns `true` si está colapsado.
 */
function isCollapsed(key: string) {
    const explicit = collapsed.value[key];

    if (explicit !== undefined) {
        return explicit;
    }

    return props.groups[0]?.key !== key;
}

/**
 * Alterna el colapso de un grupo de semanas.
 *
 * @param key Clave del grupo (año-mes-título).
 */
function toggle(key: string) {
    collapsed.value[key] = !isCollapsed(key);
}
</script>

<template>
    <ul class="divide-y divide-border">
        <li v-for="group in groups" :key="group.key">
            <Button
                variant="ghost"
                class="h-auto w-full justify-start gap-3 rounded-none px-5 py-3 text-left font-normal whitespace-normal active:scale-100 has-[>svg]:px-5"
                :aria-expanded="!isCollapsed(group.key)"
                @click="toggle(group.key)"
            >
                <ChevronRight
                    class="size-4 shrink-0 text-muted-foreground transition-transform duration-150"
                    :class="isCollapsed(group.key) ? '' : 'rotate-90'"
                    aria-hidden="true"
                />
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold text-foreground">
                        {{ group.title }}
                    </span>
                    <span
                        class="block text-xs text-muted-foreground tabular-nums"
                    >
                        {{ group.periods.length }} semana(s) generadas
                        <template v-if="group.periods.length">
                            · Rango:
                            {{ formatShortDate(group.periods[0]?.start_date) }}
                            al
                            {{
                                formatShortDate(
                                    group.periods[group.periods.length - 1]
                                        ?.end_date,
                                )
                            }}
                        </template>
                    </span>
                </span>
                <span
                    class="shrink-0 text-xs font-medium text-muted-foreground"
                >
                    {{ isCollapsed(group.key) ? 'Ver semanas' : 'Ocultar' }}
                </span>
            </Button>

            <div
                v-show="!isCollapsed(group.key)"
                class="app-table-content border-t border-border"
            >
                <table class="app-table min-w-[720px]">
                    <thead>
                        <tr>
                            <th class="w-32">Semana</th>
                            <th>Rango</th>
                            <th class="w-32">Inicio</th>
                            <th class="w-32">Fin</th>
                            <th class="w-32">Tipo</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="period in group.periods" :key="period.id">
                            <td class="font-medium whitespace-nowrap">
                                {{ getPeriodTitle(period) }}
                            </td>
                            <td class="whitespace-nowrap text-muted-foreground">
                                {{
                                    formatRange(
                                        period.start_date,
                                        period.end_date,
                                    )
                                }}
                            </td>
                            <td class="whitespace-nowrap">
                                {{ formatShortDate(period.start_date) }}
                            </td>
                            <td class="whitespace-nowrap">
                                {{ formatShortDate(period.end_date) }}
                            </td>
                            <td class="text-xs text-muted-foreground">
                                Semana base
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </li>
    </ul>
</template>
