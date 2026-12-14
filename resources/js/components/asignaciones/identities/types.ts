/** Persona con nómina sugerida para un registro con ingresos. */
export type IdentitySuggestion = {
    employee_id: number;
    name: string;
    branch: string | null;
    position: string | null;
    score: number;
    reason: string;
};

/** Registro de un periodo (ingresos sin nómina o nómina sin ingresos). */
export type IdentityPerson = {
    employee_id: number | null;
    employee_ids: number[];
    name: string;
    branch: string | null;
    position: string | null;
    placement: number;
    recovery: number;
    portfolio: number;
    payroll: number;
    opex: number;
    without_record: boolean;
    suggestions?: IdentitySuggestion[];
};

/** Persona con nómina del periodo (para elegir a mano). */
export type PayrollPerson = {
    employee_id: number;
    name: string;
    branch: string | null;
    position: string | null;
};

/** Unión registrada (alias de identidad). */
export type IdentityMerge = {
    id: number;
    employee_id: number;
    employee_name: string;
    alias_name: string;
    source: string;
    source_label: string;
    user_name: string | null;
    updated_at: string | null;
};

/** Respuesta de GET /asignaciones-empleado-sucursal/identidades/{period}. */
export type IdentityReview = {
    period: { id: number; label: string };
    available: boolean;
    message: string | null;
    income_without_payroll: IdentityPerson[];
    payroll_without_income: IdentityPerson[];
    payroll_people: PayrollPerson[];
    merges: IdentityMerge[];
};
