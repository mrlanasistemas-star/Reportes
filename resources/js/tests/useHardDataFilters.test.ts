import { describe, expect, it } from 'vitest';
import { ref } from 'vue';
import { useHardDataFilters } from '../composables/useHardDataFilters';
import { resolveCategory, shortDate } from '../lib/hardData';
import type { CategoryInfo, HardDataRow } from '../types/hardData';

// Módulo «Datos duros»: el buscador filtra al instante sin distinguir acentos ni
// mayúsculas, todas las palabras deben coincidir y los totales siguen al filtro.
function row(
    id: number,
    name: string,
    branch: string,
    category: string,
    extra: Partial<HardDataRow> = {},
): HardDataRow {
    return {
        id,
        name,
        branch,
        category,
        code: null,
        promoter_code: null,
        position: null,
        branch_id: id,
        region: null,
        routes: [`${branch} CENTRO`],
        status: 'ACTIVO',
        roster_label: null,
        placement: 100,
        operations: 1,
        placement_by_product: [],
        recovery: 200,
        recovery_components: null,
        portfolio: 1000,
        overdue: 100,
        current: 900,
        mora_pct: 10,
        buckets: {},
        payroll: 50,
        perceptions: 50,
        deductions: 0,
        payroll_concepts: {},
        commissions: 0,
        opex: 10,
        opex_items: [],
        income_base: 300,
        total_expenses: 60,
        ebitda: 240,
        margin_pct: 80,
        ...extra,
    };
}

const rows = ref<HardDataRow[]>([
    row(1, 'MARGARITA NOLASCO DOMÍNGUEZ', 'ORIZABA', 'JUNIOR', { ebitda: 500 }),
    row(2, 'ADRIAN DIAZ MENA', 'TULA', 'MANTENIDO', {
        ebitda: -20,
        status: 'BAJA',
    }),
    row(3, 'MARIO PEREZ', 'ORIZABA', 'MANTENIDO', { ebitda: 90, placement: 0 }),
]);

