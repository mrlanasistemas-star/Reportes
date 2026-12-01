import { describe, expect, it } from 'vitest';
import {
    indicatorFilter,
    INDICATOR_FILTERS,
    resolveFilter,
} from '@/components/estado-resultados/movementFilters';
import type { Movement } from '@/components/estado-resultados/types';

/** Movimiento mínimo con etiquetas de conciliación (sólo lo que leen los filtros). */
const mov = (tags: string[] | undefined) =>
    ({ conciliation_tags: tags }) as unknown as Movement;

describe('filtros de indicadores de conciliación (devoluciones)', () => {
    it('filtra por la etiqueta que manda el backend', () => {
        const f = indicatorFilter('dev_aplicada');

        expect(f.key).toBe('ind:dev_aplicada');
        expect(f.label).toBe(INDICATOR_FILTERS.dev_aplicada.label);
        expect(f.test(mov(['dev_identificada', 'dev_aplicada']))).toBe(true);
        expect(f.test(mov(['dev_identificada', 'dev_erp']))).toBe(false);
        expect(f.test(mov(undefined))).toBe(false);
    });

    it('resolveFilter entiende la clave ind:<clave>', () => {
        const f = resolveFilter('ind:dev_ambigua', {
            treatments: [],
            sectionTitle: (k) => k,
        });

        expect(f?.label).toBe('Devoluciones en revisión');
        expect(f?.test(mov(['dev_ambigua']))).toBe(true);
    });
});
