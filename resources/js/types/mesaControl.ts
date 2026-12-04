/**
 * Mesa de Control — contrato JSON de la API v1 de Chat Manager
 * (chatManager/docs/mesa-de-control.md §7). Reportes solo lo muestra: no
 * recalcula. Un indicador sin valor llega como `{ value: null, reason }`:
 * not_applicable → «No aplica», not_available → «No disponible», nunca 0.
 */
export type McReason = 'not_applicable' | 'not_available' | null;

export type McMetric = { value: number | null; reason: McReason };

export type McPeriodType = 'day' | 'week' | 'month' | 'range';

export type McOutcome = 'approved' | 'rejected' | 'cancelled';

export type McPeriod = {
    type: McPeriodType;
    from: string;
    to: string;
    label: string;
    open: boolean;
    generated_at: string;
    timezone: string;
};

export type McResults = {
    processed: number;
    approved: number;
    rejected: number;
    cancelled: number;
    approved_pct: McMetric;
    rejected_pct: McMetric;
    cancelled_pct: McMetric;
    without_outcome: number;
    administrative: number;
    authorized_amount: number;
    average_ticket: McMetric;
    net_hours: McMetric;
    productivity: McMetric;
    minutes_per_request: McMetric;
};

export type McGoal = {
    processed: number;
    goal: number;
    compliance: McMetric;
    gap: number | null;
};

export type McDayRow = {
    date: string;
    label: string;
    worked: boolean;
    processed: number;
    goal: number;
    compliance: McMetric;
    approved: number;
    rejected: number;
    cancelled: number;
};

export type McTimes = {
    lead_time: McMetric;
    lead_time_stddev: McMetric;
    /** Percentil 90 del lead time (rango más cercano); APIs anteriores no lo traen. */
    lead_time_p90?: McMetric;
    active_attention: McMetric;
    queue_time: McMetric;
    sla_closures: McMetric;
    sla_minutes: number;
    evaluable: number;
};

export type McQuality = {
    fpy: McMetric;
    reprocess_pct: McMetric;
    reprocess_by_cause: { cause: string; label: string; count: number }[];
};

export type McFlow = {
    initial: number;
    received: number;
    processed: number;
    without_outcome: number;
    administrative: number;
    final_pending: number;
    unreconciled: number;
    out_of_sla_pending: number;
};

export type McFinding = {
    id: number;
    finding: string;
    action: string | null;
    responsible: string | null;
    due_date: string | null;
    author: string;
    updated_at: string;
};

export type McAnalystRow = {
    id: number;
    name: string;
    processed: number;
    goal: number;
    compliance: McMetric;
    gap: number | null;
    productivity: McMetric;
    sla_closures: McMetric;
    fpy: McMetric;
    net_hours: McMetric;
    meets_goal: boolean | null;
};

export type McParetoItem = {
    key: string;
    label: string;
    value: number;
    share: number;
    cumulative: number;
    in_group: boolean;
    position: number;
};

export type McParetoSplit = {
    count: number;
    categories_pct: number;
    value: number;
    value_pct: number;
};

export type McPareto = {
    no_base: boolean;
    total: number;
    items: McParetoItem[];
    cut_position: number | null;
    group: McParetoSplit;
    rest: McParetoSplit;
    reading: string;
    losses: McParetoItem[];
    reconciliation: {
        positive: number;
        negative: number;
        net: number;
        zero_count: number;
    };
};

/** Un grupo del desglose de créditos (sucursal, producto o tipo). */
export type McCreditGroup = {
    label: string;
    total: number;
    approved: number;
    rejected: number;
    cancelled: number;
    /** Monto autorizado, en pesos. */
    amount: number;
    /** Autorizadas ÷ (autorizadas + rechazadas) × 100; null sin ninguna. */
    approval_rate: number | null;
};

/** Procesadas por sucursal (etiqueta del contacto en Chat Manager), producto y tipo. */
export type McCreditBreakdown = {
    by_branch: McCreditGroup[];
    by_product: McCreditGroup[];
    by_type: McCreditGroup[];
};

type McBoardBase = {
    /** Ausente con versiones de Chat Manager anteriores al 4-dic-2026. */
    breakdown?: McCreditBreakdown;
    period: McPeriod;
    results: McResults;
    goal: McGoal;
    days: McDayRow[];
    times: McTimes;
    quality: McQuality;
    flow: McFlow;
    findings: McFinding[];
};

export type McTeamBoard = McBoardBase & {
    capacity: {
        analysts_in_goal: number;
        analysts_evaluable: number;
        demand: number;
        available_hours: McMetric;
        takt_minutes: McMetric;
    };
    analysts: McAnalystRow[];
    team_row: McAnalystRow;
    pareto: McPareto;
};

export type McAnalystBoard = McBoardBase & {
    analyst: { id: number; name: string };
};

export type McDetailRow = {
    id: number;
    folio: string;
    client: string | null;
    branch: string | null;
    product: string | null;
    type: string | null;
    analyst: string | null;
    status: string;
    outcome: string | null;
    outcome_label: string | null;
    amount: number | null;
    received_at: string;
    taken_at: string | null;
    resolved_at: string | null;
    lead_minutes: number | null;
    queue_minutes: number | null;
    active_minutes: number | null;
    reprocesses: number;
    url: string;
};

export type McDetailPage = {
    data: McDetailRow[];
    meta: {
        next_cursor: string | null;
        prev_cursor: string | null;
        limit: number;
    };
};

export type McFilterOptions = {
    analysts: { id: number; name: string }[];
    departments: { id: number; name: string }[];
    branches: string[];
    products: string[];
    types: string[];
    outcomes: { value: string; label: string }[];
    periods: McPeriodType[];
    timezone: string;
};

/** Periodo y filtros (lista blanca de ControlDeskQuery en el backend). */
export type McQuery = {
    period: McPeriodType;
    date?: string;
    from?: string;
    to?: string;
    analyst?: number;
    department?: number;
    branch?: string;
    product?: string;
    type?: string;
    outcome?: McOutcome;
};

/** Cifra del detalle (drill-down). */
export type McDetailMetric =
    | 'processed'
    | 'approved'
    | 'rejected'
    | 'cancelled'
    | 'without_outcome'
    | 'administrative'
    | 'received'
    | 'final_pending'
    | `day:${string}`;

/** Props comunes de las páginas (sin URL ni token de Chat Manager). */
export type McPageProps = {
    connection: { configured: boolean; sample: boolean };
    query: Partial<Record<keyof McQuery, string | number>>;
    can: { export: boolean };
};

/** Error ya traducido por Reportes (MesaControlController::proxy). */
export type McError = {
    message: string;
    code: string;
    status: number;
    requestId?: string | null;
    retryAfter?: number | null;
};
