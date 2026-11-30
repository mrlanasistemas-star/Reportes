<script setup lang="ts">
/**
 * OkrPlacementWeeksTable — tabla "Colocación semanal" en pages/Okr/Show
 * (15-oct-2026): una fila por semana con periodo, archivo, total, gestores y
 * estado. "Desglose" expande cuánto colocó cada gestor (contado una sola vez)
 * y qué quedó sin atribución o excluido. Al inicio solo muestra las semanas
 * cargadas, la actual y la siguiente.
 *
 * Props:
 * - objectiveId: id del OKR.
 * - weeks: semanas del plazo con su estado de carga.
 * - currentWeek: número de la semana en curso.
 * - canUpload: permite cargar o reemplazar archivos.
 * - isChild: true en un OKR individual (muestra la colocación del gestor).
 *
 * Emits:
 * - upload(week): cargar o reemplazar el archivo de esa semana.
 */
import { ChevronDown, Eye, Loader2, RefreshCw, Upload } from 'lucide-vue-next';
import { computed, reactive, ref } from 'vue';
import { initialsOf } from '@/components/okr/wizard/okrWizard';
import { formatCurrency, formatFriendlyDate } from '@/lib/okrFormat';
import { okrRequest } from '@/lib/okrHttp';

const props = defineProps<{
    objectiveId: number;
    weeks: any[];
    currentWeek: number;
    canUpload: boolean;
    isChild: boolean;
}>();
const emit = defineEmits<{ upload: [week: any] }>();

/** Si se muestran todas las semanas o solo las relevantes (cargadas, la actual y la siguiente). */
const showAll = ref(false);
/** Semanas visibles según showAll. */
const visibleWeeks = computed(() =>
    showAll.value
        ? props.weeks
        : props.weeks.filter(
              (w: any) => w.uploaded || w.week_number <= props.currentWeek + 1,
          ),
);
/** Número de semanas ocultas (futuras sin archivo). */
const hiddenCount = computed(
    () =>
        props.weeks.length -
        props.weeks.filter(
            (w: any) => w.uploaded || w.week_number <= props.currentWeek + 1,
        ).length,
);

/** Desglose cargado por número de semana (undefined = plegado). */
const expanded = reactive<
    Record<
        number,
        { loading: boolean; data: any | null; error: string | null } | undefined
    >
>({});

/**
 * Pliega el desglose de la semana o lo carga desde el servidor y lo despliega.
 * @param week número de semana.
 */
async function toggle(week: number) {
    if (expanded[week]) {
        expanded[week] = undefined;

        return;
    }

    expanded[week] = { loading: true, data: null, error: null };
    const res = await okrRequest(
        `/okr/${props.objectiveId}/placement-weeks/${week}`,
    );
    expanded[week] = {
        loading: false,
        data: res.ok ? res.data : null,
        error: res.ok ? null : res.message,
    };
}

/**
 * Etiqueta y color del estado de la semana (completo, parcial, pendiente,
 * falta archivo, en curso o próxima).
 * @param w semana.
 */
function status(w: any): { label: string; class: string } {
    if (w.uploaded) {
        // 4.6: un gestor ausente de un reporte parcial queda PENDIENTE (nunca $0).
        if (props.isChild && w.counted_amount === null) {
            return {
                label: 'Pendiente · no aparece en el reporte parcial',
                class: 'border-warning-border bg-warning-soft text-warning',
            };
        }

        return w.declared_complete === true || w.coverage_status === 'full'
            ? {
                  label: 'Reporte completo',
                  class: 'border-success-border bg-success-soft text-success',
              }
            : {
                  label: 'Reporte parcial',
                  class: 'border-info-border bg-info-soft text-info',
              };
    }

    if (w.week_number < props.currentWeek) {
        return {
            label: 'Falta archivo',
            class: 'border-warning-border bg-warning-soft text-warning',
        };
    }

    if (w.week_number === props.currentWeek) {
        return {
            label: 'En curso',
            class: 'border-success-border bg-selected text-primary',
        };
    }

    return {
        label: 'Próxima',
        class: 'border-border bg-muted text-muted-foreground',
    };
}
</script>

