/**
 * Tipos del módulo «Categorías» (/categorias): lo que envía
 * CategorySchemeService::payload() y lo que la pantalla edita antes de guardar.
 */

/** Categoría de sucursal: el último nivel (Mantenido) no lleva mínimo. */
export type BranchLevel = {
    key: string;
    label: string;
    color: string;
    min: number | null;
    default_min: number | null;
};

export type BranchCategories = {
    levels: BranchLevel[];
    /** Los mínimos ya no son los predeterminados. */
    customized: boolean;
};

export type CategoryOperator = 'gte' | 'gt' | 'lte' | 'lt';

export type CategoryCondition = {
    metric: string;
    op: CategoryOperator;
    value: number;
};

export type CategoryLevel = {
    key: string;
    label: string;
    color: string;
    conditions: CategoryCondition[];
};

/** Esquema de categorías de colaboradores (el «General» o uno por puesto). */
export type EmployeeScheme = {
    id: number;
    name: string;
    description: string | null;
    positions: string[];
    is_default: boolean;
    is_active: boolean;
    levels: CategoryLevel[];
    updated_at: string | null;
};

export type MetricUnit = 'money' | 'percent' | 'number' | 'months';

/** Indicador con el que se puede escribir una condición. */
export type CategoryMetric = {
    key: string;
    label: string;
    unit: MetricUnit;
    group: string;
    higher_is_better: boolean;
};

export type CategoryOperatorOption = { key: CategoryOperator; symbol: string };

/** Puesto conocido, con cuántas personas activas tiene y qué esquema lo usa. */
export type CategoryPosition = {
    key: string;
    label: string;
    count: number;
    scheme_id: number | null;
    scheme: string | null;
};

export type CategoryPeriod = {
    id: number;
    name: string;
    range: string | null;
    type: string;
};

/** Props de la página Categorias/Index. */
export type CategoriesPageProps = {
    branch: BranchCategories;
    employee: EmployeeScheme[];
    metrics: CategoryMetric[];
    operators: CategoryOperatorOption[];
    positions: CategoryPosition[];
    periods: CategoryPeriod[];
    canEdit: boolean;
};

// ── Borrador del editor (lo que se escribe antes de guardar) ────────────────

/** Condición en edición: el número se escribe como texto ('' = vacío). */
export type ConditionDraft = {
    uid: number;
    metric: string;
    op: CategoryOperator;
    value: string;
};

export type LevelDraft = {
    uid: number;
    label: string;
    color: string;
    conditions: ConditionDraft[];
};

export type SchemeDraft = {
    name: string;
    description: string;
    positions: string[];
    is_active: boolean;
    levels: LevelDraft[];
};

/** Cuerpo que esperan POST/PUT /categorias/colaboradores y la vista previa. */
export type SchemePayload = {
    name: string;
    description: string;
    positions: string[];
    is_active: boolean;
    levels: {
        label: string;
        color: string;
        conditions: CategoryCondition[];
    }[];
};

/** Respuesta de POST /categorias/vista-previa. */
export type SchemePreviewResult = {
    period: { name: string } & Record<string, unknown>;
    total: number;
    levels: {
        key: string;
        label: string;
        color: string;
        count: number;
        people: { name: string; branch: string | null }[];
    }[];
};

/** Errores de validación por campo (name, positions, levels, levels.0.label…). */
export type SchemeErrors = Record<string, string>;
