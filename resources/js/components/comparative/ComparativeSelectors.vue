<script setup lang="ts">
/**
 * ComparativeSelectors — selectores del comparativo: periodos A y B, alcance,
 * sucursal y colaborador, en una sola barra de filtros (AppToolbar).
 *
 * Se usa en pages/ReportesMensuales/ComparativePreview. Solo ofrece periodos
 * con radiografía generada y el periodo B se limita al mismo tipo que A.
 *
 * Props:
 * - periods: periodos disponibles (con tipo y si tienen radiografía).
 * - branches: sucursales para el alcance "Sucursal".
 * - employees: colaboradores para el alcance "Gestor".
 * - employeesLoading: true mientras se cargan los colaboradores.
 * - allowGeneral: false oculta el alcance "General" (usuarios sin alcance global).
 *
 * v-model: periodA, periodB, scope, branchId, employeeId.
 * Emits:
 * - swap: el usuario pidió intercambiar los periodos A y B.
 */
import { ArrowLeftRight } from 'lucide-vue-next';
import { computed } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import SearchableSelect from '@/components/forms/SearchableSelect.vue';
import { Button } from '@/components/ui/button';

type PeriodOption = {
    id: number;
    label: string;
    code: string;
    type: string;
    has_snapshot: boolean;
};
type BranchOption = { id: number; name: string };
type EmployeeOption = { id: number; name: string };
type Scope = 'general' | 'branch' | 'employee';

const props = defineProps<{
    periods: PeriodOption[];
    branches: BranchOption[];
    employees: EmployeeOption[];
    employeesLoading: boolean;
    /** Fase 6.4 — false para usuarios sin alcance general: se oculta «General». */
    allowGeneral?: boolean;
}>();

/** Opciones del alcance; "General" se omite si allowGeneral es false. */
const scopeOptions = computed(() =>
    (
        [
            { v: 'general', l: 'General' },
            { v: 'branch', l: 'Sucursal' },
            { v: 'employee', l: 'Gestor' },
        ] as { v: Scope; l: string }[]
    ).filter((o) => o.v !== 'general' || props.allowGeneral !== false),
);

const periodA = defineModel<number | null>('periodA', { required: true });
const periodB = defineModel<number | null>('periodB', { required: true });
const scope = defineModel<Scope>('scope', {
    required: true,
});
const branchId = defineModel<number | null>('branchId', { required: true });
const employeeId = defineModel<number | null>('employeeId', { required: true });

const emit = defineEmits<{ swap: [] }>();

// Periodo B solo puede ser del MISMO tipo que Periodo A (B6) — mensual con mensual,
// bimestral con bimestral, trimestral con trimestral. Nunca mezclado.
/** Tipo (mensual, bimestral, trimestral…) del periodo A seleccionado. */
const periodAType = computed(
    () => props.periods.find((p) => p.id === periodA.value)?.type ?? null,
);

/** Periodos elegibles como A: solo los que tienen radiografía. */
const periodAOptions = computed(() =>
    props.periods.filter((p) => p.has_snapshot),
);
/** Periodos elegibles como B: con radiografía, mismo tipo que A y distintos de A. */
const periodBOptions = computed(() => {
    if (!periodAType.value) {
        return props.periods.filter((p) => p.has_snapshot);
    }

    return props.periods.filter(
        (p) =>
            p.has_snapshot &&
            p.type === periodAType.value &&
            p.id !== periodA.value,
    );
});
</script>

<template>
    <AppToolbar label="Periodos y alcance del comparativo">
        <div class="flex w-full flex-wrap items-end gap-3 p-1.5">
            <div class="min-w-0 flex-1 basis-56">
                <SearchableSelect
                    v-model="periodA"
                    :options="periodAOptions"
                    label="Periodo A"
                    label-key="label"
                    secondary-key="code"
                    placeholder="Selecciona el periodo actual"
                />
            </div>
            <Button
                variant="ghost"
                size="icon"
                class="size-10 shrink-0 text-muted-foreground hover:text-foreground"
                title="Intercambiar periodos"
                aria-label="Intercambiar periodos"
                @click="emit('swap')"
            >
                <ArrowLeftRight aria-hidden="true" />
            </Button>
            <div class="min-w-0 flex-1 basis-56">
                <SearchableSelect
                    v-model="periodB"
                    :options="periodBOptions"
                    label="Periodo B (comparado)"
                    label-key="label"
                    secondary-key="code"
                    placeholder="Selecciona el periodo a comparar"
                />
            </div>

            <div class="w-full space-y-1.5 sm:w-auto">
                <span
                    id="comparative-scope-label"
                    class="block text-[13px] font-medium text-foreground"
                    >Alcance</span
                >
                <div
                    class="flex h-10 items-center gap-0.5 rounded-lg border border-input bg-muted p-0.5"
                    role="group"
                    aria-labelledby="comparative-scope-label"
                >
                    <button
                        v-for="opt in scopeOptions"
                        :key="opt.v"
                        type="button"
                        :aria-pressed="scope === opt.v"
                        class="h-full flex-1 rounded-md px-3.5 text-[13px] font-medium transition-[background-color,color,box-shadow] duration-150 sm:flex-none"
                        :class="
                            scope === opt.v
                                ? 'bg-card text-foreground shadow-soft-xs'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="scope = opt.v"
                    >
                        {{ opt.l }}
                    </button>
                </div>
            </div>

            <div v-if="scope === 'branch'" class="min-w-0 flex-1 basis-56">
                <SearchableSelect
                    v-model="branchId"
                    :options="branches"
                    label="Sucursal"
                    label-key="name"
                    placeholder="Selecciona una sucursal"
                />
            </div>
            <div v-if="scope === 'employee'" class="min-w-0 flex-1 basis-56">
                <SearchableSelect
                    v-model="employeeId"
                    :options="employees"
                    label="Colaborador"
                    label-key="name"
                    :placeholder="
                        employeesLoading
                            ? 'Cargando colaboradores…'
                            : 'Selecciona un colaborador'
                    "
                    :disabled="employeesLoading"
                />
            </div>
        </div>
    </AppToolbar>
</template>
