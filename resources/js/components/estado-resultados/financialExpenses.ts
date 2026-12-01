/**
 * Gastos financieros (intereses LEROM / BBVA desde la tabla de amortización).
 * Contrato de GET /estado-resultados/{period}/gastos-financieros
 * (FinancialExpenseService::panel).
 */

/**
 * Archivo de tabla de amortización cargado para un crédito: estado (vigente o
 * sustituida), filas, rango de fechas, totales de pago/capital/interés, columnas
 * detectadas, advertencias y quién/cuándo lo subió o sustituyó.
 */
export interface AmortizationUpload {
    id: number;
    name: string;
    hash: string;
    status: 'vigente' | 'sustituida' | string;
    rows: number;
    first_date: string | null;
    last_date: string | null;
    total_payment: string;
    total_principal: string;
    total_interest: string;
    /** 24-nov-2026: IVA de interés, comisión financiera y su IVA (el IVA nunca es gasto). */
    total_interest_vat?: string;
    total_commission?: string;
    total_commission_vat?: string;
    /** simulacion = documento NO vinculante del acreedor; definitivo = tabla confirmada. */
    document_kind?: DocumentKind;
    columns: Record<string, string>;
    /** 01-dic-2026: encabezado del documento (tabla proporcional LEROM) y cuadre del renglón TOTAL. */
    document?: AmortizationDocument | null;
    warnings: string[];
    uploaded_by: string | null;
    uploaded_at: string | null;
    superseded_at: string | null;
}

/**
 * Encabezado del archivo de la tabla. `proporcional` = la tabla es la PARTE de MR LANA del
 * contrato («Total pagado por nosotros», «Total del contrato», «Proporción aplicada»). Sólo dato de
 * validación: los importes del ER salen de los renglones.
 */
export interface AmortizationDocument {
    kind: 'tabla' | 'proporcional';
    title: string | null;
    total_paid_by_us: string | null;
    contract_total: string | null;
    /** Fracción 0..1 (8 decimales). */
    proportion: string | null;
    totals_row?: Record<string, string | number> | null;
    sums?: Record<string, string>;
}

/**
 * Renglón de la tabla de amortización: número de pago, fecha, pago, capital,
 * interés, IVA del interés, saldo y origen (archivo o captura manual).
 */
export interface AmortizationRow {
    id: number;
    number: number | null;
    date: string;
    payment: string;
    principal: string;
    interest: string;
    interest_vat: string | null;
    /** Comisión financiera del pago (LEROM). NO es interés. */
    commission?: string | null;
    commission_vat?: string | null;
    balance: string | null;
    origin: 'archivo' | 'captura' | string;
    source_row: number | null;
}

/**
 * Pago esperado según la tabla y si se encontró en el estado de cuenta; `match`
 * trae el movimiento bancario emparejado (fecha, monto, días y diferencia).
 */
export interface BankExpected {
    row_id: number;
    number: number | null;
    date: string;
    payment: string;
    status: 'encontrado' | 'no_encontrado';
    match: {
        fingerprint: string;
        date: string;
        amount: string;
        concept: string | null;
        days: number;
        difference: string;
    } | null;
}

/**
 * Evidencia bancaria del crédito: patrón de búsqueda, tolerancias de días y
 * monto, pagos esperados, cargos del banco sin emparejar y totales del cotejo.
 */
export interface BankEvidence {
    pattern: string | null;
    tolerance_days: number;
    tolerance_amount: string;
    expected: BankExpected[];
    unmatched_bank: Array<{
        fingerprint: string;
        date: string;
        amount: string;
        concept: string | null;
    }>;
    totals: {
        expected_count: number;
        found_count: number;
        matched_count: number;
        expected: string;
        found: string;
        difference: string;
    };
}

/**
 * Situación de un crédito en el periodo: datos del crédito, tabla vigente, si
 * cubre el periodo, renglones y totales del periodo, evidencia bancaria, ajuste
 * de interés aplicado, valor congelado de la versión aprobada e historial de
 * archivos.
 */
