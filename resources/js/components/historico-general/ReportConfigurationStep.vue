<script setup lang="ts">
/**
 * Etapa «Configurar reporte» del flujo Histórico general. Permite elegir el tipo de reporte
 * (simple o comparativo mes vs mes; los periodos no mensuales solo ofrecen simple), el
 * periodo comparable, el alcance (general, por sucursal o por gestor), la sucursal o el
 * colaborador (roster canónico del periodo) y las sucursales operativas incluidas en el
 * reporte general.
 * Props: `period`, `modelValue` (reportConfig, v-model), `periods`, `branches`, `employees`,
 * `canGenerate`. Emits: `update:modelValue` (config completa actualizada) y `next`.
 * No llama rutas; solo actualiza la configuración del padre.
 */
import {
    ArrowLeftRight,
    CircleAlert,
    FileText,
    SlidersHorizontal,
} from 'lucide-vue-next';
import { computed, watch } from 'vue';
import { Button } from '@/components/ui/button';
import SearchableSelect from './SearchableSelect.vue';
import SectionHeader from './SectionHeader.vue';

/** Configuración del reporte compartida con la página (ver reportConfig en historico-general/index.vue). */
interface ReportConfig {
    report_type: string;
    scope: string;
    branch_id: number | null;
    employee_id: number | null;
    compare_period_id: number | null;
    extra_employee_expense_amount: number;
    extra_employee_expense_notes: string;
    included_branch_ids: number[];
}

/** Props: periodo actual, configuración (v-model), catálogos de periodos/sucursales/colaboradores y si el periodo puede generar. */
const props = defineProps<{
    period: any;
    modelValue: ReportConfig;
    periods: any[];
    branches: Array<{ id: number; name: string }>;
    employees: Array<{ id: number; full_name: string; branch_name?: string }>;
    canGenerate: boolean;
}>();
/** `update:modelValue`: nueva configuración; `next`: avanzar a la siguiente etapa. */
const emit = defineEmits<{
    (event: 'update:modelValue', value: ReportConfig): void;
    (event: 'next'): void;
}>();

/**
 * Emite la configuración con los campos indicados sobrescritos (inmutable).
 * @param patch Campos a cambiar.
 */
const update = (patch: Partial<ReportConfig>) =>
    emit('update:modelValue', { ...props.modelValue, ...patch });

/** El alcance es por sucursal. */
const isBranchScope = computed(() => props.modelValue.scope === 'branch');
/** El alcance es por gestor/colaborador. */
const isEmployeeScope = computed(() => props.modelValue.scope === 'employee');
/** El tipo de reporte es comparativo. */
const isComparative = computed(() => props.modelValue.report_type !== 'simple');
/** Hay algún filtro activo (sucursal, gestor o comparativo). */
const hasFilters = computed(
    () => isBranchScope.value || isEmployeeScope.value || isComparative.value,
);

/** Periodos del mismo tipo que el actual (excluyéndolo) para comparar. */
const comparablePeriods = computed(() =>
    props.periods.filter(
        (p) => p.id !== props.period?.id && p.type === props.period?.type,
    ),
);

/** Nombres de las 13 sucursales operativas oficiales. */
const OPERATIVE_BRANCH_NAMES = new Set([
    'ATLACOMULCO',
    'ATLIXCO',
    'CORDOBA',
    'CUERNAVACA',
    'HUAMANTLA',
    'IXTLAHUACA',
    'MIACATLAN',
    'ORIZABA',
    'SAN JUAN DEL RÍO',
    'SAN LUIS POTOSI',
    'TENANGO DEL VALLE',
    'TLAXCALA',
    'TULA',
]);

/** Rutas/nombres que parecen sucursal pero no lo son; nunca se ofrecen. */
const FORBIDDEN_BRANCH_LIKE_ROUTES = new Set([
    '20 DE NOVIEMBRE',
    'ACAJ',
    'AGUASCALIENTES',
    'ALMOLOYA DE JUAREZ',
    'APIX-SUR',
    'APIZ-CEN',
    'CHIHUAHUA',
    'DURANGO',
    'CORPORATIVO',
    'FALSO',
    'NORTE',
]);

/** Sucursales operativas del catálogo (con su id de BD), filtradas por las listas anteriores. */
const operativeBranches = computed(() =>
    props.branches.filter((b) => {
        const name = b.name.trim().toUpperCase();

        return (
            !FORBIDDEN_BRANCH_LIKE_ROUTES.has(name) &&
            OPERATIVE_BRANCH_NAMES.has(name)
        );
    }),
);

