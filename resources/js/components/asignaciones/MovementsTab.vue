<script setup lang="ts">
/**
 * MovementsTab — pestaña «Movimientos» de Colaboradores: quién entró, quién
 * salió y qué falta confirmar en el periodo.
 *
 * Vistas (chips): Por confirmar · Altas · Bajas y, solo si hay casos,
 * Reingresos · Cambios de sucursal · Regresos. Cada persona muestra lo que
 * dice People y, en «Por confirmar», los botones Confirmar baja / No es baja.
 * Si People ya registra la baja de varias personas, se pueden confirmar en
 * lote. Solo las bajas confirmadas cuentan en la rotación.
 *
 * Props:
 * - labor: datos laborales del periodo.
 * - periodId: periodo seleccionado (para conciliar).
 * - canReconcile: permiso «Conciliar altas y bajas».
 * - peopleStatus: conexión con People (aviso si no respondió).
 *
 * v-model:view: vista activa (la página la cambia desde la franja de cifras).
 */
import { CheckCircle2, UserMinus, Users } from 'lucide-vue-next';
import { computed, toRef, watch } from 'vue';
import MovementRow from '@/components/asignaciones/MovementRow.vue';
import { peopleBacksBaja } from '@/components/asignaciones/people';
import RosterListPager from '@/components/asignaciones/RosterListPager.vue';
import RosterListToolbar from '@/components/asignaciones/RosterListToolbar.vue';
import { useMovementReview } from '@/components/asignaciones/useMovementReview';
import { useRosterList } from '@/components/asignaciones/useRosterList';
import { Button } from '@/components/ui/button';
import type {
    LaborData,
    MovementView,
    PeopleStatus,
    RosterMovementItem,
} from '@/types/asignaciones';

const props = defineProps<{
    labor: LaborData;
    periodId: number | null;
    canReconcile: boolean;
    peopleStatus: PeopleStatus;
}>();

/** Vista activa. */
const view = defineModel<MovementView>('view', { required: true });

/** Personas de cada vista. */
const lists = computed<Record<MovementView, RosterMovementItem[]>>(() => ({
    pendientes: props.labor.pending,
    altas: props.labor.movements.altas,
    bajas: props.labor.movements.bajas,
    reingresos: props.labor.movements.reingresos,
    cambios: props.labor.movements.cambios_sucursal,
    regresos: props.labor.movements.retornos,
}));

/** Chips visibles: las tres principales siempre, el resto solo con casos. */
const chips = computed(() =>
    (
        [
            { key: 'pendientes', label: 'Por confirmar', always: true },
            { key: 'altas', label: 'Altas', always: true },
            { key: 'bajas', label: 'Bajas', always: true },
            { key: 'reingresos', label: 'Reingresos', always: false },
            { key: 'cambios', label: 'Cambios de sucursal', always: false },
            { key: 'regresos', label: 'Regresos', always: false },
        ] as { key: MovementView; label: string; always: boolean }[]
    )
        .map((c) => ({ ...c, count: lists.value[c.key].length }))
        .filter((c) => c.always || c.count > 0 || c.key === view.value),
);

/** Personas de la vista activa. */
const current = computed(() => lists.value[view.value]);

/** Búsqueda, filtros y paginación de la vista activa. */
const list = useRosterList(current, 10);
const { query, category, branch, page } = list;

/** Al cambiar de vista se limpian categoría y sucursal (pueden no existir en la nueva). */
watch(view, () => {
    category.value = '';
    branch.value = '';
});

/** Conciliación (individual y en lote). */
const { review, confirmMany, sending } = useMovementReview(
    toRef(props, 'periodId'),
);

/** Ausencias que People ya registra como baja y se pueden confirmar. */
const peopleBacked = computed(() =>
    props.labor.pending.filter((i) => i.can_review && peopleBacksBaja(i)),
);

/** Lo que se espera de People en la vista (para el tono de su etiqueta). */
const peopleExpect = computed<'baja' | 'activo'>(() =>
    view.value === 'pendientes' || view.value === 'bajas' ? 'baja' : 'activo',
);

/** Aviso de People (sin conexión o con copia anterior); null si todo bien. */
const peopleNotice = computed(() => {
    const s = props.peopleStatus;

    if (!s.configured) {
        return null;
    }

    if (!s.connected) {
        return 'People no respondió: por ahora no se muestra su evidencia.';
    }

    return s.stale
        ? 'People no respondió: se muestra su última copia disponible.'
        : null;
});

