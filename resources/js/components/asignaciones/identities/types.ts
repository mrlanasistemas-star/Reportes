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
    looks_vacancy?: boolean;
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
    vacancies: IdentityVacancy[];
    staff: PayrollPerson[];
};

/** Opción del buscador de personas. */
export type PersonOption = {
    employee_id: number | null;
    name: string;
    branch: string | null;
    position: string | null;
    /** payroll: con nómina · income: sin nómina · lendus: solo en Lendus. */
    kind: 'payroll' | 'income' | 'lendus';
};

/** Quién cubrió una vacante y cuándo. */
export type VacancyCoverage = {
    id: number;
    employee_id: number;
    employee_name: string;
    position: string | null;
    starts_on: string;
    ends_on: string;
    note: string | null;
    periods: string[];
};

/** Usuario vacante registrado. */
export type IdentityVacancy = {
    id: number;
    name: string;
    branch_name: string | null;
    note: string | null;
    user_name: string | null;
    updated_at: string | null;
    coverages: VacancyCoverage[];
};

/** Rango de fechas (YYYY-MM-DD). */
export type DateRange = { start: string | null; end: string | null };
