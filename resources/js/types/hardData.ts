/** Tipos del módulo «Rentabilidad individual» (/rentabilidad-individual) — espejo de App\Services\HardData\HardDataService. */

import type { CategoryInfo } from '@/lib/hardData';

export type { CategoryInfo };

export type HardDataPeriod = {
    id: number;
    name: string;
    range: string | null;
    type: string;
    year: number | null;
    month: number | null;
};

export type HardDataCategory =
    | 'DIAMANTE'
    | 'MASTER'
    | 'SENIOR'
    | 'JUNIOR'
    | 'MANTENIDO';

export type HardDataBucket = { contracts: number; amount: number };

export type HardDataRow = {
    id: number;
    name: string;
    code: string | null;
    promoter_code: string | null;
    position: string | null;
    branch_id: number | null;
    branch: string | null;
    region: string | null;
    routes: string[];
    status: string | null;
    roster_label: string | null;
    placement: number;
    operations: number;
    placement_by_product: {
        product: string | null;
        operations: number;
        amount: number;
    }[];
    recovery: number;
    recovery_components: Record<string, number> | null;
    portfolio: number;
    overdue: number;
    current: number;
    mora_pct: number | null;
    buckets: Record<string, HardDataBucket>;
    payroll: number;
    perceptions: number;
    deductions: number;
    payroll_concepts: Record<string, number>;
    commissions: number;
    opex: number;
    opex_items: {
        category: string;
        concept: string;
        amount: number;
        type: string;
    }[];
    income_base: number;
    total_expenses: number;
    ebitda: number;
    margin_pct: number | null;
    /** Clave de la categoría (mayúsculas, sin acentos), p. ej. 'DIAMANTE', 'ORO', 'SIN CARTERA'. */
    category: HardDataCategory | string;
    /** Nombre y color definidos en el módulo «Categorías» (faltan en datos guardados antes). */
    category_label?: string;
    category_color?: string;
    /** Esquema que se le aplicó («General», «Gerentes de sucursal») y por qué quedó en esa categoría. */
    category_scheme?: string | null;
    category_detail?: string | null;
    /** Datos del colaborador según MR LANA PEOPLE (null si no se empató o People no los concede). */
    hire_date?: string | null;
    seniority?: { months: number; label: string } | null;
    phone?: string | null;
    /** Correo de la empresa; solo gerencia y coordinación lo traen. */
    email?: string | null;
    /** Ruta relativa al sitio; anteponer usePage().props.base. */
    photo_url?: string | null;
    /** Sucursal según Reportería (para comparar con la de People). */
    reportes_branch?: string | null;
    /** Datos de MR LANA PEOPLE si se empató (por clave NOI o por nombre). */
    /** Cobra nómina sin ingresos propios (gerente, coordinación…), activo en People. */
    support?: boolean;
    people?: {
        via: 'clave' | 'nombre';
        number: string | null;
        status: string | null;
        is_baja: boolean;
        baja_date: string | null;
    } | null;
};

export type HardDataDataset = {
    period: HardDataPeriod;
    status: 'ok' | 'not_available' | string;
    message: string | null;
    calculated_at: string | null;
    rows: HardDataRow[];
    /** Categorías que pueden aparecer, ya en el orden en que se listan (filtros y leyenda). */
    categories?: CategoryInfo[];
    /** Colaboradores del alcance que no se muestran (sin ingresos o sin nómina en el periodo). */
    hidden?: number;
    scope: {
        general: boolean;
        label: string;
        /** all = todas las sucursales de su alcance; branch = solo su sucursal; none = sin permiso/sucursal. */
        mode?: 'all' | 'branch' | 'none';
        /** Sucursales oficiales que puede ver (vacío con alcance general). */
        branches?: string[];
        can_export?: boolean;
        /** Explicación cuando no hay sucursal asignada. */
        message?: string | null;
    };
    people?: {
        configured: boolean;
        connected: boolean;
        stale: boolean;
        synced_at: string | null;
        matched: number;
        unmatched: number;
        error: string | null;
        /** Si People ya concedió datos de contacto y fotos. */
        extras?: { contacto: boolean; foto: boolean };
    };
};

export type HardDataHistoryPoint = {
    period: HardDataPeriod;
    present: boolean;
    branch?: string | null;
    placement?: number;
    recovery?: number;
    portfolio?: number;
    overdue?: number;
    mora_pct?: number | null;
    payroll?: number;
    opex?: number;
    ebitda?: number;
    category?: string;
    category_label?: string;
    category_color?: string;
};

export type HardDataSortKey =
    | 'name'
    | 'placement'
    | 'recovery'
    | 'portfolio'
    | 'mora_pct'
    | 'ebitda'
    | 'payroll'
    | 'seniority';

export type HardDataFlag =
    | 'mora_alta'
    | 'ebitda_negativo'
    | 'sin_colocacion'
    | 'baja';
