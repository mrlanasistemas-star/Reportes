import { computed, ref, watch } from 'vue';
import {
    MAX_LEVELS,
    localErrors,
    newCondition,
    newLevel,
    nextFreeColor,
    toDraft,
    toPayload,
} from '@/components/categorias/categorias';
import type {
    EmployeeScheme,
    LevelDraft,
    SchemeDraft,
    SchemeErrors,
    SchemePayload,
} from '@/types/categorias';

/**
 * Borrador de un esquema de categorías de colaboradores: niveles ordenados
 * (agregar, quitar, subir, bajar), revisión antes de enviar y errores por campo.
 *
 * El último nivel siempre es «el resto» y va sin condiciones; los demás
 * necesitan al menos una.
 *
 * @param scheme Esquema que se edita (null = uno nuevo).
 */
export function useSchemeEditor(scheme: () => EmployeeScheme | null) {
    const draft = ref<SchemeDraft>(toDraft(scheme()));
    const errors = ref<SchemeErrors>({});
    /** Ya se intentó guardar: los errores se recalculan con cada cambio. */
    const tried = ref(false);

    const isDefault = computed(() => !!scheme()?.is_default);
    const payload = computed<SchemePayload>(() => toPayload(draft.value));
    const canAddLevel = computed(() => draft.value.levels.length < MAX_LEVELS);
    const canRemoveLevel = computed(() => draft.value.levels.length > 2);

    /** Vuelve a cargar el borrador desde el esquema (al abrir el editor). */
    function reset(): void {
        draft.value = toDraft(scheme());
        errors.value = {};
        tried.value = false;
    }

    /** Todo nivel que no es el último arranca con una condición por llenar. */
    function withConditions(levels: LevelDraft[]): LevelDraft[] {
        const last = levels.length - 1;

        return levels.map((level, i) =>
            i !== last && level.conditions.length === 0
                ? { ...level, conditions: [newCondition()] }
                : level,
        );
    }

    function setLevels(levels: LevelDraft[]): void {
        draft.value = { ...draft.value, levels: withConditions(levels) };
    }

    /** Agrega un nivel justo antes de «el resto». */
    function addLevel(): void {
        if (!canAddLevel.value) {
            return;
        }

        const levels = [...draft.value.levels];
        levels.splice(
            Math.max(0, levels.length - 1),
            0,
            newLevel('', nextFreeColor(levels)),
        );
        setLevels(levels);
    }

    function removeLevel(index: number): void {
        if (!canRemoveLevel.value) {
            return;
        }

        setLevels(draft.value.levels.filter((_, i) => i !== index));
    }

    function moveLevel(index: number, dir: -1 | 1): void {
        const target = index + dir;

        if (target < 0 || target >= draft.value.levels.length) {
            return;
        }

        const levels = [...draft.value.levels];
        [levels[index], levels[target]] = [levels[target], levels[index]];
        setLevels(levels);
    }

    function updateLevel(index: number, level: LevelDraft): void {
        const levels = [...draft.value.levels];
        levels[index] = level;
        draft.value = { ...draft.value, levels };
    }

    /** Revisa el borrador; deja los errores listos para mostrarse. */
    function validate(): boolean {
        tried.value = true;
        errors.value = localErrors(draft.value, isDefault.value);

        return Object.keys(errors.value).length === 0;
    }

    /** Errores que devolvió el servidor (validación al guardar o en la vista previa). */
    function setServerErrors(serverErrors: SchemeErrors): void {
        tried.value = true;
        errors.value = { ...serverErrors };
    }

    // Después del primer intento, cada cambio vuelve a revisar el borrador para
    // que el aviso desaparezca en cuanto se corrige el campo.
    watch(
        draft,
        () => {
            if (tried.value) {
                errors.value = localErrors(draft.value, isDefault.value);
            }
        },
        { deep: true },
    );

    return {
        draft,
        errors,
        isDefault,
        payload,
        canAddLevel,
        canRemoveLevel,
        reset,
        addLevel,
        removeLevel,
        moveLevel,
        updateLevel,
        validate,
        setServerErrors,
    };
}