/** Opciones del selector de sucursal (alcance sucursal): solo las sucursales incluidas. */
const operativeBranchItems = computed(() =>
    operativeBranches.value
        .filter((b) => props.modelValue.included_branch_ids.includes(b.id))
        .map((b) => ({ id: b.id, label: b.name })),
);

/** Opciones del selector de colaborador (nombre + sucursal como subetiqueta). */
const employeeItems = computed(() =>
    props.employees.map((e) => ({
        id: e.id,
        label: e.full_name,
        sublabel: e.branch_name ?? undefined,
    })),
);

/**
 * Incluye o excluye una sucursal del reporte general.
 * @param branchId Id de la sucursal.
 */
function toggleBranch(branchId: number) {
    const current = props.modelValue.included_branch_ids;
    const next = current.includes(branchId)
        ? current.filter((id) => id !== branchId)
        : [...current, branchId];
    update({ included_branch_ids: next });
}

/** Incluye todas las sucursales operativas. */
function selectAllBranches() {
    update({ included_branch_ids: operativeBranches.value.map((b) => b.id) });
}

/** Excluye todas las sucursales. */
function deselectAllBranches() {
    update({ included_branch_ids: [] });
}

/** Número de sucursales incluidas. */
const includedCount = computed(
    () => props.modelValue.included_branch_ids.length,
);
/** Sucursales operativas excluidas actualmente. */
const excludedBranches = computed(() =>
    operativeBranches.value.filter(
        (b) => !props.modelValue.included_branch_ids.includes(b.id),
    ),
);

/** La configuración está completa y el periodo puede generar: habilita «Siguiente». */
const canSubmit = computed(() => {
    if (!props.canGenerate || !props.modelValue.report_type) {
        return false;
    }

    if (isComparative.value && !props.modelValue.compare_period_id) {
        return false;
    }

    if (isBranchScope.value && !props.modelValue.branch_id) {
        return false;
    }

    if (isEmployeeScope.value && !props.modelValue.employee_id) {
        return false;
    }

    if (
        !isBranchScope.value &&
        !isEmployeeScope.value &&
        props.modelValue.included_branch_ids.length === 0
    ) {
        return false;
    }

    return true;
});

/** Catálogo de tipos de reporte (clave, etiqueta y descripción). */
const REPORT_TYPES = [
    {
        k: 'simple',
        l: 'Radiografía simple',
        d: 'Solo datos del periodo elegido. Sin comparativos ni flechas.',
    },
    {
        k: 'month_vs_month',
        l: 'Comparativo mes vs mes',
        d: 'Requiere seleccionar un periodo comparable.',
    },
    {
        k: 'bimester_vs_bimester',
        l: 'Comparativo bimestre vs bimestre',
        d: 'Solo periodos bimestrales completos.',
    },
    {
        k: 'quarter_vs_quarter',
        l: 'Comparativo trimestre vs trimestre',
        d: 'Solo periodos trimestrales completos.',
    },
];

// Un periodo bimestral/trimestral (y semestral/anual) YA es un consolidado de varios meses
// por sí mismo — no tiene sentido ofrecer "comparativo X vs X" como tipo de reporte aquí,
// eso generaría un segundo eje de comparación redundante. Solo mensual mantiene la opción
// de comparativo mes vs mes; el resto de periodos solo ofrece Radiografía simple.
/** Tipos ofrecidos para el periodo actual: simple + mes vs mes en mensuales; solo simple en el resto. */
const availableReportTypes = computed(() =>
    props.period?.type === 'monthly'
        ? REPORT_TYPES.filter(
              (rt) => rt.k === 'simple' || rt.k === 'month_vs_month',
          )
        : REPORT_TYPES.filter((rt) => rt.k === 'simple'),
);

/** Si el tipo de reporte elegido no está disponible para el tipo de periodo, regresa a simple y limpia el comparable. */
watch(
    () => props.period?.type,
    () => {
        if (
            !availableReportTypes.value.some(
                (rt) => rt.k === props.modelValue.report_type,
            )
        ) {
            update({ report_type: 'simple', compare_period_id: null });
        }
    },
    { immediate: true },
);

/** Catálogo de alcances del reporte. */
const SCOPES = [
    { k: 'general', l: 'General' },
    { k: 'branch', l: 'Por sucursal' },
    { k: 'employee', l: 'Por empleado / gestor' },
];
</script>