export interface CreditPeriod {
    credit: {
        id: number;
        key: string;
        name: string;
        creditor: string | null;
        periodicity: 'diaria' | 'semanal' | 'mensual' | string;
        concept: string;
        concept_label: string;
        /** Concepto de ajuste de la comisión (LEROM: comisiones_financieras). */
        commission_concept?: string | null;
        commission_concept_label?: string | null;
    };
    /** Política de reconocimiento del costo financiero del crédito (CreditRecognitionPolicy). */
    policy?: CreditPolicy;
    upload: AmortizationUpload | null;
    has_table: boolean;
    /** Compatibilidad: coverage.status es completo o parcial. */
    covered: boolean;
    coverage?: Coverage;
    rows: AmortizationRow[];
    totals: {
        count: number;
        payment: string;
        principal: string;
        interest: string;
        interest_vat: string;
        commission?: string;
        commission_vat?: string;
    };
    first_date: string | null;
    last_date: string | null;
    /** Legado (UI actual): cotejo simple tabla vs. banco. Lo nuevo está en creditor_payments. */
    bank: BankEvidence;
    creditor_payments?: CreditorPayments;
    /** Cobertura de FONDOS (máx. aportaciones / pagos al acreedor) repartida FIFO: indicador, NO pago. */
    application?: CreditApplication;
    /** Liquidación separada: aportado · fondos · observado · conciliado · confirmado · costo. */
    settlement?: CreditSettlement;
    contributions?: CreditContributions;
    status?: CreditStatus;
    recognized?: CreditRecognized;
    commission_adjustment?: CreditAdjustment | null;
    adjustment: {
        key: string;
        label: string;
        state: string;
        amount: string | null;
        origin: 'manual' | 'tabla_amortizacion' | null;
        difference: string | null;
        updated_by: string | null;
        notes: string | null;
    } | null;
    frozen?: {
        version: number;
        state: string | null;
        amount: string | null;
        live_amount: string | null;
        outdated: boolean;
    };
    history: AmortizationUpload[];
}

/**
 * Respuesta completa del panel de gastos financieros: periodo, versión
 * bloqueada (si la hay), créditos, totales y reglas de carga del archivo.
 */
export interface FinancialExpensesPayload {
    period: { id: number; label: string; start: string; end: string };
    locked: { version: number } | null;
    credits: CreditPeriod[];
    totals: {
        payment: string;
        principal: string;
        interest: string;
        interest_vat: string;
        commission?: string;
        commission_vat?: string;
    };
    summary?: FinancialSummary;
    /** Aportaciones que no se pudieron atribuir a un crédito (sin acreedor o con dos). */
    contributions_unassigned?: Contribution[];
    allocation?: FinancialAllocation;
    rules: {
        extensions: string[];
        accept: string;
        columns: string[];
        tolerance: string;
        document_kinds?: DocumentKind[];
        tolerance_days?: number;
        tolerance_amount?: string;
        late_window_days?: number;
        commissions_in_financial_result?: boolean;
        allocation_method?: string;
        max_installments_per_charge?: number;
        policy_bases?: Record<RecognitionBasis, string>;
    };
}

/* ───────────── Contrato 24-nov-2026 (FinancialExpenseService::panel / allocation) ─────────────
 * Campos NUEVOS y opcionales (?) para no romper los componentes actuales. Importes: string con
 * 2 decimales. Las cuentas bancarias siempre llegan enmascaradas («****1234»).
 */

export type DocumentKind = 'simulacion' | 'definitivo';

/**
 * Cobertura de la tabla sobre el periodo. «parcial» (la tabla empieza o termina dentro del
 * periodo) es VÁLIDA y alimenta el ER; «fuera_de_calendario» = sin pagos programados (antes del
 * primero o después del último); NUNCA significa liquidado.
 */
export interface Coverage {
    status: 'completo' | 'parcial' | 'sin_tabla' | 'fuera_de_calendario';
    position: 'antes' | 'despues' | null;
    reason: string;
}

/** Resumen del ajuste del ER de un concepto (interés o comisión). */
export interface CreditAdjustment {
    key: string;
    label: string;
    state: string;
    amount: string | null;
    origin: 'manual' | 'tabla_amortizacion' | null;
    difference: string | null;
    updated_by: string | null;
    notes: string | null;
}

/** Movimiento bancario referenciado (cuenta enmascarada). */
export interface MovementRef {
    fingerprint: string;
    date: string;
    amount: string;
    concept: string | null;
    account: string;
    branch: string | null;
}

export type CreditorPaymentStatus =
    | 'conciliado'
    | 'parcial'
    | 'no_localizado'
    | 'atrasado'
    | 'adelantado';

/**
 * Renglón previsto de la tabla contra los cargos al acreedor. `stage`: previsto (sólo tabla),
 * observado (con cargo) o confirmado (periodo aprobado o cargos clasificados a mano). Con
 * varios cargos posibles no se asocia ninguno: `ambiguous` + `candidates`.
 */
