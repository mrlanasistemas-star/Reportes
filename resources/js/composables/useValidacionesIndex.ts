/**
 * Lógica de filtrado, contadores y clases visuales para la pantalla de
 * Validaciones (pages/Validaciones/Index.vue).
 */
import { computed, ref } from 'vue';

/** Una validación/incidencia tal como llega del backend. */
type ValidationItem = {
    /** Llave compuesta del backend (ej. "noi-no-branch-123"). */
    id: string;
    type: string;
    title: string;
    description?: string | null;
    employee_name?: string | null;
    period_label?: string | null;
    severity: 'low' | 'medium' | 'high';
    status: 'open' | 'reviewed' | 'resolved';
    updated_at?: string | null;
};

/** Props de la página: lista de validaciones. */
type Props = {
    validations: ValidationItem[];
};

/**
 * Composable con filtros por texto, severidad y estado.
 * @param props props de la página (reactivas).
 */
export function useValidacionesIndex(props: Props) {
    /** Texto de búsqueda libre (título, tipo, colaborador o descripción). */
    const filters = ref({
        query: '',
    });

    /** Filtros de severidad y estado ('all' = sin filtro). */
    const selectedSeverity = ref<'all' | 'low' | 'medium' | 'high'>('all');
    const selectedStatus = ref<'all' | 'open' | 'reviewed' | 'resolved'>('all');

    /** Validaciones que cumplen los tres filtros. */
    const filteredValidations = computed(() => {
        const query = filters.value.query.trim().toLowerCase();

        return props.validations.filter((item) => {
            const matchesQuery =
                !query ||
                item.title.toLowerCase().includes(query) ||
                item.type.toLowerCase().includes(query) ||
                (item.employee_name ?? '').toLowerCase().includes(query) ||
                (item.description ?? '').toLowerCase().includes(query);

            const matchesSeverity =
                selectedSeverity.value === 'all' ||
                item.severity === selectedSeverity.value;

            const matchesStatus =
                selectedStatus.value === 'all' ||
                item.status === selectedStatus.value;

            return matchesQuery && matchesSeverity && matchesStatus;
        });
    });

    /** Contadores para las tarjetas resumen. */
    const totalValidations = computed(() => props.validations.length);
    const openValidations = computed(
        () => props.validations.filter((v) => v.status === 'open').length,
    );
    const resolvedValidations = computed(
        () => props.validations.filter((v) => v.status === 'resolved').length,
    );
    const highValidations = computed(
        () => props.validations.filter((v) => v.severity === 'high').length,
    );

    return {
        filters,
        selectedSeverity,
        selectedStatus,
        filteredValidations,
        totalValidations,
        openValidations,
        resolvedValidations,
        highValidations,
    };
}