<template>
    <div class="app-table-content">
        <table class="app-table min-w-[760px] text-[13px]">
            <thead>
                <tr>
                    <th>Semana</th>
                    <th>Periodo</th>
                    <th>Archivo</th>
                    <th class="text-right">
                        {{
                            isChild ? 'Colocación del gestor' : 'Total sucursal'
                        }}
                    </th>
                    <th v-if="!isChild" class="text-center">Gestores</th>
                    <th v-if="!isChild" class="text-right">No atribuible</th>
                    <th>Estado</th>
                    <th class="text-right">Acción</th>
                </tr>
            </thead>
            <tbody>
                <template v-for="w in visibleWeeks" :key="w.week_number">
                    <tr
                        :class="
                            w.week_number === currentWeek
                                ? 'bg-selected/50'
                                : ''
                        "
                    >
                        <td class="font-medium text-foreground">
                            S{{ w.week_number }}
                        </td>
                        <td class="whitespace-nowrap text-muted-foreground">
                            {{ formatFriendlyDate(w.week_start) }} –
                            {{ formatFriendlyDate(w.week_end) }}
                        </td>
                        <td class="max-w-[200px]">
                            <span
                                v-if="w.uploaded"
                                class="block truncate text-foreground"
                                :title="w.original_filename"
                                >{{ w.original_filename }}</span
                            >
                            <span
                                v-if="w.from_branch_file"
                                class="text-[11px] text-muted-foreground"
                                >archivo de la sucursal</span
                            >
                            <span
                                v-if="!w.uploaded"
                                class="text-muted-foreground"
                                >—</span
                            >
                        </td>
                        <td class="text-right text-foreground tabular-nums">
                            <template v-if="!w.uploaded">—</template>
                            <span
                                v-else-if="isChild && w.counted_amount === null"
                                class="text-[11px] font-semibold text-warning"
                                >Sin dato</span
                            >
                            <template v-else>{{
                                formatCurrency(
                                    w.counted_amount ?? w.total_amount,
                                )
                            }}</template>
                        </td>
                        <td v-if="!isChild" class="text-center">
                            {{ w.uploaded ? w.gestores_count : '—' }}
                        </td>
                        <td
                            v-if="!isChild"
                            class="text-right"
                            :class="
                                w.unattributed_amount
                                    ? 'font-semibold text-warning'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{
                                w.uploaded
                                    ? formatCurrency(w.unattributed_amount ?? 0)
                                    : '—'
                            }}
                        </td>
                        <td>
                            <span
                                class="inline-flex rounded-sm border px-1.5 py-0.5 text-xs font-medium whitespace-nowrap"
                                :class="status(w).class"
                                >{{ status(w).label }}</span
                            >
                        </td>
                        <td class="text-right">
                            <div class="flex justify-end gap-1.5">
                                <button
                                    v-if="w.uploaded"
                                    type="button"
                                    class="inline-flex h-7 items-center gap-1 rounded-md border border-border bg-card px-2 text-xs font-medium text-foreground transition-colors duration-150 hover:bg-hover"
                                    @click="toggle(w.week_number)"
                                >
                                    <Eye class="size-3.5" /> Desglose
                                    <ChevronDown
                                        class="size-3 transition-colors"
                                        :class="
                                            expanded[w.week_number]
                                                ? 'rotate-180'
                                                : ''
                                        "
                                    />
                                </button>
                                <button
                                    v-if="
                                        canUpload &&
                                        !w.uploaded &&
                                        w.week_number <= currentWeek
                                    "
                                    type="button"
                                    class="inline-flex h-7 items-center gap-1 rounded-md border border-border bg-card px-2 text-xs font-medium text-primary transition-colors duration-150 hover:bg-selected"
                                    @click="emit('upload', w)"
                                >
                                    <Upload class="size-3.5" /> Cargar
                                    colocación
                                </button>
                                <button
                                    v-if="
                                        canUpload &&
                                        w.uploaded &&
                                        !w.from_branch_file
                                    "
                                    type="button"
                                    class="inline-flex h-7 items-center gap-1 rounded-md px-2 text-xs font-medium text-muted-foreground transition-colors duration-150 hover:bg-hover hover:text-foreground"
                                    @click="emit('upload', w)"
                                >
                                    <RefreshCw class="size-3.5" /> Reemplazar
                                </button>
                            </div>
                        </td>
                    </tr>
                    <!-- Fila de desglose por gestor -->
                    <tr
                        v-if="expanded[w.week_number]"
                        class="bg-muted/30 hover:bg-hover"
                    >
                        <td :colspan="isChild ? 6 : 8" class="px-4 py-3">
                            <div
                                v-if="expanded[w.week_number]?.loading"
                                class="flex items-center gap-2 text-muted-foreground"
                            >
                                <Loader2 class="size-4 animate-spin" /> Cargando
                                desglose…
                            </div>
                            <p
                                v-else-if="expanded[w.week_number]?.error"
                                class="text-danger"
                            >
                                {{ expanded[w.week_number]?.error }}
                            </p>
                            <div
                                v-else-if="expanded[w.week_number]?.data"
                                class="animate-in space-y-2 duration-200 fade-in"
                            >
                                <p
                                    v-if="
                                        !expanded[w.week_number]?.data.rows
                                            .length
                                    "
                                    class="rounded-lg border border-dashed border-border bg-background px-3 py-2 text-muted-foreground"
                                >
                                    {{
                                        expanded[w.week_number]?.data.upload
                                            ?.declared_complete === true ||
                                        expanded[w.week_number]?.data.upload
                                            ?.coverage_status === 'full'
                                            ? 'Este gestor no aparece en el reporte completo de la semana: su colocación de la semana es $0.00.'
                                            : 'Este gestor no aparece en el reporte parcial de la semana: su colocación queda pendiente hasta cargar el reporte completo (no se registra en cero).'
                                    }}
                                </p>
                                <div
                                    class="grid grid-cols-1 gap-1.5 sm:grid-cols-2 lg:grid-cols-3"
                                >
                                    <div
                                        v-for="r in expanded[w.week_number]
                                            ?.data.rows"
                                        :key="r.employee_id ?? r.name"
                                        class="flex items-center gap-2 rounded-lg border border-border bg-card px-2.5 py-1.5"
                                    >
                                        <span
                                            class="flex size-7 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold"
                                            :class="
                                                r.attributed
                                                    ? 'bg-muted text-muted-foreground ring-1 ring-border'
                                                    : 'bg-muted text-muted-foreground'
                                            "
                                            >{{ initialsOf(r.name) }}</span
                                        >
                                        <div class="min-w-0 flex-1">
                                            <p
                                                class="truncate font-medium text-foreground"
                                            >
                                                {{ r.name }}
                                            </p>
                                            <p
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                {{ r.movements }} mov.<template
                                                    v-if="r.duplicates"
                                                >
                                                    ·
                                                    {{ r.duplicates }}
                                                    repetido(s)
                                                    excluidos</template
                                                ><template
                                                    v-if="r.child_objective_id"
                                                >
                                                    · con OKR
                                                    individual</template
                                                ><template v-if="!r.attributed">
                                                    · pendiente de atribución
                                                    (no suma a ningún
                                                    gestor)</template
                                                >
                                            </p>
                                            <p
                                                v-if="r.pending_reason"
                                                class="text-[11px] text-warning"
                                                :title="r.pending_reason"
                                            >
                                                {{ r.pending_reason }}
                                            </p>
                                        </div>
                                        <span
                                            class="font-medium tabular-nums"
                                            >{{
                                                formatCurrency(r.amount)
                                            }}</span
                                        >
                                    </div>
                                </div>
                                <p class="text-[11px] text-muted-foreground">
                                    Excluidos — otra sucursal:
                                    {{
                                        expanded[w.week_number]?.data.upload
                                            .rows_other_branch ?? 0
                                    }}
                                    · cancelados:
                                    {{
                                        expanded[w.week_number]?.data.upload
                                            .rows_cancelled ?? 0
                                    }}
                                    · fuera del plazo:
                                    {{
                                        expanded[w.week_number]?.data.upload
                                            .rows_out_of_objective_range ?? 0
                                    }}
                                    · repetidos de semanas previas:
                                    {{
                                        expanded[w.week_number]?.data.upload
                                            .rows_duplicated ?? 0
                                    }}. Cargado por
                                    {{
                                        expanded[w.week_number]?.data.upload
                                            .uploaded_by ?? '—'
                                    }}.
                                </p>
                            </div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <button
            v-if="hiddenCount > 0"
            type="button"
            class="w-full rounded-b-xl border-t border-border py-2.5 text-xs font-medium text-primary transition-colors duration-150 hover:bg-hover"
            @click="showAll = !showAll"
        >
            {{
                showAll
                    ? 'Ocultar semanas futuras'
                    : 'Ver las ' +
                      hiddenCount +
                      ' semanas restantes del periodo'
            }}
        </button>
    </div>
</template>