export interface CreditorPaymentRow {
    row_id: number;
    number: number | null;
    scheduled_date: string;
    bank_date: string | null;
    expected_payment: string;
    detected_payment: string;
    principal: string;
    interest: string;
    commission: string;
    /** IVA de interés + IVA de comisión (separado, nunca gasto). */
    vat: string;
    /** detectado − esperado. */
    difference: string;
    status: CreditorPaymentStatus;
    stage: 'previsto' | 'observado' | 'confirmado';
    /** La fecha prevista ya pasó (hoy, CDMX). */
    due: boolean;
    days: number | null;
    movements: MovementRef[];
    ambiguous: boolean;
    candidates: MovementRef[];
    /** Fondos asignados a este pago (FIFO) y lo que le falta, al centavo (indicador, no pago). */
    applied?: string;
    shortfall?: string;
    coverage?: PaymentCoverage;
    /** Estado de PAGO sólo por conciliación bancaria contra la tabla. */
    paid_state?: PaidState;
    /** Un solo cargo pagó varias cuotas consecutivas (p. ej. 5 pagos diarios en un cargo semanal). */
    group?: {
        size: number;
        amount: string;
        numbers: Array<number | null>;
    } | null;
}

/** Estado de pago de una cuota según el banco. */
export type PaidState = 'pagada' | 'parcial' | 'sin_pago';

/** Cargo al acreedor que no se asoció a una cuota del periodo. */
export type UnscheduledKind =
    | 'otro_periodo'
    | 'ambiguo'
    | 'extraordinario'
    | 'sin_referencia';

/** Bases de reconocimiento de un componente del costo financiero. */
export type RecognitionBasis = 'programado' | 'pagado' | 'excluir';

/** Política de reconocimiento de un crédito (por componente). */
export interface CreditPolicy {
    interest: RecognitionBasis;
    commission: RecognitionBasis;
    interest_label: string;
    commission_label: string;
    status: 'pendiente_aprobar' | 'aprobada';
    status_label: string;
    source: 'credito' | 'configuracion';
    approved_by: number | null;
    approved_at: string | null;
    notes: string | null;
}

/** Costo de un componente: programado (tabla) · pagado (banco) · reconocido (EBT) · pendiente. */
export interface ComponentRecognition {
    basis: RecognitionBasis;
    basis_label: string;
    in_result: boolean;
    scheduled: string;
    paid: string | null;
    recognized: string;
    pending: string;
    difference: string | null;
    available: boolean;
    preliminary: boolean;
}

/** Liquidación del crédito en el periodo, cada concepto por separado. */
export interface CreditSettlement {
    scheduled: {
        count: number;
        payment: string;
        principal: string;
        interest: string;
        commission: string;
        vat: string;
    };
    contributions: { identified: string; pending: string; total: string };
    /** Indicador: máx(aportaciones, observado). No es pago. */
    funds_coverage: string;
    paid_observed: string;
    reversals: string;
    paid_net: string;
    paid_reconciled: string;
    paid_confirmed: string;
    paid_other_period: string;
    unscheduled: string;
    counts: { paid: number; partial: number; unpaid: number; expected: number };
    principal_amortized: string;
    interest: {
        scheduled: string;
        paid: string;
        recognized: string;
        pending: string;
        basis: RecognitionBasis;
    };
    commission: {
        scheduled: string;
        paid: string;
        recognized: string;
        pending: string;
        basis: RecognitionBasis;
        in_result: boolean;
    };
    vat_paid: string;
    differences: {
        paid_vs_scheduled: string;
        observed_vs_contributions: string;
        contributions_vs_scheduled: string;
        recognized_vs_paid_cost: string;
    };
    preliminary: boolean;
    checks: {
        breakdown: { difference: string; tolerance: string; ok: boolean };
    };
}

/** Cobertura de un pago con lo aplicado: cubierto / parcial / sin_cubrir. */
export type PaymentCoverage = 'cubierto' | 'parcial' | 'sin_cubrir';

/**
 * COBERTURA DE FONDOS del crédito (FinancialExpenseService::applyFunds): indicador, no pago.
 * applied = máx(contributed, paid_to_creditor): es el mismo dinero (entra por depósito de
 * las sucursales y sale por cargo al acreedor), por eso no se suma. Se reparte FIFO sobre
 * los pagos de la tabla; difference = applied − expected (negativo = faltante de fondos).
 */
export interface CreditApplication {
    rule: 'indicador_cobertura_fondos' | 'max_aportaciones_pagos';
    label?: string;
    basis: 'aportaciones' | 'pagos_acreedor' | 'sin_fondos';
    expected: string;
    contributed: string;
    paid_to_creditor: string;
    applied: string;
    difference: string;
    shortfall: string;
    excess: string;
    due_shortfall: string;
    expected_count: number;
    covered_count: number;
    partial_count: number;
    uncovered_count: number;
    note: string;
}