<template>
    <div class="space-y-4">
        <SectionHeader
            step="config"
            hint="Tipo, alcance y sucursales del reporte."
            title="Configurar reporte"
            description="Define el tipo, alcance y filtros del reporte. Una vez guardada la configuración podrás proceder a generar el reporte."
        />

        <div
            class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,0.85fr)]"
        >
            <!-- Columna izquierda: tipo, alcance y filtros en una sola superficie -->
            <section class="app-section divide-y divide-border">
                <!-- Tipo de reporte -->
                <div class="p-5">
                    <h3 class="mb-3 text-[13px] font-medium text-foreground">
                        Tipo de reporte
                    </h3>
                    <div class="grid gap-2 md:grid-cols-2">
                        <button
                            v-for="option in availableReportTypes"
                            :key="option.k"
                            type="button"
                            class="flex items-start gap-3 rounded-lg border px-3.5 py-3 text-left transition-[background-color,border-color] duration-150 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :class="
                                modelValue.report_type === option.k
                                    ? 'border-primary bg-selected'
                                    : 'border-border hover:border-foreground/20 hover:bg-hover'
                            "
                            :aria-pressed="modelValue.report_type === option.k"
                            @click="
                                update({
                                    report_type: option.k,
                                    compare_period_id:
                                        option.k === 'simple'
                                            ? null
                                            : modelValue.compare_period_id,
                                })
                            "
                        >
                            <span
                                class="flex size-9 shrink-0 items-center justify-center rounded-lg transition-colors duration-150"
                                :class="
                                    modelValue.report_type === option.k
                                        ? 'bg-primary text-primary-foreground'
                                        : 'bg-muted text-muted-foreground'
                                "
                                aria-hidden="true"
                            >
                                <FileText
                                    v-if="option.k === 'simple'"
                                    class="size-[18px]"
                                />
                                <ArrowLeftRight v-else class="size-[18px]" />
                            </span>
                            <span class="min-w-0">
                                <span
                                    class="block text-sm font-medium text-foreground"
                                >
                                    {{ option.l }}
                                </span>
                                <span
                                    class="mt-0.5 block text-xs text-muted-foreground"
                                >
                                    {{ option.d }}
                                </span>
                            </span>
                        </button>
                    </div>
                </div>

                <!-- Alcance -->
                <div class="p-5">
                    <h3 class="mb-3 text-[13px] font-medium text-foreground">
                        Alcance
                    </h3>
                    <div
                        class="grid gap-1 rounded-lg border border-border bg-muted p-1 sm:grid-cols-3"
                        role="group"
                        aria-label="Alcance del reporte"
                    >
                        <button
                            v-for="option in SCOPES"
                            :key="option.k"
                            type="button"
                            class="h-8 rounded-md px-3 text-sm font-medium transition-[color,background-color,box-shadow] duration-150 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :class="
                                modelValue.scope === option.k
                                    ? 'bg-card text-foreground shadow-soft-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            "
                            :aria-pressed="modelValue.scope === option.k"
                            @click="
                                update({
                                    scope: option.k,
                                    branch_id: null,
                                    employee_id: null,
                                })
                            "
                        >
                            {{ option.l }}
                        </button>
                    </div>
                </div>

                <!-- Filtros condicionales -->
                <div v-if="hasFilters" class="space-y-4 p-5">
                    <h3 class="text-[13px] font-medium text-foreground">
                        Filtros y comparación
                    </h3>

                    <div v-if="isBranchScope">
                        <label class="block">
                            <span
                                class="text-xs font-medium text-muted-foreground"
                                >Sucursal</span
                            >
                            <div class="mt-1">
                                <SearchableSelect
                                    :items="operativeBranchItems"
                                    :model-value="modelValue.branch_id"
                                    placeholder="Buscar sucursal..."
                                    @update:model-value="
                                        update({ branch_id: $event })
                                    "
                                />
                            </div>
                        </label>
                        <p
                            v-if="!modelValue.branch_id"
                            class="mt-1.5 text-xs text-warning"
                        >
                            Selecciona una sucursal para continuar.
                        </p>
                    </div>

                    <div v-if="isEmployeeScope">
                        <label class="block">
                            <span
                                class="text-xs font-medium text-muted-foreground"
                                >Empleado / gestor</span
                            >
                            <div class="mt-1">
                                <SearchableSelect
                                    :items="employeeItems"
                                    :model-value="modelValue.employee_id"
                                    placeholder="Buscar empleado o gestor..."
                                    @update:model-value="
                                        update({ employee_id: $event })
                                    "
                                />
                            </div>
                        </label>
                        <p
                            v-if="!modelValue.employee_id"
                            class="mt-1.5 text-xs text-warning"
                        >
                            Selecciona un empleado o gestor para continuar.
                        </p>
                    </div>

                    <div v-if="isComparative">
                        <label class="block">
                            <span
                                class="text-xs font-medium text-muted-foreground"
                                >Periodo a comparar</span
                            >
                            <select
                                :value="modelValue.compare_period_id ?? ''"
                                class="mt-1 h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground shadow-soft-xs transition-[border-color,box-shadow] duration-150 outline-none hover:border-foreground/20 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25"
                                @change="
                                    update({
                                        compare_period_id:
                                            Number(
                                                (
                                                    $event.target as HTMLSelectElement
                                                ).value,
                                            ) || null,
                                    })
                                "
                            >
                                <option value="">
                                    Selecciona periodo comparable
                                </option>
                                <option
                                    v-for="item in comparablePeriods"
                                    :key="item.id"
                                    :value="item.id"
                                >
                                    {{ item.label }}
                                </option>
                            </select>
                        </label>
                        <p
                            v-if="!modelValue.compare_period_id"
                            class="mt-1.5 text-xs text-warning"
                        >
                            Selecciona el periodo a comparar.
                        </p>
                    </div>
                </div>
            </section>

            <!-- Columna derecha -->
            <div class="space-y-4">
                <!-- Sucursales editables — solo cuando alcance = general -->
                <section
                    v-if="!isBranchScope && !isEmployeeScope"
                    class="app-section"
                >
                    <div
                        class="flex items-center justify-between gap-3 border-b border-border px-5 py-3"
                    >
                        <h3 class="app-section-title">
                            Sucursales que se tomarán en cuenta
                        </h3>
                        <div class="flex shrink-0 items-center gap-1">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="h-7 px-2 text-xs"
                                @click="selectAllBranches"
                            >
                                Todas
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="h-7 px-2 text-xs"
                                @click="deselectAllBranches"
                            >
                                Ninguna
                            </Button>
                        </div>
                    </div>

                    <div class="grid gap-0.5 p-2 sm:grid-cols-2">
                        <label
                            v-for="branch in operativeBranches"
                            :key="branch.id"
                            class="flex cursor-pointer items-center gap-2.5 rounded-md px-3 py-2 transition-colors duration-150 hover:bg-hover"
                        >
                            <input
                                type="checkbox"
                                class="size-4 shrink-0 rounded-sm accent-primary"
                                :checked="
                                    modelValue.included_branch_ids.includes(
                                        branch.id,
                                    )
                                "
                                @change="toggleBranch(branch.id)"
                            />
                            <span
                                class="truncate text-sm"
                                :class="
                                    modelValue.included_branch_ids.includes(
                                        branch.id,
                                    )
                                        ? 'font-medium text-foreground'
                                        : 'text-muted-foreground line-through decoration-muted-foreground/40'
                                "
                                >{{ branch.name }}</span
                            >
                        </label>
                    </div>

                    <div
                        class="space-y-1 border-t border-border px-5 py-3 text-xs text-muted-foreground"
                    >
                        <p class="font-medium text-foreground tabular-nums">
                            {{ includedCount }} sucursal(es) incluida(s)
                        </p>
                        <p v-if="excludedBranches.length > 0">
                            Excluidas para este reporte:
                            <span class="text-danger"
                                ><span
                                    v-for="(b, i) in excludedBranches"
                                    :key="b.id"
                                    >{{ b.name
                                    }}<span
                                        v-if="i < excludedBranches.length - 1"
                                        >,
                                    </span></span
                                ></span
                            >
                        </p>
                        <p>
                            Siempre excluida:
                            <span class="font-medium text-foreground"
                                >CORPORATIVO</span
                            >
                            (no operativo) · SAN JUAN DEL RÍO se incluye si
                            tiene movimiento en el periodo.
                        </p>
                        <p
                            v-if="includedCount === 0"
                            class="pt-1 font-medium text-warning"
                        >
                            Selecciona al menos una sucursal para continuar.
                        </p>
                    </div>
                </section>

                <!-- Sucursales en modo lectura cuando alcance = sucursal -->
                <div
                    v-if="isBranchScope"
                    class="app-banner border-border bg-muted text-muted-foreground"
                >
                    El reporte por sucursal solo incluye la sucursal
                    seleccionada.
                </div>

                <!-- Gasto general por gestor -->
                <section v-if="isEmployeeScope" class="app-section">
                    <div
                        class="flex items-center gap-2.5 border-b border-border px-5 py-3.5"
                    >
                        <SlidersHorizontal
                            class="size-4 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <h3 class="app-section-title">
                            Gasto general por gestor
                        </h3>
                    </div>
                    <div class="space-y-3 p-5">
                        <p class="text-xs text-muted-foreground">
                            Gastos operativos mensuales del gestor; se guarda en
                            el reporte para auditoría.
                        </p>
                        <label class="block">
                            <span
                                class="text-xs font-medium text-muted-foreground"
                                >Gasto mensual aproximado (MXN)</span
                            >
                            <div class="relative mt-1">
                                <span
                                    class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-muted-foreground"
                                    aria-hidden="true"
                                    >$</span
                                >
                                <input
                                    type="number"
                                    min="0"
                                    step="100"
                                    :value="
                                        modelValue.extra_employee_expense_amount
                                    "
                                    class="h-9 w-full rounded-md border border-input bg-card pr-3 pl-7 text-sm text-foreground tabular-nums shadow-soft-xs transition-[border-color,box-shadow] duration-150 outline-none placeholder:text-muted-foreground hover:border-foreground/20 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25"
                                    placeholder="0"
                                    @input="
                                        update({
                                            extra_employee_expense_amount:
                                                Number(
                                                    (
                                                        $event.target as HTMLInputElement
                                                    ).value,
                                                ),
                                        })
                                    "
                                />
                            </div>
                        </label>
                        <label class="block">
                            <span
                                class="text-xs font-medium text-muted-foreground"
                                >Notas del gasto (opcional)</span
                            >
                            <input
                                type="text"
                                :value="modelValue.extra_employee_expense_notes"
                                class="mt-1 h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground shadow-soft-xs transition-[border-color,box-shadow] duration-150 outline-none placeholder:text-muted-foreground hover:border-foreground/20 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25"
                                placeholder="Ej. incluye viáticos y comunicación"
                                @input="
                                    update({
                                        extra_employee_expense_notes: (
                                            $event.target as HTMLInputElement
                                        ).value,
                                    })
                                "
                            />
                        </label>
                    </div>
                </section>

                <!-- Botón guardar configuración -->
                <div class="space-y-3">
                    <Button
                        type="button"
                        size="lg"
                        class="w-full"
                        :disabled="!canSubmit"
                        @click="emit('next')"
                    >
                        Guardar configuración y continuar
                    </Button>

                    <!-- Razón de bloqueo cuando la etapa 2 no está completa -->
                    <div
                        v-if="!canGenerate"
                        class="app-banner app-banner-danger"
                        role="alert"
                    >
                        <CircleAlert aria-hidden="true" />
                        <div class="min-w-0">
                            <p class="font-medium">
                                No puedes continuar todavía:
                            </p>
                            <ul
                                v-if="period?.blocking_reasons?.length"
                                class="mt-1 list-disc space-y-0.5 pl-4 text-muted-foreground"
                            >
                                <li
                                    v-for="reason in period.blocking_reasons"
                                    :key="reason"
                                >
                                    {{ reason }}
                                </li>
                            </ul>
                            <p v-else class="text-muted-foreground">
                                Completa las etapas previas (Cargar registros)
                                antes de configurar el reporte.
                            </p>
                        </div>
                    </div>

                    <!-- Razón de bloqueo cuando canGenerate=true pero falta configuración -->
                    <div
                        v-else-if="!canSubmit"
                        class="app-banner app-banner-warning"
                    >
                        <CircleAlert aria-hidden="true" />
                        <p v-if="isBranchScope && !modelValue.branch_id">
                            Selecciona una sucursal para continuar.
                        </p>
                        <p
                            v-else-if="
                                isEmployeeScope && !modelValue.employee_id
                            "
                        >
                            Selecciona un empleado o gestor para continuar.
                        </p>
                        <p
                            v-else-if="
                                isComparative && !modelValue.compare_period_id
                            "
                        >
                            Selecciona el periodo a comparar.
                        </p>
                        <p
                            v-else-if="
                                !isBranchScope &&
                                !isEmployeeScope &&
                                includedCount === 0
                            "
                        >
                            Selecciona al menos una sucursal para continuar.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