describe('useHardDataFilters', () => {
    it('busca por sucursal sin importar mayúsculas y por una sola letra del nombre', () => {
        const f = useHardDataFilters(rows);
        f.query.value = 'orizaba';
        expect(f.filtered.value.map((r) => r.id)).toEqual([1, 3]);
        f.query.value = 'dominguez';
        expect(f.filtered.value.map((r) => r.id)).toEqual([1]);
        f.query.value = 'orizaba mario';
        expect(f.filtered.value.map((r) => r.id)).toEqual([3]);
    });

    it('sugiere la sucursal y la persona que coinciden con lo escrito', () => {
        const f = useHardDataFilters(rows);
        f.query.value = 'ORIZ';
        expect(f.suggestions.value[0]).toMatchObject({
            kind: 'branch',
            value: 'ORIZABA',
            count: 2,
        });
        f.query.value = 'adri';
        expect(
            f.suggestions.value.some(
                (s) => s.kind === 'person' && s.row.id === 2,
            ),
        ).toBe(true);
    });

    it('combina chips de sucursal, categoría y alertas, y recalcula totales', () => {
        const f = useHardDataFilters(rows);
        f.toggleBranch('ORIZABA');
        expect(f.totals.value.count).toBe(2);
        expect(f.totals.value.ebitda).toBe(590);
        f.toggleCategory('MANTENIDO');
        expect(f.filtered.value.map((r) => r.id)).toEqual([3]);
        f.clearAll();
        f.toggleFlag('ebitda_negativo');
        expect(f.filtered.value.map((r) => r.id)).toEqual([2]);
        f.clearAll();
        f.toggleFlag('sin_colocacion');
        expect(f.filtered.value.map((r) => r.id)).toEqual([3]);
    });

    it('ordena por EBITDA descendente por defecto y alterna la dirección', () => {
        const f = useHardDataFilters(rows);
        expect(f.filtered.value.map((r) => r.id)).toEqual([1, 3, 2]);
        f.setSort('ebitda');
        expect(f.filtered.value.map((r) => r.id)).toEqual([2, 3, 1]);
        f.setSort('name');
        expect(f.filtered.value[0].name).toBe('ADRIAN DIAZ MENA');
    });

    it('encuentra por teléfono (con o sin espacios) y por correo', () => {
        const people = ref<HardDataRow[]>([
            row(1, 'ANA RUIZ', 'TULA', 'ORO', {
                phone: '771 123 4567',
                email: 'ana.ruiz@mr-lana.com',
            }),
            row(2, 'LUIS SOTO', 'TULA', 'ORO', { phone: '5598765432' }),
            row(3, 'EVA LARA', 'TULA', 'ORO', { phone: null, email: null }),
        ]);
        const f = useHardDataFilters(people);
        f.query.value = '7711234567';
        expect(f.filtered.value.map((r) => r.id)).toEqual([1]);
        f.query.value = '771 123';
        expect(f.filtered.value.map((r) => r.id)).toEqual([1]);
        f.query.value = '9876';
        expect(f.filtered.value.map((r) => r.id)).toEqual([2]);
        f.query.value = 'ana.ruiz@mr-lana.com';
        expect(f.filtered.value.map((r) => r.id)).toEqual([1]);
        f.query.value = 'MR-LANA';
        expect(f.filtered.value.map((r) => r.id)).toEqual([1]);
    });

    it('arma las categorías con el orden, nombre y color que define el administrador', () => {
        const legend = ref<CategoryInfo[]>([
            {
                key: 'ORO',
                label: 'Oro',
                color: '#d4a017',
                scheme: 'General',
                detail: 'EBITDA ≥ $100,000',
            },
            {
                key: 'PLATA',
                label: 'Plata',
                color: '#94a3b8',
                scheme: 'General',
                detail: 'No alcanza los niveles anteriores.',
            },
            {
                key: 'ELITE',
                label: 'Élite',
                color: '#7c3aed',
                scheme: 'Gerentes de sucursal',
                detail: 'Mora ≤ 5%',
            },
            {
                key: 'SIN CARTERA',
                label: 'Sin cartera',
                color: '#64748b',
                scheme: null,
                detail: '',
            },
        ]);
        const people = ref<HardDataRow[]>([
            row(1, 'ANA RUIZ', 'TULA', 'PLATA', {
                category_label: 'Plata',
                category_color: '#94a3b8',
            }),
            row(2, 'LUIS SOTO', 'ORIZABA', 'ORO', {
                category_label: 'Oro',
                category_color: '#d4a017',
            }),
            row(3, 'EVA LARA', 'TULA', 'ORO', {
                category_label: 'Oro',
                category_color: '#d4a017',
            }),
            // Categoría que no viene en la lista: se agrega al final con los datos de la fila.
            row(4, 'RAUL MEZA', 'TULA', 'BRONCE', {
                category_label: 'Bronce',
                category_color: '#b45309',
            }),
        ]);
        const f = useHardDataFilters(people, legend);

        // Orden de la lista; «Élite» y «Sin cartera» no aparecen porque nadie las tiene.
        expect(f.categoryFacets.value).toEqual([
            {
                key: 'ORO',
                label: 'Oro',
                color: '#d4a017',
                hint: 'General: EBITDA ≥ $100,000',
                count: 2,
            },
            {
                key: 'PLATA',
                label: 'Plata',
                color: '#94a3b8',
                hint: 'General: No alcanza los niveles anteriores.',
                count: 1,
            },
            {
                key: 'BRONCE',
                label: 'Bronce',
                color: '#b45309',
                hint: '',
                count: 1,
            },
        ]);
        expect(f.categoryLabel('ORO')).toBe('Oro');

        // El conteo sigue al resto de filtros, pero la categoría no desaparece.
        f.toggleBranch('ORIZABA');
        expect(f.categoryFacets.value.map((c) => [c.key, c.count])).toEqual([
            ['ORO', 1],
            ['PLATA', 0],
            ['BRONCE', 0],
        ]);
        f.clearAll();

        f.toggleCategory('ORO');
        expect(f.filtered.value.map((r) => r.id).sort()).toEqual([2, 3]);
        f.clearAll();

        // Se encuentra por el nombre visible y se sugiere con su color.
        f.query.value = 'bronce';
        expect(f.filtered.value.map((r) => r.id)).toEqual([4]);
        expect(f.suggestions.value).toContainEqual({
            kind: 'category',
            value: 'BRONCE',
            label: 'Bronce',
            color: '#b45309',
            count: 1,
        });
    });

    it('sin lista de categorías usa las de siempre y oculta «Sin cartera» si nadie la tiene', () => {
        const f = useHardDataFilters(rows);
        expect(f.categoryFacets.value.map((c) => [c.key, c.count])).toEqual([
            ['JUNIOR', 1],
            ['MANTENIDO', 2],
        ]);
        expect(f.categoryLabel('MANTENIDO')).toBe('Mantenido');
    });

    it('el personal sin cartera no cuenta como alerta', () => {
        const people = ref<HardDataRow[]>([
            row(1, 'GERENTE UNO', 'TULA', 'SIN CARTERA', {
                support: true,
                ebitda: -50,
                placement: 0,
            }),
            row(2, 'GESTOR DOS', 'TULA', 'MANTENIDO', { ebitda: -10 }),
        ]);
        const f = useHardDataFilters(people);
        f.toggleFlag('ebitda_negativo');
        expect(f.filtered.value.map((r) => r.id)).toEqual([2]);
        expect(f.categoryFacets.value.map((c) => c.key)).toEqual([
            'MANTENIDO',
            'SIN CARTERA',
        ]);
    });

    it('ordena por antigüedad y deja al final a quien no tiene fecha de alta', () => {
        const people = ref<HardDataRow[]>([
            row(1, 'A', 'TULA', 'ORO', { seniority: null }),
            row(2, 'B', 'TULA', 'ORO', {
                seniority: { months: 27, label: '2 años 3 meses' },
            }),
            row(3, 'C', 'TULA', 'ORO', {
                seniority: { months: 5, label: '5 meses' },
            }),
        ]);
        const f = useHardDataFilters(people);
        f.setSort('seniority');
        expect(f.filtered.value.map((r) => r.id)).toEqual([2, 3, 1]);
        f.setSort('seniority');
        expect(f.filtered.value.map((r) => r.id)).toEqual([3, 2, 1]);
    });
});

describe('categorías y fechas', () => {
    it('usa el nombre y color de la fila, y el respaldo fijo si no vienen', () => {
        expect(resolveCategory('ORO', 'Oro', '#D4A017')).toMatchObject({
            key: 'ORO',
            label: 'Oro',
            color: '#D4A017',
        });
        expect(resolveCategory('diamante')).toMatchObject({
            label: 'Diamante',
            color: '#0ea5e9',
        });
        // Clave desconocida o color inválido: nombre legible y tono neutro.
        expect(resolveCategory('PLATINO', null, 'red; x')).toMatchObject({
            label: 'Platino',
            color: '#64748b',
        });
    });

    it('escribe la fecha de alta como «12 mar 2024»', () => {
        expect(shortDate('2024-03-12')).toBe('12 mar 2024');
        expect(shortDate('2023-12-01')).toBe('1 dic 2023');
        expect(shortDate(null)).toBeNull();
        expect(shortDate('sin fecha')).toBeNull();
    });
});