/** Mensaje de lista vacía por vista. */
const emptyText = computed(() => {
    if (current.value.length) {
        return 'Sin coincidencias con la búsqueda.';
    }

    return (
        {
            pendientes: 'Nada por confirmar en este periodo.',
            altas: 'Sin altas en este periodo.',
            bajas: 'Sin bajas confirmadas en este periodo.',
            reingresos: 'Sin reingresos en este periodo.',
            cambios: 'Sin cambios de sucursal en este periodo.',
            regresos: 'Sin regresos en este periodo.',
        } as Record<MovementView, string>
    )[view.value];
});
</script>

<template>
    <section class="app-section">
        <!-- Vistas -->
        <div
            class="flex flex-wrap gap-1.5 border-b border-border px-4 py-3 sm:px-5"
            role="group"
            aria-label="Tipo de movimiento"
        >
            <Button
                v-for="chip in chips"
                :key="chip.key"
                variant="ghost"
                size="sm"
                :aria-pressed="view === chip.key"
                :class="
                    view === chip.key
                        ? 'bg-selected text-foreground hover:bg-selected'
                        : 'text-muted-foreground'
                "
                @click="view = chip.key"
            >
                {{ chip.label }}
                <span
                    class="rounded-sm px-1 text-xs font-semibold tabular-nums"
                    :class="
                        chip.key === 'pendientes' && chip.count
                            ? 'bg-warning-soft text-warning'
                            : view === chip.key
                              ? 'text-primary'
                              : ''
                    "
                    >{{ chip.count }}</span
                >
            </Button>
        </div>

        <!-- Búsqueda y filtros -->
        <div class="space-y-2 border-b border-border px-4 py-3 sm:px-5">
            <RosterListToolbar
                v-model:query="query"
                v-model:category="category"
                v-model:branch="branch"
                placeholder="Buscar por nombre o sucursal..."
                :category-options="
                    view === 'pendientes' ? list.categoryOptions.value : []
                "
                :branch-options="list.branchOptions.value"
            />
            <p v-if="peopleNotice" class="text-xs text-muted-foreground">
                {{ peopleNotice }}
            </p>
            <p
                v-if="view === 'pendientes' && !canReconcile && current.length"
                class="text-xs text-muted-foreground"
            >
                Solo consulta: confirmar requiere el permiso «Conciliar altas y
                bajas».
            </p>
        </div>

        <!-- Confirmación en lote de lo que People ya respalda -->
        <div
            v-if="view === 'pendientes' && canReconcile && peopleBacked.length"
            class="flex flex-col gap-2 border-b border-border bg-muted/40 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5"
        >
            <p class="flex items-center gap-2 text-sm text-foreground">
                <Users
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                <span>
                    <strong class="tabular-nums">{{
                        peopleBacked.length
                    }}</strong>
                    con baja registrada en People
                </span>
            </p>
            <Button
                variant="destructive"
                size="sm"
                :disabled="sending"
                @click="confirmMany(peopleBacked)"
            >
                <UserMinus aria-hidden="true" />
                Confirmar {{ peopleBacked.length }}
            </Button>
        </div>

        <!-- Personas -->
        <ul v-if="list.paged.value.length" class="divide-y divide-border">
            <MovementRow
                v-for="item in list.paged.value"
                :key="`${view}-${item.identity_key ?? item.nombre_normalizado ?? item.id}-${item.is_active ? 'a' : 'b'}`"
                :item="item"
                :show-status="view === 'pendientes'"
                :people-expect="peopleExpect"
                :branch-prefix="
                    view === 'bajas' ||
                    (view === 'pendientes' && !item.is_active)
                        ? 'Última sucursal'
                        : ''
                "
            >
                <template
                    v-if="
                        view === 'pendientes' && canReconcile && item.can_review
                    "
                    #actions
                >
                    <Button
                        variant="destructive"
                        size="sm"
                        :disabled="sending"
                        :aria-label="`Confirmar baja de ${item.employee_name}`"
                        @click="review(item, 'confirmar_baja')"
                    >
                        <UserMinus aria-hidden="true" />
                        Confirmar baja
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="sending"
                        :aria-label="`${item.employee_name} no es baja`"
                        @click="review(item, 'descartar_baja')"
                    >
                        <CheckCircle2 aria-hidden="true" />
                        No es baja
                    </Button>
                </template>
            </MovementRow>
        </ul>
        <p v-else class="px-5 py-10 text-center text-sm text-muted-foreground">
            {{ emptyText }}
        </p>

        <RosterListPager
            v-if="list.filtered.value.length > list.pageSize"
            v-model="page"
            :total="list.filtered.value.length"
            :page-size="list.pageSize"
            :total-pages="list.totalPages.value"
        />
    </section>
</template>