/** Pagos al acreedor del periodo (cargos que coinciden con bank_pattern). */
export interface CreditorPayments {
    pattern: string | null;
    tolerance_days: number;
    tolerance_amount: string;
    rows: CreditorPaymentRow[];
    /** Cargos al acreedor sin cuota del periodo (otro periodo, ambiguos, extraordinarios, sin referencia). */
    unscheduled: Array<
        MovementRef & {
            status: 'no_previsto';
            kind?: UnscheduledKind;
            reason?: string;
            numbers?: Array<number | null>;
        }
    >;
    /** Abonos del acreedor (devoluciones / reversos), listados aparte. */
    reversals: MovementRef[];
    totals: {
        expected_count: number;
        reconciled_count: number;
        expected: string;
        detected: string;
        detected_scheduled: string;
        unscheduled: string;
        reversals: string;
        difference: string;
        /** Cuotas con fondos completos (indicador). */
        covered_count?: number;
        /** Cuotas pagadas / parciales / sin pago SEGÚN EL BANCO. */
        paid_count?: number;
        partial_count?: number;
        unpaid_count?: number;
        paid_amount?: string;
        confirmed_amount?: string;
        other_period?: string;
        net_paid?: string;
        /** Sin conciliar en banco (cuotas no conciliadas + cargos sin cuota) y su importe. */
        unreconciled_count: number;
        unreconciled_amount: string;
    };
}

/**
 * Aportación de sucursal para el servicio de deuda (abono; rule aportacion_credito o
 * aportacion_credito_sugerida). Nunca marca un pago al acreedor como pagado.
 */
export interface Contribution {
    fingerprint: string;
    date: string;
    branch: string | null;
    account: string;
    concept: string | null;
    amount: string;
    credit_key: string | null;
    rule: string | null;
    manual: boolean;
    status: 'identificada' | 'pendiente';
    reason: string | null;
}

/** Aportaciones del periodo de un crédito. */
export interface CreditContributions {
    items: Contribution[];
    /** Sólo identificadas, por sucursal (orden alfabético). */
    by_branch: Array<{ branch: string; amount: string }>;
    identified: string;
    pending: string;
    total: string;
    count: number;
}

/**
 * Estado DERIVADO del crédito en el periodo (no se guarda). posible_liquidacion no es
 * «liquidado». document_balance es el saldo SEGÚN LA TABLA, no el saldo bancario.
 */
export interface CreditStatus {
    status:
        | 'vigente'
        /** Antes del primer pago de la tabla (first_payment; document_balance = monto del crédito). */
        | 'por_iniciar'
        | 'sin_pagos_programados'
        | 'pago_no_localizado'
        | 'pago_incompleto'
        | 'posible_liquidacion';
    reason: string;
    last_scheduled: { number: number | null; date: string } | null;
    next_payment: {
        number: number | null;
        date: string;
        payment: string;
    } | null;
    /** Primer pago de la tabla (para «Aún no inicia»). */
    first_payment?: {
        number: number | null;
        date: string;
        payment: string;
    } | null;
    remaining_payments: number;
    document_balance: string | null;
    document_balance_note: string;
    document_kind: DocumentKind | null;
}

/** Importes que el ER reconoce del crédito en el periodo (la captura manual gana). */
export interface CreditRecognized {
    interest: string;
    commission: string;
    total: string;
    /** Comisión de la tabla cuando la política la deja fuera del EBT (sólo informativa). */
    commission_informative: string | null;
    /** Política pendiente de aprobar o pagos sin conciliar. */
    preliminary?: boolean;
    detail?: {
        interest: ComponentRecognition;
        commission: ComponentRecognition;
    };
}

/** Resumen del periodo (consolidado). */
export interface FinancialSummary {
    observed_payment: string;
    /** Σ debía pagar / aplicado / faltante de los créditos con tabla (ver CreditApplication). */
    expected_payment?: string;
    applied_payment?: string;
    shortfall?: string;
    principal_informative: string;
    interest_recognized: string;
    commission_recognized: string;
    vat_separated: string;
    financial_cost: string;
    /** Negativo: lo que reduce el EBT. */
    ebt_effect: string;
    unreconciled: { count: number; amount: string };
    contributions_total: string;
    contributions_identified: string;
    contributions_pending: string;
    commissions_in_financial_result: boolean;
    commission_criterion: string;
    notes: string[];
    /** 01-dic-2026: cobertura de fondos, pagado conciliado/confirmado y costo programado/pagado/pendiente. */
    funds_coverage?: string;
    reversals?: string;
    paid_reconciled?: string;
    paid_confirmed?: string;
    paid_other_period?: string;
    principal_paid?: string;
    interest_scheduled?: string;
    interest_paid?: string;
    interest_pending?: string;
    commission_scheduled?: string;
    commission_paid?: string;
    commission_pending?: string;
    commission_informative?: string;
    vat_paid?: string;
    unpaid_scheduled?: string;
    preliminary?: boolean;
    policies?: Array<
        CreditPolicy & { credit_key: string; credit_name: string }
    >;
}

/**
 * Prorrateo GERENCIAL por sucursal de un crédito (analítico: no crea ajustes ni toca el ER ni
 * Radiografía). Σ branches.assigned + unassigned.amount = recognized.total, exacto a centavos.
 */
export interface AllocationCredit {
    credit_key: string;
    credit_name: string;
    recognized: { interest: string; commission: string; total: string };
    principal_informative: string;
    contributions: { identified: string; pending: string; total: string };
    branches: Array<{
        branch: string;
        contributed: string;
        /** Participación 0..1 (6 decimales). */
        share: string;
        /** Le toca: debía pagar del periodo × participación (al centavo). */
        due: string;
        /** Aportó − le toca (negativo = debe). */
        difference: string;
        standing: BranchStanding;
        interest: string;
        commission: string;
        assigned: string;
        /** Capital atribuido con la misma participación: SÓLO informativo. */
        principal_informative: string;
    }>;
    unassigned: {
        amount: string;
        interest: string;
        commission: string;
        principal_informative: string;
        /** Servicio de deuda sin sucursal (aportaciones pendientes o todo si no hubo aportaciones). */
        due: string;
        contributed: string;
        difference: string;
        reason: string | null;
    };
    /** Servicio de deuda del periodo: Σ due + unassigned.due = expected (ok). */
    debt_service: {
        expected: string;
        contributed: string;
        difference: string;
        ok: boolean;
    };
    check: {
        assigned_plus_unassigned: string;
        recognized: string;
        ok: boolean;
    };
}

/** Prorrateo del periodo (FinancialExpenseService::allocation, mismo cálculo para PDF/Excel). */
export interface FinancialAllocation {
    method: 'aportaciones' | string;
    analytic: true;
    note: string;
    credits: AllocationCredit[];
    by_branch: Array<{
        branch: string;
        assigned: string;
        interest: string;
        due: string;
        contributed: string;
        difference: string;
        standing: BranchStanding;
    }>;
    unassigned: string;
    unassigned_due: string;
    unassigned_contributed: string;
    recognized: string;
    /** Σ debía pagar / aportado de todos los créditos. */
    expected: string;
    contributed: string;
}

/** Situación de una sucursal frente a lo que le toca. */
export type BranchStanding = 'cubierto' | 'a_favor' | 'debe';

/** Detalle que el backend agrega a los ajustes de interés (AdjustmentService::forPeriod). */
export interface AdjustmentAmortization {
    covered: boolean;
    payments: number;
    payment: string;
    principal_excluded: string;
    interest: string;
    difference: string | null;
    applied: boolean;
    /** 24-nov-2026: interes | comision, comisión del periodo e importe que alimenta el concepto. */
    kind?: 'interes' | 'comision';
    commission?: string;
    vat_excluded?: string;
    amount?: string;
    /** 01-dic-2026: programado · pagado · pendiente y si entra al EBT (política del crédito). */
    scheduled?: string;
    paid?: string | null;
    pending?: string;
    in_result?: boolean;
    preliminary?: boolean;
}

/** Texto de la periodicidad de pagos de un crédito. */
export const PERIODICITY_LABEL: Record<string, string> = {
    diaria: 'Pagos diarios (días hábiles)',
    semanal: 'Pagos semanales',
    mensual: 'Pagos mensuales',
};

/**
 * dd/mm/aaaa a partir de aaaa-mm-dd. Tolera fechas con hora
 * ("aaaa-mm-dd hh:mm:ss" o ISO "aaaa-mm-ddThh:mm:ss…"): se descarta la hora.
 */
export function dmy(d: string | null | undefined): string {
    if (!d) {
        return '—';
    }

    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(d.trim());

    if (!match) {
        return d;
    }

    const [, y, m, day] = match;

    return `${day}/${m}/${y}`;
}
