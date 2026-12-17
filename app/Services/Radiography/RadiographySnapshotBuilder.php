<?php

namespace App\Services\Radiography;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\MonthlyEmployeeSummary;
use App\Models\Period;
use App\Models\PeriodBranchSummary;
use App\Models\PeriodSummary;
use App\Models\Placement;
use App\Models\Portfolio;
use App\Models\Recovery;
use App\Services\BranchResolverService;
use App\Services\CanonicalEmployeeResolver;
use App\Services\EmployeeNameCanonicalizer;
use App\Services\Identity\IdentityMergeService;
use App\Services\ImssFromNoiFiscalService;
use App\Services\Expenses\OpexProrationService;
use App\Services\OpexClassificationService;
use App\Services\Roster\RosterMovementStatus;
use App\Services\TemporaryOpexAdjustmentService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Construye el "snapshot" completo de la Radiografía financiera de un periodo: un
 * solo arreglo con resumen de KPIs, radiografía por sucursal, secciones de detalle
 * (nómina, productos, gestores, mora, recuperación, gastos, fondeos, rotación,
 * IMSS, préstamos activos, efectividad de cobranza), incidencias y gráficas.
 *
 * Es la FUENTE ÚNICA de verdad para el Excel (RadiographyWorkbookBuilder), el PDF,
 * la vista previa web, el dashboard, la API/OKR y el correo. Las métricas por
 * sucursal y GLOBAL salen de BranchRadiographyCalculator (nunca se recalculan aquí
 * con otra fórmula). Lo usan RadiografiaExportService, PeriodRadiographyService,
 * GenerateRadiographyJob y EmployeesHistoricoExportService.
 *
 * Flujo de build(): resolver periodos de datos (semanas base / meses de cierre) →
 * calcular sucursales y GLOBAL → armar summary y secciones → guardia de cuadre de
 * Recuperación → proyectar alcance (sucursal/colaborador) o ajuste manual general.
 * Alcances y ajustes manuales son EFÍMEROS: este servicio solo lee la BD.
 */
class RadiographySnapshotBuilder
{
    private array $branchCache = [];

    private array $dataIds = [];

    private array $closingDataIds = [];

    private array $branchCalcGlobal = [];

    private array $branchCalcBranches = [];

    // Cacheado por la última llamada a build(scope=general) en esta instancia — permite
    // proyectar sucursal/colaborador vía projectScope() sin repetir la agregación pesada de
    // fact_* (ver projectScope() y reports:audit-scopes).
    private array $lastEmpGestores = [];

    private array $lastGm = [];

    private ?int $lastPeriodId = null;

    /** Conflictos de identidad detectados en la ÚLTIMA llamada a buildEmployeesGestores() — ver detectEmployeeIdentityConflicts(). */
    private array $lastIdentityConflicts = [];

    /**
     * Mapa de fusión por variante de escritura (llave normalizada → llave canónica) de la
     * ÚLTIMA llamada a buildEmployeesGestores() — ver lastGestorMergeMap(). Aditivo
     * (2026-11-17): lo usa la actividad semanal de la API para plegar las llaves de gestor
     * EXACTAMENTE como el reporte, sin reconstruir la fusión por otro camino.
     */
    private array $lastGestorMergeMap = [];

    /**
     * @param  EmployeeNameCanonicalizer  $canonicalizer  Normaliza nombres de colaboradores/gestores para fusionar variantes.
     * @param  BranchRadiographyCalculator  $branchCalculator  Fuente canónica de métricas por sucursal y fórmulas de KPI.
     * @param  OpexClassificationService  $opexClassifier  Clasificación canónica de conceptos OPEX.
     * @param  TemporaryOpexAdjustmentService  $temporaryAdjustment  Ajuste manual efímero de OPEX.
     */
    public function __construct(
        private readonly EmployeeNameCanonicalizer $canonicalizer,
        private readonly BranchRadiographyCalculator $branchCalculator,
        private readonly OpexClassificationService $opexClassifier,
        private readonly TemporaryOpexAdjustmentService $temporaryAdjustment,
        private readonly OpexProrationService $proration,
    ) {}

    /**
     * Construye el snapshot completo del periodo.
     * Pasos: resuelve dataIds (semanas base + periodo) y closingDataIds (mes de
     * cierre para cartera/mora); calcula sucursales y GLOBAL con
     * BranchRadiographyCalculator; agrega el seguro CRECE/COMADRES informativo;
     * arma summary (cartera, mora, colocación, recuperación, OPEX, Nómina y Capital
     * Humano, Ingreso base EBITDA, EBITDA, margen y categoría), todas las secciones y
     * gráficas; agrega incidencias (incluida la crítica de colaboradores NOI sin
     * sucursal); valida el cuadre de Recuperación; guarda en memoria el estado general
     * para proyecciones posteriores; y por último aplica alcance o ajuste manual.
     * Efectos: solo lectura de BD; cachea estado en propiedades de la instancia.
     *
     * @param  Period  $period  Periodo a reportar.
     * @param  PeriodSummary  $summary  Resumen persistido del periodo (global_metrics, sucursales, incidencias).
     * @param  array  $config  Configuración: scope (general|branch|employee), branch_id, employee_id, included_branch_ids, manual_adjustment...
     * @return array Snapshot completo (period, summary, branch_radiography, sections, charts, scope).
     *
     * @throws \RuntimeException Si la guardia de cuadre de Recuperación detecta diferencias (ver assertRecoveryReconciles()).
     */
    public function build(Period $period, PeriodSummary $summary, array $config = []): array
    {
        $this->branchCache = [];
        $this->dataIds = $this->resolveDataIds($period);
        $this->closingDataIds = $this->resolveClosingDataIds($period);
        $includedBranchIds = $config['included_branch_ids'] ?? [];

        $gm = $summary->global_metrics ?? [];

        // Cartera, mora (por bucket) y colocación se recalculan más abajo a partir de
        // BranchRadiographyCalculator::sumGlobal() — ÚNICA fuente para estas métricas
        // (cartera total, mora total, buckets, mora%, por sucursal, Excel, PDF, dashboard).
        // No se ejecutan queries propias aquí para evitar dos lógicas distintas.

        // Seguro CRECE/COMADRES — informativo, NO se resta de colocacion_total.
        $gm['seguro_crece_comadres_informativo'] = (float) (DB::table('fact_placements as p')
            ->whereIn('p.period_id', $this->dataIds)
            ->whereRaw("UPPER(JSON_UNQUOTE(JSON_EXTRACT(JSON_UNQUOTE(p.raw_payload), '$.credit_origin'))) IN ('DESEMBOLSO', 'REFINANCIAMIENTO')")
            ->whereRaw("UPPER(COALESCE(p.product_name,'')) LIKE '%CRECE%' OR UPPER(COALESCE(p.product_name,'')) LIKE '%COMADRES%'")
            ->selectRaw("SUM(COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(JSON_UNQUOTE(p.raw_payload), '$.seguro')) AS DECIMAL(14,2)), 0)) as tot")
            ->value('tot') ?? 0);

        // Recuperación: suma total del archivo, excluye seguros + unificación + condonación.
        // Seguros (is_savehearts=1): aportan savehearts_crece_share (30% CRECE, 0 resto).
        // No-savehearts con COBERTURA/SEGURO/UNIFICACION/CONDONACION: aportan 0.
        if (($gm['recuperacion_total'] ?? 0) == 0) {
            $gm['recuperacion_total'] = (float) DB::table('fact_recoveries')
                ->whereIn('period_id', $this->dataIds)
                ->selectRaw("SUM(CASE
                    WHEN is_savehearts = 1 THEN COALESCE(savehearts_crece_share, 0)
                    WHEN is_savehearts = 0 AND (
                        UPPER(COALESCE(concept,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(operation,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(concept,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(operation,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(concept,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(operation,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(concept,'')) LIKE '%CONDONACION%'
                        OR UPPER(COALESCE(operation,'')) LIKE '%CONDONACION%'
                    ) THEN 0
                    ELSE total_amount
                END) as total")
                ->value('total') ?? 0;
        }

        // gasto_total se resuelve DESPUÉS de construir branchCalcGlobal abajo (ver sección de reemplazo)

        $payroll = $this->buildPayroll($period);
        $empGestoresResult = $this->buildEmployeesGestores($period);
        $empGestores = $empGestoresResult['rows'];
        $mergedIncidents = $empGestoresResult['merged_incidents'];

        $interbranchLoans = $this->buildInterbranchLoans($period);
        $mergedIncidents = array_merge($mergedIncidents, $interbranchLoans['incidents'] ?? []);

        $payrollByBranchResult = $this->buildPayrollByBranchConceptResolved($period);
        $mergedIncidents = array_merge($mergedIncidents, $payrollByBranchResult['incidents'] ?? []);

        // Empleados NOI activos sin sucursal resuelta afectan directamente IMSS y Rotación
        // derivados — nunca se ocultan en "sin asignar" silenciosamente (regla 2026-07-23).
        $rosterSinSucursal = DB::table('period_employee_rosters')
            ->where('period_id', $period->id)
            ->where('is_active_for_period', true)
            ->whereNull('branch_id')
            ->count();
        if ($rosterSinSucursal > 0) {
            $mergedIncidents[] = [
                'type' => 'roster_sin_sucursal',
                'severity' => 'critical',
                'message' => "{$rosterSinSucursal} colaborador(es) activo(s) en NOI sin sucursal resuelta (ni periodo actual ni histórico) — excluidos de IMSS y Rotación derivados. Ver hoja IMSS / pestaña ROTACIÓN, sección auditoría.",
            ];
        }

        // Conciliación de nómina: si buildPayroll devolvió 0 pero employees_gestores tiene pagos, se deriva de ahí
        if (($payroll['pagos'] + $payroll['bonos']) == 0.0) {
            $egPagos = collect($empGestores)->sum('pagos');
            $egBonos = collect($empGestores)->sum('bonos');
            if (($egPagos + $egBonos) > 0) {
                $payroll['pagos'] = round($egPagos, 2);
                $payroll['bonos'] = round($egBonos, 2);
                $payroll['descuentos'] = round(collect($empGestores)->sum('descuentos'), 2);
                $payroll['neto'] = round(collect($empGestores)->sum('neto'), 2);
                if ($payroll['total_empleados'] === 0) {
                    $payroll['total_empleados'] = collect($empGestores)->filter(fn ($r) => ($r['pagos'] + $r['bonos']) > 0)->count();
                }
            }
        }

        // Datos por sucursal y GLOBAL con BranchRadiographyCalculator.
        // Devuelve ['branches' => [...13 resúmenes...], 'unassigned' => [...]]
        // GLOBAL = suma de 13 sucursales + unassigned (solo nómina/comisiones/bonos/gastos).
        // Cartera / recuperación / colocación / mora SOLO de las sucursales (no de sin asignar).
        $branchCalcResult = $this->branchCalculator->buildBranches($period, $this->dataIds, $includedBranchIds, $this->closingDataIds);
        $branchCalcBranches = $branchCalcResult['branches'];
        $branchCalcUnassigned = $branchCalcResult['unassigned'];
        $branchCalcGlobal = $this->branchCalculator->sumGlobal($branchCalcBranches, $branchCalcUnassigned);
        $this->branchCalcGlobal = $branchCalcGlobal;   // fuente única (global) para cartera/mora
        $this->branchCalcBranches = $branchCalcBranches; // fuente única (por sucursal) para cartera/mora

        // Para las métricas principales del summary se prefieren los totales de BranchRadiographyCalculator
        $calcRecuperacion = (float) $branchCalcGlobal['recuperacion_total'];
        $calcColocacion = (float) $branchCalcGlobal['colocacion'];

        // Valor cartera / Cartera vencida: fuente "Saldos Por Cliente" (Saldo actual), único
        // filtro = excluir Aguascalientes/AGS. Incluye TODAS las sucursales/rutas, no solo las
        // 13 oficiales — distinto del resto de KPIs (cartera/colocación/recuperación/mora por
        // sucursal), que sí están limitados a las 13 sucursales operativas.
        $carteraGlobalSinFiltro = $this->branchCalculator->computeCarteraGlobalSinFiltro($this->closingDataIds);
        $calcCartera = (float) $carteraGlobalSinFiltro['valor_cartera'];
        $calcMoraTotal = (float) $carteraGlobalSinFiltro['cartera_vencida'];

        if ($calcCartera > 0) {
            $gm['valor_cartera_total'] = $calcCartera;
            $gm['cartera_vencida_total'] = $calcMoraTotal;
            $gm['mora_porcentaje'] = $calcCartera > 0 ? round($calcMoraTotal / $calcCartera * 100, 2) : 0;
        }
        if ($calcRecuperacion > 0) {
            $gm['recuperacion_total'] = $calcRecuperacion;
        }
        if ($calcColocacion > 0) {
            $gm['colocacion_total'] = $calcColocacion;
        }

        // Gastos: la fuente autorizada es BranchRadiographyCalculator.
        // gastos_operativos = gastos_erp_total + gastos_lendus_total (Pólizas Lendus excluded — in seguros_puente).
        $calcGastosOp = (float) ($branchCalcGlobal['gastos_operativos'] ?? 0);
        if ($calcGastosOp > 0 || ($gm['gasto_total'] ?? 0) == 0) {
            $gm['gasto_total'] = $calcGastosOp;
            $gm['gasto_erp'] = (float) ($branchCalcGlobal['gastos_erp_total'] ?? 0);
            $gm['gasto_lendus'] = (float) ($branchCalcGlobal['gastos_lendus_total'] ?? 0);
            $gm['seguros_lendus_puente'] = (float) ($branchCalcGlobal['seguros_lendus_puente'] ?? 0);
            $gm['excedentes_total'] = (float) ($branchCalcGlobal['excedentes'] ?? 0);
            $gm['fondeo_total'] = (float) ($branchCalcGlobal['prestamos_fondea'] ?? 0);
        }

        // ── EBITDA, Ingreso base EBITDA y Margen EBITDA — CRITERIO FINAL (2026-07) ──────
        // Percepciones/Deducciones/Neto pagado: cifra informativa de "lo que el trabajador
        // recibió", distinta de Nómina y Capital Humano (que es un concepto de gasto de la
        // empresa). Las deducciones se muestran para explicar el neto — nunca se vuelven a
        // sumar/restar como gasto.
        $noiPercepDeducc = $this->branchCalculator->computeNoiPercepcionesDeducciones($this->dataIds);
        // Fuentes únicas — ver BranchRadiographyCalculator::nominaTotalFor()/ingresoEbitdaBaseFor()/
        // gastosTotalesFor()/ebitdaFinalFor()/margenEbitdaFor(). EBITDA NUNCA usa Recuperación
        // total (incluye capital recuperado, que no es ingreso real) ni Colocación ni saldo de
        // caja — únicamente Ingreso base EBITDA (intereses+impuestos+moratorios+comisión de
        // apertura+cargos adicionales+excedentes+30% Seguro CRECE) menos Gastos Totales (OPEX +
        // Nómina y Capital Humano).
        $nominaParaEbitda = BranchRadiographyCalculator::nominaTotalFor($branchCalcGlobal);
        $opexParaEbitda = (float) ($branchCalcGlobal['gastos_operativos'] ?? 0);
        $totalGastosEbitda = BranchRadiographyCalculator::gastosTotalesFor($branchCalcGlobal);
        $ingresoEbitdaBase = BranchRadiographyCalculator::ingresoEbitdaBaseFor($branchCalcGlobal);
        $ebitdaGlobal = BranchRadiographyCalculator::ebitdaFinalFor($branchCalcGlobal);
        $capitalRecuperado = (float) ($branchCalcGlobal['capital_recuperado'] ?? 0);
        $impuestoRecuperado = (float) ($branchCalcGlobal['impuesto_recuperado'] ?? 0);
        $interesRecuperado = (float) ($branchCalcGlobal['interes_recuperado'] ?? 0);
        $cargosInicioComision = (float) ($branchCalcGlobal['comision_apertura'] ?? 0);
        $cargosCalendario = (float) ($branchCalcGlobal['cargos_adicionales'] ?? 0);
        $cargosVencimiento = (float) ($branchCalcGlobal['charges'] ?? 0);
        $excedenteRecuperado = (float) ($branchCalcGlobal['excedente_recuperado'] ?? 0);
        $seguroCreceReconocido = (float) ($branchCalcGlobal['seguro_crece_reconocido'] ?? 0);
        // "Venta"/"ingreso base EBITDA" — mismo valor, dos nombres (venta_global se conserva
        // para no romper consumidores existentes; ingreso_ebitda_base es el nombre canónico).
        $ventaGlobal = $ingresoEbitdaBase;
        $margenEbitda = BranchRadiographyCalculator::margenEbitdaFor($branchCalcGlobal);

        $snapshot = [
            'period' => [
                'id' => $period->id,
                'label' => $period->label,
                'code' => $period->code,
                'start_date' => optional($period->start_date)->format('d/m/Y'),
                'end_date' => optional($period->end_date)->format('d/m/Y'),
                'composite' => $this->buildPeriodCompositeMeta($period),
            ],
            'saldo_inicial_caja' => (float) ($period->saldo_inicial_caja ?? 0),
            'saldo_final_caja' => ($period->saldo_final_caja !== null) ? (float) $period->saldo_final_caja : null,
            'generated_at' => now('America/Mexico_City')->format('d/m/Y H:i'),
            'version' => $summary->version ?? 1,
            'branch_radiography' => [
                'branches' => $branchCalcBranches,
                'global' => $branchCalcGlobal,
                'unassigned' => $branchCalcUnassigned,
            ],
            'summary' => [
                'employees_count' => $payroll['total_empleados'],
                'recovery_total' => (float) ($gm['recuperacion_total'] ?? 0),
                'recovery_bruta' => (float) ($branchCalcGlobal['recuperacion_bruta'] ?? 0),
                'recovery_seguro_excluido' => (float) ($branchCalcGlobal['seguro_excluido_bruto'] ?? 0),
                'recovery_savehearts_bruto' => (float) ($branchCalcGlobal['seguro_savehearts_bruto'] ?? 0),
                'recovery_comadres_bruto' => (float) ($branchCalcGlobal['seguro_comadres_bruto'] ?? 0),
                'recovery_crece_bruto' => (float) ($branchCalcGlobal['seguro_crece_bruto'] ?? 0),
                'recovery_crece_reconocido' => (float) ($branchCalcGlobal['seguro_crece_reconocido'] ?? 0),
                'recovery_crece_no_reconocido' => max(0.0, (float) ($branchCalcGlobal['seguro_crece_bruto'] ?? 0) - (float) ($branchCalcGlobal['seguro_crece_reconocido'] ?? 0)),
                'placement_total' => (float) ($gm['colocacion_total'] ?? 0),
                'portfolio_total' => (float) ($gm['valor_cartera_total'] ?? 0),
                'overdue_portfolio' => (float) ($gm['cartera_vencida_total'] ?? 0),
                'mora_index' => (float) ($gm['mora_porcentaje'] ?? 0),
                'expenses_total' => (float) ($gm['gasto_total'] ?? 0),
                'expenses_erp' => (float) ($gm['gasto_erp'] ?? 0),
                'expenses_lendus' => (float) ($gm['gasto_lendus'] ?? 0),
                'seguros_lendus_puente' => (float) ($gm['seguros_lendus_puente'] ?? 0),
                'excedentes_total' => (float) ($gm['excedentes_total'] ?? 0),
                'fondeo_total' => (float) ($gm['fondeo_total'] ?? 0),
                'payroll_total' => $payroll['pagos'] + $payroll['bonos'],
                'net_payroll' => $payroll['neto'],
                // Percepciones/Deducciones/Neto pagado a trabajadores — informativo,
                // distinto de "Nómina y Capital Humano" (concepto de gasto de la empresa).
                'noi_percepciones' => $noiPercepDeducc['percepciones'],
                'noi_deducciones' => $noiPercepDeducc['deducciones'],
                'noi_neto_pagado' => $noiPercepDeducc['neto_pagado'],
                'opex_total' => $opexParaEbitda,
                // "Nómina y Capital Humano" — nombre completo del KPI (gasto de la empresa,
                // NUNCA llamarlo solo "Nómina").
                'nomina_capital_humano_total' => $nominaParaEbitda,
                'nomina_ebitda_total' => $nominaParaEbitda,
                'total_gastos_ebitda' => $totalGastosEbitda,
                'ebitda_global' => $ebitdaGlobal,
                'venta_global' => $ventaGlobal,
                'margen_ebitda' => $margenEbitda,
                'ebitda_categoria' => $this->ebitdaCategory($ebitdaGlobal),
                // Nombres canónicos del criterio final (2026-07) — mismos valores que arriba,
                // expuestos con el nombre que UI/Excel/PDF deben mostrar literalmente:
                // "Ingreso base EBITDA" / "Gastos Totales" / "EBITDA" / "Margen EBITDA".
                'ingreso_ebitda_base' => $ingresoEbitdaBase,
                'gastos_totales' => $totalGastosEbitda,
                'ebitda_final' => $ebitdaGlobal,
                'unificacion_excluida' => (float) ($branchCalcGlobal['unificacion_excluida'] ?? 0),
                'condonacion_excluida' => (float) ($branchCalcGlobal['condonacion_excluida'] ?? 0),
            ],
            'sections' => [
                'payroll' => $payroll,
                'products' => $this->buildProducts($period),
                'branches' => $this->buildBranches($period, $summary),
                'employees' => $this->buildEmployees($period),
                'promoters' => $this->buildPromoters($period),
                // Campos internos (_norm_key/_placements_by_product, ver applyEmployeeScope())
                // se quitan de la copia expuesta — $empGestores (con ellos) sigue disponible
                // más abajo para applyScope(), que se ejecuta con la variable original, no con
                // este array ya construido.
                'employees_gestores' => array_map(fn (array $r) => Arr::except($r, self::EMPLOYEE_GESTOR_INTERNAL_FIELDS), $empGestores),
                'portfolio_buckets' => $this->buildPortfolioBuckets($period),
                'expenses_detail' => $this->buildExpensesDetail($period),
                'incidents' => $this->buildIncidents($summary, $period, $mergedIncidents),
                'payroll_by_branch_concept' => $payrollByBranchResult['data'],
                'expenses_matrix' => $this->buildExpensesMatrix($period),
                'interbranch_loans' => $interbranchLoans,
                'cuadre_mensual' => $this->buildCuadreMensual(),
                'recovery_detail' => $this->buildRecoveryDetail($period),
                'recovery_by_product' => $recoveryByProduct = $this->buildRecoveryByProduct($period),
                'portfolio_by_branch_product' => $this->buildPortfolioByBranchProduct($period),
                'mora_by_branch' => $this->buildMoraByBranch($period),
                'mora_by_product' => $this->buildMoraByProduct($period),
                'mora_by_gestor' => $this->buildMoraByGestor($period),
                'mora_by_branch_product' => $this->buildMoraByBranchProduct($period),
                'corporate_funding' => $this->buildCorporateFunding($period),
                'fondeo_detalle' => $this->buildFondeoDetalle(),
                'placement_by_branch_product' => $this->buildPlacementByBranchProduct($period),
                'rotation' => $this->buildRotationData($period),
                'rotation_detail' => $this->buildRotationDetail($period),
                'imss_meta' => $this->buildImssMeta($period),
                'imss' => $this->buildImssDetail($period),
                'active_loans' => $this->buildActiveLoans($period),
                'efectividad_cobranza' => $this->buildEfectividadCobranza($period),
            ],
            'charts' => [
                'recovery_by_branch' => $this->chartByBranch($period, 'recuperacion'),
                'placement_by_product' => $this->chartPlacementByProduct($period),
                'mora_by_bucket' => $this->chartMoraByBucket($period),
                'top_promoters_placement' => $this->chartTopPromoters($period),
                'portfolio_by_branch' => $this->chartByBranch($period, 'cartera'),
            ],
        ];

        $this->assertRecoveryReconciles($branchCalcGlobal, $branchCalcBranches, $recoveryByProduct);

        // ── SCOPE (sucursal / colaborador) — proyección del snapshot ya calculado ──
        // Se aplica AL FINAL, después de que el snapshot general (y su guardia de cuadre)
        // ya están completos. Nunca reimporta ni recalcula desde cero: todo lo que sigue
        // reutiliza $branchCalcBranches/$empGestores/$this->dataIds ya resueltos arriba,
        // más un puñado de consultas puntuales ya acotadas a una sola sucursal/promotor
        // (equivalentes a lo que ya hacía RadiografiaExportService::resolveBranchRow()/
        // resolveEmployeeRow() para Excel/PDF — ahora es la MISMA función la que alimenta
        // Web/Excel/PDF, ver applyScope()). scope=general deja $snapshot intacto.
        // Cachear el estado de ESTA corrida general para permitir proyecciones baratas
        // subsecuentes vía projectScope() (ver docblock del método) — build() sigue siendo
        // 100% igual que antes para cualquier llamador existente, esto solo añade memoria.
        $this->lastEmpGestores = $empGestores;
        $this->lastGm = $gm;
        $this->lastPeriodId = $period->id;

        $scope = $config['scope'] ?? 'general';
        if ($scope === 'branch' || $scope === 'employee') {
            $snapshot = $this->applyScope($snapshot, $config, $period, $empGestores, $gm);
        } else {
            $snapshot['scope'] = ['type' => 'general', 'branch_id' => null, 'branch_name' => null, 'employee_id' => null, 'employee_name' => null, 'available' => true];
            $snapshot = $this->applyGeneralManualAdjustment($snapshot, $config, $empGestores);
        }

        return $snapshot;
    }

    /**
     * Ajuste manual EFÍMERO de esta request/reporte, alcance GENERAL (cierre
     * 17-sep-2026, ronda 2 — TemporaryOpexAdjustmentService es ahora la ÚNICA
     * fuente de "cuánto suma este ajuste a este alcance"): mode=all_each_employee
     * suma amount_per_employee × colaboradores CANÓNICOS del periodo completo
     * (nunca la plantilla de empleados actual — A6). No toca
     * branch_radiography.branches ni sections.employees_gestores — solo el
     * bloque summary (visible en Web/Excel general/PDF general). Nunca se
     * persiste — si $config no trae manual_adjustment, el snapshot es
     * exactamente el oficial de BD.
     *
     * @param  array  $snapshot  Snapshot general ya construido.
     * @param  array  $config  Configuración (puede traer manual_adjustment).
     * @param  array  $empGestores  Filas canónicas de colaboradores del periodo.
     * @return array Snapshot con el summary ajustado (o intacto si no hay ajuste).
     */
    private function applyGeneralManualAdjustment(array $snapshot, array $config, array $empGestores): array
    {
        $amount = $this->temporaryAdjustment->totalForScope($empGestores, $config['manual_adjustment'] ?? null, 'general');
        if ($amount <= 0) {
            return $snapshot;
        }
        $adjustment = $this->temporaryAdjustment->normalize($config['manual_adjustment'] ?? null);

        $s = $snapshot['summary'];
        $ingresoBase = (float) ($s['ingreso_ebitda_base'] ?? 0);
        $s['expenses_total'] = round((float) ($s['expenses_total'] ?? 0) + $amount, 2);
        $s['opex_total'] = round((float) ($s['opex_total'] ?? 0) + $amount, 2);
        $s['gastos_totales'] = round((float) ($s['gastos_totales'] ?? 0) + $amount, 2);
        $newEbitda = round((float) ($s['ebitda_final'] ?? 0) - $amount, 2);
        $s['ebitda_final'] = $newEbitda;
        $s['ebitda_global'] = $newEbitda;
        $s['margen_ebitda'] = $ingresoBase > 0 ? round($newEbitda / $ingresoBase * 100, 2) : 0.0;
        $s['ebitda_categoria'] = $this->ebitdaCategory($newEbitda);
        $s['manual_adjustment_applied'] = [
            'amount' => $amount,
            'amount_per_employee' => $adjustment['amount_per_employee'] ?? $amount,
            'employee_count' => $this->temporaryAdjustment->affectedEmployeeCount($empGestores, $config['manual_adjustment'] ?? null),
            'notes' => (string) ($adjustment['notes'] ?? ''),
        ];
        $snapshot['summary'] = $s;

        // Bug real confirmado (cierre 17-sep-2026, ronda 3): el Excel GLOBAL/GASTOS y el
        // PDF general NUNCA leen `summary.*` para su EBITDA/OPEX narrativo — recalculan
        // todo desde cero vía extractGlobalCoreMetrics()/BranchRadiographyCalculator sobre
        // `branch_radiography.global` (ver RadiographyWorkbookBuilder::
        // extractGlobalCoreMetrics()). Sin esta línea, el ajuste general SÍ actualizaba
        // Web (summary.*) pero el Excel/PDF general seguían mostrando el OPEX/EBITDA
        // OFICIAL sin ajustar — la nota "AJUSTE TEMPORAL (ya incluido arriba)" mentía.
        // Mutar aquí (fuente única, RadiographySnapshotBuilder) en vez de en cada export
        // — así CUALQUIER consumidor futuro de branch_radiography.global también queda
        // correcto por construcción, no por acordarse de repetir la suma.
        if (isset($snapshot['branch_radiography']['global']['gastos_operativos'])) {
            $snapshot['branch_radiography']['global']['gastos_operativos'] =
                round((float) $snapshot['branch_radiography']['global']['gastos_operativos'] + $amount, 2);
        }

        return $snapshot;
    }

    // ════════════════════════════════════════════════════════════════════════════
    // SCOPE — proyecta el snapshot general ya construido a sucursal o colaborador.
    // Toda métrica NO atribuible con la granularidad disponible se expone como NULL
    // (nunca hereda silenciosamente el total general) y las secciones sin dimensión
    // de sucursal/colaborador se marcan explícitamente 'not_attributable' => true.
    // ════════════════════════════════════════════════════════════════════════════

    /**
     * Despacha la proyección de alcance: 'branch' → applyBranchScope(); 'employee' →
     * applyEmployeeScope(). Si falta el id correspondiente marca el alcance como no
     * disponible (identity_resolution = branch_id_missing / employee_id_missing).
     *
     * @param  array  $snapshot  Snapshot general.
     * @param  array  $config  Configuración con scope y branch_id/employee_id.
     * @param  Period  $period  Periodo del reporte.
     * @param  array  $empGestores  Filas canónicas de colaboradores.
     * @param  array  $gm  Métricas globales del resumen persistido.
     * @return array Snapshot proyectado al alcance.
     */
    private function applyScope(array $snapshot, array $config, Period $period, array $empGestores, array $gm): array
    {
        $scope = $config['scope'];

        if ($scope === 'branch') {
            $branchId = (int) ($config['branch_id'] ?? 0);
            if (! $branchId) {
                $snapshot['scope'] = ['type' => 'branch', 'branch_id' => null, 'branch_name' => null, 'employee_id' => null, 'employee_name' => null, 'available' => false, 'identity_resolution' => 'branch_id_missing'];

                return $snapshot;
            }

            return $this->applyBranchScope($snapshot, $branchId, $period, $config, $empGestores);
        }

        if ($scope === 'employee') {
            $employeeId = (int) ($config['employee_id'] ?? 0);
            if (! $employeeId) {
                $snapshot['scope'] = ['type' => 'employee', 'branch_id' => null, 'branch_name' => null, 'employee_id' => null, 'employee_name' => null, 'available' => false, 'identity_resolution' => 'employee_id_missing'];

                return $snapshot;
            }

            return $this->applyEmployeeScope($snapshot, $employeeId, $empGestores, $period, $config);
        }

        return $snapshot;
    }

    /**
     * Proyecta un scope (sucursal/colaborador) sobre un snapshot GENERAL ya construido por
     * build() para ESE MISMO periodo en esta misma instancia, sin repetir la agregación
     * pesada de fact_* (reutiliza $empGestores/$gm cacheados por build() — ver
     * $lastEmpGestores/$lastGm). build() completo tarda ~30s en datos reales; esta
     * proyección solo agrega un puñado de queries puntuales ya acotadas a una sola
     * sucursal/colaborador (las mismas que applyBranchScope()/applyEmployeeScope() siempre
     * hicieron). Pensada para barridos masivos (ver `php artisan reports:audit-scopes`):
     * 1 build() por periodo + N proyecciones baratas, en vez de 1 build() por cada
     * sucursal/colaborador del roster.
     *
     * @param  array  $generalSnapshot  Snapshot general del mismo periodo.
     * @param  Period  $period  Periodo.
     * @param  array  $config  Configuración de alcance.
     * @return array Snapshot proyectado.
     *
     * @throws \LogicException si build() no se llamó para este mismo periodo en esta instancia.
     */
    public function projectScope(array $generalSnapshot, Period $period, array $config): array
    {
        if ($this->lastPeriodId !== $period->id) {
            throw new \LogicException(
                'RadiographySnapshotBuilder::projectScope() requiere haber llamado build() '
                ."para el periodo {$period->id} (scope=general) en esta misma instancia antes de proyectar."
            );
        }

        $scope = $config['scope'] ?? 'general';
        if ($scope === 'branch' || $scope === 'employee') {
            return $this->applyScope($generalSnapshot, $config, $period, $this->lastEmpGestores, $this->lastGm);
        }

        $generalSnapshot['scope'] = ['type' => 'general', 'branch_id' => null, 'branch_name' => null, 'employee_id' => null, 'employee_name' => null, 'available' => true];

        return $this->applyGeneralManualAdjustment($generalSnapshot, $config, $this->lastEmpGestores);
    }

    /**
     * Fase 7.4 (rendimiento, 15-oct-2026) — corrida GENERAL (sin ajuste ni alcance)
     * más el estado interno que projectScope() necesita, en un arreglo plano
     * serializable: así RadiografiaExportService puede cachear UNA sola corrida
     * pesada por periodo y servir cualquier sucursal proyectándola después (ver
     * projectScopeFromState()), incluso desde otra request/proceso. No cambia
     * ningún cálculo: es exactamente build($period, $summary, []).
     *
     * @param  Period  $period  Periodo.
     * @param  PeriodSummary  $summary  Resumen persistido.
     * @return array{snapshot: array, empGestores: array, gm: array}
     */
    public function buildGeneralState(Period $period, PeriodSummary $summary): array
    {
        $snapshot = $this->build($period, $summary, []);

        return ['snapshot' => $snapshot, 'empGestores' => $this->lastEmpGestores, 'gm' => $this->lastGm];
    }

    /**
     * Proyección de alcance sobre un estado capturado por buildGeneralState() —
     * MISMO camino que projectScope() (applyScope()/applyGeneralManualAdjustment()),
     * restaurando antes los ids de datos del periodo (lo único de instancia que esas
     * proyecciones leen además de empGestores/gm).
     *
     * @param  array  $state  Estado devuelto por buildGeneralState().
     * @param  Period  $period  Periodo.
     * @param  array  $config  Configuración de alcance.
     * @return array Snapshot proyectado.
     */
    public function projectScopeFromState(array $state, Period $period, array $config): array
    {
        $this->warmDataIds($period);
        $this->lastEmpGestores = $state['empGestores'];
        $this->lastGm = $state['gm'];
        $this->lastPeriodId = $period->id;

        return $this->projectScope($state['snapshot'], $period, $config);
    }

    /**
     * Fila fusionada de employees_gestores (CON _employee_ids, sin Arr::except) para un
     * colaborador y periodo — expone la MISMA identidad robusta que usa Web
     * (applyEmployeeScope()) a consumidores que solo tienen el snapshot GENERAL ya construido
     * y expuesto (RadiografiaExportService::resolveEmployeeRow(), RadiographyWorkbookBuilder::
     * buildEmployeeFromSnapshot() — Excel/PDF), en vez de que cada uno repita su propio
     * matching por texto contra la sección ya expuesta (que nunca lleva _employee_ids, por
     * diseño — ver EMPLOYEE_GESTOR_INTERNAL_FIELDS). Recalcula buildEmployeesGestores() para
     * este periodo (no se cachea entre llamadas: se usa en exportaciones bajo demanda, no en
     * el hot path del dashboard) — mismo pipeline, cero lógica paralela.
     */
    /**
     * Conflictos de identidad detectados en la ÚLTIMA llamada a build()/
     * buildEmployeesGestores() para este builder — ver detectEmployeeIdentityConflicts().
     * Usado por reports:audit-scopes para reportarlos explícitamente (nunca silencioso).
     *
     * @return array<int, array{normalized_name:string, employee_ids:int[], branch_ids:array<int,?int>, period_id:int}>
     */
    public function lastIdentityConflicts(): array
    {
        return $this->lastIdentityConflicts;
    }

    /**
     * Mapa de fusión de gestores (llave normalizada → llave canónica = `_norm_key` de la
     * fila) usado en la ÚLTIMA llamada a buildEmployeesGestores() de este builder. Una
     * llave ausente del mapa se usa tal cual (no se fusionó con nada).
     *
     * @return array<string, string>
     */
    public function lastGestorMergeMap(): array
    {
        return $this->lastGestorMergeMap;
    }

    /**
     * Detecta nombres normalizados con >1 employee_id cuya evidencia es CONTRADICTORIA
     * (asignación de sucursal operativa distinta en el MISMO periodo) — señal fuerte de
     * que son dos personas reales distintas que casualmente comparten nombre, no un
     * duplicado del mismo colaborador entre fuentes. Nunca decide "cuál es cuál": solo
     * lo hace visible (log + retorno) para revisión, en vez de fusionarlo en silencio.
     *
     * @param  array<string, int[]>  $employeeIdsByNorm
     * @param  Period  $period  Periodo.
     * @return array<int, array{normalized_name:string, employee_ids:int[], branch_ids:array<int,?int>, period_id:int}>
     */
    private function detectEmployeeIdentityConflicts(array $employeeIdsByNorm, Period $period): array
    {
        $conflicts = [];

        $candidateNorms = array_filter($employeeIdsByNorm, fn (array $ids) => count($ids) > 1);
        if (empty($candidateNorms)) {
            return $conflicts;
        }

        $allCandidateIds = array_values(array_unique(array_merge(...array_values($candidateNorms))));
        $operativeMap = $this->branchCalculator->buildBranchMap()['operative'];

        $branchByEmployee = DB::table('employee_branch_assignments')
            ->where('period_id', $period->id)
            ->whereIn('employee_id', $allCandidateIds)
            ->whereNotNull('branch_id')
            ->pluck('branch_id', 'employee_id');

        foreach ($candidateNorms as $norm => $ids) {
            $branchIds = [];
            foreach ($ids as $id) {
                $branchIds[$id] = $branchByEmployee[$id] ?? null;
            }

            $distinctOperativeBranches = array_unique(array_filter(
                $branchIds,
                fn ($b) => $b !== null && isset($operativeMap[(int) $b]),
            ));

            if (count($distinctOperativeBranches) > 1) {
                $conflicts[] = [
                    'normalized_name' => $norm,
                    'employee_ids' => $ids,
                    'branch_ids' => $branchIds,
                    'period_id' => $period->id,
                ];

                Log::warning('RadiographySnapshotBuilder::detectEmployeeIdentityConflicts — IDENTITY_CONFLICT: mismo nombre normalizado con sucursales operativas distintas y contradictorias en el mismo periodo. NO se fusionó automáticamente.', [
                    'normalized_name' => $norm,
                    'employee_ids' => $ids,
                    'branch_ids' => $branchIds,
                    'period_id' => $period->id,
                ]);
            }
        }

        return $conflicts;
    }

    /**
     * OPEX de un colaborador = DOS FUENTES DISTINTAS que se SUMAN — nunca una
     * reemplaza a la otra:
     *
     *   A) AUTOMÁTICO: fact_expenses ya atribuidos a este employee_id (import
     *      directo + GastosExcelBranchResolverService + FinanciamientoMotosAssignmentService
     *      + ExpenseObservationAttributionService), filtrado por
     *      OpexClassificationService::eligible_for_attribution — combina OPEX
     *      puro (recargas, transporte...) con Nómina-empleado (Finiquito/
     *      Médicos/Motos: dinero real pagado al colaborador, no debe
     *      "desaparecer" solo por tener otra subcategoría financiera). Dato
     *      oficial persistido, agnóstico de qué reporte se esté viendo.
     *   B) MANUAL: "Ajuste manual temporal del reporte" — REVERSIÓN explícita
     *      07-sep-2026 (cierre): YA NO se persiste en BD (el diseño anterior,
     *      EmployeePeriodManualExpenseService/employee_period_manual_expenses,
     *      quedó desconectado de todo cálculo — ver su docblock). Ahora es
     *      puramente un parámetro de ESTA llamada: quien construye el snapshot
     *      (applyEmployeeScope) lo lee de $config['manual_adjustment'] (nunca
     *      de BD) y lo pasa aquí. Si no se pasa, es 0 — el reporte vuelve a los
     *      datos oficiales exactamente.
     *
     * Fuente ÚNICA para Web (applyEmployeeScope), Excel
     * (RadiographyWorkbookBuilder::buildEmployeeFromSnapshot) y PDF
     * (RadiografiaExportService::resolveEmployeeRow) — los tres deben llamar
     * exactamente este método, nunca sumar por su cuenta, para garantizar
     * Web = Excel = PDF sin duplicar ni perder ninguna de las dos fuentes.
     *
     * Requiere que $this->dataIds ya esté resuelto (build() o
     * findEmployeeGestorRowByEmployeeId() ya lo hacen antes de llegar aquí).
     *
     * @param  int[]  $employeeIds  Normalmente [$employeeId] — fact_expenses.employee_id
     *                              ya es un id canónico único por persona (a diferencia
     *                              de fact_noi_movements, que puede traer más de un
     *                              employee_id para la misma persona real).
     * @param  ?int  $primaryEmployeeId  Identidad canónica del colaborador que se está viendo
     *                                   (no participa en el cálculo — se conserva por
     *                                   compatibilidad de llamadas existentes).
     * @param  float  $manualAmount  Ajuste manual EFÍMERO de esta request/reporte — nunca BD.
     * @param  string  $manualNotes  Notas del ajuste manual — solo se conservan si amount > 0.
     * @return array Detalle de OPEX del colaborador (automático + manual efímero).
     */
    public function buildEmployeeExpenseDetail(
        array $employeeIds,
        ?int $primaryEmployeeId = null,
        float $manualAmount = 0.0,
        string $manualNotes = '',
    ): array {
        // Prorrateo (17-dic-2026, OpexProrationService — fuente única): el OPEX de la
        // persona es su parte del OPEX de oficina de su sucursal (partes iguales entre la
        // plantilla del periodo). Lo que no es OPEX pero es gasto real suyo (motos, cascos,
        // finiquito, médicos) se le carga directo, sólo desde el Excel de caja. Antes se
        // sumaba todo fact_expenses con employee_id: el PDF (cuyo «empleado» es la
        // coordinadora que capturó) y su gemelo del Excel contaban el mismo gasto dos veces.
        $share = empty($employeeIds) ? ['amount' => 0.0, 'items' => []] : $this->proration->shareFor($this->dataIds, $employeeIds);
        $opexItems = collect($share['items']);
        $nominaEmpleadoItems = collect($this->proration->directItems($this->dataIds, $employeeIds))
            ->map(fn (array $i) => ['concept' => $i['concept'], 'category' => $i['category'], 'amount' => $i['amount'], 'fuente' => 'automatico']);

        $opexPureTotal = round((float) $opexItems->sum('amount'), 2);
        $nominaEmpleadoTotal = round((float) $nominaEmpleadoItems->sum('amount'), 2);
        $automaticTotal = round($opexPureTotal + $nominaEmpleadoTotal, 2);

        $manualAmount = round(max(0.0, $manualAmount), 2);
        $manualNotes = $manualAmount > 0 ? trim($manualNotes) : '';

        return [
            'automatic_total' => $automaticTotal,
            'automatic_items' => $opexItems->concat($nominaEmpleadoItems)->values()->all(),
            'automatic_opex_pure_total' => $opexPureTotal,
            'automatic_nomina_empleado_total' => $nominaEmpleadoTotal,
            'nomina_empleado_items' => $nominaEmpleadoItems->values()->all(),
            'manual_total' => $manualAmount,
            'manual_notes' => $manualNotes,
            'total' => round($automaticTotal + $manualAmount, 2),
        ];
    }

    /**
     * Fuente ÚNICA de EBITDA/margen/OPEX total de un colaborador (auditoría
     * 07-sep-2026, cierre, sección 11) — antes vivía inline dentro de
     * summaryFromRow() (rama colaborador) Y, por separado, recalculada a mano en
     * Radiography\EmployeesHistoricoExportService (misma resta, dos
     * implementaciones). Ahora ambos llaman este método — mismo resultado por
     * construcción, no por coincidencia. Ninguna fórmula cambió:
     *   OPEX total = $expenseDetail['total'] (buildEmployeeExpenseDetail() —
     *     automático OPEX + Nómina-empleado + manual, YA fuente única también).
     *   EBITDA = ingreso_base − (OPEX total + neto NOI).
     *   Margen EBITDA % = EBITDA / ingreso_base × 100 (0 si no hay ingreso_base).
     *
     * @param  array  $employeeRow  Fila de buildEmployeesGestores() (pagos/bonos/descuentos/
     *                              neto/ingreso_ebitda_base/cartera/vencida).
     * @param  array  $expenseDetail  buildEmployeeExpenseDetail() ya resuelto (o [] para 0).
     * @return array EBITDA, margen y OPEX total del colaborador.
     */
    public function computeEmployeeFinancialMetrics(array $employeeRow, array $expenseDetail = []): array
    {
        $pagos = (float) ($employeeRow['pagos'] ?? 0);
        $bonos = (float) ($employeeRow['bonos'] ?? 0);
        $descuentos = (float) ($employeeRow['descuentos'] ?? 0);
        $opexTotal = $expenseDetail['total'] ?? (float) ($employeeRow['gastos'] ?? 0);
        $neto = (float) ($employeeRow['neto'] ?? ($pagos + $bonos - $descuentos));
        $ingresoBase = (float) ($employeeRow['ingreso_ebitda_base'] ?? 0);
        $cartera = (float) ($employeeRow['cartera'] ?? 0);
        $vencida = (float) ($employeeRow['vencida'] ?? 0);
        $ebitda = $ingresoBase - ($opexTotal + $neto);
        $margen = $ingresoBase > 0 ? round($ebitda / $ingresoBase * 100, 2) : 0.0;
        $moraIndex = $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0.0;

        return [
            'pagos' => $pagos,
            'bonos' => $bonos,
            'descuentos' => $descuentos,
            'opex_total' => $opexTotal,
            'neto' => $neto,
            'ingreso_base' => $ingresoBase,
            'cartera' => $cartera,
            'vencida' => $vencida,
            'mora_index' => $moraIndex,
            'ebitda' => $ebitda,
            'margen_ebitda' => $margen,
            'ebitda_categoria' => $this->ebitdaCategory($ebitda),
        ];
    }

    /**
     * Fila canónica de un colaborador (la fila fusionada cuyo _employee_ids contiene
     * el id). Calienta antes dataIds/closingDataIds del periodo.
     *
     * @param  Period  $period  Periodo.
     * @param  int  $employeeId  Colaborador buscado.
     * @return array|null Fila del colaborador o null si no tiene actividad en el periodo.
     */
    public function findEmployeeGestorRowByEmployeeId(Period $period, int $employeeId): ?array
    {
        $this->dataIds = $this->resolveDataIds($period);
        $this->closingDataIds = $this->resolveClosingDataIds($period);

        foreach ($this->buildEmployeesGestores($period)['rows'] as $row) {
            if (in_array($employeeId, $row['_employee_ids'] ?? [], true)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * TODAS las filas de gestor del periodo (no filtradas a un solo employee_id) —
     * usado por el export "Descargar Excel de colaboradores" (frente 6, auditoría
     * 07-sep-2026, EmployeesHistoricoExportService). MISMA fuente que
     * findEmployeeGestorRowByEmployeeId() (una sola llamada a
     * buildEmployeesGestores(), sin N+1: ya trae recuperación/colocación/cartera/
     * vencida/nómina de TODOS los colaboradores en un solo pase).
     *
     * @param  Period  $period  Periodo.
     * @return array<int, array<string,mixed>>
     */
    public function buildAllEmployeeGestorRows(Period $period): array
    {
        $this->dataIds = $this->resolveDataIds($period);
        $this->closingDataIds = $this->resolveClosingDataIds($period);

        return $this->buildEmployeesGestores($period)['rows'];
    }

    /**
     * Clave de comparación de nombres: mayúsculas y sin espacios en los extremos.
     *
     * @param  mixed  $value  Nombre.
     * @return string Nombre normalizado para comparar.
     */
    private function eqName(mixed $value): string
    {
        return strtoupper(trim((string) $value));
    }

    /**
     * Filtra un array de filas a las que coincidan (comparación insensible a mayúsculas) en cualquiera de los campos dados.
     *
     * @param  array  $rows  Filas a filtrar.
     * @param  array  $fields  Campos donde buscar.
     * @param  string  $needle  Valor buscado.
     * @return array Filas que coinciden.
     */
    private function filterRowsByField(array $rows, array $fields, string $needle): array
    {
        $needle = $this->eqName($needle);

        return array_values(array_filter($rows, function ($row) use ($fields, $needle) {
            foreach ($fields as $field) {
                if (isset($row[$field]) && $this->eqName($row[$field]) === $needle) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Marcador estándar de sección "no atribuible" para snapshots con alcance.
     *
     * @param  string  $reason  Motivo visible.
     * @return array{not_attributable:bool,reason:string} Marcador.
     */
    private function notAttributable(string $reason = 'No se puede atribuir de forma inequívoca a este alcance.'): array
    {
        return ['not_attributable' => true, 'reason' => $reason];
    }

    /**
     * Secciones agregadas a nivel EMPRESA (todas las sucursales/colaboradores/productos)
     * sin equivalente acotado en el snapshot con alcance. Ningún consumidor del snapshot
     * con alcance las lee (Preview, Dashboard, API/OKR usan summary/rotation/efectividad;
     * Excel/PDF de sucursal/gestor parten del snapshot GENERAL), así que se marcan
     * no atribuibles en vez de viajar completas en el JSON de un usuario restringido.
     *
     * @param  array  $s  Secciones del snapshot con alcance.
     * @param  string  $scopeLabel  Etiqueta del alcance (para el motivo).
     * @return array Secciones con las de nivel empresa marcadas no atribuibles.
     */
    private function scrubCompanyWideSections(array $s, string $scopeLabel): array
    {
        foreach (['branches', 'employees', 'promoters', 'payroll', 'expenses_matrix', 'recovery_detail', 'mora_by_product', 'incidents'] as $k) {
            if (array_key_exists($k, $s)) {
                $s[$k] = $this->notAttributable("Dato agregado a nivel empresa — no disponible para este alcance ({$scopeLabel}).");
            }
        }

        return $s;
    }

    /**
     * Colocación por producto de UNA sucursal — a partir de placement_by_branch_product YA
     * filtrado a la sucursal (misma regla que accumulateColocacion(): credit_origin
     * DESEMBOLSO/REFINANCIAMIENTO + mapa operativo de rutas). Mismo shape que
     * buildProducts() (producto/tipo/operaciones/colocacion/recuperacion/cartera/contratos/pct)
     * para que Web lo pinte igual; 'recuperacion' = null porque no existe un desglose de
     * recuperación por producto por sucursal reconciliado en este snapshot (nunca $0 falso).
     * Guardia: SUM(colocacion) debe igualar la colocación de la sucursal ($0.01).
     *
     * @param  array  $placementRows  Colocación por sucursal y producto.
     * @param  mixed  $portfolioRows  Cartera por sucursal y producto.
     * @param  array  $branchRow  Fila de la sucursal (branchCalcBranches).
     * @param  int  $branchId  Sucursal.
     * @return array Productos de la sucursal.
     */
    private function buildBranchScopedProducts(array $placementRows, mixed $portfolioRows, array $branchRow, int $branchId): array
    {
        $byProduct = [];
        foreach ($placementRows as $r) {
            $p = (string) ($r['product'] ?? 'Sin producto');
            $byProduct[$p] ??= ['operaciones' => 0, 'colocacion' => 0.0];
            $byProduct[$p]['operaciones'] += (int) ($r['creditos'] ?? 0);
            $byProduct[$p]['colocacion'] += (float) ($r['monto'] ?? 0);
        }

        $carteraByProduct = [];
        if (is_array($portfolioRows) && array_is_list($portfolioRows)) {
            foreach ($portfolioRows as $r) {
                $p = (string) ($r['product'] ?? 'Sin producto');
                $carteraByProduct[$p] ??= ['cartera' => 0.0, 'contratos' => 0];
                $carteraByProduct[$p]['cartera'] += (float) ($r['cartera'] ?? 0);
                $carteraByProduct[$p]['contratos'] += (int) ($r['contratos'] ?? 0);
            }
        }

        $colocacionRow = round((float) ($branchRow['colocacion'] ?? 0), 2);
        $productSum = round(array_sum(array_column($byProduct, 'colocacion')), 2);

        if (abs($productSum - $colocacionRow) > 0.01) {
            Log::warning('RadiographySnapshotBuilder::applyBranchScope — colocación por producto no reconcilia contra el total de la sucursal.', [
                'branch_id' => $branchId, 'product_sum' => $productSum, 'colocacion_total' => $colocacionRow,
            ]);

            return $this->notAttributable("Desglose por producto no disponible para esta sucursal: no reconcilia contra el total de colocación (\${$productSum} vs \${$colocacionRow}). Ver logs.");
        }

        $total = $productSum > 0 ? $productSum : 1;
        $rows = [];
        foreach ($byProduct as $producto => $d) {
            $rows[] = [
                'producto' => $producto,
                'tipo' => 'operativo',
                'operaciones' => $d['operaciones'],
                'colocacion' => round($d['colocacion'], 2),
                'recuperacion' => null,
                'cartera' => isset($carteraByProduct[$producto]) ? round($carteraByProduct[$producto]['cartera'], 2) : null,
                'contratos' => isset($carteraByProduct[$producto]) ? $carteraByProduct[$producto]['contratos'] : null,
                'pct' => round($d['colocacion'] / $total * 100, 1),
            ];
        }
        usort($rows, fn ($a, $b) => $b['colocacion'] <=> $a['colocacion']);

        return $rows;
    }

    /**
     * Rotación de UNA sucursal a partir de la sección general ya construida por
     * buildRotationData(). Los totales SON la fila de la sucursal en por_sucursal (mismos
     * campos/fórmula: índice = bajas confirmadas / plantilla × 100), nunca recalculados;
     * por_sucursal conserva SOLO esa fila sin modificar (API/OKR con alcance sucursal la
     * buscan ahí por nombre → mismo valor). bajas_pendientes = ausencias sin baja
     * confirmada de esta sucursal (rotation_detail ya filtrado; informativo, no entra al
     * índice). Sin fila para la sucursal → not_attributable (nunca el total global).
     *
     * @param  mixed  $rotation  Sección de rotación general.
     * @param  mixed  $rotationDetail  Detalle de rotación general.
     * @param  string  $branchName  Sucursal.
     * @param  Period  $period  Periodo.
     * @return array Rotación de la sucursal.
     */
    private function scopeRotationToBranch(mixed $rotation, mixed $rotationDetail, string $branchName, Period $period): array
    {
        if (! is_array($rotation) || ! empty($rotation['not_attributable'])) {
            return is_array($rotation) ? $rotation : $this->notAttributable('Sin datos de rotación para esta sucursal en el periodo.');
        }

        $eq = $this->eqName($branchName);
        $row = collect($rotation['por_sucursal'] ?? [])->first(fn ($r) => $this->eqName($r['sucursal'] ?? '') === $eq);

        if (! $row) {
            return $this->notAttributable("Sin registros de rotación (plantilla NOI) para {$branchName} en este periodo — no se muestra el total de la empresa.");
        }

        $plantilla = round((float) ($row['promedio_personal'] ?? 0), 2);
        $anterior = round((float) ($row['plantilla_anterior'] ?? 0), 2);
        $pendientes = is_array($rotationDetail) && is_array($rotationDetail['bajas_pendientes'] ?? null)
            ? count($rotationDetail['bajas_pendientes'])
            : null;

        // Detalle mensual (solo periodos automáticos, igual que el general): mismas filas de
        // fact_rotacion, acotadas a esta sucursal.
        $detalleMensual = [];
        if (! empty($rotation['detalle_mensual']) && $period->isAutoGenerated()) {
            $rows = DB::table('fact_rotacion')
                ->whereIn('period_id', $this->dataIds)
                ->where('source', 'derived_noi')
                ->orderBy('period_id')
                ->get(['period_id', 'sucursal_nombre', 'mes', 'altas', 'bajas', 'promedio_personal'])
                ->filter(fn ($r) => $this->eqName($r->sucursal_nombre) === $eq);
            foreach ($rows->groupBy('period_id')->sortKeys() as $group) {
                $altasMes = (int) $group->sum('altas');
                $bajasMes = (int) $group->sum('bajas');
                $plantillaMes = (float) $group->sum('promedio_personal');
                $detalleMensual[] = [
                    'mes' => $group->first()->mes,
                    'altas' => $altasMes,
                    'bajas' => $bajasMes,
                    'plantilla' => $plantillaMes,
                    'indice' => $plantillaMes > 0 ? round($bajasMes / $plantillaMes * 100, 2) : 0.0,
                ];
            }
        }

        return [
            'fuente' => $rotation['fuente'] ?? null,
            'mes' => $row['mes'] ?? ($rotation['mes'] ?? ''),
            'altas' => (int) ($row['altas'] ?? 0),
            'bajas' => (int) ($row['bajas'] ?? 0),
            'bajas_confirmadas' => (int) ($row['bajas'] ?? 0),
            'bajas_pendientes' => $pendientes,
            'promedio' => $plantilla,
            'indice' => (float) ($row['indice_rotacion'] ?? 0),
            'current_count' => $plantilla,
            'prev_count' => $anterior,
            'prev_mes' => $rotation['prev_mes'] ?? null,
            'variacion_neta' => round((float) ($row['variacion_plantilla'] ?? ($plantilla - $anterior)), 2),
            'por_sucursal' => [$row],
            'detalle_mensual' => $detalleMensual,
            'scope' => ['type' => 'branch', 'sucursal' => $row['sucursal'] ?? $branchName],
        ];
    }

    /**
     * Alcance sin datos (sucursal/colaborador sin ningún movimiento este periodo). NUNCA se
     * deja pasar el summary/secciones generales — eso sería exactamente el "fallback
     * silencioso a total general" que la spec prohíbe. `scope.available=false` es la señal
     * que el frontend usa para mostrar un estado vacío en vez del dashboard.
     *
     * @param  array  $snapshot  Snapshot general.
     * @return array Snapshot vacío para el alcance.
     */
    private function emptyScopedSnapshot(array $snapshot): array
    {
        $snapshot['scope']['available'] = false;
        $snapshot['summary'] = array_map(fn () => null, $snapshot['summary']);
        $snapshot['branch_radiography']['global'] = $this->notAttributable('Sin datos para este alcance en el periodo.');
        $snapshot['branch_radiography']['branches'] = [];
        $snapshot['branch_radiography']['unassigned'] = $this->notAttributable();
        foreach (array_keys($snapshot['sections']) as $key) {
            $snapshot['sections'][$key] = is_array($snapshot['sections'][$key]) && array_is_list($snapshot['sections'][$key])
                ? []
                : $this->notAttributable('Sin datos para este alcance en el periodo.');
        }
        $snapshot['charts'] = array_map(fn () => [], $snapshot['charts']);

        return $snapshot;
    }

    /**
     * Proyecta el snapshot general a UNA sucursal: summary desde su fila de
     * branchCalcBranches, colocación por producto, componentes de recuperación, tramos
     * de mora, efectividad de cobranza, colaboradores y rotación de la sucursal; las
     * secciones de nivel empresa se marcan no atribuibles (evita fugas de datos de
     * otras sucursales a usuarios restringidos) y se aplica el ajuste manual efímero
     * de sucursal. Sin movimientos devuelve un snapshot vacío, nunca el general.
     *
     * @param  array  $snapshot  Snapshot general.
     * @param  int  $branchId  Sucursal del alcance.
     * @param  Period  $period  Periodo.
     * @param  array  $config  Configuración (ajuste manual).
     * @param  array  $empGestores  Filas canónicas de colaboradores.
     * @return array Snapshot con alcance de sucursal.
     */
    private function applyBranchScope(array $snapshot, int $branchId, Period $period, array $config = [], array $empGestores = []): array
    {
        $branch = Branch::find($branchId);
        if (! $branch) {
            $snapshot['scope'] = ['type' => 'branch', 'branch_id' => $branchId, 'branch_name' => null, 'employee_id' => null, 'employee_name' => null, 'available' => false];

            return $snapshot;
        }

        $name = $branch->name;
        $eq = $this->eqName($name);

        $row = collect($snapshot['branch_radiography']['branches'] ?? [])
            ->first(fn ($b) => $this->eqName($b['sucursal'] ?? '') === $eq);

        $snapshot['scope'] = [
            'type' => 'branch', 'branch_id' => $branchId, 'branch_name' => $name,
            'employee_id' => null, 'employee_name' => null, 'available' => (bool) $row,
        ];

        if (! $row) {
            // Sucursal operativa válida pero sin ningún movimiento este periodo — NUNCA dejar
            // pasar el summary/secciones generales tal cual (eso sería el fallback silencioso
            // prohibido). Se limpia explícitamente para que el frontend muestre "sin datos".
            return $this->emptyScopedSnapshot($snapshot);
        }

        $percepDeducc = $this->branchCalculator->computeNoiPercepcionesDeduccionesForBranch($this->dataIds, $period->id, $branchId);

        $snapshot['summary'] = $this->summaryFromRow($row, $percepDeducc, null);
        $snapshot['branch_radiography']['global'] = $row;
        $snapshot['branch_radiography']['branches'] = [$row];
        $snapshot['branch_radiography']['unassigned'] = $this->notAttributable('Los montos "sin sucursal" son, por definición, ajenos a cualquier sucursal individual.');

        $s = $snapshot['sections'];
        $s['employees_gestores'] = $this->filterRowsByField($s['employees_gestores'] ?? [], ['branch'], $name);
        $s['mora_by_gestor'] = $this->filterRowsByField($s['mora_by_gestor'] ?? [], ['sucursal'], $name);
        $s['active_loans'] = $this->filterRowsByField($s['active_loans'] ?? [], ['sucursal'], $name);
        $s['portfolio_by_branch_product'] = $this->filterRowsByField($s['portfolio_by_branch_product'] ?? [], ['branch'], $name);
        $s['placement_by_branch_product'] = $this->filterRowsByField($s['placement_by_branch_product'] ?? [], ['branch'], $name);
        $s['mora_by_branch_product'] = $this->filterRowsByField($s['mora_by_branch_product'] ?? [], ['branch'], $name);
        $s['mora_by_branch'] = $this->filterRowsByField($s['mora_by_branch'] ?? [], ['sucursal', 'branch'], $name);

        // Colocación por producto (fix 15-oct-2026): antes 'products' quedaba SIN TOCAR bajo
        // alcance sucursal — la tabla "Colocación por producto" del Preview mostraba el
        // desglose de TODA la empresa (ej. Junio 2026 CUERNAVACA: s12 = $6,458,000 global
        // contra un total de sucursal de $410,390) — fuga para usuarios restringidos e
        // incoherencia con el KPI. Ahora sale de placement_by_branch_product (ya filtrado
        // arriba; MISMA regla credit_origin/mapa operativo que accumulateColocacion(), y
        // MISMA fuente que ya usan el Excel y el PDF de sucursal). Guardia: si no reconcilia
        // contra la colocación de la sucursal, no se inventa un desglose.
        $s['products'] = $this->buildBranchScopedProducts($s['placement_by_branch_product'], $s['portfolio_by_branch_product'], $row, $branchId);

        // Secciones a nivel EMPRESA que ningún consumidor del snapshot con alcance usa
        // (Web/Excel/PDF de sucursal leen el snapshot general, no este) pero que viajaban
        // completas en el JSON de scoped-data — fuga de datos de otras sucursales para
        // usuarios restringidos.
        $s = $this->scrubCompanyWideSections($s, 'sucursal');

        // Componentes de Recuperación — YA vienen en $row (accumulateRecuperacion() los
        // calcula por sucursal); no es un cálculo nuevo, solo se expone lo que ya existe.
        $s['recovery_components'] = [
            'capital_recuperado' => round((float) ($row['capital_recuperado'] ?? 0), 2),
            'interes_recuperado' => round((float) ($row['interes_recuperado'] ?? 0), 2),
            'impuesto_recuperado' => round((float) ($row['impuesto_recuperado'] ?? 0), 2),
            'charges' => round((float) ($row['charges'] ?? 0), 2),
            'cargos_adicionales' => round((float) ($row['cargos_adicionales'] ?? 0), 2),
            'excedente_recuperado' => round((float) ($row['excedente_recuperado'] ?? 0), 2),
            'comision_apertura' => round((float) ($row['comision_apertura'] ?? 0), 2),
            'cargos_inicio' => round((float) ($row['cargos_inicio'] ?? 0), 2),
            'seguro_crece_reconocido' => round((float) ($row['seguro_crece_reconocido'] ?? 0), 2),
            'otros_recuperacion' => round((float) ($row['otros_recuperacion'] ?? 0), 2),
        ];

        // portfolio_buckets — antes quedaba SIN TOCAR bajo alcance sucursal (fuga: mostraba la
        // distribución de TODA la cartera de la empresa). $row (branchCalcBranches) ya trae los
        // mismos campos mora_X_Y/_cnt que branchCalcGlobal, así que se reutiliza el mismo cálculo.
        $s['portfolio_buckets'] = $this->buildPortfolioBuckets($period, $row);

        // Efectividad de cobranza — antes quedaba SIN TOCAR bajo alcance sucursal (misma fuga).
        // fact_recoveries sí tiene branch_id directo, sin ambigüedad de resolución de ruta.
        $s['efectividad_cobranza'] = $this->buildEfectividadCobranza($period, null, $branchId);

        $payrollData = $s['payroll_by_branch_concept']['data'] ?? [];
        $matchedPayrollKey = collect(array_keys($payrollData))->first(fn ($k) => $this->eqName($k) === $eq);
        $s['payroll_by_branch_concept'] = [
            'data' => $matchedPayrollKey ? [$matchedPayrollKey => $payrollData[$matchedPayrollKey]] : [],
            'incidents' => [],
        ];

        $expByBranchRow = collect($s['expenses_detail']['byBranch'] ?? [])->first(fn ($r) => $this->eqName($r['sucursal'] ?? '') === $eq);
        $s['expenses_detail'] = [
            'total' => (float) ($expByBranchRow['total'] ?? 0),
            'byBranch' => $expByBranchRow ? [$expByBranchRow] : [],
            'byCategory' => null,
            'byConcept' => null,
            'byEmployee' => null,
            'bySource' => null,
            'detail_not_attributable' => 'El desglose por categoría/concepto/fuente solo está disponible a nivel general en este snapshot.',
        ];

        if (isset($s['imss']['colaboradores'])) {
            $s['imss'] = [
                'porSucursal' => collect($s['imss']['porSucursal'] ?? [])->filter(fn ($r) => $this->eqName($r['sucursal'] ?? '') === $eq)->values()->all(),
                'colaboradores' => $this->filterRowsByField($s['imss']['colaboradores'], ['sucursal'], $name),
            ];
        }
        if (isset($s['rotation_detail'])) {
            foreach (['altas', 'bajas', 'bajas_pendientes', 'activos', 'empleados_mes_actual', 'empleados_mes_anterior'] as $k) {
                if (isset($s['rotation_detail'][$k]) && is_array($s['rotation_detail'][$k])) {
                    $s['rotation_detail'][$k] = $this->filterRowsByField($s['rotation_detail'][$k], ['sucursal'], $name);
                }
            }
            // Colaboradores sin sucursal resuelta: por definición ajenos a esta sucursal.
            if (isset($s['rotation_detail']['sin_sucursal'])) {
                $s['rotation_detail']['sin_sucursal'] = [];
            }
        }

        // Rotación (fix 15-oct-2026): antes 'rotation' quedaba SIN TOCAR bajo alcance
        // sucursal — el Preview de un restringido mostraba plantilla/altas/bajas/índice de
        // TODA la empresa y la fila de cada sucursal en por_sucursal. Ahora los totales son
        // la fila de ESTA sucursal (misma fila que ya leen API/OKR, sin recalcular).
        if (isset($s['rotation'])) {
            $s['rotation'] = $this->scopeRotationToBranch($s['rotation'], $s['rotation_detail'] ?? null, $name, $period);
        }

        foreach (['interbranch_loans', 'corporate_funding', 'fondeo_detalle'] as $k) {
            if (isset($s[$k])) {
                $s[$k] = $this->notAttributable('Transferencia entre sucursales/corporativo — no se puede atribuir de forma inequívoca a una sola sucursal.');
            }
        }

        // 'recovery_by_product' (buildRecoveryByProduct()) es un desglose a nivel EMPRESA
        // completa — antes quedaba sin tocar bajo alcance sucursal (fuga: mostraba el
        // desglose de TODAS las sucursales). No hay un equivalente por-sucursal construido
        // todavía (ver sections.recovery_components arriba, que sí es por-sucursal).
        $s['recovery_by_product'] = $this->notAttributable('El desglose de recuperación por producto en este snapshot está agregado a nivel empresa completa — no filtrable por sucursal todavía.');

        $snapshot['sections'] = $s;
        $snapshot['charts'] = $this->scopeChartsByLabel($snapshot['charts'], $name);

        // Ajuste manual EFÍMERO de SUCURSAL (cierre 17-sep-2026, ronda 2 — A5 Caso 2):
        // mode=branch_each_employee suma amount_per_employee × colaboradores
        // CANÓNICOS de ESTA sucursal en ESTE periodo (A6: nunca la plantilla de
        // empleados actual) — nunca un monto fijo a repartir. Único punto que sabe
        // esta cuenta: TemporaryOpexAdjustmentService — Web/Excel/PDF de sucursal
        // nunca pueden divergir porque los tres llaman este mismo método.
        $branchAdjustmentAmount = $this->temporaryAdjustment->totalForScope($empGestores, $config['manual_adjustment'] ?? null, 'branch', $branchId);
        if ($branchAdjustmentAmount > 0) {
            $adj = $this->temporaryAdjustment->normalize($config['manual_adjustment'] ?? null);
            $s2 = $snapshot['summary'];
            $ingresoBase = (float) ($s2['ingreso_ebitda_base'] ?? 0);
            $s2['expenses_total'] = round((float) ($s2['expenses_total'] ?? 0) + $branchAdjustmentAmount, 2);
            $s2['opex_total'] = round((float) ($s2['opex_total'] ?? 0) + $branchAdjustmentAmount, 2);
            $s2['gastos_totales'] = round((float) ($s2['gastos_totales'] ?? 0) + $branchAdjustmentAmount, 2);
            $newEbitda = round((float) ($s2['ebitda_final'] ?? 0) - $branchAdjustmentAmount, 2);
            $s2['ebitda_final'] = $newEbitda;
            $s2['ebitda_global'] = $newEbitda;
            $s2['margen_ebitda'] = $ingresoBase > 0 ? round($newEbitda / $ingresoBase * 100, 2) : 0.0;
            $s2['ebitda_categoria'] = $this->ebitdaCategory($newEbitda);
            $s2['manual_adjustment_applied'] = [
                'amount' => $branchAdjustmentAmount,
                'amount_per_employee' => $adj['amount_per_employee'] ?? $branchAdjustmentAmount,
                'employee_count' => $this->temporaryAdjustment->affectedEmployeeCount($empGestores, $config['manual_adjustment'] ?? null),
                'notes' => (string) ($adj['notes'] ?? ''),
            ];
            $snapshot['summary'] = $s2;

            // Bug real confirmado (cierre 17-sep-2026, ronda 3 — mismo hallazgo que en
            // applyGeneralManualAdjustment()): Web (Preview.vue::brGlobal) lee el desglose
            // de gastos/OPEX de sucursal directamente de branch_radiography.global (aquí
            // reasignado a `$row`, la fila de ESTA sucursal — ver arriba), NUNCA de
            // summary.*. Sin esta línea, la tabla de detalle de gastos en pantalla seguía
            // mostrando el OPEX sin ajustar aunque las tarjetas de resumen (summary.*) ya
            // reflejaban el ajuste — exactamente el síntoma reportado ("se aplica el
            // ajuste pero OPEX no se actualiza en pantalla").
            if (isset($snapshot['branch_radiography']['global']['gastos_operativos'])) {
                $snapshot['branch_radiography']['global']['gastos_operativos'] =
                    round((float) $snapshot['branch_radiography']['global']['gastos_operativos'] + $branchAdjustmentAmount, 2);
                $snapshot['branch_radiography']['branches'] = [$snapshot['branch_radiography']['global']];
            }
        }

        return $snapshot;
    }

    /**
     * Proyecta el snapshot general a UN colaborador: ubica su fila canónica por
     * employee_id (no por texto), arma su summary (recuperación, colocación,
     * cartera, mora, nómina, OPEX automático + ajuste manual, EBITDA), su detalle de
     * gastos y nómina, estado operativo, efectividad y gráficas filtradas; las
     * secciones de empresa se marcan no atribuibles. Si no se puede resolver la
     * identidad, el alcance queda no disponible con el motivo.
     *
     * @param  array  $snapshot  Snapshot general.
     * @param  int  $employeeId  Colaborador del alcance.
     * @param  array  $empGestores  Filas canónicas de colaboradores.
     * @param  Period  $period  Periodo.
     * @param  array  $config  Configuración (ajuste manual).
     * @return array Snapshot con alcance de colaborador.
     */
    private function applyEmployeeScope(array $snapshot, int $employeeId, array $empGestores, Period $period, array $config = []): array
    {
        $employee = Employee::find($employeeId);
        if (! $employee) {
            $snapshot['scope'] = ['type' => 'employee', 'branch_id' => null, 'branch_name' => null, 'employee_id' => $employeeId, 'employee_name' => null, 'available' => false, 'identity_resolution' => 'employee_not_found'];

            return $snapshot;
        }

        // Identidad PRIMERO por employee_id: la fila fusionada que ya trae a este colaborador
        // entre sus _employee_ids (ver buildEmployeesGestores()::$employeeIdsByNorm, resuelto
        // sobre el MISMO $mergeMap de variantes de escritura que fusiona 'colocacion'/
        // 'recuperacion'/etc.). Causa raíz real (auditoría 2026-08-24) de "funciona un mes,
        // falla otro": el fallback de abajo compara el nombre canónico del Employee contra el
        // nombre de DISPLAY de la fila — que en un periodo puede venir de nómina (igual al
        // canónico) y en otro de un promoter_name crudo de cartera/colocación (variante que no
        // es substring literal del canónico aunque el merge ya sepa que es la misma persona).
        $row = null;
        $identityResolution = 'not_found';
        foreach ($empGestores as $e) {
            if (in_array($employeeId, $e['_employee_ids'] ?? [], true)) {
                $row = $e;
                $identityResolution = 'employee_id';
                break;
            }
        }

        // Fallback por nombre — SOLO si la vinculación por employee_id no encontró nada.
        // Nunca silencioso: su uso es en sí una señal de identidad incompleta para este
        // periodo (ver `php artisan reports:audit-scopes`, código ERROR_IDENTITY).
        if (! $row) {
            $target = $this->canonicalizer->normalize($employee->full_name ?? '');
            foreach ($empGestores as $e) {
                if ($this->canonicalizer->normalize($e['name'] ?? '') === $target) {
                    $row = $e;
                    $identityResolution = 'name_fallback_exact';
                    break;
                }
            }
            if (! $row) {
                foreach ($empGestores as $e) {
                    $norm = $this->canonicalizer->normalize($e['name'] ?? '');
                    if ($norm && (str_contains($norm, $target) || str_contains($target, $norm))) {
                        $row = $e;
                        $identityResolution = 'name_fallback_substring';
                        break;
                    }
                }
            }
            if ($row) {
                Log::warning('RadiographySnapshotBuilder::applyEmployeeScope — fila resuelta por nombre, no por employee_id (vinculación de identidad incompleta este periodo).', [
                    'employee_id' => $employeeId, // sin nombre en el log (Fase 10: datos personales innecesarios)
                    'period_id' => $period->id, 'resolution' => $identityResolution, 'matched_row_name' => $row['name'] ?? null,
                ]);
            }
        }

        $branchName = $row['branch'] ?? null;
        $snapshot['scope'] = [
            'type' => 'employee', 'branch_id' => null, 'branch_name' => $branchName,
            'employee_id' => $employeeId, 'employee_name' => $employee->full_name, 'available' => (bool) $row,
            'identity_resolution' => $identityResolution,
        ];

        if (! $row) {
            return $this->emptyScopedSnapshot($snapshot);
        }

        // NOI (percepciones/deducciones/detalle) se consulta con TODO el grupo de employee_id
        // fusionado este periodo (no solo el id que llegó por parámetro) — si nómina/gastos
        // resolvieron a un employee_id distinto al que originó la búsqueda (mismo colaborador,
        // fila duplicada histórica no fusionada), no se pierde su NOI. Ver
        // computeNoiPercepcionesDeduccionesForEmployees()/buildEmployeePayrollDetail().
        $employeeIdsForNoi = ! empty($row['_employee_ids']) ? $row['_employee_ids'] : [$employeeId];
        $percepDeducc = $this->branchCalculator->computeNoiPercepcionesDeduccionesForEmployees($this->dataIds, $employeeIdsForNoi);

        // OPEX del gestor = automático (fact_expenses) + ajuste manual EFÍMERO de
        // ESTA request — ver buildEmployeeExpenseDetail(). Misma identidad
        // (employeeIdsForNoi) que usa el resto del scope para no divergir de NOI.
        // Cierre 17-sep-2026, ronda 2: el manual YA NO se lee de BD — viaja en
        // $config['manual_adjustment'] (nunca persistido). TemporaryOpexAdjustmentService
        // es el ÚNICO que decide si aplica — mode='employee' y employee_id EXACTO
        // (nunca se filtra "de paso" a otro colaborador que comparta grupo NOI).
        $manualAmount = $this->temporaryAdjustment->totalForScope($empGestores, $config['manual_adjustment'] ?? null, 'employee', null, $employeeId);
        $manualNotes = $manualAmount > 0 ? (string) ($this->temporaryAdjustment->normalize($config['manual_adjustment'] ?? null)['notes'] ?? '') : '';
        $expenseDetail = $this->buildEmployeeExpenseDetail($employeeIdsForNoi, $employeeId, $manualAmount, $manualNotes);

        $snapshot['summary'] = $this->summaryFromRow($row, $percepDeducc, $row, $expenseDetail);
        $snapshot['branch_radiography']['global'] = $this->notAttributable('El colaborador no representa una sucursal completa — ver sections.employees_gestores.');
        $snapshot['branch_radiography']['branches'] = [];
        $snapshot['branch_radiography']['unassigned'] = $this->notAttributable();

        $s = $snapshot['sections'];
        $s['mora_by_gestor'] = $this->filterRowsByField($s['mora_by_gestor'] ?? [], ['gestor'], $row['name']);

        // Colocación por producto — MISMA agregación (por promoter_name/promoter_code) que
        // produjo 'colocacion' en $row (ver buildEmployeesGestores()::$placementsByProduct),
        // nunca una consulta independiente — así reconcilia por construcción, no por
        // coincidencia. Guardia explícita: si por algún motivo no reconciliara (ej. un
        // producto con amount NULL agrupado aparte), NO se muestra un desglose que
        // contradiga el KPI — se marca no disponible y se registra en logs.
        $productRows = $row['_placements_by_product'] ?? [];
        $productSum = round(array_sum(array_column($productRows, 'colocacion')), 2);
        $colocacionRow = round((float) ($row['colocacion'] ?? 0), 2);

        if (! empty($productRows) && abs($productSum - $colocacionRow) > 0.01) {
            Log::warning('RadiographySnapshotBuilder::applyEmployeeScope — colocación por producto no reconcilia contra el total del colaborador.', [
                'employee_id' => $employeeId, // sin nombre en el log (Fase 10: datos personales innecesarios)
                'product_sum' => $productSum, 'colocacion_total' => $colocacionRow,
            ]);
            $s['products'] = $this->notAttributable("Desglose por producto no disponible: no reconcilia contra el total de colocación (\${$productSum} vs \${$colocacionRow}). Ver logs.");
        } else {
            $s['products'] = $productRows;
        }

        $s['employees_gestores'] = [Arr::except($row, self::EMPLOYEE_GESTOR_INTERNAL_FIELDS)];

        $recuperacionRow = round((float) ($row['recuperacion'] ?? 0), 2);

        // Componentes de Recuperación — MISMA agregación por promotor canónico que produjo
        // 'recuperacion' arriba (ver buildEmployeesGestores()::$recoveryComponentsByNorm,
        // que replica accumulateRecuperacion() Pass 1+3+5+residual). Guardia: SUM(componentes)
        // == recuperación total ($0.01) — si no reconcilia, no se inventa el desglose.
        $rc = $row['_recovery_components'] ?? null;
        if ($rc === null) {
            $s['recovery_components'] = $this->notAttributable('Sin movimientos de recuperación para este colaborador en el periodo.');
        } else {
            $rcSum = round(array_sum($rc), 2);
            if (abs($rcSum - $recuperacionRow) > 0.01) {
                Log::warning('RadiographySnapshotBuilder::applyEmployeeScope — componentes de recuperación no reconcilian.', [
                    'employee_id' => $employeeId, // sin nombre en el log (Fase 10: datos personales innecesarios)
                    'components_sum' => $rcSum, 'recuperacion_total' => $recuperacionRow,
                ]);
                $s['recovery_components'] = $this->notAttributable("Desglose por componente no disponible: no reconcilia contra recuperación total (\${$rcSum} vs \${$recuperacionRow}). Ver logs.");
            } else {
                $s['recovery_components'] = $rc;
            }
        }

        // Recuperación por producto — misma fuente (_recovery_by_product), misma guardia.
        // Clave DISTINTA de la sección general 'recovery_by_product' (buildRecoveryByProduct(),
        // shape rico con capital/interés/impuesto/moratorios por producto a nivel EMPRESA) —
        // nunca se sobrescribe esa sección con este shape más simple (solo recuperacion total
        // por producto); esa sección general se marca 'not_attributable' más abajo para este
        // colaborador, evitando la fuga de mostrar el desglose de TODA la empresa.
        $rbp = $row['_recovery_by_product'] ?? [];
        $rbpSum = round(array_sum(array_column($rbp, 'recuperacion')), 2);
        if (! empty($rbp) && abs($rbpSum - $recuperacionRow) > 0.01) {
            Log::warning('RadiographySnapshotBuilder::applyEmployeeScope — recuperación por producto no reconcilia.', [
                'employee_id' => $employeeId, // sin nombre en el log (Fase 10: datos personales innecesarios)
                'product_sum' => $rbpSum, 'recuperacion_total' => $recuperacionRow,
            ]);
            $s['recovery_by_product_scope'] = $this->notAttributable("Desglose por producto no disponible: no reconcilia contra recuperación total (\${$rbpSum} vs \${$recuperacionRow}). Ver logs.");
        } else {
            $s['recovery_by_product_scope'] = $rbp;
        }

        // Mora por bucket (5 columnas por bucket) — MISMA agregación por promotor canónico que
        // produjo 'cartera'/'vencida' arriba (ver buildEmployeesGestores()::$moraBucketsByNorm).
        // Guardia: SUM(buckets != al_corriente) == vencida ($0.01).
        $moraBuckets = $row['_mora_buckets'] ?? [];
        $vencidaSum = 0.0;
        foreach ($moraBuckets as $bucketKey => $b) {
            if ($bucketKey !== 'al_corriente') {
                $vencidaSum += (float) ($b['monto'] ?? 0);
            }
        }
        $vencidaSum = round($vencidaSum, 2);
        $vencidaRow = round((float) ($row['vencida'] ?? 0), 2);

        if (! empty($moraBuckets) && abs($vencidaSum - $vencidaRow) > 0.01) {
            Log::warning('RadiographySnapshotBuilder::applyEmployeeScope — buckets de mora no reconcilian.', [
                'employee_id' => $employeeId, // sin nombre en el log (Fase 10: datos personales innecesarios)
                'buckets_sum' => $vencidaSum, 'vencida_total' => $vencidaRow,
            ]);
            $s['mora_buckets'] = $this->notAttributable("Desglose por bucket no disponible: no reconcilia contra vencida total (\${$vencidaSum} vs \${$vencidaRow}). Ver logs.");
            $s['portfolio_buckets'] = $this->notAttributable('Ver mora_buckets — no reconcilia, no se expone un desglose que contradiga el KPI.');
        } else {
            $defs = $this->moraBucketDefs();
            $orderedBuckets = array_map(function (array $def) use ($moraBuckets) {
                $b = $moraBuckets[$def['key']] ?? [];

                return [
                    'key' => $def['key'],
                    'label' => $def['label'],
                    'contratos' => (int) ($b['contratos'] ?? 0),
                    'monto' => round((float) ($b['monto'] ?? 0), 2),
                    'capital_due' => round((float) ($b['capital_due'] ?? 0), 2),
                    'interes_atrasado' => round((float) ($b['interes_atrasado'] ?? 0), 2),
                    'impuesto_atrasado' => round((float) ($b['impuesto_atrasado'] ?? 0), 2),
                    'saldo_interes_moratorio' => round((float) ($b['saldo_interes_moratorio'] ?? 0), 2),
                    'saldo_impuesto_interes_moratorio' => round((float) ($b['saldo_impuesto_interes_moratorio'] ?? 0), 2),
                ];
            }, $defs);

            $s['mora_buckets'] = $orderedBuckets;

            // portfolio_buckets — mismo shape que el general (label/contratos/balance/vencida),
            // pero acotado a ESTE colaborador. Antes esta sección quedaba intacta bajo alcance
            // individual: mostraba la distribución de TODA la cartera de la empresa (fuga de
            // datos generales bajo un scope individual).
            $s['portfolio_buckets'] = array_values(array_filter(array_map(fn (array $b) => $b['contratos'] > 0 ? [
                'label' => $b['label'],
                'contratos' => $b['contratos'],
                'balance' => $b['monto'],
                'vencida' => $b['key'] === 'al_corriente' ? 0.0 : $b['monto'],
            ] : null, $orderedBuckets)));
        }

        // GENERAL DEL OPEX DE ESTE COLABORADOR (auditoría 27-ago-2026): dos fuentes que se
        // SUMAN, nunca una reemplaza a la otra — ver buildEmployeeExpenseDetail(). 'total' es
        // el mismo valor que summary.expenses_total/opex_total (misma llamada, un solo cálculo).
        $s['expenses_detail'] = [
            'total' => $expenseDetail['total'],
            'automatic_total' => $expenseDetail['automatic_total'],
            'automatic_items' => $expenseDetail['automatic_items'],
            'manual_total' => $expenseDetail['manual_total'],
            'manual_notes' => $expenseDetail['manual_notes'],
            'byCategory' => null, 'byConcept' => null, 'byBranch' => null, 'bySource' => null,
            'detail_not_attributable' => 'El desglose por categoría/concepto/sucursal/fuente solo está disponible a nivel general en este snapshot.',
        ];

        // Nómina por categoría canónica (Sueldo/Comisiones/Vacaciones/Prima vacacional/Bonos/
        // Bonos aceleradores/Otras percepciones) — MISMA clasificación que accumulateNomina() a
        // nivel sucursal (BranchRadiographyCalculator::classifyPercepcionConcept()). Partición
        // exhaustiva de las mismas filas de fact_noi_movements que noi_percepciones/deducciones
        // ya usan, así SUM(categorías) == esos totales por construcción, no por coincidencia.
        $s['payroll_detail'] = $this->buildEmployeePayrollDetail($employeeIdsForNoi, $percepDeducc);
        $s['payroll_by_branch_concept'] = [
            'data' => [
                $employee->full_name => array_merge(
                    array_column($s['payroll_detail']['percepciones'], 'monto', 'concepto'),
                    array_column($s['payroll_detail']['deducciones'], 'monto', 'concepto'),
                ),
            ],
            'incidents' => [],
        ];

        // Efectividad de cobranza — MISMA clasificación vigente/atrasado/vencido que el
        // alcance general (buildEfectividadCobranza()), acotada por promoter_name (fact_recoveries
        // SÍ tiene esa columna). Nota: esta sección usa su propia exclusión (distinta de
        // recoveryExclusionSql — excluye TODO seguro no-CRECE por concepto/operación en vez de
        // solo is_savehearts) por lo que su total puede no coincidir centavo a centavo con
        // 'recuperacion' — es una vista complementaria por estatus de crédito, no una
        // redefinición del KPI.
        $s['efectividad_cobranza'] = $this->buildEfectividadCobranza($period, $row['name'] ?? null);

        if (isset($s['imss']['colaboradores'])) {
            $s['imss'] = ['colaboradores' => $this->filterRowsByField($s['imss']['colaboradores'], ['nombre'], $employee->full_name)];
        }
        if (isset($s['rotation_detail'])) {
            foreach (['altas', 'bajas', 'bajas_pendientes', 'activos', 'empleados_mes_actual', 'empleados_mes_anterior'] as $k) {
                if (isset($s['rotation_detail'][$k]) && is_array($s['rotation_detail'][$k])) {
                    $s['rotation_detail'][$k] = $this->filterRowsByField($s['rotation_detail'][$k], ['nombre'], $employee->full_name);
                }
            }
            if (isset($s['rotation_detail']['sin_sucursal'])) {
                $s['rotation_detail']['sin_sucursal'] = [];
            }
            $s['rotation_detail']['operational_status'] = $this->buildOperationalStatus($period, $employeeId, $row, $expenseDetail);
        }

        // Rotación agregada (plantilla/altas/bajas/índice) no existe por colaborador —
        // motivo explícito; el estado individual sigue en rotation_detail.
        if (isset($s['rotation'])) {
            $s['rotation'] = $this->notAttributable('La rotación (plantilla, altas, bajas e índice) se mide por sucursal o empresa; no aplica a un colaborador individual. Su estado en el periodo está en el detalle de rotación.');
        }

        foreach ([
            'active_loans', 'portfolio_by_branch_product', 'placement_by_branch_product', 'mora_by_branch_product',
            'mora_by_branch',
            // Transferencias entre sucursales/corporativo — nunca atribuibles a un solo
            // colaborador, sin excepción.
            'interbranch_loans', 'corporate_funding', 'fondeo_detalle',
            // Rotación/IMSS agregados (plantilla, altas/bajas de TODA la empresa) no aplican a
            // un individuo — el contexto personal (alta/baja/sucursal este periodo) sigue
            // disponible vía sections.rotation_detail (ya filtrado arriba) e imss.colaboradores.
            // ('rotation' ya se marcó arriba con su motivo específico.)
            'imss_meta',
            // 'recovery_by_product' (buildRecoveryByProduct()) es un desglose a nivel EMPRESA
            // completa — antes quedaba sin tocar bajo alcance colaborador (fuga: mostraba el
            // desglose de TODOS los promotores). El equivalente por-colaborador reconciliado
            // se expone arriba como 'recovery_by_product_scope', clave distinta a propósito.
            'recovery_by_product',
        ] as $k) {
            if (isset($s[$k])) {
                $s[$k] = $this->notAttributable('No existe desglose por colaborador para este dato en el snapshot del periodo.');
            }
        }
        $s = $this->scrubCompanyWideSections($s, 'colaborador');

        $snapshot['sections'] = $s;
        $snapshot['charts'] = $this->scopeChartsByLabel($snapshot['charts'], $row['name']);

        return $snapshot;
    }

    /**
     * Reduce cada gráfica {label,value,pct}[] a la entrada cuyo label coincide con el
     * alcance activo (recalculando pct=100). Gráficas sin esa dimensión (ej. por producto)
     * quedan sin tocar — siguen siendo información general válida, no del colaborador/sucursal.
     *
     * @param  array  $charts  Gráficas del snapshot.
     * @param  string  $needle  Etiqueta del alcance.
     * @return array Gráficas reducidas al alcance.
     */
    private function scopeChartsByLabel(array $charts, string $needle): array
    {
        $eq = $this->eqName($needle);
        foreach ($charts as $key => $rows) {
            if (! is_array($rows) || empty($rows) || ! isset($rows[0]['label'])) {
                continue;
            }
            $match = collect($rows)->first(fn ($r) => $this->eqName($r['label'] ?? '') === $eq);
            $charts[$key] = $match ? [array_merge($match, ['pct' => 100.0])] : [];
        }

        return $charts;
    }

    /**
     * Construye el bloque `summary` (mismas llaves que el summary general) a partir de UNA
     * fila de sucursal (branchCalcBranches) o de gestor (employees_gestores). Reutiliza las
     * MISMAS fórmulas estáticas que el global (BranchRadiographyCalculator::nominaTotalFor()/
     * ingresoEbitdaBaseFor()/gastosTotalesFor()/ebitdaFinalFor()/margenEbitdaFor()) para que
     * "sucursal"/"colaborador" nunca diverja de "general" salvo en el dato de entrada.
     *
     * $branchRow: fila de branchCalcBranches (shape completo) para scope=branch, o null.
     * $employeeRow: fila de employees_gestores para scope=employee, o null.
     * $expenseDetail: buildEmployeeExpenseDetail() ya resuelto (automático + manual) —
     * solo aplica cuando $employeeRow !== null; si no se pasa, cae a $employeeRow['gastos']
     * solo (compatibilidad, sin manual) — nunca debería pasar en el flujo real desde
     * applyEmployeeScope(), que siempre lo calcula y lo pasa.
     *
     * @param  array  $row  Fila de sucursal o de colaborador.
     * @param  array  $percepDeducc  Percepciones/deducciones/neto del alcance.
     * @param  array|null  $employeeRow  Fila del colaborador (null para sucursal).
     * @param  array|null  $expenseDetail  Detalle de OPEX del colaborador.
     * @return array Bloque summary del alcance.
     */
    private function summaryFromRow(array $row, array $percepDeducc, ?array $employeeRow, ?array $expenseDetail = null): array
    {
        if ($employeeRow !== null) {
            // Alcance colaborador: la fila YA trae recuperacion/colocacion/cartera/vencida/mora/
            // pagos/bonos/descuentos/neto/ingreso_ebitda_base — mismos campos que usa
            // RadiografiaExportService::resolveEmployeeRow() para Excel/PDF. Los GASTOS/OPEX
            // salen de $expenseDetail (auditoría 27-ago-2026: automático de fact_expenses +
            // manual de "Gasto general por gestor" — DOS FUENTES QUE SE SUMAN), nunca solo de
            // $employeeRow['gastos'] (que es SOLO el automático).
            //
            // EBITDA/margen/OPEX total — fuente ÚNICA (auditoría 07-sep-2026, cierre, sección
            // 11): computeEmployeeFinancialMetrics(), la MISMA función que usa
            // EmployeesHistoricoExportService — nunca dos fórmulas separadas.
            $metrics = $this->computeEmployeeFinancialMetrics($employeeRow, $expenseDetail ?? []);
            $gastos = $metrics['opex_total'];
            $neto = $metrics['neto'];
            $ingresoBase = $metrics['ingreso_base'];
            $cartera = $metrics['cartera'];
            $vencida = $metrics['vencida'];
            $ebitda = $metrics['ebitda'];
            $pagos = $metrics['pagos'];
            $bonos = $metrics['bonos'];

            return [
                'employees_count' => 1,
                'recovery_total' => (float) ($employeeRow['recuperacion'] ?? 0),
                'placement_total' => (float) ($employeeRow['colocacion'] ?? 0),
                'portfolio_total' => $cartera,
                'overdue_portfolio' => $vencida,
                'mora_index' => $metrics['mora_index'],
                'expenses_total' => $gastos,
                'expenses_automatic_total' => $expenseDetail['automatic_total'] ?? $gastos,
                'expenses_manual_total' => $expenseDetail['manual_total'] ?? 0.0,
                'expenses_manual_notes' => $expenseDetail['manual_notes'] ?? '',
                'payroll_total' => $pagos + $bonos,
                'net_payroll' => $neto,
                'noi_percepciones' => $percepDeducc['percepciones'],
                'noi_deducciones' => $percepDeducc['deducciones'],
                'noi_neto_pagado' => $percepDeducc['neto_pagado'],
                'opex_total' => $gastos,
                'nomina_capital_humano_total' => $neto,
                'nomina_ebitda_total' => $neto,
                'total_gastos_ebitda' => $gastos + $neto,
                'ebitda_global' => $ebitda,
                'venta_global' => $ingresoBase,
                'margen_ebitda' => $metrics['margen_ebitda'],
                'ebitda_categoria' => $metrics['ebitda_categoria'],
                'ingreso_ebitda_base' => $ingresoBase,
                'gastos_totales' => $gastos + $neto,
                'ebitda_final' => $ebitda,
                // No atribuible a un solo colaborador con la granularidad disponible:
                'unificacion_excluida' => null,
                'condonacion_excluida' => null,
                'excedentes_total' => null,
                'fondeo_total' => null,
                'seguros_lendus_puente' => null,
            ];
        }

        // Alcance sucursal: $row viene de branchCalcBranches, mismo shape que branchCalcGlobal.
        $nomina = BranchRadiographyCalculator::nominaTotalFor($row);
        $gastosTot = BranchRadiographyCalculator::gastosTotalesFor($row);
        $ingresoBase = BranchRadiographyCalculator::ingresoEbitdaBaseFor($row);
        $ebitda = BranchRadiographyCalculator::ebitdaFinalFor($row);
        $margen = BranchRadiographyCalculator::margenEbitdaFor($row);
        $moraTotal = (float) ($row['mora_0_30'] ?? 0) + (float) ($row['mora_31_60'] ?? 0) + (float) ($row['mora_61_90'] ?? 0)
            + (float) ($row['mora_91_120'] ?? 0) + (float) ($row['mora_120_plus'] ?? 0);
        $cartera = (float) ($row['valor_cartera'] ?? 0);

        return [
            'employees_count' => null,
            'recovery_total' => (float) ($row['recuperacion_total'] ?? 0),
            'recovery_bruta' => (float) ($row['recuperacion_bruta'] ?? 0),
            'recovery_seguro_excluido' => (float) ($row['seguro_excluido_bruto'] ?? 0),
            'recovery_savehearts_bruto' => (float) ($row['seguro_savehearts_bruto'] ?? 0),
            'recovery_comadres_bruto' => (float) ($row['seguro_comadres_bruto'] ?? 0),
            'recovery_crece_bruto' => (float) ($row['seguro_crece_bruto'] ?? 0),
            'recovery_crece_reconocido' => (float) ($row['seguro_crece_reconocido'] ?? 0),
            'recovery_crece_no_reconocido' => max(0.0, (float) ($row['seguro_crece_bruto'] ?? 0) - (float) ($row['seguro_crece_reconocido'] ?? 0)),
            'placement_total' => (float) ($row['colocacion'] ?? 0),
            'portfolio_total' => $cartera,
            'overdue_portfolio' => $moraTotal,
            'mora_index' => $cartera > 0 ? round($moraTotal / $cartera * 100, 2) : 0.0,
            'expenses_total' => (float) ($row['gastos_operativos'] ?? 0),
            'expenses_erp' => (float) ($row['gastos_erp_total'] ?? 0),
            'expenses_lendus' => (float) ($row['gastos_lendus_total'] ?? 0),
            'seguros_lendus_puente' => (float) ($row['seguros_lendus_puente'] ?? 0),
            'excedentes_total' => (float) ($row['excedentes'] ?? 0),
            'fondeo_total' => (float) ($row['prestamos_fondea'] ?? 0),
            'payroll_total' => $nomina,
            'net_payroll' => $nomina,
            'noi_percepciones' => $percepDeducc['percepciones'],
            'noi_deducciones' => $percepDeducc['deducciones'],
            'noi_neto_pagado' => $percepDeducc['neto_pagado'],
            'opex_total' => (float) ($row['gastos_operativos'] ?? 0),
            'nomina_capital_humano_total' => $nomina,
            'nomina_ebitda_total' => $nomina,
            'total_gastos_ebitda' => $gastosTot,
            'ebitda_global' => $ebitda,
            'venta_global' => $ingresoBase,
            'margen_ebitda' => $margen,
            'ebitda_categoria' => $this->ebitdaCategory($ebitda),
            'ingreso_ebitda_base' => $ingresoBase,
            'gastos_totales' => $gastosTot,
            'ebitda_final' => $ebitda,
            'unificacion_excluida' => (float) ($row['unificacion_excluida'] ?? 0),
            'condonacion_excluida' => (float) ($row['condonacion_excluida'] ?? 0),
        ];
    }

    /**
     * Guardia de cuadre obligatoria: Recuperación global == suma por componentes ==
     * suma por sucursales == suma por productos, con tolerancia máxima $0.01. Se
     * ejecuta en cada generación de reporte (todos los periodos, no solo Junio) para
     * que un futuro archivo con formato distinto NUNCA produzca un reporte descuadrado
     * en silencio — si algo no cuadra, se detiene la generación aquí mismo.
     *
     * @param  array  $global  Resumen GLOBAL.
     * @param  array  $branches  Resúmenes por sucursal.
     * @param  array  $recoveryByProduct  Recuperación por producto.
     */
    private function assertRecoveryReconciles(array $global, array $branches, array $recoveryByProduct): void
    {
        $globalTotal = round((float) ($global['recuperacion_total'] ?? 0), 2);

        $componentSum = round(
            (float) ($global['capital_recuperado'] ?? 0)
            + (float) ($global['interes_recuperado'] ?? 0)
            + (float) ($global['impuesto_recuperado'] ?? 0)
            + (float) ($global['charges'] ?? 0)
            + (float) ($global['cargos_adicionales'] ?? 0)
            + (float) ($global['excedente_recuperado'] ?? 0)
            + (float) ($global['cargos_inicio'] ?? 0)
            + (float) ($global['comision_apertura'] ?? 0)
            + (float) ($global['seguro_crece_reconocido'] ?? 0)
            + (float) ($global['otros_recuperacion'] ?? 0),
            2
        );

        $branchSum = round(array_sum(array_map(
            fn ($b) => (float) ($b['recuperacion_total'] ?? 0),
            $branches
        )), 2);

        $productSum = round((float) ($recoveryByProduct['total'] ?? 0), 2);

        $tolerance = 0.01;
        $diffComponents = round($globalTotal - $componentSum, 2);
        $diffBranches = round($globalTotal - $branchSum, 2);
        $diffProducts = round($globalTotal - $productSum, 2);

        if (abs($diffComponents) > $tolerance || abs($diffBranches) > $tolerance || abs($diffProducts) > $tolerance) {
            throw new \RuntimeException(sprintf(
                'Recuperación descuadrada: global=%.2f, componentes=%.2f (diff %.2f), sucursales=%.2f (diff %.2f), productos=%.2f (diff %.2f). '
                .'No se generó el reporte — revisar accumulateRecuperacion()/buildRecoveryByProduct() antes de reintentar.',
                $globalTotal, $componentSum, $diffComponents, $branchSum, $diffBranches, $productSum, $diffProducts
            ));
        }
    }

    // ── PERIOD IDS RESOLVER ───────────────────────────────────────────────────

    /**
     * Versión pública de resolveDataIds() para otros servicios (Job de generación,
     * export de colaboradores).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,int> Ids de periodos de datos.
     */
    public function resolveDataIdsPublic(Period $period): array
    {
        return $this->resolveDataIds($period);
    }

    /**
     * "Calienta" $this->dataIds/$this->closingDataIds sin reconstruir todo el snapshot —
     * necesario antes de llamar métodos que leen ese estado directamente (p.ej.
     * buildEfectividadCobranza()) sobre una instancia resuelta ad-hoc vía app() que nunca
     * pasó por build()/findEmployeeGestorRowByEmployeeId() (que ya calienta este mismo
     * estado como efecto secundario, ver esa implementación). Sin esto, esos métodos
     * filtran contra un array vacío y devuelven ceros silenciosos — no un error visible.
     *
     * @param  Period  $period  Periodo.
     */
    public function warmDataIds(Period $period): void
    {
        $this->dataIds = $this->resolveDataIds($period);
        $this->closingDataIds = $this->resolveClosingDataIds($period);
    }

    /**
     * Periodos de datos de flujo: las semanas base del periodo más el propio periodo
     * (para cubrir cargas guardadas directamente en el mensual).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,int> Ids de periodos.
     */
    private function resolveDataIds(Period $period): array
    {
        $allPeriods = Period::all();
        $weeklyIds = $period->resolveBaseWeeklyIds($allPeriods);
        if (empty($weeklyIds)) {
            return [$period->id];
        }

        // Incluye el propio periodo para cubrir cargas guardadas directamente en el mensual
        return array_values(array_unique(array_merge($weeklyIds, [$period->id])));
    }

    /**
     * Metadata legible del alcance real de un periodo automático (bimestral/trimestral/
     * semestral/anual): qué meses lo componen y qué rango de semanas/fechas cubre. Null
     * para un periodo mensual — ahí "el periodo" ya es autoexplicativo.
     *
     * @param  Period  $period  Periodo.
     * @return array|null Metadatos de composición o null si es mensual.
     */
    private function buildPeriodCompositeMeta(Period $period): ?array
    {
        if (! $period->isAutoGenerated() || empty($period->component_period_ids)) {
            return null;
        }

        $allPeriods = Period::all();
        $componentIds = collect($period->component_period_ids)->map(fn ($id) => (int) $id)->all();
        $componentMonths = $allPeriods->whereIn('id', $componentIds)
            ->sortBy(fn ($p) => sprintf('%04d%02d%03d', (int) $p->year, (int) $p->month, (int) $p->sequence))
            ->values();

        $weeklyIds = $period->resolveBaseWeeklyIds($allPeriods);
        $weeks = $allPeriods->whereIn('id', $weeklyIds)
            ->where('type', 'weekly')
            ->sortBy(fn ($w) => $w->start_date)
            ->values();

        return [
            'component_labels' => $componentMonths->pluck('label')->values()->all(),
            'component_range' => $componentMonths->pluck('label')->implode(' + '),
            'week_start' => $weeks->first()?->label,
            'week_end' => $weeks->last()?->label,
            'week_range' => $weeks->isNotEmpty() ? ($weeks->first()->label.' a '.$weeks->last()->label) : null,
            'date_start' => optional($period->start_date)->format('d/m/Y'),
            'date_end' => optional($period->end_date)->format('d/m/Y'),
        ];
    }

    /**
     * dataIds para métricas de CIERRE (cartera, mora, préstamo activo — un estado al corte,
     * no un flujo). Para un periodo mensual normal es idéntico a resolveDataIds(). Para un
     * periodo automático (bimestral/trimestral/semestral/anual) es SOLO el último mes
     * componente — ver Period::resolveLastMonthlyComponent().
     *
     * @param  Period  $period  Periodo.
     * @return array<int,int> Ids de periodos de cierre.
     */
    private function resolveClosingDataIds(Period $period): array
    {
        if (! $period->isAutoGenerated()) {
            return $this->resolveDataIds($period);
        }

        $allPeriods = Period::all();
        $lastMonthly = $period->resolveLastMonthlyComponent($allPeriods);

        return $lastMonthly ? $this->resolveDataIds($lastMonthly) : $this->resolveDataIds($period);
    }

    // ── PAYROLL ─────────────────────────────────────────────────────────────

    /**
     * Totales de nómina del periodo (empleados, pagos, bonos, descuentos, gastos,
     * neto) desde fact_period_employee_summary del periodo mensual; si no hay datos,
     * los agrega desde fact_noi_movements, fact_expenses y employee_branch_assignments.
     *
     * @param  Period  $period  Periodo.
     * @return array Totales de nómina.
     */
    private function buildPayroll(Period $period): array
    {
        // fact_period_employee_summary siempre se escribe con el id exacto del periodo mensual
        $mes = DB::table('fact_period_employee_summary')
            ->where('period_id', $period->id)
            ->selectRaw('COUNT(*) as cnt, SUM(total_payments) as pagos, SUM(total_bonuses) as bonos, SUM(total_discounts) as descuentos, SUM(total_expenses) as gastos, SUM(net_amount) as neto')
            ->first();

        $mesCount = (int) ($mes?->cnt ?? 0);

        if ($mesCount > 0 && ((float) ($mes?->pagos ?? 0) + (float) ($mes?->bonos ?? 0)) > 0) {
            return [
                'total_empleados' => $mesCount,
                'pagos' => round((float) ($mes->pagos ?? 0), 2),
                'bonos' => round((float) ($mes->bonos ?? 0), 2),
                'descuentos' => round((float) ($mes->descuentos ?? 0), 2),
                'gastos' => round((float) ($mes->gastos ?? 0), 2),
                'neto' => round((float) ($mes->neto ?? 0), 2),
                'source' => 'consolidation',
            ];
        }

        // Respaldo: agrega desde fact_noi_movements con todos los periodos relevantes
        $empCount = (int) DB::table('fact_noi_movements')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('employee_id')
            ->distinct('employee_id')
            ->count('employee_id');

        $pagos = (float) DB::table('fact_noi_movements')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('employee_id')
            ->whereRaw("LOWER(COALESCE(concept_type,'')) = 'percepcion'")
            ->whereRaw("LOWER(COALESCE(concept,'')) NOT LIKE '%bono%'")
            ->sum('amount');

        $bonos = (float) DB::table('fact_noi_movements')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('employee_id')
            ->whereRaw("LOWER(COALESCE(concept_type,'')) = 'percepcion'")
            ->whereRaw("LOWER(COALESCE(concept,'')) LIKE '%bono%'")
            ->sum('amount');

        $descuentos = (float) DB::table('fact_noi_movements')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('employee_id')
            ->whereRaw("LOWER(COALESCE(concept_type,'')) IN ('deduccion','descuento')")
            ->sum('amount');

        if ($pagos === 0.0 && $bonos === 0.0 && $descuentos === 0.0) {
            $pagos = (float) DB::table('fact_noi_movements')
                ->whereIn('period_id', $this->dataIds)
                ->whereNotNull('employee_id')
                ->sum('amount');
        }

        $neto = $pagos + $bonos - $descuentos;

        $gastos = (float) DB::table('fact_expenses')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('employee_id')
            ->sum('amount');

        if ($empCount === 0) {
            $empCount = (int) DB::table('employee_branch_assignments')
                ->whereIn('period_id', $this->dataIds)
                ->whereNotNull('branch_id')
                ->distinct('employee_id')
                ->count('employee_id');
        }

        return [
            'total_empleados' => $empCount,
            'pagos' => round($pagos, 2),
            'bonos' => round($bonos, 2),
            'descuentos' => round($descuentos, 2),
            'gastos' => round($gastos, 2),
            'neto' => round($neto, 2),
            'source' => 'noi_direct',
        ];
    }

    // ── EMPLEADOS (desde MonthlyEmployeeSummary + respaldo NOI) ──────────────

    /**
     * Lista de colaboradores con pagos, bonos, descuentos y sucursal desde el resumen
     * mensual por empleado (MonthlyEmployeeSummary), ordenada por pagos.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas de colaboradores.
     */
    private function buildEmployees(Period $period): array
    {
        $rows = MonthlyEmployeeSummary::query()
            ->with(['employee:id,full_name', 'branch:id,name'])
            ->where('period_id', $period->id)
            ->orderByDesc('total_payments')
            ->get();

        if ($rows->isNotEmpty()) {
            return $rows->map(fn ($r) => [
                'name' => $r->employee?->full_name ?? 'Sin empleado',
                'branch' => $r->branch?->name ?? '—',
                'pagos' => (float) $r->total_payments,
                'bonos' => (float) $r->total_bonuses,
                'descuentos' => (float) $r->total_discounts,
                'gastos' => (float) $r->total_expenses,
                'neto' => (float) $r->net_amount,
                'included' => (bool) $r->included_in_report,
            ])->values()->all();
        }

        $rows = DB::table('fact_noi_movements as n')
            ->join('employees as e', 'n.employee_id', '=', 'e.id')
            ->leftJoin('employee_branch_assignments as eba', function ($j) use ($period) {
                $j->on('eba.employee_id', '=', 'n.employee_id')
                    ->where('eba.period_id', '=', $period->id);
            })
            ->leftJoin('branches as b', 'eba.branch_id', '=', 'b.id')
            ->whereIn('n.period_id', $this->dataIds)
            ->whereNotNull('n.employee_id')
            ->selectRaw('
                n.employee_id,
                e.full_name as name,
                e.normalized_name as normalized_name,
                b.name as branch,
                SUM(n.amount) as pagos,
                SUM(n.amount) as neto
            ')
            ->groupBy('n.employee_id', 'e.full_name', 'e.normalized_name', 'b.name')
            ->orderByDesc('pagos')
            ->get();

        $needsBranch = $rows->filter(fn ($r) => ! $r->branch)->pluck('normalized_name')->values()->all();

        $activityBranches = [];
        if (! empty($needsBranch)) {
            $placements = DB::table('fact_placements as p')
                ->join('branches as b', 'p.branch_id', '=', 'b.id')
                ->whereIn('p.period_id', $this->dataIds)
                ->whereIn('p.normalized_promoter_name', $needsBranch)
                ->selectRaw('p.normalized_promoter_name, b.name as branch')
                ->distinct()
                ->get()
                ->groupBy('normalized_promoter_name')
                ->map(fn ($g) => $g->first()->branch);

            $recoveries = DB::table('fact_recoveries as r')
                ->join('branches as b', 'r.branch_id', '=', 'b.id')
                ->whereIn('r.period_id', $this->dataIds)
                ->selectRaw('r.promoter_name, b.name as branch')
                ->whereNotNull('r.promoter_name')
                ->distinct()
                ->get()
                ->groupBy(fn ($r) => $this->canonicalizer->normalize($r->promoter_name))
                ->map(fn ($g) => $g->first()->branch);

            $activityBranches = array_merge($placements->all(), $recoveries->all());
        }

        return $rows->map(function ($r) use ($activityBranches) {
            $branch = $r->branch
                ?? $activityBranches[$r->normalized_name ?? '']
                ?? null;

            return [
                'name' => $r->name,
                'branch' => $branch ?? 'Sin asignar',
                'pagos' => (float) $r->pagos,
                'bonos' => 0.0,
                'descuentos' => 0.0,
                'gastos' => 0.0,
                'neto' => (float) $r->neto,
                'included' => true,
            ];
        })->values()->all();
    }

    // ── PRODUCTS ─────────────────────────────────────────────────────────────

    // Campos internos de employees_gestores (ver buildEmployeesGestores()) — nunca se exponen
    // tal cual en sections.employees_gestores; applyEmployeeScope() los usa para reconstruir
    // desgloses reconciliados por construcción y luego los quita con Arr::except().
    private const EMPLOYEE_GESTOR_INTERNAL_FIELDS = [
        '_norm_key', '_placements_by_product', '_recovery_components', '_recovery_by_product', '_mora_buckets',
        '_employee_ids',
    ];

    private const PRODUCT_SPECIAL_PATTERN = 'A LA MEDIDA|DIARIO|CREDITO CONSUMO';

    private const PRODUCT_RESTRUCTURE_PATTERN = 'REESTRUCTURA|UNIFICACION|MIGRACION|INSOLUTOS';

    // Excludes multi-option grouped product names like "S12 / S16" or "I20 / I30"
    private const PRODUCT_GROUP_PATTERN = '[Ss][0-9]+\\s*/\\s*[Ss][0-9]+|[Ii][0-9]+\\s*/\\s*[Ii][0-9]+';

    /**
     * Colocación, recuperación y cartera por producto (excluye productos especiales,
     * reestructuras, seguros, recursos propios y códigos agrupados tipo "s12/s16").
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas por producto.
     */
    private function buildProducts(Period $period): array
    {
        $excludeAll = self::PRODUCT_SPECIAL_PATTERN.'|'.self::PRODUCT_RESTRUCTURE_PATTERN.'|SEGURO|RECURSOS PROPIOS';

        $placements = DB::table('fact_placements')
            ->whereIn('period_id', $this->dataIds)
            ->whereRaw('(product_name NOT REGEXP ? OR product_name IS NULL)', [$excludeAll])
            ->whereRaw('(product_name NOT REGEXP ? OR product_name IS NULL)', [self::PRODUCT_GROUP_PATTERN])
            ->selectRaw('COALESCE(NULLIF(product_name, ""), "Sin producto") as producto, COUNT(*) as operaciones, SUM(amount) as colocacion')
            ->groupBy('product_name')
            ->orderByDesc('colocacion')
            ->get()
            ->keyBy('producto');

        $recoveries = DB::table('fact_recoveries')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('product_name')
            ->where('product_name', '<>', '')
            ->whereRaw('product_name NOT REGEXP ?', [$excludeAll])
            ->whereRaw('product_name NOT REGEXP ?', [self::PRODUCT_GROUP_PATTERN])
            ->selectRaw('product_name as producto, SUM(total_amount) as recuperacion')
            ->groupBy('product_name')
            ->get()
            ->keyBy('producto');

        $realBranchNamesForProducts = $this->resolveRealBranchNormalizedNames();
        $vencidaExpr = 'SUM(CASE WHEN days_past_due > 0 THEN
            COALESCE(capital_due, 0) + COALESCE(interes_atrasado, 0) + COALESCE(impuesto_atrasado, 0)
            + COALESCE(saldo_interes_moratorio, 0) + COALESCE(saldo_impuesto_interes_moratorio, 0)
        ELSE 0 END) as vencida';

        $portfolioMain = DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->whereNotNull('po.product_name')
            ->where('po.product_name', '<>', '')
            ->whereRaw('po.product_name NOT REGEXP ?', [$excludeAll])
            ->whereRaw('po.product_name NOT REGEXP ?', [self::PRODUCT_GROUP_PATTERN])
            ->when(! empty($realBranchNamesForProducts), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNamesForProducts))
            ->selectRaw("po.product_name as producto, COUNT(*) as contratos, SUM(po.balance) as cartera, {$vencidaExpr}")
            ->groupBy('po.product_name')
            ->get()
            ->keyBy('producto');

        $portfolioOtros = DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->whereNotNull('po.product_name')
            ->where('po.product_name', '<>', '')
            ->whereRaw('po.product_name REGEXP ? AND po.product_name NOT REGEXP ?', [self::PRODUCT_SPECIAL_PATTERN, self::PRODUCT_RESTRUCTURE_PATTERN])
            ->when(! empty($realBranchNamesForProducts), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNamesForProducts))
            ->selectRaw("po.product_name as producto, COUNT(*) as contratos, SUM(po.balance) as cartera, {$vencidaExpr}")
            ->groupBy('po.product_name')
            ->orderByDesc('cartera')
            ->get();

        $portfolioReestructuras = DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->whereNotNull('po.product_name')
            ->where('po.product_name', '<>', '')
            ->whereRaw('po.product_name REGEXP ?', [self::PRODUCT_RESTRUCTURE_PATTERN])
            ->when(! empty($realBranchNamesForProducts), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNamesForProducts))
            ->selectRaw("po.product_name as producto, COUNT(*) as contratos, SUM(po.balance) as cartera, {$vencidaExpr}")
            ->groupBy('po.product_name')
            ->orderByDesc('cartera')
            ->get();

        $allProducts = $placements->keys()
            ->merge($recoveries->keys())
            ->merge($portfolioMain->keys())
            ->unique()
            ->values();

        $totalColocacion = $placements->sum('colocacion') ?: 1;

        $buildRow = function (string $producto, string $tipo) use ($placements, $recoveries, $portfolioMain, $portfolioOtros, $portfolioReestructuras, $totalColocacion) {
            $p = $placements->get($producto);
            $r = $recoveries->get($producto);
            $pp = match ($tipo) {
                'otro_cartera' => $portfolioOtros->firstWhere('producto', $producto),
                'reestructura' => $portfolioReestructuras->firstWhere('producto', $producto),
                default => $portfolioMain->get($producto),
            };
            $col = (float) ($p?->colocacion ?? 0);

            return [
                'producto' => $producto,
                'tipo' => $tipo,
                'operaciones' => (int) ($p?->operaciones ?? 0),
                'colocacion' => $col,
                'recuperacion' => (float) ($r?->recuperacion ?? 0),
                'cartera' => (float) ($pp?->cartera ?? 0),
                'contratos' => (int) ($pp?->contratos ?? 0),
                'pct' => round($col / $totalColocacion * 100, 1),
            ];
        };

        // Solo se muestran productos con al menos una métrica monetaria positiva
        $operativos = $allProducts->map(fn (string $p) => $buildRow($p, 'operativo'))
            ->filter(fn ($p) => $p['colocacion'] > 0 || $p['recuperacion'] > 0 || $p['cartera'] > 0)
            ->sortByDesc('colocacion')
            ->values();

        $otrosCartera = $portfolioOtros
            ->map(fn ($row) => $buildRow($row->producto, 'otro_cartera'))
            ->filter(fn ($p) => $p['cartera'] > 0)
            ->sortByDesc('cartera')
            ->values();

        $reestructuras = $portfolioReestructuras
            ->map(fn ($row) => $buildRow($row->producto, 'reestructura'))
            ->filter(fn ($p) => $p['cartera'] > 0)
            ->sortByDesc('cartera')
            ->values();

        return $operativos->concat($otrosCartera)->concat($reestructuras)->all();
    }

    // ── BRANCHES ─────────────────────────────────────────────────────────────

    /**
     * Lista de sucursales del resumen persistido (PeriodBranchSummary) con cartera,
     * vencida y recuperación por sucursal real; omite rutas/oficinas que no son sucursales reales.
     *
     * @param  Period  $period  Periodo.
     * @param  PeriodSummary  $summary  Resumen persistido.
     * @return array<int,array> Filas por sucursal.
     */
    private function buildBranches(Period $period, PeriodSummary $summary): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();
        $recoveryByBranch = $this->getRecoveryByRealBranch();

        $fromSummary = $summary->branchSummaries->map(function (PeriodBranchSummary $bs) use ($realBranchNames, $recoveryByBranch) {
            $branch = $this->resolveBranch($bs->branch_id);
            $m = $bs->metrics ?? [];
            $cartera = (float) ($m['valor_cartera'] ?? 0);
            $vencida = (float) ($m['cartera_vencida'] ?? 0);

            // Omite registros que son rutas/oficinas, no sucursales reales
            if (! empty($realBranchNames) && $branch && ! in_array($this->normalizeText($branch->name), $realBranchNames, true)) {
                return null;
            }

            if ($vencida === 0.0 && $cartera > 0 && $bs->branch_id) {
                $vencida = (float) Portfolio::query()
                    ->whereIn('period_id', $this->dataIds)
                    ->where('branch_id', $bs->branch_id)
                    ->where('days_past_due', '>', 0)
                    ->sum('past_due_balance');
            }
            $mora = $cartera > 0 ? round($vencida / $cartera * 100, 2) : (float) ($m['mora_porcentaje'] ?? 0);
            $nombre = $branch?->name ?? "Sucursal #{$bs->branch_id}";
            // Recuperación real: suma a esta sucursal real todas las recuperaciones de sus rutas
            $recuperacion = $recoveryByBranch[$this->normalizeText($nombre)]
                ?? (float) ($m['recuperacion_total'] ?? 0);

            return [
                'branch_id' => $bs->branch_id,
                'nombre' => $nombre,
                'recuperacion' => $recuperacion,
                'colocacion' => (float) ($m['colocacion_total'] ?? 0),
                'cartera' => $cartera,
                'vencida' => $vencida,
                'mora' => $mora,
                'gastos' => (float) ($m['gasto_total'] ?? 0),
            ];
        })->filter()->sortByDesc('cartera')->values()->all();

        if (! empty($fromSummary)) {
            return $fromSummary;
        }

        // Respaldo: arma desde las tablas crudas, filtrado solo a sucursales reales
        $branchIds = collect()
            ->merge(Placement::query()->whereIn('period_id', $this->dataIds)->pluck('branch_id'))
            ->merge(Portfolio::query()->whereIn('period_id', $this->dataIds)->pluck('branch_id'))
            ->merge(Expense::query()->whereIn('period_id', $this->dataIds)->pluck('branch_id'))
            ->filter()->unique()->values();

        return $branchIds->map(function ($bId) use ($realBranchNames, $recoveryByBranch) {
            $branch = $this->resolveBranch($bId);

            // Omite rutas/oficinas
            if (! empty($realBranchNames) && $branch && ! in_array($this->normalizeText($branch->name), $realBranchNames, true)) {
                return null;
            }

            $nombre = $branch?->name ?? "Sucursal #{$bId}";
            $cartera = (float) Portfolio::query()->whereIn('period_id', $this->dataIds)->where('branch_id', $bId)->sum('balance');
            $vencidaPdb = (float) Portfolio::query()->whereIn('period_id', $this->dataIds)->where('branch_id', $bId)->where('days_past_due', '>', 0)->sum('past_due_balance');
            $vencida = $vencidaPdb > 0 ? $vencidaPdb : (float) Portfolio::query()->whereIn('period_id', $this->dataIds)->where('branch_id', $bId)->where('days_past_due', '>', 0)->sum('balance');
            // Usa la recuperación mapeada; solo si no está en el mapa consulta directo por sucursal
            $recuperacion = $recoveryByBranch[$this->normalizeText($nombre)]
                ?? (float) Recovery::query()->whereIn('period_id', $this->dataIds)->where('branch_id', $bId)->sum('total_amount');

            return [
                'branch_id' => $bId,
                'nombre' => $nombre,
                'recuperacion' => $recuperacion,
                'colocacion' => (float) Placement::query()->whereIn('period_id', $this->dataIds)->where('branch_id', $bId)->sum('amount'),
                'cartera' => $cartera,
                'vencida' => $vencida,
                'mora' => $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0,
                'gastos' => (float) Expense::query()->whereIn('period_id', $this->dataIds)->where('branch_id', $bId)->sum('amount'),
            ];
        })->filter()->sortByDesc('cartera')->values()->all();
    }

    /**
     * Agrega fact_recoveries por sucursal real, convirtiendo rutas/oficinas a su
     * sucursal padre con BranchResolverService::resolveRealBranchFromRoute().
     *
     * @return array<string,float> [nombre normalizado de sucursal real => recuperación total].
     */
    private function getRecoveryByRealBranch(): array
    {
        $resolver = app(BranchResolverService::class);

        $rows = DB::table('fact_recoveries as r')
            ->join('branches as b', 'r.branch_id', '=', 'b.id')
            ->whereIn('r.period_id', $this->dataIds)
            ->selectRaw('b.name as branch_name, SUM(r.total_amount) as total')
            ->groupBy('r.branch_id', 'b.name')
            ->get();

        $byRealBranch = [];
        foreach ($rows as $r) {
            // Omite rutas que no se pueden mapear a sucursal real — nunca se exponen nombres de ruta
            $real = $resolver->resolveRealBranchFromRoute($r->branch_name);
            if (! $real) {
                continue;
            }
            $key = $this->normalizeText($real);
            $byRealBranch[$key] = ($byRealBranch[$key] ?? 0.0) + (float) $r->total;
        }

        return $byRealBranch;
    }

    // ── PROMOTERS ──────────────────────────────────────────────────────────

    /**
     * Gestores/promotores con colocación (operaciones y monto) y su sucursal, a partir
     * de fact_placements, con su ruta, cartera y porcentaje de mora.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas por gestor.
     */
    private function buildPromoters(Period $period): array
    {
        $placementRows = DB::table('fact_placements as p')
            ->leftJoin('branches as b', 'p.branch_id', '=', 'b.id')
            ->whereIn('p.period_id', $this->dataIds)
            ->where(function ($q) {
                $q->whereNotNull('p.promoter_name')->orWhereNotNull('p.promoter_code');
            })
            ->selectRaw('
                p.normalized_promoter_name as norm_key,
                COALESCE(p.promoter_name, p.promoter_code, "Sin nombre") as gestor,
                COALESCE(p.promoter_code, "") as codigo,
                b.name as sucursal,
                COUNT(*) as operaciones,
                SUM(p.amount) as colocacion
            ')
            ->groupBy('p.normalized_promoter_name', 'p.promoter_name', 'p.promoter_code', 'b.name')
            ->orderByDesc('colocacion')
            ->limit(100)
            ->get()
            ->keyBy('norm_key');

        $portfolioRows = DB::table('fact_portfolios as po')
            ->leftJoin('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->where(function ($q) {
                $q->whereNotNull('po.promoter_name')->orWhereNotNull('po.promoter_code');
            })
            ->selectRaw('
                COALESCE(po.promoter_name, po.promoter_code) as norm_key,
                COALESCE(po.promoter_name, po.promoter_code, "Sin nombre") as gestor,
                COALESCE(po.promoter_code, "") as codigo,
                b.name as sucursal,
                po.route_name as ruta,
                SUM(po.balance) as cartera,
                SUM(CASE WHEN po.days_past_due > 0 THEN
                    COALESCE(po.capital_due, 0) + COALESCE(po.interes_atrasado, 0) + COALESCE(po.impuesto_atrasado, 0)
                    + COALESCE(po.saldo_interes_moratorio, 0) + COALESCE(po.saldo_impuesto_interes_moratorio, 0)
                ELSE 0 END) as vencida
            ')
            ->groupBy('po.promoter_name', 'po.promoter_code', 'b.name', 'po.route_name')
            ->orderByDesc('cartera')
            ->limit(100)
            ->get()
            ->keyBy('norm_key');

        $allKeys = collect($placementRows->keys())
            ->merge($portfolioRows->keys())
            ->filter()
            ->unique()
            ->values();

        return $allKeys->map(function (string $key) use ($placementRows, $portfolioRows) {
            $p = $placementRows->get($key);
            $po = $portfolioRows->get($key);

            $nombre = $p?->gestor ?? $po?->gestor ?? $key;
            $codigo = ($p?->codigo ?: null) ?? ($po?->codigo ?: null);
            $sucursal = $p?->sucursal ?? $po?->sucursal ?? '—';
            $ruta = $po?->ruta ?? null;

            $cartera = (float) ($po?->cartera ?? 0);
            $vencida = (float) ($po?->vencida ?? 0);

            return [
                'gestor' => $nombre,
                'codigo' => $codigo,
                'sucursal' => $sucursal,
                'ruta' => $ruta,
                'operaciones' => (int) ($p?->operaciones ?? 0),
                'colocacion' => (float) ($p?->colocacion ?? 0),
                'cartera' => $cartera,
                'mora' => $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0,
            ];
        })
            ->sortByDesc('colocacion')
            ->values()
            ->all();
    }

    // ── PORTFOLIO BUCKETS ────────────────────────────────────────────────────

    // Fuente ÚNICA de cartera/mora: deriva de BranchRadiographyCalculator::sumGlobal()
    // (mismo cálculo que alimenta cartera total, mora total, mora%, por sucursal, Excel y PDF).
    // No ejecuta una query propia — evita que buckets y totales salgan de filtros distintos.
    /**
     * $row: fila de branchCalcGlobal (general) o de branchCalcBranches (una sola sucursal,
     * ver applyBranchScope()) — mismo shape, mismos campos mora_X_Y/mora_X_Y_cnt, así que
     * el mismo cálculo sirve para ambos alcances sin reescribirlo.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Tramos de mora con cartera vencida y conteos.
     */
    private function buildPortfolioBuckets(Period $period, ?array $row = null): array
    {
        $g = $row ?? $this->branchCalcGlobal;
        if (empty($g)) {
            return [];
        }

        $defs = [
            ['key' => 'mora_0_30',     'label' => 'Mora 1-30'],
            ['key' => 'mora_31_60',    'label' => 'Mora 31-60'],
            ['key' => 'mora_61_90',    'label' => 'Mora 61-90'],
            ['key' => 'mora_91_120',   'label' => 'Mora 91-120'],
            ['key' => 'mora_120_plus', 'label' => 'Mora 120+'],
        ];

        $carteraTotal = (float) ($g['valor_cartera'] ?? 0);
        $moraTotal = 0.0;
        $cntMoraTotal = 0;
        $results = [];

        foreach ($defs as $d) {
            $balance = (float) ($g[$d['key']] ?? 0);
            $cnt = (int) ($g["{$d['key']}_cnt"] ?? 0);
            $moraTotal += $balance;
            $cntMoraTotal += $cnt;
            if ($cnt === 0) {
                continue;
            }
            $results[] = [
                'label' => $d['label'],
                'contratos' => $cnt,
                'balance' => $balance,
                'vencida' => $balance, // el contrato completo (Saldo actual) se bucketiza según días vencido
            ];
        }

        $cntAlCorriente = (int) ($g['contratos'] ?? 0) - $cntMoraTotal;
        $balAlCorriente = $carteraTotal - $moraTotal;
        if ($cntAlCorriente > 0) {
            array_unshift($results, [
                'label' => 'Al corriente',
                'contratos' => $cntAlCorriente,
                'balance' => $balAlCorriente,
                'vencida' => 0.0,
            ]);
        }

        return $results;
    }

    // ── EXPENSES DETAIL ──────────────────────────────────────────────────────

    /**
     * Detalle de gastos del periodo: total y agrupaciones por categoría, concepto,
     * sucursal, empleado y fuente, usando paid_amount o, si es cero, amount.
     *
     * @param  Period  $period  Periodo.
     * @return array Detalle de gastos.
     */
    private function buildExpensesDetail(Period $period): array
    {
        $amtExpr = 'COALESCE(NULLIF(e.paid_amount, 0), e.amount)';

        $total = (float) DB::table('fact_expenses as e')
            ->whereIn('e.period_id', $this->dataIds)
            ->selectRaw("SUM($amtExpr) as t")
            ->value('t');

        $byCategory = DB::table('fact_expenses as e')
            ->whereIn('e.period_id', $this->dataIds)
            ->selectRaw("COALESCE(e.category,'Sin categoría') as categoria, COUNT(*) as cnt, SUM($amtExpr) as total")
            ->groupBy('e.category')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['categoria' => $r->categoria, 'count' => (int) $r->cnt, 'total' => (float) $r->total])
            ->values()->all();

        $byConcept = DB::table('fact_expenses as e')
            ->whereIn('e.period_id', $this->dataIds)
            ->selectRaw("COALESCE(e.concept, e.category,'Sin concepto') as concepto, COUNT(*) as cnt, SUM($amtExpr) as total")
            ->groupBy('e.concept', 'e.category')
            ->orderByDesc('total')
            ->limit(50)
            ->get()
            ->map(fn ($r) => ['concepto' => $r->concepto, 'count' => (int) $r->cnt, 'total' => (float) $r->total])
            ->values()->all();

        $byBranch = DB::table('fact_expenses as e')
            ->leftJoin('branches as b', 'e.branch_id', '=', 'b.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->selectRaw("COALESCE(b.name,'Sin sucursal') as sucursal, COUNT(*) as cnt, SUM($amtExpr) as total")
            ->groupBy('e.branch_id', 'b.name')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['sucursal' => $r->sucursal, 'count' => (int) $r->cnt, 'total' => (float) $r->total])
            ->values()->all();

        $byEmployee = DB::table('fact_expenses as e')
            ->join('employees as emp', 'e.employee_id', '=', 'emp.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->whereNotNull('e.employee_id')
            ->selectRaw("emp.full_name as empleado, SUM($amtExpr) as total")
            ->groupBy('e.employee_id', 'emp.full_name')
            ->orderByDesc('total')
            ->limit(50)
            ->get()
            ->map(fn ($r) => ['empleado' => $r->empleado, 'total' => (float) $r->total])
            ->values()->all();

        $bySource = DB::table('fact_expenses as e')
            ->leftJoin('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->leftJoin('data_sources as ds', 'ru.data_source_id', '=', 'ds.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->selectRaw("COALESCE(ds.code,'Desconocida') as fuente, COUNT(*) as cnt, SUM($amtExpr) as total")
            ->groupBy('e.report_upload_id', 'ds.id', 'ds.code')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => ['fuente' => $r->fuente, 'count' => (int) $r->cnt, 'total' => (float) $r->total])
            ->values()->all();

        return compact('total', 'byCategory', 'byConcept', 'byBranch', 'byEmployee', 'bySource');
    }

    // ── EMPLOYEES + GESTORES ─────────────────────────────────────────────────

    /**
     * Construye las filas CANÓNICAS por colaborador/gestor del periodo: fusiona
     * variantes de escritura del mismo nombre (EmployeeNameCanonicalizer + mapa de
     * fusión) y separa homónimos con rechazo explícito; reúne por persona nómina NOI,
     * colocación, recuperación, cartera, vencida, productos y gastos, y guarda los
     * employee_id fusionados en _employee_ids. Registra conflictos de identidad y el
     * mapa de fusión para auditoría (lastIdentityConflicts/lastGestorMergeMap).
     * Es la base de applyEmployeeScope(), del Excel de colaboradores y de la API.
     *
     * @param  Period  $period  Periodo.
     * @return array{rows: array<int,array>, merged_incidents: array} Filas canónicas e incidencias de fusión.
     */
    private function buildEmployeesGestores(Period $period): array
    {
        $rawNameByNorm = []; // UPPERCASE display name per normalized lowercase key

        // Identidad → employee_id: acumula, para cada nombre normalizado, TODOS los
        // employee_id que una fuente con FK nativa (nómina/NOI, gastos) trajo este periodo.
        // Se funde con el mismo $mergeMap que fusiona 'colocacion'/'recuperacion'/etc. más
        // abajo, así que cada fila final del merge termina con su propio grupo de
        // employee_id — sin esto, applyEmployeeScope() solo podía ubicar la fila comparando
        // el nombre canónico del Employee contra el nombre de DISPLAY de la fila (frágil: en
        // un periodo puede venir de nómina —igual al canónico— y en otro de un promoter_name
        // crudo de cartera/colocación —variante que el merge ya sabe que es la misma persona
        // pero que no es substring literal del canónico—). Causa raíz real, confirmada en
        // código, de "funciona un mes, falla otro" (auditoría 2026-08-24).
        $employeeIdsByNorm = [];

        // Cierre 2026-10 — homónimos con rechazo de fusión explícito
        // (employee_match_rejections: clave NOI distinta en la misma nómina, o decisión de
        // un usuario) NUNCA se suman en una sola fila: cada persona extra recibe su propia
        // llave "nombre#id" para todo lo que trae employee_id (nómina, gastos, identidad).
        // Sin rechazos (caso actual de los datos) el mapa está vacío y nada cambia.
        $homonymKeyById = $this->homonymSplitKeys();
        $linkEmployeeId = function (?string $rawName, $id) use (&$employeeIdsByNorm, $homonymKeyById) {
            $id = (int) $id;
            if ($id <= 0) {
                return;
            }
            $norm = $this->canonicalizer->normalize($rawName ?? '');
            if ($norm === '') {
                return;
            }
            $employeeIdsByNorm[$homonymKeyById[$id] ?? $norm][] = $id;
        };

        $payroll = [];
        $mesRows = MonthlyEmployeeSummary::query()
            ->with(['employee:id,full_name,normalized_name', 'branch:id,name'])
            ->where('period_id', $period->id)
            ->get();

        $mesHasPayments = $mesRows->isNotEmpty()
            && ($mesRows->sum('total_payments') + $mesRows->sum('total_bonuses')) > 0;

        if ($mesHasPayments) {
            foreach ($mesRows as $mes) {
                $norm = $this->canonicalizer->normalize($mes->employee?->full_name ?? '');
                if (! $norm) {
                    continue;
                }
                $norm = $homonymKeyById[(int) $mes->employee_id] ?? $norm;
                $rawNameByNorm[$norm] = $mes->employee?->full_name ?? '';
                $linkEmployeeId($mes->employee?->full_name, $mes->employee_id);
                if (isset($payroll[$norm])) {
                    // Same employee in both fiscal + non-fiscal: accumulate, don't overwrite
                    $payroll[$norm]['pagos'] += (float) $mes->total_payments;
                    $payroll[$norm]['bonos'] += (float) $mes->total_bonuses;
                    $payroll[$norm]['descuentos'] += (float) $mes->total_discounts;
                    $payroll[$norm]['gastos'] += (float) $mes->total_expenses;
                    $payroll[$norm]['neto'] += (float) $mes->net_amount;
                } else {
                    $payroll[$norm] = [
                        'name' => $mes->employee?->full_name ?? 'Sin empleado',
                        'code' => null,
                        'branch_src' => $mes->branch?->name ?? null,
                        'pagos' => (float) $mes->total_payments,
                        'bonos' => (float) $mes->total_bonuses,
                        'descuentos' => (float) $mes->total_discounts,
                        'gastos' => (float) $mes->total_expenses,
                        'neto' => (float) $mes->net_amount,
                    ];
                }
            }
        } else {
            $noiRows = DB::table('fact_noi_movements as n')
                ->join('employees as e', 'n.employee_id', '=', 'e.id')
                ->leftJoin('employee_branch_assignments as eba', function ($j) use ($period) {
                    $j->on('eba.employee_id', '=', 'n.employee_id')
                        ->where('eba.period_id', '=', $period->id);
                })
                ->leftJoin('branches as b', 'eba.branch_id', '=', 'b.id')
                ->whereIn('n.period_id', $this->dataIds)
                ->whereNotNull('n.employee_id')
                ->selectRaw("
                    e.normalized_name as norm_key, e.full_name as name, b.name as branch,
                    SUM(CASE WHEN LOWER(COALESCE(n.concept_type,''))='percepcion' AND LOWER(COALESCE(n.concept,'')) NOT LIKE '%bono%' THEN n.amount
                             WHEN LOWER(COALESCE(n.concept,'')) LIKE '%comisi%' THEN n.amount
                             ELSE 0 END) as pagos,
                    SUM(CASE WHEN LOWER(COALESCE(n.concept_type,''))='percepcion' AND LOWER(COALESCE(n.concept,'')) LIKE '%bono%' THEN n.amount ELSE 0 END) as bonos,
                    SUM(CASE WHEN LOWER(COALESCE(n.concept_type,'')) IN ('deduccion','descuento') THEN n.amount ELSE 0 END) as descuentos
                ")
                ->groupBy('e.normalized_name', 'e.full_name', 'b.name')
                // Solo si hay homónimos separados se agrupa también por persona (sin ellos
                // la consulta queda idéntica a la histórica).
                ->when($homonymKeyById !== [], fn ($q) => $q->addSelect('e.id as employee_id')->groupBy('e.id'))
                ->get();

            foreach ($noiRows as $row) {
                $norm = $this->canonicalizer->normalize($row->name ?? '');
                if (! $norm) {
                    continue;
                }
                $norm = $homonymKeyById[(int) ($row->employee_id ?? 0)] ?? $norm;
                $rawNameByNorm[$norm] ??= $row->name ?? '';
                $neto = (float) $row->pagos + (float) $row->bonos - (float) $row->descuentos;
                if (isset($payroll[$norm])) {
                    $payroll[$norm]['pagos'] += (float) $row->pagos;
                    $payroll[$norm]['bonos'] += (float) $row->bonos;
                    $payroll[$norm]['descuentos'] += (float) $row->descuentos;
                    $payroll[$norm]['neto'] += $neto;
                } else {
                    $payroll[$norm] = [
                        'name' => $row->name,
                        'code' => null,
                        'branch_src' => $row->branch ?? null,
                        'pagos' => (float) $row->pagos,
                        'bonos' => (float) $row->bonos,
                        'descuentos' => (float) $row->descuentos,
                        'gastos' => 0.0,
                        'neto' => $neto,
                    ];
                }
            }
        }

        // Vincula employee_id ↔ nombre normalizado desde CUALQUIER movimiento NOI de este
        // periodo, independientemente de si $payroll se llenó desde MonthlyEmployeeSummary o
        // desde el fallback de arriba (ese fallback agrupa por nombre, no por employee_id, y
        // puede ocultar que dos employee_id distintos —duplicado histórico sin fusionar—
        // comparten el mismo nombre). Consulta aparte y barata: solo identidad, sin montos.
        DB::table('fact_noi_movements as n')
            ->join('employees as e', 'n.employee_id', '=', 'e.id')
            ->whereIn('n.period_id', $this->dataIds)
            ->select('e.id', 'e.full_name')
            ->distinct()
            ->get()
            ->each(fn ($r) => $linkEmployeeId($r->full_name, $r->id));

        $gestorPlacements = [];
        // Desglose por producto EN LA MISMA agregación que colocacion (gestor = COALESCE
        // (promoter_name, promoter_code), idéntico criterio) — así SUM(placementsByProduct)
        // reconcilia por construcción contra $gestorPlacements[norm]['colocacion'], nunca
        // dos totales calculados por caminos distintos que puedan divergir (ver
        // applyEmployeeScope(), que expone esto para "Colocación por producto" del scope).
        $placementsByProduct = [];
        DB::table('fact_placements as p')
            ->leftJoin('branches as b', 'p.branch_id', '=', 'b.id')
            ->whereIn('p.period_id', $this->dataIds)
            ->where(fn ($q) => $q->whereNotNull('p.promoter_name')->orWhereNotNull('p.promoter_code'))
            ->selectRaw("
                COALESCE(p.promoter_name, p.promoter_code,'Sin nombre') as gestor,
                COALESCE(p.promoter_code,'') as codigo,
                b.name as sucursal,
                COALESCE(NULLIF(p.product_name, ''), 'Sin producto') as producto,
                COUNT(*) as operaciones,
                SUM(p.amount) as colocacion
            ")
            ->groupBy('p.promoter_name', 'p.promoter_code', 'b.name', 'p.product_name')
            ->get()
            ->each(function ($row) use (&$gestorPlacements, &$placementsByProduct, &$rawNameByNorm) {
                $norm = $this->canonicalizer->normalize($row->gestor ?? '');
                if (! $norm) {
                    return;
                }
                $rawNameByNorm[$norm] ??= mb_strtoupper(trim($row->gestor ?? ''));
                if (! isset($gestorPlacements[$norm])) {
                    $gestorPlacements[$norm] = [
                        'gestor' => $row->gestor,
                        'codigo' => $row->codigo,
                        'sucursal' => $row->sucursal,
                        'operaciones' => (int) $row->operaciones,
                        'colocacion' => (float) $row->colocacion,
                    ];
                } else {
                    $gestorPlacements[$norm]['operaciones'] += (int) $row->operaciones;
                    $gestorPlacements[$norm]['colocacion'] += (float) $row->colocacion;
                    $gestorPlacements[$norm]['sucursal'] ??= $row->sucursal;
                }

                $placementsByProduct[$norm][$row->producto] ??= ['producto' => $row->producto, 'operaciones' => 0, 'colocacion' => 0.0];
                $placementsByProduct[$norm][$row->producto]['operaciones'] += (int) $row->operaciones;
                $placementsByProduct[$norm][$row->producto]['colocacion'] += (float) $row->colocacion;
            });

        $portfolioByNorm = [];
        $poRows = DB::table('fact_portfolios as po')
            ->leftJoin('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->where(fn ($q) => $q->whereNotNull('po.promoter_name')->orWhereNotNull('po.promoter_code'))
            ->selectRaw('
                COALESCE(po.promoter_name, po.promoter_code) as raw_name,
                b.name as sucursal, po.route_name as ruta,
                SUM(po.balance) as cartera,
                SUM(CASE WHEN po.days_past_due > 0 THEN
                    COALESCE(po.capital_due, 0) + COALESCE(po.interes_atrasado, 0) + COALESCE(po.impuesto_atrasado, 0)
                    + COALESCE(po.saldo_interes_moratorio, 0) + COALESCE(po.saldo_impuesto_interes_moratorio, 0)
                ELSE 0 END) as vencida
            ')
            ->groupBy('po.promoter_name', 'po.promoter_code', 'b.name', 'po.route_name')
            ->get();

        foreach ($poRows as $po) {
            $norm = $this->canonicalizer->normalize($po->raw_name ?? '');
            if (! $norm) {
                continue;
            }
            $rawNameByNorm[$norm] ??= mb_strtoupper(trim($po->raw_name ?? ''));
            if (! isset($portfolioByNorm[$norm])) {
                $portfolioByNorm[$norm] = ['cartera' => 0.0, 'vencida' => 0.0, 'sucursal' => null, 'ruta' => null];
            }
            $portfolioByNorm[$norm]['cartera'] += (float) $po->cartera;
            $portfolioByNorm[$norm]['vencida'] += (float) $po->vencida;
            $portfolioByNorm[$norm]['sucursal'] ??= $po->sucursal;
            $portfolioByNorm[$norm]['ruta'] ??= $po->ruta;
        }

        // Mora por bucket (5 columnas SEPARADAS, no combinadas) por promotor canónico — misma
        // fuente/regla que buildMoraByGestor() (fact_portfolios, closingDataIds, moraBucketDefs())
        // pero integrada en ESTE pipeline de fuzzy-merge para que nunca pueda divergir de
        // 'cartera'/'vencida' calculados arriba en $portfolioByNorm. SUM(buckets != al_corriente)
        // == vencida por construcción (misma partición de filas, ver applyEmployeeScope()).
        $moraBucketDefs = $this->moraBucketDefs();
        $moraBucketsByNorm = [];
        DB::table('fact_portfolios as po')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->where(fn ($q) => $q->whereNotNull('po.promoter_name')->orWhereNotNull('po.promoter_code'))
            ->selectRaw('
                COALESCE(po.promoter_name, po.promoter_code) as raw_name,
                po.days_past_due,
                COUNT(*) as contratos,
                SUM(po.balance) as balance,
                SUM(COALESCE(po.capital_due, 0)) as capital_due,
                SUM(COALESCE(po.interes_atrasado, 0)) as interes_atrasado,
                SUM(COALESCE(po.impuesto_atrasado, 0)) as impuesto_atrasado,
                SUM(COALESCE(po.saldo_interes_moratorio, 0)) as saldo_interes_moratorio,
                SUM(COALESCE(po.saldo_impuesto_interes_moratorio, 0)) as saldo_impuesto_interes_moratorio
            ')
            ->groupBy('po.promoter_name', 'po.promoter_code', 'po.days_past_due')
            ->get()
            ->each(function ($row) use (&$moraBucketsByNorm, &$rawNameByNorm, $moraBucketDefs) {
                $norm = $this->canonicalizer->normalize($row->raw_name ?? '');
                if (! $norm) {
                    return;
                }
                $rawNameByNorm[$norm] ??= mb_strtoupper(trim($row->raw_name ?? ''));

                $dpd = (int) $row->days_past_due;
                $bucketKey = null;
                foreach ($moraBucketDefs as $def) {
                    if ($dpd >= $def['min'] && $dpd <= $def['max']) {
                        $bucketKey = $def['key'];
                        break;
                    }
                }
                if (! $bucketKey) {
                    return;
                }

                $moraBucketsByNorm[$norm][$bucketKey] ??= [
                    'contratos' => 0, 'monto' => 0.0, 'capital_due' => 0.0, 'interes_atrasado' => 0.0,
                    'impuesto_atrasado' => 0.0, 'saldo_interes_moratorio' => 0.0, 'saldo_impuesto_interes_moratorio' => 0.0,
                ];
                $b = &$moraBucketsByNorm[$norm][$bucketKey];
                $b['contratos'] += (int) $row->contratos;
                if ($bucketKey === 'al_corriente') {
                    $b['monto'] += (float) $row->balance;
                } else {
                    $b['capital_due'] += (float) $row->capital_due;
                    $b['interes_atrasado'] += (float) $row->interes_atrasado;
                    $b['impuesto_atrasado'] += (float) $row->impuesto_atrasado;
                    $b['saldo_interes_moratorio'] += (float) $row->saldo_interes_moratorio;
                    $b['saldo_impuesto_interes_moratorio'] += (float) $row->saldo_impuesto_interes_moratorio;
                    $b['monto'] += (float) $row->capital_due + (float) $row->interes_atrasado + (float) $row->impuesto_atrasado
                        + (float) $row->saldo_interes_moratorio + (float) $row->saldo_impuesto_interes_moratorio;
                }
                unset($b);
            });

        // Recuperación total por promotor canónico — MISMA exclusión que recuperacion_total a
        // nivel sucursal/global (BranchRadiographyCalculator::recoveryExclusionSql()['recovery']).
        // Antes esto era un SUM(total_amount) sin exclusiones, lo que hacía imposible que un
        // desglose por componentes (que SÍ respeta las exclusiones) reconciliara jamás contra
        // este total — se corrige aquí, en la fuente, no inventando un total distinto para el
        // desglose.
        $recoveryByNorm = [];
        ['recovery' => $exclRecoveryNorm] = BranchRadiographyCalculator::recoveryExclusionSql();
        ['components' => $exclComponents] = BranchRadiographyCalculator::recoveryExclusionSql();
        // Fase 7.4 (rendimiento, 15-oct-2026) — las TRES agregaciones por promotor de
        // abajo (recuperación total, ingreso base EBITDA y componentes) tenían el MISMO
        // WHERE y el MISMO GROUP BY: eran tres barridos completos de fact_recoveries
        // (~1.1 s cada uno en datos reales). Ahora es UNA consulta con las mismas
        // expresiones SUM(...) textuales; cada bloque recorre las mismas filas en el
        // mismo orden que antes, así que los acumulados son idénticos.
        $promoterRecoveryRows = DB::table('fact_recoveries')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('promoter_name')
            ->selectRaw("
                promoter_name,
                SUM(CASE {$exclRecoveryNorm} ELSE total_amount END) as recuperacion,
                SUM(CASE {$exclComponents} ELSE capital END) as capital_recuperado,
                SUM(CASE {$exclComponents} ELSE interest END) as interes_recuperado,
                SUM(CASE {$exclComponents} ELSE tax END) as impuesto_recuperado,
                SUM(CASE {$exclComponents} ELSE charges_due END) as charges,
                SUM(CASE {$exclComponents} ELSE charges END) as cargos_adicionales,
                SUM(CASE {$exclComponents} ELSE excedente END) as excedente_recuperado,
                SUM(CASE WHEN operation = 'COMISIÓN POR APERTURA' THEN total_amount ELSE 0 END) as comision_apertura,
                SUM(CASE WHEN operation = 'ACUERDO CON CLIENTE' AND charges_due > 0
                    AND `transaction` IN ('PAGO', 'DESCUENTO') AND is_savehearts != 1
                    THEN charges_due ELSE 0 END) as cargos_inicio,
                SUM(CASE WHEN `transaction` IN ('PAGO', 'DESCUENTO') THEN COALESCE(savehearts_crece_share, 0) ELSE 0 END) as seguro_crece_reconocido
            ")
            ->groupBy('promoter_name')
            ->get();

        $promoterRecoveryRows
            ->each(function ($r) use (&$recoveryByNorm, &$rawNameByNorm) {
                $norm = $this->canonicalizer->normalize($r->promoter_name);
                if ($norm) {
                    $rawNameByNorm[$norm] ??= mb_strtoupper(trim($r->promoter_name));
                    $recoveryByNorm[$norm] = ($recoveryByNorm[$norm] ?? 0.0) + (float) $r->recuperacion;
                }
            });

        // Ingreso base EBITDA por empleado/gestor — mismos componentes y exclusiones que
        // BranchRadiographyCalculator::ingresoEbitdaBaseFor() a nivel sucursal/global, pero
        // agrupado por promoter_name. Nunca usar recuperación total ni colocación (ver
        // BranchRadiographyCalculator.php:94-113) — la utilidad por empleado debe salir de
        // aquí, no de "recuperación − colocación".
        $ingresoBaseByNorm = [];
        $promoterRecoveryRows
            ->each(function ($r) use (&$ingresoBaseByNorm, &$rawNameByNorm) {
                $norm = $this->canonicalizer->normalize($r->promoter_name);
                if (! $norm) {
                    return;
                }
                $rawNameByNorm[$norm] ??= mb_strtoupper(trim($r->promoter_name));
                // Solo las 7 columnas que esta consulta traía antes (ingresoEbitdaBaseFor() no lee otras).
                $ingresoBaseByNorm[$norm] = ($ingresoBaseByNorm[$norm] ?? 0.0)
                    + BranchRadiographyCalculator::ingresoEbitdaBaseFor([
                        'interes_recuperado' => $r->interes_recuperado,
                        'impuesto_recuperado' => $r->impuesto_recuperado,
                        'charges' => $r->charges,
                        'cargos_adicionales' => $r->cargos_adicionales,
                        'excedente_recuperado' => $r->excedente_recuperado,
                        'comision_apertura' => $r->comision_apertura,
                        'seguro_crece_reconocido' => $r->seguro_crece_reconocido,
                    ]);
            });

        // Desglose de Recuperación por componente, por promotor canónico — MISMAS pasadas que
        // BranchRadiographyCalculator::accumulateRecuperacion() (Pass 1 capital/interés/impuesto/
        // moratorios/cargos/excedente, Pass 3 comisión de apertura, Pass 5 cargos de inicio, y el
        // residual otros_recuperacion). Las pasadas 2/4/6 de accumulateRecuperacion() (fallback de
        // sucursal vía prefijo de contrato) no aplican aquí: agrupamos por promoter_name, que ya
        // viene resuelto en la fila — no hay ambigüedad de sucursal que resolver.
        $recoveryComponentsByNorm = [];
        $promoterRecoveryRows
            ->each(function ($r) use (&$recoveryComponentsByNorm, &$rawNameByNorm) {
                $norm = $this->canonicalizer->normalize($r->promoter_name);
                if (! $norm) {
                    return;
                }
                $rawNameByNorm[$norm] ??= mb_strtoupper(trim($r->promoter_name));
                $recoveryComponentsByNorm[$norm] ??= [
                    'capital_recuperado' => 0.0, 'interes_recuperado' => 0.0, 'impuesto_recuperado' => 0.0,
                    'charges' => 0.0, 'cargos_adicionales' => 0.0, 'excedente_recuperado' => 0.0,
                    'comision_apertura' => 0.0, 'cargos_inicio' => 0.0, 'seguro_crece_reconocido' => 0.0,
                ];
                $recoveryComponentsByNorm[$norm]['capital_recuperado'] += (float) $r->capital_recuperado;
                $recoveryComponentsByNorm[$norm]['interes_recuperado'] += (float) $r->interes_recuperado;
                $recoveryComponentsByNorm[$norm]['impuesto_recuperado'] += (float) $r->impuesto_recuperado;
                $recoveryComponentsByNorm[$norm]['charges'] += (float) $r->charges;
                $recoveryComponentsByNorm[$norm]['cargos_adicionales'] += (float) $r->cargos_adicionales;
                $recoveryComponentsByNorm[$norm]['excedente_recuperado'] += (float) $r->excedente_recuperado;
                $recoveryComponentsByNorm[$norm]['comision_apertura'] += (float) $r->comision_apertura;
                $recoveryComponentsByNorm[$norm]['cargos_inicio'] += (float) $r->cargos_inicio;
                $recoveryComponentsByNorm[$norm]['seguro_crece_reconocido'] += (float) $r->seguro_crece_reconocido;
            });

        // Recuperación por producto, por promotor canónico — MISMA exclusión 'recovery' que el
        // total de arriba, así SUM(recoveryByProductNorm[norm]) == recoveryByNorm[norm] siempre.
        $recoveryByProductNorm = [];
        DB::table('fact_recoveries')
            ->whereIn('period_id', $this->dataIds)
            ->whereNotNull('promoter_name')
            ->selectRaw("
                promoter_name,
                COALESCE(NULLIF(product_name,''),'Sin producto') as producto,
                SUM(CASE {$exclRecoveryNorm} ELSE total_amount END) as recuperacion
            ")
            ->groupBy('promoter_name', 'product_name')
            ->get()
            ->each(function ($r) use (&$recoveryByProductNorm, &$rawNameByNorm) {
                $norm = $this->canonicalizer->normalize($r->promoter_name);
                if (! $norm) {
                    return;
                }
                $rawNameByNorm[$norm] ??= mb_strtoupper(trim($r->promoter_name));
                $recoveryByProductNorm[$norm][$r->producto] ??= ['producto' => $r->producto, 'recuperacion' => 0.0];
                $recoveryByProductNorm[$norm][$r->producto]['recuperacion'] += (float) $r->recuperacion;
            });

        // Gasto por persona = parte del OPEX de oficina (prorrateo entre la plantilla) +
        // gasto real directo (motos, cascos, finiquito, médicos del Excel de caja) —
        // OpexProrationService, la misma fuente que Rentabilidad y el reporte por
        // colaborador (17-dic-2026). Antes: todo fact_expenses con employee_id (incluía
        // el PDF, cuyo «empleado» es la coordinadora, y su gemelo del Excel: doble).
        $expensesByNorm = [];
        $proration = $this->proration->forDataIds($this->dataIds);
        $gastoPorPersona = [];
        foreach ($proration['by_employee'] as $eid => $sh) {
            $gastoPorPersona[(int) $eid] = (float) $sh['amount'];
        }
        $directIds = DB::table('fact_expenses')->whereIn('period_id', $this->dataIds)->whereNotNull('employee_id')->distinct()->pluck('employee_id')->map(fn ($v) => (int) $v)->all();
        foreach ($this->proration->directItems($this->dataIds, $directIds) as $item) {
            $gastoPorPersona[$item['employee_id']] = ($gastoPorPersona[$item['employee_id']] ?? 0.0) + $item['amount'];
        }
        DB::table('employees as emp')
            ->whereIn('emp.id', array_keys($gastoPorPersona) ?: [0])
            ->get(['emp.id as employee_id', 'emp.full_name as full_name'])
            ->map(function ($ex) use ($gastoPorPersona) {
                $ex->gastos = $gastoPorPersona[(int) $ex->employee_id] ?? 0.0;

                return $ex;
            })
            ->each(function ($ex) use (&$expensesByNorm, &$rawNameByNorm, $linkEmployeeId, $homonymKeyById) {
                $norm = $this->canonicalizer->normalize($ex->full_name ?? '');
                if ($norm) {
                    $norm = $homonymKeyById[(int) $ex->employee_id] ?? $norm;
                    $rawNameByNorm[$norm] ??= mb_strtoupper(trim($ex->full_name ?? ''));
                    $expensesByNorm[$norm] = ($expensesByNorm[$norm] ?? 0.0) + (float) $ex->gastos;
                    $linkEmployeeId($ex->full_name, $ex->employee_id);
                }
            });

        // Semilla: el nombre normalizado de CADA Employee entra al mismo pool de fusión que
        // los nombres crudos de nómina/promotor. Necesario para que un colaborador SIN
        // ninguna otra fuente este periodo (ej. solo aparece en cartera, con una variante
        // tipográfica de su nombre) igual quede vinculado por employee_id vía el mismo
        // buildCanonicalMap() (Levenshtein≤2 + ≥3 tokens) que ya fusiona esas variantes —
        // sin esto, _employee_ids solo cubriría personas con presencia en nómina/gastos ese
        // periodo, dejando el mismo hueco de identidad que esta corrección busca cerrar.
        foreach (Employee::query()->select('id', 'full_name')->get() as $emp) {
            $linkEmployeeId($emp->full_name, $emp->id);
        }

        // ── FUZZY MERGE: unify near-duplicate names across sources ───────────
        $allUniqueKeys = array_values(array_unique(array_merge(
            array_keys($payroll),
            array_keys($gestorPlacements),
            array_keys($portfolioByNorm),
            array_keys($recoveryByNorm),
            array_keys($employeeIdsByNorm),
            array_keys($expensesByNorm),
            array_keys($ingresoBaseByNorm),
            array_keys($moraBucketsByNorm),
            array_keys($recoveryComponentsByNorm),
            array_keys($recoveryByProductNorm),
        )));

        // Las llaves de homónimos separados ("nombre#id") nunca entran a la fusión por
        // variante de escritura: son personas distintas por decisión explícita.
        $isSplitKey = fn (string $k) => str_contains($k, '#');
        // Decisiones manuales de identidad + coberturas de vacantes de ESTE periodo
        // (el usuario vacante cuenta para la persona que lo cubrió).
        $identityDecisions = IdentityMergeService::cachedDecisions();
        $identityDecisions['forced'] = app(IdentityMergeService::class)->coverageFor($period) + ($identityDecisions['forced'] ?? []);
        $mergeMap = $this->canonicalizer->buildCanonicalMap(
            array_values(array_filter($allUniqueKeys, fn ($k) => ! $isSplitKey($k))),
            array_values(array_filter(array_keys($payroll), fn ($k) => ! $isSplitKey($k))),
            $identityDecisions,
        );
        $this->lastGestorMergeMap = $mergeMap;
        $mergedIncidents = [];
        foreach (array_unique(array_map(fn ($k) => strstr($k, '#', true), array_filter($allUniqueKeys, $isSplitKey))) as $baseName) {
            $mergedIncidents[] = [
                'type' => 'homonimo_separado',
                'severity' => 'warning',
                'message' => 'Homónimos separados: "'.mb_strtoupper($baseName).'" corresponde a más de una persona (rechazo de fusión registrado). Nómina y gastos se muestran por persona; colocación, cartera y recuperación vienen solo por nombre de gestor y se quedan en la primera persona hasta conciliarlas.',
            ];
        }

        foreach ($mergeMap as $key => $canonical) {
            if ($key === $canonical) {
                continue;
            }

            $mergedIncidents[] = [
                'type' => 'nombre_fusionado',
                'severity' => 'info',
                'message' => 'Colaborador fusionado por variante de escritura: "'.mb_strtoupper($key).'" → "'.mb_strtoupper($canonical).'".',
            ];

            if (isset($payroll[$key]) && ! isset($payroll[$canonical])) {
                $payroll[$canonical] = $payroll[$key];
            }
            unset($payroll[$key]);

            if (isset($gestorPlacements[$key])) {
                if (isset($gestorPlacements[$canonical])) {
                    $gestorPlacements[$canonical]['operaciones'] += $gestorPlacements[$key]['operaciones'];
                    $gestorPlacements[$canonical]['colocacion'] += $gestorPlacements[$key]['colocacion'];
                    $gestorPlacements[$canonical]['sucursal'] ??= $gestorPlacements[$key]['sucursal'];
                } else {
                    $gestorPlacements[$canonical] = $gestorPlacements[$key];
                }
                unset($gestorPlacements[$key]);
            }

            if (isset($placementsByProduct[$key])) {
                foreach ($placementsByProduct[$key] as $producto => $data) {
                    if (isset($placementsByProduct[$canonical][$producto])) {
                        $placementsByProduct[$canonical][$producto]['operaciones'] += $data['operaciones'];
                        $placementsByProduct[$canonical][$producto]['colocacion'] += $data['colocacion'];
                    } else {
                        $placementsByProduct[$canonical][$producto] = $data;
                    }
                }
                unset($placementsByProduct[$key]);
            }

            if (isset($portfolioByNorm[$key])) {
                if (isset($portfolioByNorm[$canonical])) {
                    $portfolioByNorm[$canonical]['cartera'] += $portfolioByNorm[$key]['cartera'];
                    $portfolioByNorm[$canonical]['vencida'] += $portfolioByNorm[$key]['vencida'];
                    $portfolioByNorm[$canonical]['sucursal'] ??= $portfolioByNorm[$key]['sucursal'];
                } else {
                    $portfolioByNorm[$canonical] = $portfolioByNorm[$key];
                }
                unset($portfolioByNorm[$key]);
            }

            if (isset($recoveryByNorm[$key])) {
                $recoveryByNorm[$canonical] = ($recoveryByNorm[$canonical] ?? 0.0) + $recoveryByNorm[$key];
                unset($recoveryByNorm[$key]);
            }

            if (isset($expensesByNorm[$key])) {
                $expensesByNorm[$canonical] = ($expensesByNorm[$canonical] ?? 0.0) + $expensesByNorm[$key];
                unset($expensesByNorm[$key]);
            }

            if (isset($employeeIdsByNorm[$key])) {
                $employeeIdsByNorm[$canonical] = array_values(array_unique(array_merge(
                    $employeeIdsByNorm[$canonical] ?? [], $employeeIdsByNorm[$key]
                )));
                unset($employeeIdsByNorm[$key]);
            }

            if (isset($ingresoBaseByNorm[$key])) {
                $ingresoBaseByNorm[$canonical] = ($ingresoBaseByNorm[$canonical] ?? 0.0) + $ingresoBaseByNorm[$key];
                unset($ingresoBaseByNorm[$key]);
            }

            if (isset($moraBucketsByNorm[$key])) {
                foreach ($moraBucketsByNorm[$key] as $bucketKey => $data) {
                    if (isset($moraBucketsByNorm[$canonical][$bucketKey])) {
                        foreach ($data as $field => $val) {
                            $moraBucketsByNorm[$canonical][$bucketKey][$field] += $val;
                        }
                    } else {
                        $moraBucketsByNorm[$canonical][$bucketKey] = $data;
                    }
                }
                unset($moraBucketsByNorm[$key]);
            }

            if (isset($recoveryComponentsByNorm[$key])) {
                if (isset($recoveryComponentsByNorm[$canonical])) {
                    foreach ($recoveryComponentsByNorm[$key] as $field => $val) {
                        $recoveryComponentsByNorm[$canonical][$field] += $val;
                    }
                } else {
                    $recoveryComponentsByNorm[$canonical] = $recoveryComponentsByNorm[$key];
                }
                unset($recoveryComponentsByNorm[$key]);
            }

            if (isset($recoveryByProductNorm[$key])) {
                foreach ($recoveryByProductNorm[$key] as $producto => $data) {
                    if (isset($recoveryByProductNorm[$canonical][$producto])) {
                        $recoveryByProductNorm[$canonical][$producto]['recuperacion'] += $data['recuperacion'];
                    } else {
                        $recoveryByProductNorm[$canonical][$producto] = $data;
                    }
                }
                unset($recoveryByProductNorm[$key]);
            }

            $rawNameByNorm[$canonical] ??= $rawNameByNorm[$key] ?? mb_strtoupper($key);
            unset($rawNameByNorm[$key]);
        }

        foreach ($employeeIdsByNorm as $normKey => $ids) {
            $employeeIdsByNorm[$normKey] = array_values(array_unique($ids));
        }

        // ── Guardia de identidad (2026-08-25, item 11 del cierre) ────────────────
        // Un mismo nombre normalizado con >1 employee_id distinto puede ser: (a) el
        // mismo colaborador duplicado entre fuentes (NOI vs NOI Fiscal) — el caso normal
        // que este merge ya fusiona correctamente — o (b) DOS PERSONAS REALES distintas
        // que casualmente comparten nombre. Nunca se decide esto a ciegas: si hay
        // evidencia CONTRADICTORIA (sucursales operativas distintas y ambas con datos
        // reales en el MISMO periodo), se registra como IDENTITY_CONFLICT — logueado,
        // nunca silencioso — para que reports:audit-scopes lo reporte explícitamente.
        // No se "arregla" solo automáticamente: no hay suficiente señal en este punto
        // para decidir con certeza cuál de las dos personas es cuál.
        $this->lastIdentityConflicts = $this->detectEmployeeIdentityConflicts($employeeIdsByNorm, $period);

        $allKeys = collect(array_keys($payroll))
            ->merge(array_keys($gestorPlacements))
            ->merge(array_keys($portfolioByNorm))
            ->unique()
            ->filter(fn ($k) => $k !== '')
            ->values();

        $rows = $allKeys->map(function (string $key) use (
            $payroll, $gestorPlacements, $portfolioByNorm, $recoveryByNorm, $expensesByNorm, $ingresoBaseByNorm,
            $rawNameByNorm, $placementsByProduct, $moraBucketsByNorm, $recoveryComponentsByNorm, $recoveryByProductNorm,
            $employeeIdsByNorm,
        ) {
            $emp = $payroll[$key] ?? null;
            $ges = $gestorPlacements[$key] ?? null;
            $po = $portfolioByNorm[$key] ?? null;
            $rec = $recoveryByNorm[$key] ?? 0.0;
            $gasEmp = $expensesByNorm[$key] ?? ($emp['gastos'] ?? 0.0);
            $ingresoBase = $ingresoBaseByNorm[$key] ?? 0.0;

            $name = $emp['name'] ?? $ges['gestor'] ?? $rawNameByNorm[$key] ?? mb_strtoupper($key);
            $code = ($emp['code'] ?? null) ?: ($ges['codigo'] ?? null) ?: null;
            $branch = ($emp['branch_src'] ?? null) ?? ($ges['sucursal'] ?? null) ?? ($po['sucursal'] ?? null);
            $route = $po['ruta'] ?? null;

            $cartera = (float) ($po['cartera'] ?? 0);
            $vencida = (float) ($po['vencida'] ?? 0);

            // Residual "otros_recuperacion" — MISMA fórmula que accumulateRecuperacion(): lo que
            // no explica ningún componente nombrado. Se calcula aquí (no en la query) porque
            // depende del total ya fusionado por fuzzy-merge ($rec), no del total pre-merge.
            $rcRaw = $recoveryComponentsByNorm[$key] ?? null;
            $recoveryComponents = null;
            if ($rcRaw !== null) {
                $otros = round(
                    $rec
                    - $rcRaw['capital_recuperado'] - $rcRaw['interes_recuperado'] - $rcRaw['impuesto_recuperado']
                    - $rcRaw['charges'] - $rcRaw['cargos_adicionales'] - $rcRaw['excedente_recuperado']
                    - $rcRaw['cargos_inicio'] - $rcRaw['comision_apertura'] - $rcRaw['seguro_crece_reconocido'],
                    2
                );
                $recoveryComponents = array_map(fn ($v) => round($v, 2), $rcRaw) + ['otros_recuperacion' => $otros];
            }

            return [
                'name' => $name,
                'code' => $code,
                'branch' => $branch ?? 'Sin sucursal',
                'route' => $route,
                'pagos' => $emp['pagos'] ?? 0.0,
                'bonos' => $emp['bonos'] ?? 0.0,
                'descuentos' => $emp['descuentos'] ?? 0.0,
                'neto' => $emp['neto'] ?? 0.0,
                'gastos' => round($gasEmp, 2),
                'colocacion' => (float) ($ges['colocacion'] ?? 0),
                'operaciones' => (int) ($ges['operaciones'] ?? 0),
                'recuperacion' => round($rec, 2),
                'cartera' => $cartera,
                'vencida' => $vencida,
                'mora' => $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0.0,
                'ingreso_ebitda_base' => round($ingresoBase, 2),
                // Campos internos (no se muestran en tablas UI) — permiten a applyEmployeeScope()
                // reconstruir desgloses del colaborador reconciliados EXACTO contra los totales
                // de arriba, sin recalcular por un camino distinto (ver notas en cada bloque de
                // construcción más arriba en este mismo método).
                '_norm_key' => $key,
                '_placements_by_product' => array_values($placementsByProduct[$key] ?? []),
                '_recovery_components' => $recoveryComponents,
                '_recovery_by_product' => array_values($recoveryByProductNorm[$key] ?? []),
                '_mora_buckets' => $moraBucketsByNorm[$key] ?? [],
                // employee_id(s) fusionados en esta fila — ver $employeeIdsByNorm arriba.
                // applyEmployeeScope() la usa para ubicar esta fila SIN comparar texto.
                '_employee_ids' => array_values(array_unique($employeeIdsByNorm[$key] ?? [])),
            ];
        })->sortByDesc(fn ($r) => $r['colocacion'] + $r['pagos'])->values()->all();

        return ['rows' => $rows, 'merged_incidents' => $mergedIncidents];
    }

    /**
     * employee_id → llave propia ("nombre#id") para cada homónimo EXTRA con rechazo de
     * fusión explícito — misma regla que CanonicalEmployeeResolver. La primera persona
     * (la que contiene el id más antiguo) conserva la llave del nombre. Vacío si no hay
     * rechazos: entonces la agrupación por nombre queda exactamente como siempre.
     *
     * @return array<int, string>
     */
    private function homonymSplitKeys(): array
    {
        if (! Schema::hasTable('employee_match_rejections')
            || ! DB::table('employee_match_rejections')->exists()) {
            return [];
        }

        $rejectedIds = DB::table('employee_match_rejections')->get(['employee_id_a', 'employee_id_b'])
            ->flatMap(fn ($r) => [(int) $r->employee_id_a, (int) $r->employee_id_b])->unique()->values()->all();
        $names = Employee::query()->whereIn('id', $rejectedIds)->pluck('full_name')
            ->map(fn ($n) => $this->canonicalizer->normalize((string) $n))->filter()->unique()->all();
        if ($names === []) {
            return [];
        }

        $byName = [];
        foreach (Employee::query()->get(['id', 'full_name', 'normalized_name']) as $e) {
            $norm = $this->canonicalizer->normalize((string) $e->full_name);
            if (in_array($norm, $names, true)) {
                $byName[$norm][] = $e;
            }
        }

        $map = [];
        $resolver = app(CanonicalEmployeeResolver::class);
        foreach ($byName as $norm => $rows) {
            // Agrupar por el nombre del canonicalizador (mismo criterio que este builder).
            $groups = $resolver->canonicalize(collect($rows)->map(fn ($e) => (object) ['id' => $e->id, 'full_name' => $e->full_name, 'normalized_name' => $norm]))
                ->sortBy(fn ($g) => min($g->employee_ids))->values();
            foreach ($groups->slice(1) as $g) {
                foreach ($g->employee_ids as $id) {
                    $map[(int) $id] = $norm.'#'.min($g->employee_ids);
                }
            }
        }

        return $map;
    }

    // ── INCIDENTS ────────────────────────────────────────────────────────────

    /**
     * Incidencias del periodo: primero las persistidas en el resumen y luego las
     * detectadas en vivo (solo si su tipo no estaba ya), más las extra recibidas.
     *
     * @param  PeriodSummary  $summary  Resumen persistido (carga sus incidencias).
     * @param  Period  $period  Periodo.
     * @param  array  $extraIncidents  Incidencias calculadas durante build().
     * @return array<int,array> Incidencias.
     */
    private function buildIncidents(PeriodSummary $summary, Period $period, array $extraIncidents = []): array
    {
        if (! $summary->relationLoaded('incidents')) {
            $summary->load('incidents');
        }

        $stored = $summary->incidents->map(fn ($i) => [
            'type' => $i->type,
            'severity' => $i->severity,
            'message' => $i->message,
        ])->values()->all();

        $live = $this->detectLiveIncidents($period);

        // Combina: primero las incidencias guardadas, luego las en vivo cuyo tipo no esté ya
        $storedTypes = array_column($stored, 'type');
        foreach ($live as $inc) {
            if (! in_array($inc['type'], $storedTypes, true)) {
                $stored[] = $inc;
            }
        }

        // Append merge-by-similarity incidents (each has unique message)
        foreach ($extraIncidents as $inc) {
            $stored[] = $inc;
        }

        return $stored;
    }

    /**
     * Detecta incidencias en vivo: empleados NOI sin sucursal, gestores de colocación
     * sin empleado NOI, cartera sin producto y cartera vencida recalculada (resumen
     * desactualizado).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Incidencias detectadas.
     */
    private function detectLiveIncidents(Period $period): array
    {
        $items = [];

        // Employees in NOI without branch assignment
        $sinSucursal = DB::table('fact_noi_movements as n')
            ->join('employees as e', 'n.employee_id', '=', 'e.id')
            ->leftJoin('employee_branch_assignments as eba', function ($j) use ($period) {
                $j->on('eba.employee_id', '=', 'n.employee_id')
                    ->whereIn('eba.period_id', array_merge([$period->id], $this->dataIds));
            })
            ->whereIn('n.period_id', $this->dataIds)
            ->whereNotNull('n.employee_id')
            ->whereNull('eba.branch_id')
            ->distinct('n.employee_id')
            ->count('n.employee_id');

        if ($sinSucursal > 0) {
            $items[] = [
                'type' => 'empleados_sin_sucursal',
                'severity' => 'warning',
                'message' => "{$sinSucursal} empleado(s) del archivo NOI no tienen sucursal asignada. Asígnalos en el módulo Empleados para que aparezcan correctamente en el reporte.",
            ];
        }

        // Promotores de colocación que no coinciden con ningún empleado de la tabla employees
        $gestoresSinMatch = DB::table('fact_placements as p')
            ->whereIn('p.period_id', $this->dataIds)
            ->whereNotNull('p.normalized_promoter_name')
            ->where('p.normalized_promoter_name', '<>', '')
            ->whereNotExists(function ($q) {
                $q->from('employees as e')
                    ->whereColumn('e.normalized_name', 'p.normalized_promoter_name');
            })
            ->distinct('p.normalized_promoter_name')
            ->count('p.normalized_promoter_name');

        if ($gestoresSinMatch > 0) {
            $items[] = [
                'type' => 'gestores_sin_match_noi',
                'severity' => 'warning',
                'message' => "{$gestoresSinMatch} gestor(es) de ministraciones no coinciden con ningún empleado del archivo NOI. Revisa la normalización de nombres.",
            ];
        }

        // Portfolios with no product name
        $sinProducto = DB::table('fact_portfolios')
            ->whereIn('period_id', $this->closingDataIds)
            ->where(fn ($q) => $q->whereNull('product_name')->orWhere('product_name', ''))
            ->count();

        if ($sinProducto > 0) {
            $items[] = [
                'type' => 'cartera_sin_producto',
                'severity' => 'warning',
                'message' => "{$sinProducto} contrato(s) de cartera no tienen producto identificado.",
            ];
        }

        // Summary cartera vs bucket sum mismatch (indicates stale global_metrics)
        $bucketSum = (float) DB::table('fact_portfolios')
            ->whereIn('period_id', $this->closingDataIds)
            ->where('days_past_due', '>', 0)
            ->sum('balance');

        $globalVencida = (float) DB::table('fact_portfolios')
            ->whereIn('period_id', $this->closingDataIds)
            ->sum('past_due_balance');

        if ($bucketSum > 0 && $globalVencida === 0.0) {
            $items[] = [
                'type' => 'cartera_vencida_recalculada',
                'severity' => 'info',
                'message' => 'La cartera vencida fue calculada usando días vencidos porque la columna de saldo vencido estaba vacía.',
            ];
        }

        return $items;
    }

    // ── CHART DATA ───────────────────────────────────────────────────────────

    /**
     * Datos de gráfica por sucursal real (sin corporativo) para la métrica indicada.
     *
     * @param  Period  $period  Periodo.
     * @param  string  $metric  'recuperacion' o 'cartera'.
     * @return array<int,array{label:string,value:float,pct:float}> Puntos de la gráfica.
     */
    private function chartByBranch(Period $period, string $metric): array
    {
        // Solo sucursales reales (no rutas/oficinas); CORPORATIVO excluido de cartera/recuperación
        $realNames = array_values(array_filter(
            $this->resolveRealBranchNormalizedNames(),
            fn ($n) => $n !== 'corporativo'
        ));

        if ($metric === 'recuperacion') {
            $rows = DB::table('fact_recoveries as r')
                ->join('branches as b', 'r.branch_id', '=', 'b.id')
                ->whereIn('r.period_id', $this->dataIds)
                ->when(! empty($realNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realNames))
                ->selectRaw('b.name as label, SUM(r.total_amount) as value')
                ->groupBy('b.id', 'b.name')
                ->orderByDesc('value')
                ->limit(10)
                ->get();
        } else {
            $rows = DB::table('fact_portfolios as p')
                ->join('branches as b', 'p.branch_id', '=', 'b.id')
                ->whereIn('p.period_id', $this->closingDataIds)
                ->when(! empty($realNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realNames))
                ->selectRaw('b.name as label, SUM(p.balance) as value')
                ->groupBy('b.id', 'b.name')
                ->orderByDesc('value')
                ->limit(10)
                ->get();
        }

        $max = $rows->max('value') ?: 1;

        return $rows->map(fn ($r) => [
            'label' => $r->label,
            'value' => (float) $r->value,
            'pct' => min(100, round((float) $r->value / $max * 100, 1)),
        ])->values()->all();
    }

    /**
     * Top 10 productos por colocación (sin códigos agrupados, reestructuras ni recursos propios).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array{label:string,value:float,pct:float}> Puntos de la gráfica.
     */
    private function chartPlacementByProduct(Period $period): array
    {
        $rows = DB::table('fact_placements')
            ->whereIn('period_id', $this->dataIds)
            ->whereRaw('(product_name NOT REGEXP ? OR product_name IS NULL)', [self::PRODUCT_GROUP_PATTERN])
            ->whereRaw('(product_name NOT REGEXP ? OR product_name IS NULL)', [self::PRODUCT_RESTRUCTURE_PATTERN.'|RECURSOS PROPIOS'])
            ->selectRaw('COALESCE(NULLIF(product_name, ""), "Sin producto") as label, SUM(amount) as value')
            ->groupBy('product_name')
            ->orderByDesc('value')
            ->limit(10)
            ->get();

        $max = $rows->max('value') ?: 1;

        return $rows->map(fn ($r) => [
            'label' => $r->label,
            'value' => (float) $r->value,
            'pct' => min(100, round((float) $r->value / $max * 100, 1)),
        ])->values()->all();
    }

    /**
     * Cartera vencida por tramo de mora (porcentaje relativo al tramo mayor).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array{label:string,value:float,pct:float}> Puntos de la gráfica.
     */
    private function chartMoraByBucket(Period $period): array
    {
        $buckets = $this->buildPortfolioBuckets($period);
        $max = collect($buckets)->max('vencida') ?: 1;

        return array_map(fn ($b) => [
            'label' => $b['label'],
            'value' => $b['vencida'],
            'pct' => min(100, round($b['vencida'] / $max * 100, 1)),
        ], $buckets);
    }

    /**
     * Top 10 gestores por colocación.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array{label:string,value:float,pct:float}> Puntos de la gráfica.
     */
    private function chartTopPromoters(Period $period): array
    {
        $rows = DB::table('fact_placements')
            ->whereIn('period_id', $this->dataIds)
            ->where(fn ($q) => $q->whereNotNull('promoter_name')->orWhereNotNull('promoter_code'))
            ->selectRaw('COALESCE(promoter_name, promoter_code, "Sin nombre") as label, SUM(amount) as value')
            ->groupBy('normalized_promoter_name', 'promoter_name', 'promoter_code')
            ->orderByDesc('value')
            ->limit(10)
            ->get();

        $max = $rows->max('value') ?: 1;

        return $rows->map(fn ($r) => [
            'label' => $r->label,
            'value' => (float) $r->value,
            'pct' => min(100, round((float) $r->value / $max * 100, 1)),
        ])->values()->all();
    }

    // ── SECCIONES PARA LAS PESTAÑAS DEL EXCEL ─────────────────────────────────────────

    /**
     * Movimientos NOI agrupados por sucursal → concepto → monto total, con la sucursal
     * resuelta por asignación del periodo o por actividad del colaborador.
     * Se usa en la pestaña NÓMINAS del Excel.
     *
     * @param  Period  $period  Periodo.
     * @return array{data: array, incidents: array} Datos agrupados e incidencias de resolución.
     */
    private function buildPayrollByBranchConceptResolved(Period $period): array
    {
        $resolver = app(BranchResolverService::class);

        // ── 1. Mapa EBA: employee_id → sucursal real (con todos los dataIds, no solo el mensual) ──
        //    LEFT JOIN para encontrar también empleados con branch_id huérfano/vacío.
        //    Para cada empleado se prefiere una asignación (EBA) que resuelva a sucursal real.
        $ebaMap = [];
        DB::table('employee_branch_assignments as eba')
            ->leftJoin('branches as b', 'eba.branch_id', '=', 'b.id')
            ->whereIn('eba.period_id', $this->dataIds)
            ->select('eba.employee_id', 'b.name as branch')
            ->get()
            ->each(function ($r) use (&$ebaMap, $resolver) {
                $empId = $r->employee_id;
                if (! $r->branch) {
                    return;
                } // branch_id huérfano/vacío → se omite y se usa la búsqueda por actividad
                $real = $resolver->resolveRealBranchFromRoute($r->branch);
                $resolved = $real ?? $r->branch;
                // Se conserva si aún no hay valor, o se sustituye una sucursal no real por una real
                if (! isset($ebaMap[$empId]) || (! $resolver->isRealReportBranch($ebaMap[$empId]) && $real)) {
                    $ebaMap[$empId] = $resolved;
                }
            });

        // ── 2. Búsqueda por actividad: nombre normalizado → sucursal real desde colocación/cartera/recuperación ──
        $activityMap = $this->buildPayrollActivityLookup($resolver);

        // ── 3. Filas NOI preagregadas por (empleado, concepto) ────────────────
        $noiRows = DB::table('fact_noi_movements as n')
            ->join('employees as e', 'n.employee_id', '=', 'e.id')
            ->whereIn('n.period_id', $this->dataIds)
            ->whereNotNull('n.employee_id')
            ->selectRaw("
                n.employee_id,
                e.full_name,
                COALESCE(n.concept, n.concept_type, 'Sin concepto') as concept,
                SUM(n.amount) as total
            ")
            ->groupBy('n.employee_id', 'e.full_name', 'n.concept', 'n.concept_type')
            ->get();

        // ── 4. Mapa canónico para resolver alias ────────────────────────────
        $employeeNorms = $noiRows->pluck('full_name')->unique()
            ->map(fn ($n) => $this->canonicalizer->normalize($n))->values()->all();
        $allNorms = array_values(array_unique(array_merge($employeeNorms, array_keys($activityMap))));
        $canonicalMap = $this->canonicalizer->buildCanonicalMap($allNorms, $employeeNorms);

        // ── 5. Resuelve la sucursal de cada fila ─────────────────────────────────────────
        $data = [];
        $sinTotal = 0.0;
        $sinCount = [];

        foreach ($noiRows as $row) {
            // Priority A: EBA (manual assignment)
            $branch = $ebaMap[$row->employee_id] ?? null;

            // Priority B/C/D: activity lookup by norm, canonical, or any alias
            if (! $branch) {
                $norm = $this->canonicalizer->normalize($row->full_name ?? '');
                $canonical = $canonicalMap[$norm] ?? $norm;
                $branch = $activityMap[$norm] ?? $activityMap[$canonical] ?? null;

                if (! $branch) {
                    foreach ($canonicalMap as $alias => $can) {
                        if ($can === $canonical && isset($activityMap[$alias])) {
                            $branch = $activityMap[$alias];
                            break;
                        }
                    }
                }

                // Convierte ruta → sucursal real; se descarta si no se puede resolver
                if ($branch) {
                    $branch = $resolver->resolveRealBranchFromRoute($branch);
                }
            }

            $branchKey = $branch ?? 'Sin asignar';
            $conceptKey = $row->concept ?? 'Sin concepto';
            $amount = (float) $row->total;

            $data[$branchKey][$conceptKey] = ($data[$branchKey][$conceptKey] ?? 0.0) + $amount;

            if ($branchKey === 'Sin asignar') {
                $sinTotal += $amount;
                $sinCount[$row->employee_id] = true;
            }
        }

        ksort($data);

        // ── 6. Incidencia para empleados realmente irresolubles (solo UI) ───────────
        $incidents = [];
        $unresolved = count($sinCount);
        if ($unresolved > 0) {
            $incidents[] = [
                'type' => 'nomina_sin_sucursal',
                'severity' => 'warning',
                'message' => "Hay {$unresolved} colaborador(es) de NOI pendientes de asignar a sucursal. "
                            .'Monto sin asignar: $'.number_format($sinTotal, 2).'. '
                            .'Revísalos en el módulo Empleados / Gestores.',
            ];
        }

        return ['data' => $data, 'incidents' => $incidents];
    }

    /**
     * Mapa nombre normalizado de colaborador → sucursal real según su actividad en
     * colocación/cartera/recuperación (respaldo para ubicar nómina sin asignación).
     *
     * @param  BranchResolverService  $resolver  Resolver de sucursales.
     * @return array<string,string> Nombre normalizado => sucursal real.
     */
    private function buildPayrollActivityLookup(BranchResolverService $resolver): array
    {
        $lookup = [];

        DB::table('fact_placements as p')
            ->join('branches as b', 'p.branch_id', '=', 'b.id')
            ->whereIn('p.period_id', $this->dataIds)
            ->whereNotNull('p.promoter_name')
            ->select('p.promoter_name', 'b.name as branch')
            ->distinct()
            ->get()
            ->each(function ($row) use (&$lookup, $resolver) {
                $norm = $this->canonicalizer->normalize($row->promoter_name);
                $real = $resolver->resolveRealBranchFromRoute($row->branch);
                if ($real && ! isset($lookup[$norm])) {
                    $lookup[$norm] = $real;
                }
            });

        DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->whereNotNull('po.promoter_name')
            ->select('po.promoter_name', 'b.name as branch')
            ->distinct()
            ->get()
            ->each(function ($row) use (&$lookup, $resolver) {
                $norm = $this->canonicalizer->normalize($row->promoter_name);
                $real = $resolver->resolveRealBranchFromRoute($row->branch);
                if ($real && ! isset($lookup[$norm])) {
                    $lookup[$norm] = $real;
                }
            });

        DB::table('fact_recoveries as r')
            ->join('branches as b', 'r.branch_id', '=', 'b.id')
            ->whereIn('r.period_id', $this->dataIds)
            ->whereNotNull('r.promoter_name')
            ->select('r.promoter_name', 'b.name as branch')
            ->distinct()
            ->get()
            ->each(function ($row) use (&$lookup, $resolver) {
                $norm = $this->canonicalizer->normalize($row->promoter_name);
                $real = $resolver->resolveRealBranchFromRoute($row->branch);
                if ($real && ! isset($lookup[$norm])) {
                    $lookup[$norm] = $real;
                }
            });

        return $lookup;
    }

    /**
     * Matriz de categorías de gasto × sucursales reales.
     * Se usa en la pestaña GASTOS del Excel.
     *
     * @param  Period  $period  Periodo.
     * @return array Matriz de gastos.
     */
    private function buildExpensesMatrix(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();

        $rows = DB::table('fact_expenses as e')
            ->leftJoin('branches as b', 'e.branch_id', '=', 'b.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->selectRaw("
                COALESCE(e.category, 'Sin categoría') as category,
                COALESCE(b.name, 'Sin sucursal') as branch,
                SUM(COALESCE(NULLIF(e.paid_amount,0), e.amount)) as total
            ")
            ->groupBy('e.category', 'e.branch_id', 'b.name')
            ->get();

        $categories = [];
        $branches = [];
        $matrix = [];

        foreach ($rows as $row) {
            $branch = $row->branch;
            // Normaliza solo a sucursales reales; lo no reconocido se agrupa en 'Otras'
            $normalizedBranch = $this->normalizeText($branch);
            if (! empty($realBranchNames) && ! in_array($normalizedBranch, $realBranchNames, true)) {
                $branch = 'Otras';
            }

            $categories[$row->category] = true;
            $branches[$branch] = true;
            $matrix[$row->category][$branch] = ($matrix[$row->category][$branch] ?? 0.0) + (float) $row->total;
        }

        $categoryList = array_keys($categories);
        $branchList = array_keys($branches);
        sort($categoryList);
        sort($branchList);

        $totalsByCategory = [];
        $totalsByBranch = [];

        foreach ($categoryList as $cat) {
            $totalsByCategory[$cat] = 0.0;
            foreach ($branchList as $br) {
                $v = $matrix[$cat][$br] ?? 0.0;
                $totalsByCategory[$cat] += $v;
                $totalsByBranch[$br] = ($totalsByBranch[$br] ?? 0.0) + $v;
            }
        }

        return [
            'categories' => $categoryList,
            'branches' => $branchList,
            'matrix' => $matrix,
            'totals_by_category' => $totalsByCategory,
            'totals_by_branch' => $totalsByBranch,
            'grand_total' => array_sum($totalsByCategory),
        ];
    }

    /**
     * Préstamos entre sucursales — cruza el PDF de Lendus con el Excel complementario.
     * El PDF es la fuente principal; el Excel aporta la sucursal destino vía
     * raw_payload.branch_to_detected. Se usa en la pestaña P. INTERSUC. del Excel.
     *
     * @param  Period  $period  Periodo.
     * @return array Préstamos, totales e incidencias.
     */
    private function buildInterbranchLoans(Period $period): array
    {
        $resolver = app(BranchResolverService::class);

        // ── A: Registros intersucursales del PDF de Lendus (filas individuales) ────────────
        $pdfRows = DB::table('fact_expenses as e')
            ->leftJoin('branches as b', 'e.branch_id', '=', 'b.id')
            ->leftJoin('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->leftJoin('data_sources as ds', 'ru.data_source_id', '=', 'ds.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->where(function ($q) {
                $q->whereRaw("UPPER(COALESCE(e.category,'')) LIKE '%FONDEO%'")
                    ->orWhereRaw("UPPER(COALESCE(e.category,'')) LIKE '%INTERSUCURSAL%'")
                    ->orWhere('e.category', 'Envío de utilidad a corporativo')
                    ->orWhereRaw("UPPER(COALESCE(e.concept,'')) LIKE '%PRESTAMO INTERSUC%'")
                    ->orWhereRaw("UPPER(COALESCE(e.concept,'')) LIKE '%FONDEO%'");
            })
            ->where(function ($q) {
                $q->whereNull('ds.code')
                    ->orWhereIn('ds.code', ['gastos_lendus', 'gastos']);
            })
            ->selectRaw("
                e.id,
                COALESCE(b.name, 'Sin sucursal') as branch,
                COALESCE(e.category, '') as category,
                COALESCE(e.concept, e.category, 'Préstamo intersucursal') as concept,
                e.observations,
                e.expense_date,
                COALESCE(NULLIF(e.paid_amount, 0), e.amount) as amount
            ")
            ->orderBy('e.expense_date')
            ->orderByDesc('amount')
            ->get();

        // ── B: Excel complementario — solo filas intersucursales ────────────────
        // El Excel puede cubrir meses distintos a los del PDF.
        // Se filtra solo category='Préstamos Intersucursales' para reducir cruces falsos,
        // y se prefieren las filas con branch_to_detected al cruzar por monto.
        $excelRows = DB::table('fact_expenses as e')
            ->leftJoin('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->leftJoin('data_sources as ds', 'ru.data_source_id', '=', 'ds.id')
            ->leftJoin('branches as b', 'e.branch_id', '=', 'b.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->where('ds.code', 'gastos_lendus_excel')
            ->where('e.category', 'Préstamos Intersucursales')
            ->selectRaw("
                e.id,
                COALESCE(b.name, '') as branch,
                COALESCE(e.concept, e.category, 'Sin concepto') as concept,
                e.observations,
                e.expense_date,
                COALESCE(NULLIF(e.paid_amount, 0), e.amount) as amount,
                e.raw_payload
            ")
            ->get()
            ->map(function ($row) {
                $row->decoded_payload = is_string($row->raw_payload)
                    ? (json_decode($row->raw_payload, true) ?? [])
                    : (array) ($row->raw_payload ?? []);

                return $row;
            })
            ->all();

        // Indexa los registros intersucursales del Excel por monto redondeado.
        // Sin restricción de fecha — el PDF y el Excel pueden cubrir meses distintos.
        // Las filas con branch_to_detected se ponen al inicio para preferirlas en el cruce.
        $excelIndex = [];
        $usedExcelIds = [];
        foreach ($excelRows as $ex) {
            $key = (int) round((float) $ex->amount);
            $excelIndex[$key] ??= [];
            if (($ex->decoded_payload['branch_to_detected'] ?? null) !== null) {
                array_unshift($excelIndex[$key], $ex);
            } else {
                $excelIndex[$key][] = $ex;
            }
        }

        $detail = [];
        $unmatched = [];
        $incidents = [];

        foreach ($pdfRows as $pdfRow) {
            $pdfAmount = (float) $pdfRow->amount;
            $pdfDate = $pdfRow->expense_date
                ? Carbon::parse($pdfRow->expense_date)
                : null;
            $category = (string) ($pdfRow->category ?? '');
            // La fuente de verdad para fondeo vs excedente es la categoría del PDF, no
            // la adivinanza por texto del destino. 'Envío de utilidad a corporativo' SIEMPRE es
            // excedente — no tiene sucursal destino operativa.
            $isExcedenteCat = $category === 'Envío de utilidad a corporativo';

            // Resolve from_branch — never expose routes
            $fromBranch = $resolver->resolveRealBranchFromRoute($pdfRow->branch) ?? 'No identificada';

            // ── Cruza la fila del PDF contra los registros intersucursales del Excel ─────────
            // Cruce solo por monto ±1 peso — sin restricción de fecha porque
            // el PDF y el Excel pueden cubrir legítimamente meses distintos.
            // El índice del Excel ya viene ordenado: primero las filas con branch_to_detected.
            $matchedExcel = null;
            $amtKey = (int) round($pdfAmount);
            foreach ([$amtKey, $amtKey - 1, $amtKey + 1] as $key) {
                if (! isset($excelIndex[$key])) {
                    continue;
                }
                foreach ($excelIndex[$key] as $ex) {
                    if (in_array($ex->id, $usedExcelIds, true)) {
                        continue;
                    }
                    $matchedExcel = $ex;
                    break 2;
                }
            }

            $toBranch = $isExcedenteCat ? 'CORPORATIVO' : 'No identificada';
            $observation = $pdfRow->observations ?? '';
            $justification = '';
            $source = 'pdf';

            if ($matchedExcel) {
                $usedExcelIds[] = $matchedExcel->id;
                $payload = $matchedExcel->decoded_payload;

                if (! $isExcedenteCat) {
                    // 1. Usa branch_to_detected asignado por el importador del Excel
                    $toBranchRaw = $payload['branch_to_detected'] ?? null;
                    if ($toBranchRaw) {
                        $toBranch = $resolver->resolveRealBranchFromRoute($toBranchRaw) ?? $toBranchRaw;
                    }

                    // 2. Respaldo: detección por patrones en el texto del Excel
                    if ($toBranch === 'No identificada') {
                        $exText = implode(' ', array_filter([$matchedExcel->concept, $matchedExcel->observations]));
                        $detected = $this->detectBranchFromText($exText, $resolver);
                        if ($detected) {
                            $toBranch = $detected;
                        }
                    }
                }

                $observation = $matchedExcel->observations ?? $observation;
                $justification = $payload['justification'] ?? '';
                $source = 'pdf+excel';
            } elseif (! $isExcedenteCat) {
                // No Excel match — try PDF concept/observation text
                $pdfText = implode(' ', array_filter([$pdfRow->concept, $pdfRow->observations]));
                $detected = $this->detectBranchFromText($pdfText, $resolver);
                if ($detected) {
                    $toBranch = $detected;
                }
            }

            if (! $isExcedenteCat && $toBranch === 'No identificada') {
                $unmatched[] = [
                    'date' => $pdfDate ? $pdfDate->format('d/m/Y') : '—',
                    'from_branch' => $fromBranch,
                    'amount' => $pdfAmount,
                    'concept' => $pdfRow->concept,
                    'source' => $source,
                ];
                $incidents[] = [
                    'type' => 'prestamo_intersucursal_sin_destino',
                    'severity' => 'warning',
                    'message' => sprintf(
                        'Préstamo intersucursal sin sucursal destino identificada: %s — $%s el %s.',
                        $fromBranch,
                        number_format($pdfAmount, 2),
                        $pdfDate ? $pdfDate->format('d/m/Y') : 'fecha desconocida'
                    ),
                ];
            }

            $detail[] = [
                'date' => $pdfDate ? $pdfDate->format('d/m/Y') : '—',
                'from_branch' => $fromBranch,
                'to_branch' => $toBranch,
                'amount' => $pdfAmount,
                'concept' => $pdfRow->concept,
                'category' => $category,
                'observation' => $observation,
                'justification' => $justification,
                'source' => $source,
            ];
        }

        // Nota: las filas de Excel sin par en el PDF NO se suman a los totales — el PDF
        // (gastos_lendus) es la única fuente para activos/pasivos/excedentes; el Excel
        // solo se usa arriba para enriquecer el destino de filas del PDF. Sumar filas de
        // Excel no pareadas duplicaba/abultaba "Pasivos (recibe)" frente a "Activos (fondea)".

        // ── D: Clasifica cada fila como fondeo operativo o excedente ───────────────
        // Fuente de verdad: la categoría del registro PDF (Préstamos Intersucursales
        // vs Envío de utilidad a corporativo). El texto de destino solo enriquece el
        // detalle visual — nunca decide si una fila es fondeo o excedente.
        // Regla: fondeos operativos deben cumplir fondea_total == recibe_total (neto=$0).
        $fondeaOperMap = [];
        $recibeOperMap = [];
        $excedenteByMap = [];

        $detailFondeos = [];
        $detailExcedentes = [];

        foreach ($detail as $row) {
            $isExcedente = ($row['category'] ?? '') === 'Envío de utilidad a corporativo';
            if ($isExcedente) {
                $excedenteByMap[$row['from_branch']] = ($excedenteByMap[$row['from_branch']] ?? 0.0) + $row['amount'];
                $row['type'] = 'excedente';
                $detailExcedentes[] = $row;
            } else {
                // Caso límite: la categoría es fondeo pero el texto destino resolvió a
                // 'CORPORATIVO' (falso positivo del texto) — la fila se conserva como fondeo operativo
                // (para que los totales cuadren con la división por categoría) pero nunca se etiqueta un destino como
                // CORPORATIVO dentro de la sección operativa.
                if ($row['to_branch'] === 'CORPORATIVO') {
                    $row['to_branch'] = 'No identificada';
                }
                $fondeaOperMap[$row['from_branch']] = ($fondeaOperMap[$row['from_branch']] ?? 0.0) + $row['amount'];
                $recibeOperMap[$row['to_branch']] = ($recibeOperMap[$row['to_branch']] ?? 0.0) + $row['amount'];
                $row['type'] = 'fondeo';
                $detailFondeos[] = $row;
            }
        }

        $totalFondeoOper = array_sum($fondeaOperMap);
        $totalExcedentes = array_sum($excedenteByMap);
        $total = $totalFondeoOper + $totalExcedentes;

        $fondeaOperRows = collect($fondeaOperMap)
            ->map(fn ($v, $k) => ['branch' => $k, 'total' => $v])
            ->sortByDesc('total')->values()->all();

        $recibeOperRows = collect($recibeOperMap)
            ->map(fn ($v, $k) => ['branch' => $k, 'total' => $v])
            ->sortByDesc('total')->values()->all();

        $excedenteRows = collect($excedenteByMap)
            ->map(fn ($v, $k) => ['branch' => $k, 'total' => $v])
            ->sortByDesc('total')->values()->all();

        return [
            // Operative fondeos section (fondea = recibe, neto = $0)
            'operative_fondeos' => [
                'fondea' => $fondeaOperRows,
                'recibe' => $recibeOperRows,
                'fondea_total' => $totalFondeoOper,
                'recibe_total' => $totalFondeoOper, // = fondea (neto=0 by design)
                'detail' => $detailFondeos,
            ],
            // Excedentes / envío a CORPORATIVO section
            'excedentes' => [
                'by_branch' => $excedenteRows,
                'total' => $totalExcedentes,
                'detail' => $detailExcedentes,
            ],
            // Backward-compat aliases — SIEMPRE operativo puro (nunca mezclan excedentes).
            'total' => $totalFondeoOper,
            'fondea' => $fondeaOperRows,
            'recibe' => $recibeOperRows,
            'by_branch' => $fondeaOperRows,
            'detail' => array_merge($detailFondeos, $detailExcedentes),
            'unmatched' => $unmatched,
            'incidents' => $incidents,
        ];
    }

    /**
     * Extrae el nombre de una sucursal real de un texto libre con patrones como
     * "FONDEO A ORIZABA", "PRÉSTAMO PARA TULA", etc. (divide por "|" y prueba cada segmento).
     *
     * @param  string  $text  Texto del gasto.
     * @param  BranchResolverService  $resolver  Resolver de sucursales.
     * @return string|null Sucursal real o null.
     */
    private function detectBranchFromText(string $text, BranchResolverService $resolver): ?string
    {
        if (empty(trim($text))) {
            return null;
        }

        // Divide por "|" y prueba cada segmento por separado para que "FONDEO | A CUERNAVACA"
        // resuelva "A CUERNAVACA" correctamente.
        $segments = array_map('trim', explode('|', $text));
        foreach ($segments as $segment) {
            $result = $this->detectBranchFromSegment($segment, $resolver);
            if ($result) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Aplica los patrones de fondeo/préstamo/intersucursal/depósito a un segmento y
     * convierte el candidato a sucursal real; como respaldo prueba el segmento completo.
     *
     * @param  string  $text  Segmento de texto.
     * @param  BranchResolverService  $resolver  Resolver de sucursales.
     * @return string|null Sucursal real o null.
     */
    private function detectBranchFromSegment(string $text, BranchResolverService $resolver): ?string
    {
        if (empty(trim($text))) {
            return null;
        }

        $upper = mb_strtoupper(trim($text));

        $patterns = [
            '/FOND(?:EA|EO)\s+(?:A|PARA|DE)\s+SUC(?:URSAL)?\.?\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/FOND(?:EA|EO)\s+(?:A|PARA|DE)\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/FOND(?:EA|EO)\s+SUC(?:URSAL)?\.?\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/FOND(?:EA|EO)\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/PR[EÉ]STAMO\s+(?:A|PARA|INTER)?\s*SUC(?:URSAL)?\.?\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/PR[EÉ]STAMO\s+(?:A|PARA|INTER)?\s*([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/INTERSUCURSAL\s+(?:A|PARA)?\s*SUC(?:URSAL)?\.?\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/INTERSUCURSAL\s+(?:A|PARA)?\s*([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/(?:A|PARA)\s+SUC(?:URSAL)?\.?\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/\bSUC(?:URSAL)?\.?\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/DEP[OÓ]SITO\s+(?:A|PARA)?\s*([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
            '/APOYO\s+(?:A|PARA)\s+([A-ZÁÉÍÓÚÜÑ][A-ZÁÉÍÓÚÜÑ\s]{2,30}?)(?:\s*[-,.|]|$)/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $upper, $matches)) {
                // Toma el ÚLTIMO grupo coincidente — cubre el doble prefijo "FONDEO FONDEO IXTLAHUACA"
                $lastIdx = count($matches[1]) - 1;
                $candidate = $this->stripBranchNoise(trim($matches[1][$lastIdx]));
                if (mb_strlen($candidate) >= 3) {
                    $resolved = $resolver->resolveRealBranchFromRoute($candidate);
                    if ($resolved) {
                        return $resolved;
                    }
                }
            }
        }

        // Respaldo: quita todo el ruido del segmento y prueba la resolución directa.
        // Covers "SAN JUAN DEL RIO", "SUCURSAL CORDOBA", "A SUC TENANGO", etc.
        $stripped = $this->stripBranchNoise($upper);
        if (mb_strlen($stripped) >= 3) {
            $resolved = $resolver->resolveRealBranchFromRoute($stripped);
            if ($resolved) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * Quita repetidamente palabras de ruido al inicio (FONDEO, DEPÓSITO, A, PARA, DE, SUC, SUCURSAL).
     *
     * @param  string  $candidate  Texto candidato.
     * @return string Texto en mayúsculas sin ruido inicial.
     */
    private function stripBranchNoise(string $candidate): string
    {
        static $noiseLeading = ['FONDEO', 'FONDEA', 'DEPOSITO', 'DEPÓSITO', 'A', 'PARA', 'DE', 'SUC', 'SUCURSAL'];
        $c = mb_strtoupper(trim($candidate));
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($noiseLeading as $noise) {
                if (str_starts_with($c, $noise.' ')) {
                    $c = trim(mb_substr($c, mb_strlen($noise)));
                    $changed = true;
                    break;
                }
            }
        }

        return $c;
    }

    /**
     * Recuperación por sucursal real y por gestor; las rutas/oficinas se pliegan en su
     * sucursal padre. Se usa en la pestaña RECUP. del Excel.
     *
     * @param  Period  $period  Periodo.
     * @return array Detalle de recuperación.
     */
    private function buildRecoveryDetail(Period $period): array
    {
        $resolver = app(BranchResolverService::class);

        // Aplica la misma lógica de exclusión que BranchRadiographyCalculator::accumulateRecuperacion()
        // para que el total cuadre con el KPI global de recuperación ($18,324,971.76).
        // Las filas excluidas (savehearts + patrones CONDONACION/COBERTURA/SEGURO/UNIFICACION)
        // se exponen como columnas informativas aparte en la pestaña Ingresos.
        $rawRows = DB::table('fact_recoveries as r')
            ->join('branches as b', 'r.branch_id', '=', 'b.id')
            ->whereIn('r.period_id', $this->dataIds)
            ->selectRaw("
                b.name as branch,
                SUM(CASE
                    WHEN r.is_savehearts = 1 THEN 0
                    WHEN r.transaction = 'CONDONACION' THEN 0
                    WHEN r.is_savehearts = 0 AND (
                        UPPER(COALESCE(r.concept,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%UNIFICACION%'
                    ) THEN 0
                    ELSE r.total_amount
                END) as total,
                SUM(CASE
                    WHEN r.is_savehearts = 1 THEN 0
                    WHEN r.transaction = 'CONDONACION' THEN 0
                    WHEN r.is_savehearts = 0 AND (
                        UPPER(COALESCE(r.concept,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%UNIFICACION%'
                    ) THEN 0
                    ELSE r.capital
                END) as capital,
                SUM(CASE
                    WHEN r.is_savehearts = 1 THEN 0
                    WHEN r.transaction = 'CONDONACION' THEN 0
                    WHEN r.is_savehearts = 0 AND (
                        UPPER(COALESCE(r.concept,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%UNIFICACION%'
                    ) THEN 0
                    ELSE r.interest
                END) as interest,
                SUM(CASE
                    WHEN r.is_savehearts = 1 THEN 0
                    WHEN r.transaction = 'CONDONACION' THEN 0
                    WHEN r.is_savehearts = 0 AND (
                        UPPER(COALESCE(r.concept,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%UNIFICACION%'
                    ) THEN 0
                    ELSE r.tax
                END) as tax,
                SUM(CASE
                    WHEN r.is_savehearts = 1 THEN 0
                    WHEN r.transaction = 'CONDONACION' THEN 0
                    WHEN r.is_savehearts = 0 AND (
                        UPPER(COALESCE(r.concept,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%COBERTURA%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%SEGURO%'
                        OR UPPER(COALESCE(r.concept,'')) LIKE '%UNIFICACION%'
                        OR UPPER(COALESCE(r.operation,'')) LIKE '%UNIFICACION%'
                    ) THEN 0
                    ELSE r.charges
                END) as charges,
                SUM(CASE WHEN r.is_savehearts = 1 THEN r.total_amount ELSE 0 END) as seguros_excluidos,
                SUM(CASE WHEN r.transaction = 'CONDONACION' THEN r.total_amount ELSE 0 END) as condonacion_excluida,
                SUM(CASE WHEN r.transaction = 'CONDONACION'
                    AND UPPER(COALESCE(r.operation,'')) LIKE '%UNIFICACION%'
                    THEN r.total_amount ELSE 0 END) as unificacion_excluida,
                SUM(r.total_amount) as bruto,
                COUNT(*) as operaciones
            ")
            ->groupBy('r.branch_id', 'b.name')
            ->orderByDesc('total')
            ->get();

        $grouped = [];
        foreach ($rawRows as $r) {
            // Nunca se usa el nombre crudo de la ruta — las rutas sin mapeo se omiten en silencio
            $real = $resolver->resolveRealBranchFromRoute($r->branch);
            if (! $real) {
                continue;
            }
            if (! isset($grouped[$real])) {
                $grouped[$real] = [
                    'branch' => $real,
                    'capital' => 0.0,
                    'interest' => 0.0,
                    'tax' => 0.0,
                    'charges' => 0.0,
                    'moratorios' => 0.0,
                    'total' => 0.0,
                    'bruto' => 0.0,
                    'seguros_excluidos' => 0.0,
                    'condonacion_excluida' => 0.0,
                    'unificacion_excluida' => 0.0,
                    'operaciones' => 0,
                ];
            }
            $grouped[$real]['capital'] += (float) ($r->capital ?? 0);
            $grouped[$real]['interest'] += (float) ($r->interest ?? 0);
            $grouped[$real]['tax'] += (float) ($r->tax ?? 0);
            $grouped[$real]['charges'] += (float) ($r->charges ?? 0);
            $grouped[$real]['total'] += (float) ($r->total ?? 0);
            $grouped[$real]['bruto'] += (float) ($r->bruto ?? 0);
            $grouped[$real]['seguros_excluidos'] += (float) ($r->seguros_excluidos ?? 0);
            $grouped[$real]['condonacion_excluida'] += (float) ($r->condonacion_excluida ?? 0);
            $grouped[$real]['unificacion_excluida'] += (float) ($r->unificacion_excluida ?? 0);
            $grouped[$real]['operaciones'] += (int) ($r->operaciones ?? 0);
        }

        usort($grouped, fn ($a, $b) => $b['total'] <=> $a['total']);
        $byBranch = array_values($grouped);

        $byGestor = DB::table('fact_recoveries as r')
            ->leftJoin('branches as b', 'r.branch_id', '=', 'b.id')
            ->whereIn('r.period_id', $this->dataIds)
            ->whereNotNull('r.promoter_name')
            ->selectRaw('
                r.promoter_name as gestor,
                COALESCE(b.name,\'Sin sucursal\') as branch,
                SUM(r.total_amount) as total,
                COUNT(*) as operaciones
            ')
            ->groupBy('r.promoter_name', 'r.branch_id', 'b.name')
            ->orderByDesc('total')
            ->limit(100)
            ->get()
            ->map(fn ($r) => [
                'gestor' => $r->gestor,
                'branch' => $r->branch,
                'total' => (float) $r->total,
                'operaciones' => (int) $r->operaciones,
            ])
            ->values()->all();

        return ['by_branch' => $byBranch, 'by_gestor' => $byGestor];
    }

    /**
     * Cartera y cartera vencida desglosadas por sucursal real y producto.
     * Se usa en la pestaña VAL. CART del Excel.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas sucursal × producto.
     */
    private function buildPortfolioByBranchProduct(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();

        // vencida = SUM de las 5 columnas vencidas (misma fórmula que BranchRadiographyCalculator),
        // solo donde days_past_due > 0. NO usar balance ni past_due_balance.
        $rows = DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->when(! empty($realBranchNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNames))
            ->selectRaw("
                b.name as branch,
                COALESCE(NULLIF(po.product_name,''), 'Sin producto') as product,
                COUNT(*) as contratos,
                SUM(po.balance) as cartera,
                SUM(CASE WHEN po.days_past_due > 0 THEN
                    COALESCE(po.capital_due, 0)
                    + COALESCE(po.interes_atrasado, 0)
                    + COALESCE(po.impuesto_atrasado, 0)
                    + COALESCE(po.saldo_interes_moratorio, 0)
                    + COALESCE(po.saldo_impuesto_interes_moratorio, 0)
                ELSE 0 END) as vencida,
                SUM(CASE WHEN po.days_past_due > 0 THEN COALESCE(po.capital_due, 0) ELSE 0 END) as capital_atrasado,
                SUM(CASE WHEN po.days_past_due > 0 THEN COALESCE(po.interes_atrasado, 0) ELSE 0 END) as interes_atrasado,
                SUM(CASE WHEN po.days_past_due > 0 THEN COALESCE(po.impuesto_atrasado, 0) ELSE 0 END) as impuesto_atrasado,
                SUM(CASE WHEN po.days_past_due > 0 THEN COALESCE(po.saldo_interes_moratorio, 0) ELSE 0 END) as saldo_interes_moratorio,
                SUM(CASE WHEN po.days_past_due > 0 THEN COALESCE(po.saldo_impuesto_interes_moratorio, 0) ELSE 0 END) as saldo_impuesto_interes_moratorio
            ")
            ->groupBy('po.branch_id', 'b.name', 'po.product_name')
            ->orderBy('b.name')
            ->orderByDesc('cartera')
            ->get();

        return $rows->map(fn ($r) => [
            'branch' => $r->branch,
            'product' => $r->product,
            'contratos' => (int) $r->contratos,
            'cartera' => (float) $r->cartera,
            'vencida' => (float) $r->vencida,
            'capital_atrasado' => (float) $r->capital_atrasado,
            'interes_atrasado' => (float) $r->interes_atrasado,
            'impuesto_atrasado' => (float) $r->impuesto_atrasado,
            'saldo_interes_moratorio' => (float) $r->saldo_interes_moratorio,
            'saldo_impuesto_interes_moratorio' => (float) $r->saldo_impuesto_interes_moratorio,
            'mora' => (float) $r->cartera > 0 ? round((float) $r->vencida / (float) $r->cartera * 100, 2) : 0.0,
        ])->values()->all();
    }

    /**
     * Una fila por préstamo/contrato activo (fact_portfolios) para la hoja PRÉSTAMOS
     * ACTIVOS del Excel. Solo se usan columnas reales de fact_portfolios — no existe
     * fecha de otorgamiento/vencimiento en el esquema, así que no se incluyen. Los
     * tramos reutilizan moraBucketDefs() para ser idénticos al resto del libro.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Préstamos activos.
     */
    private function buildActiveLoans(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();
        $defs = $this->moraBucketDefs();

        $rows = DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->when(! empty($realBranchNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNames))
            ->selectRaw("
                b.name as branch,
                po.client_name,
                po.contract,
                po.product_name,
                COALESCE(NULLIF(po.promoter_name,''), NULLIF(po.promoter_code,''), 'Sin gestor') as gestor,
                po.route_name,
                po.periodicity,
                po.days_past_due,
                po.balance,
                po.capital_activo,
                po.past_due_balance,
                po.capital_due
            ")
            ->orderBy('b.name')
            ->orderByDesc('po.days_past_due')
            ->orderByDesc('po.balance')
            ->get();

        return $rows->map(function ($r) use ($defs) {
            $dpd = (int) $r->days_past_due;
            $bucket = 'Al corriente';
            foreach ($defs as $d) {
                if ($dpd >= $d['min'] && $dpd <= $d['max']) {
                    $bucket = $d['label'];
                    break;
                }
            }

            return [
                'sucursal' => $r->branch,
                'cliente' => $r->client_name,
                'contrato' => $r->contract,
                'producto' => $r->product_name,
                'gestor' => $r->gestor,
                'ruta' => $r->route_name,
                'periodicidad' => $r->periodicity,
                'dias_vencidos' => $dpd,
                'bucket_mora' => $bucket,
                'saldo_activo' => (float) $r->balance,
                'capital_activo' => (float) ($r->capital_activo ?? 0),
                'vencido' => (float) ($r->past_due_balance ?? 0),
                'capital_vencido' => (float) ($r->capital_due ?? 0),
                'estado' => $dpd === 0 ? 'Al corriente' : 'En mora',
            ];
        })->values()->all();
    }

    /**
     * Tramos de mora de la cartera desglosados por sucursal real.
     * Se usa en la pestaña MORA del Excel.
     */
    // Fuente ÚNICA: deriva de BranchRadiographyCalculator (mismas 13 sucursales,
    // mismo balance/Saldo actual, mismos buckets que cartera total y mora total).
    /**
     * Mora por sucursal desde branchCalcBranches (cartera total, vencida y % de mora);
     * omite sucursales sin cartera ni vencida.
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas por sucursal.
     */
    private function buildMoraByBranch(Period $period): array
    {
        $result = [];
        foreach ($this->branchCalcBranches as $branch) {
            // cartera_vencida = SUM(5 columnas vencidas) donde days_past_due>0 (fórmula definitiva)
            $vencida = (float) ($branch['cartera_vencida'] ?? 0);
            $cartera = (float) ($branch['valor_cartera'] ?? 0);
            if ($cartera == 0.0 && $vencida == 0.0) {
                continue;
            }
            $result[] = [
                'branch' => $branch['sucursal'],
                'cartera_total' => $cartera,
                'vencida_total' => $vencida,
                'al_corriente' => $cartera - $vencida,
                'mora_1_30' => (float) ($branch['mora_0_30'] ?? 0),
                'mora_31_60' => (float) ($branch['mora_31_60'] ?? 0),
                'mora_61_90' => (float) ($branch['mora_61_90'] ?? 0),
                'mora_91_120' => (float) ($branch['mora_91_120'] ?? 0),
                'mora_120_plus' => (float) ($branch['mora_120_plus'] ?? 0),
            ];
        }

        usort($result, fn ($a, $b) => $b['cartera_total'] <=> $a['cartera_total']);

        return $result;
    }

    /**
     * Fondeos entre sucursales (Préstamos Intersucursales): solo rastreo de flujo, NO afecta EBITDA.
     *
     * Fuente autorizada: gastos_lendus_excel (tiene destino en branch_to_detected u observations).
     * El PDF (gastos_lendus) solo se usa para construir el mapa empleado→sucursal_origen,
     * ya que el PDF registra la sucursal de cargo (branch_id) pero no el destino.
     *
     * @return array Detalle de fondeos entre sucursales.
     */
    private function buildFondeoDetalle(): array
    {
        // Alias map: texto normalizado (sin acentos) → nombre oficial de sucursal
        static $branchAliases = [
            'ATLACOMULCO' => 'ATLACOMULCO',
            'ATLIXCO' => 'ATLIXCO',
            'CORDOBA' => 'CÓRDOBA',
            'CUERNAVACA' => 'CUERNAVACA',
            'HUAMANTLA' => 'HUAMANTLA',
            'IXTLAHUACA' => 'IXTLAHUACA',
            'MIACATLAN' => 'MIACATLÁN',
            'ORIZABA' => 'ORIZABA',
            'SAN JUAN DEL RIO' => 'SAN JUAN DEL RÍO',
            'SAN JUAN RIO' => 'SAN JUAN DEL RÍO',
            'SAN JUAN' => 'SAN JUAN DEL RÍO',
            'SAN LUIS POTOSI' => 'SAN LUIS POTOSÍ',
            'SAN LUIS' => 'SAN LUIS POTOSÍ',
            'TENANGO DEL VALLE' => 'TENANGO DEL VALLE',
            'TENANGO' => 'TENANGO DEL VALLE',
            'TLAXCALA' => 'TLAXCALA',
            'TULA' => 'TULA',
        ];

        $normalize = static function (string $v): string {
            return strtr(mb_strtoupper(trim($v)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        };

        $resolveAlias = static function (string $text) use ($branchAliases, $normalize): string {
            $norm = $normalize($text);
            if (isset($branchAliases[$norm])) {
                return $branchAliases[$norm];
            }
            // Búsqueda parcial: útil para textos "FONDEO A CUERNAVACA | ..."
            foreach ($branchAliases as $keyword => $official) {
                if (str_contains($norm, $keyword)) {
                    return $official;
                }
            }

            return $text;
        };

        // Paso 1: mapa nombre de empleado → sucursal origen desde los registros del PDF.
        // Los registros del PDF traen branch_id (origen) pero no destino; observations = nombre del empleado.
        $pdfRows = DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->join('data_sources as ds', 'ru.data_source_id', '=', 'ds.id')
            ->leftJoin('branches as b', 'e.branch_id', '=', 'b.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->where('e.category', 'Préstamos Intersucursales')
            ->where('ds.code', 'gastos_lendus')
            ->whereNotNull('b.name')
            ->select('e.observations', 'b.name as branch_name')
            ->get();

        // Map normalized employee → origin branch
        $empToBranch = [];
        foreach ($pdfRows as $pdf) {
            if (! $pdf->branch_name || ! $pdf->observations) {
                continue;
            }
            $empToBranch[$normalize($pdf->observations)] = $pdf->branch_name;
        }

        // Paso 2: carga los fondeos del Excel — estos sí traen el destino.
        // Excluye EXCEDENTES (a CORPORATIVO) — se rastrean aparte en buildCorporateFunding.
        $xlRows = DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->join('data_sources as ds', 'ru.data_source_id', '=', 'ds.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->where('e.category', 'Préstamos Intersucursales')
            ->where('ds.code', 'gastos_lendus_excel')
            ->whereRaw("UPPER(COALESCE(e.concept,'')) NOT LIKE '%EXCEDENTE%'")
            ->whereRaw("IFNULL(JSON_UNQUOTE(JSON_EXTRACT(e.raw_payload,'$.branch_to_detected')),'') != 'CORPORATIVO'")
            ->select('e.id', 'e.amount', 'e.paid_amount', 'e.observations', 'e.expense_date', 'e.raw_payload')
            ->orderByDesc('e.amount')
            ->get();

        $detail = [];
        $total = 0.0;

        foreach ($xlRows as $row) {
            $monto = (float) ($row->paid_amount ?: $row->amount);
            $total += $monto;

            $rp = json_decode($row->raw_payload ?? '{}', true);
            $solicitante = trim((string) ($rp['solicitante'] ?? ''));
            $branchDet = trim((string) ($rp['branch_to_detected'] ?? ''));

            // Resolve DESTINATION
            if ($branchDet !== '' && strtoupper($branchDet) !== 'CORPORATIVO') {
                $destino = $resolveAlias($branchDet);
            } else {
                // Interpreta el texto de observaciones (p. ej. "FONDEO A CUERNAVACA | FONDEO A CUERNAVACA")
                $destino = $resolveAlias((string) ($row->observations ?? ''));
                if ($destino === $normalize((string) ($row->observations ?? ''))) {
                    $destino = '—'; // no se pudo resolver
                }
            }

            // Resuelve el ORIGEN por solicitante → mapa empleado→sucursal
            $origen = '—';
            if ($solicitante !== '') {
                $normSol = $normalize($solicitante);
                if (isset($empToBranch[$normSol])) {
                    $origen = $empToBranch[$normSol];
                } else {
                    // La coincidencia por prefijo cubre los casos en que el PDF trunca el nombre del empleado
                    foreach ($empToBranch as $empKey => $branchName) {
                        if (str_starts_with($normSol, $empKey) || str_starts_with($empKey, $normSol)) {
                            $origen = $branchName;
                            break;
                        }
                    }
                }
                if ($origen !== '—') {
                    $norm = $normalize($origen);
                    $origen = $branchAliases[$norm] ?? $origen;
                }
            }

            $detail[] = [
                'sucursal_origen' => $origen,
                'sucursal_destino' => $destino,
                'responsable' => $solicitante,
                'monto' => $monto,
                'observacion' => (string) ($row->observations ?? ''),
                'fecha' => $row->expense_date,
                'fuente' => 'gastos_lendus_excel',
            ];
        }

        return ['total' => $total, 'detalle' => $detail];
    }

    /**
     * Envíos de excedente a corporativo por sucursal real y fecha (gastos cuyo concepto contiene "excedente").
     *
     * @param  Period  $period  Periodo.
     * @return array Envíos por sucursal y fecha.
     */
    private function buildCorporateFunding(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();

        $rows = DB::table('fact_expenses as e')
            ->leftJoin('branches as b', 'e.branch_id', '=', 'b.id')
            ->whereIn('e.period_id', $this->dataIds)
            ->whereRaw("LOWER(COALESCE(e.concept,'')) LIKE '%excedente%'")
            ->whereNotNull('e.expense_date')
            ->when(! empty($realBranchNames), fn ($q) => $q->whereIn(DB::raw("LOWER(COALESCE(b.name,''))"), $realBranchNames))
            ->selectRaw('b.name as branch, e.expense_date, SUM(e.amount) as total')
            ->groupBy('b.name', 'e.expense_date')
            ->get();

        // P13 (7-dic → 3-ene) no tiene mes propio: se usa diciembre para la rejilla de días.
        $month = min(12, (int) ($period->month ?? (int) date('n')));
        $year = (int) ($period->year ?? (int) date('Y'));
        $daysInMonth = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
        $dayNames = ['DOMINGO', 'LUNES', 'MARTES', 'MIÉRCOLES', 'JUEVES', 'VIERNES', 'SÁBADO'];

        $amountByDay = [];
        $byBranch = [];
        foreach ($rows as $row) {
            $day = (int) date('j', strtotime($row->expense_date));
            $amountByDay[$day] = ($amountByDay[$day] ?? 0.0) + (float) $row->total;
            if ($row->branch) {
                $byBranch[$row->branch] = ($byBranch[$row->branch] ?? 0.0) + (float) $row->total;
            }
        }

        $byDay = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $ts = mktime(0, 0, 0, $month, $d, $year);
            $byDay[] = [
                'day' => $d,
                'weekday' => $dayNames[(int) date('w', $ts)],
                'total' => $amountByDay[$d] ?? 0.0,
            ];
        }

        $byBranchResult = [];
        foreach ($byBranch as $branch => $total) {
            $byBranchResult[] = ['branch' => $branch, 'total' => $total];
        }
        usort($byBranchResult, fn ($a, $b) => $b['total'] <=> $a['total']);

        return [
            'total' => array_sum($amountByDay),
            'by_day' => $byDay,
            'by_branch' => $byBranchResult,
        ];
    }

    /**
     * Recuperación por producto — delega en BranchRadiographyCalculator, que es dueño
     * de la única fuente de verdad de reglas de Recuperación (recoveryExclusionSql()).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Recuperación por producto.
     */
    private function buildRecoveryByProduct(Period $period): array
    {
        return $this->branchCalculator->buildRecoveryByProduct($this->dataIds);
    }

    /**
     * Colocación por sucursal real y producto usando el MISMO mapa operativo y reglas
     * que BranchRadiographyCalculator::accumulateColocacion(), para que el total
     * cuadre con el KPI (las rutas se resuelven a su sucursal).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas sucursal × producto.
     */
    private function buildPlacementByBranchProduct(Period $period): array
    {
        // Usa el mismo mapa de sucursales operativas que BranchRadiographyCalculator para que
        // las rutas (CUITLAHUAC → TEPIC, etc.) se resuelvan y el total cuadre con el KPI.
        $maps = $this->branchCalculator->buildBranchMap();
        $operativeMap = $maps['operative'];  // branch_id => real_sucursal_name

        if (empty($operativeMap)) {
            return [];
        }

        $operativeIds = array_keys($operativeMap);

        // Misma regla que BranchRadiographyCalculator::accumulateColocacion():
        // solo DESEMBOLSO y REFINANCIAMIENTO (excluye REESTRUCTURACIÓN, UNIFICACIÓN).
        $rows = DB::table('fact_placements as p')
            ->whereIn('p.period_id', $this->dataIds)
            ->whereIn('p.branch_id', $operativeIds)
            ->whereRaw("UPPER(JSON_UNQUOTE(JSON_EXTRACT(JSON_UNQUOTE(raw_payload), '$.credit_origin'))) IN ('DESEMBOLSO', 'REFINANCIAMIENTO')")
            ->selectRaw("
                p.branch_id,
                COALESCE(NULLIF(TRIM(p.product_name), ''), 'Sin producto') as product,
                COUNT(*) as creditos,
                SUM(p.amount) as monto
            ")
            ->groupBy('p.branch_id', 'p.product_name')
            ->having('monto', '>', 0)
            ->orderByDesc('monto')
            ->get();

        return $rows->map(fn ($r) => [
            'branch' => $operativeMap[(int) $r->branch_id] ?? 'Sin sucursal',
            'product' => $r->product,
            'creditos' => (int) $r->creditos,
            'monto' => (float) $r->monto,
            'apertura' => 0.0,
        ])->values()->all();
    }

    // ── ROTACIÓN DE PERSONAL ─────────────────────────────────────────────────
    //
    // Fuente ÚNICA y definitiva (cierre 2026-07-23): fact_rotacion con
    // source='derived_noi', poblado por RotacionDerivedFromNoiService (roster NOI
    // normal + fiscal). El archivo manual de rotación ya NO existe como fuente del
    // sistema — no hay fallback a source='file' en ningún caso; un periodo sin
    // derivado simplemente reporta "sin_datos" (nunca se resucita el archivo manual).
    /**
     * Rotación del periodo derivada de NOI (fact_rotacion, source = derived_noi):
     * plantilla, altas, bajas e índice global y por sucursal.
     *
     * @param  Period  $period  Periodo.
     * @return array Sección de rotación.
     */
    private function buildRotationData(Period $period): array
    {
        $rows = DB::table('fact_rotacion as fr')
            ->leftJoin('branches as b', 'fr.branch_id', '=', 'b.id')
            ->whereIn('fr.period_id', $this->dataIds)
            ->where('fr.source', 'derived_noi')
            ->select(
                'fr.period_id',
                'fr.sucursal_nombre',
                'fr.branch_id',
                'fr.mes',
                'fr.bajas',
                'fr.altas',
                'fr.promedio_personal',
                'fr.indice_rotacion',
                'fr.source',
                'b.name as branch_name',
            )
            ->orderBy('fr.period_id')
            ->orderBy('fr.sucursal_nombre')
            ->get();

        // Plantilla del periodo anterior (global y por sucursal) — mismo criterio que
        // AuditRotacionCierreCommand::sectionA()/sectionB(): resuelve el mes de cierre
        // real (para periodos automáticos, el último mes componente) y suma
        // promedio_personal de fact_rotacion (source=derived_noi) de su mes anterior.
        $allPeriods = Period::all();
        $closingPeriod = $period->isAutoGenerated() ? $period->resolveLastMonthlyComponent($allPeriods) : $period;
        $prevMonthly = $closingPeriod?->previousMonthly($allPeriods);

        $prevCount = 0.0;
        $prevPorSucursal = collect();
        if ($prevMonthly) {
            $prevGlobal = DB::table('fact_rotacion')
                ->where('period_id', $prevMonthly->id)
                ->where('source', 'derived_noi')
                ->selectRaw('SUM(promedio_personal) as plantilla')
                ->first();
            $prevCount = (float) ($prevGlobal->plantilla ?? 0);

            $prevPorSucursal = DB::table('fact_rotacion')
                ->where('period_id', $prevMonthly->id)
                ->where('source', 'derived_noi')
                ->get(['sucursal_nombre', 'promedio_personal'])
                ->keyBy(fn ($r) => $r->sucursal_nombre);
        }

        if ($rows->isEmpty()) {
            return [
                'fuente' => 'sin_datos',
                'mes' => '',
                'altas' => 0,
                'bajas' => 0,
                'promedio' => 0,
                'indice' => 0.0,
                'current_count' => 0,
                'prev_count' => round($prevCount, 2),
                'prev_mes' => $prevMonthly?->label,
                'por_sucursal' => [],
                'detalle_mensual' => [],
            ];
        }

        // Altas/Bajas: FLUJO — se suman entre todos los meses componentes (rows ya cubre
        // todo $this->dataIds, es decir todos los meses en un periodo automático).
        // Plantilla: CIERRE — solo el último mes componente (closingRows), nunca sumada.
        $closingIds = $this->closingDataIds;
        $closingRows = $rows->filter(fn ($r) => in_array((int) $r->period_id, $closingIds, true));
        if ($closingRows->isEmpty()) {
            $closingRows = $rows;
        }

        $totalBajas = (int) $rows->sum('bajas');
        $totalAltas = (int) $rows->sum('altas');
        $totalPromedio = (float) $closingRows->sum('promedio_personal');
        $mesUsado = $closingRows->pluck('mes')->filter()->unique()->first() ?? ($rows->pluck('mes')->filter()->unique()->first() ?? '');
        $indiceGlobal = $totalPromedio > 0 ? round($totalBajas / $totalPromedio * 100, 2) : 0.0;

        // Altas/bajas acumuladas por sucursal (todos los meses)
        $altasBajasPorSucursal = [];
        foreach ($rows as $r) {
            $key = $r->sucursal_nombre;
            $altasBajasPorSucursal[$key] ??= ['altas' => 0, 'bajas' => 0];
            $altasBajasPorSucursal[$key]['altas'] += (int) $r->altas;
            $altasBajasPorSucursal[$key]['bajas'] += (int) $r->bajas;
        }

        $porSucursal = [];
        foreach ($closingRows as $r) {
            $ab = $altasBajasPorSucursal[$r->sucursal_nombre] ?? ['altas' => (int) $r->altas, 'bajas' => (int) $r->bajas];
            $plantilla = (float) $r->promedio_personal;
            $plantillaAnterior = (float) ($prevPorSucursal->get($r->sucursal_nombre)->promedio_personal ?? 0);
            $porSucursal[] = [
                'sucursal' => $r->sucursal_nombre,
                'altas' => $ab['altas'],
                'bajas' => $ab['bajas'],
                'promedio_personal' => $plantilla,
                'plantilla_anterior' => $plantillaAnterior,
                'variacion_plantilla' => round($plantilla - $plantillaAnterior, 2),
                'indice_rotacion' => $plantilla > 0 ? round($ab['bajas'] / $plantilla * 100, 2) : 0.0,
                'mes' => $r->mes,
            ];
        }

        // Detalle mensual (Mes | Altas | Bajas | Plantilla | Índice) — solo relevante para
        // periodos automáticos, donde varios meses se consolidan en un solo reporte.
        $detalleMensual = [];
        if ($period->isAutoGenerated()) {
            foreach ($rows->groupBy('period_id')->sortKeys() as $group) {
                $altasMes = (int) $group->sum('altas');
                $bajasMes = (int) $group->sum('bajas');
                $plantillaMes = (float) $group->sum('promedio_personal');
                $detalleMensual[] = [
                    'mes' => $group->first()->mes,
                    'altas' => $altasMes,
                    'bajas' => $bajasMes,
                    'plantilla' => $plantillaMes,
                    'indice' => $plantillaMes > 0 ? round($bajasMes / $plantillaMes * 100, 2) : 0.0,
                ];
            }
        }

        return [
            'fuente' => 'derived_noi',
            'mes' => $mesUsado,
            'altas' => $totalAltas,
            'bajas' => $totalBajas,
            'promedio' => round($totalPromedio, 2),
            'indice' => $indiceGlobal,
            'current_count' => round($totalPromedio, 2),
            'prev_count' => round($prevCount, 2),
            'prev_mes' => $prevMonthly?->label,
            'variacion_neta' => round($totalPromedio - $prevCount, 2),
            'por_sucursal' => $porSucursal,
            'detalle_mensual' => $detalleMensual,
        ];
    }

    /**
     * Fuente ÚNICA (cierre 2026-07-23): derivado de NOI fiscal (fact_imss). El archivo
     * manual legado ya no se consulta aquí en ningún caso. Expuesto para que Excel/PDF/UI
     * muestren la fuente real sin duplicar la consulta en cada consumidor.
     *
     * @param  Period  $period  Periodo.
     * @return array Metadatos de la fuente IMSS.
     */
    private function buildImssMeta(Period $period): array
    {
        $derivedExists = DB::table('fact_imss')->whereIn('period_id', $this->dataIds)->exists();

        return ['fuente' => $derivedExists ? 'derived_noi_fiscal' : 'sin_datos'];
    }

    // ── ROTACIÓN — DETALLE PARA PESTAÑA EXCEL / AUDITORÍA ───────────────────
    //
    // Listas empleado por empleado (altas, bajas, activos, sin sucursal) para la
    // pestaña Excel ROTACIÓN y para reportes:audit-rotacion-derivada --detail.
    // Fuente ÚNICA: period_employee_rosters (roster NOI normal + fiscal), nunca
    // Lendus ni archivo manual.
    /**
     * Detalle de rotación por persona desde period_employee_rosters: activos, bajas
     * confirmadas con evidencia y ausencias pendientes de confirmar, con su sucursal,
     * fuente y estado de conciliación.
     *
     * @param  Period  $period  Periodo.
     * @return array Detalle de rotación.
     */
    private function buildRotationDetail(Period $period): array
    {
        $activeRows = DB::table('period_employee_rosters as per')
            ->leftJoin('employees as e', 'per.employee_id', '=', 'e.id')
            ->where('per.period_id', $period->id)
            ->where('per.is_active_for_period', true)
            ->orderBy('per.branch_name')
            ->orderBy('per.nombre_original')
            ->get(['per.branch_id', 'per.branch_name', 'per.nombre_original', 'per.source', 'per.movement_type', 'per.reconciliation_status', 'e.employee_code']);

        $bajaRows = DB::table('period_employee_rosters as per')
            ->leftJoin('employees as e', 'per.employee_id', '=', 'e.id')
            ->where('per.period_id', $period->id)
            ->where('per.is_active_for_period', false)
            ->where('per.movement_type', 'baja')
            // Cierre 2026-10: una fila antigua 'baja' SIN categoría (roster anterior a la
            // conciliación) no es una baja confirmada: va a pendientes, no aquí.
            ->where('per.reconciliation_status', RosterMovementStatus::BAJA_CONFIRMADA)
            ->orderBy('per.branch_name')
            ->orderBy('per.nombre_original')
            ->get(['per.branch_id', 'per.branch_name', 'per.nombre_original', 'per.source', 'per.reconciliation_note', 'e.employee_code']);

        // 18-oct-2026: movement_type='baja' ya es SOLO baja confirmada con evidencia; las
        // ausencias sin confirmar (movement_type='ausencia') se listan aparte como pendientes
        // de conciliación — nunca como baja ni dentro del índice de rotación.
        $pendingRows = DB::table('period_employee_rosters as per')
            ->leftJoin('employees as e', 'per.employee_id', '=', 'e.id')
            ->where('per.period_id', $period->id)
            ->where('per.is_active_for_period', false)
            ->where(fn ($q) => $q->where('per.movement_type', 'ausencia')
                ->orWhere(fn ($qq) => $qq->where('per.movement_type', 'baja')
                    ->where(fn ($s) => $s->whereNull('per.reconciliation_status')
                        ->orWhere('per.reconciliation_status', '!=', RosterMovementStatus::BAJA_CONFIRMADA))))
            ->orderBy('per.branch_name')
            ->orderBy('per.nombre_original')
            ->get(['per.branch_name', 'per.nombre_original', 'per.reconciliation_status', 'per.reconciliation_note', 'e.employee_code']);

        $sourceLabel = fn (string $s) => match ($s) {
            'ambos' => 'NOI Nómina + NOI Nómina Fiscal',
            'noi_nomina_fiscal' => 'NOI Nómina Fiscal',
            default => 'NOI Nómina',
        };

        $altas = $activeRows->where('movement_type', 'alta')->map(fn ($r) => [
            'sucursal' => $r->branch_name ?: 'SIN SUCURSAL',
            'clave' => $r->employee_code ?: '—',
            'nombre' => $r->nombre_original,
            'motivo' => 'Aparece en el periodo actual y no en el periodo anterior',
        ])->values()->all();

        $bajas = $bajaRows->map(fn ($r) => [
            'sucursal' => $r->branch_name ?: 'SIN SUCURSAL',
            'clave' => $r->employee_code ?: '—',
            'nombre' => $r->nombre_original,
            'motivo' => $r->reconciliation_note ?: 'Aparecía en el periodo anterior y no aparece en el periodo actual',
        ])->values()->all();

        $bajasPendientes = $pendingRows->map(fn ($r) => [
            'sucursal' => $r->branch_name ?: 'SIN SUCURSAL',
            'clave' => $r->employee_code ?: '—',
            'nombre' => $r->nombre_original,
            'estatus' => RosterMovementStatus::label(RosterMovementStatus::resolve($r->reconciliation_status, 'ausencia', false)),
            'motivo' => $r->reconciliation_note ?: 'Ausente de la nómina del periodo, sin baja confirmada',
        ])->values()->all();

        $activos = $activeRows->map(fn ($r) => [
            'sucursal' => $r->branch_name ?: 'SIN SUCURSAL',
            'clave' => $r->employee_code ?: '—',
            'nombre' => $r->nombre_original,
            'fuente' => $sourceLabel($r->source),
            'movement_type' => $r->movement_type,
            'estatus' => $r->reconciliation_status,
        ])->values()->all();

        $sinSucursal = $activeRows->whereNull('branch_id')->map(fn ($r) => [
            'clave' => $r->employee_code ?: '—',
            'nombre' => $r->nombre_original,
            'fuente' => $sourceLabel($r->source),
            'motivo' => 'Sin sucursal resuelta en employee_branch_assignments (ni periodo actual ni histórico)',
        ])->values()->all();

        // Lista del periodo anterior reconstruida a partir del roster actual: los que
        // siguen activos (movement_type='activo') más los que causaron baja. Evita una
        // consulta aparte — el periodo anterior ya no tiene por qué seguir en BD igual.
        $notInPrev = ['retorno_tras_ausencia', 'registro_duplicado', 'plantilla_inicial'];
        $mesAnteriorLista = array_values(array_filter($activos, fn ($r) => $r['movement_type'] === 'activo' && ! in_array($r['estatus'] ?? null, $notInPrev, true)));
        foreach (array_merge($bajas, $bajasPendientes) as $b) {
            $mesAnteriorLista[] = [
                'sucursal' => $b['sucursal'],
                'clave' => $b['clave'],
                'nombre' => $b['nombre'],
                'fuente' => '—',
            ];
        }
        usort($mesAnteriorLista, fn ($a, $b) => strcmp($a['nombre'], $b['nombre']));

        $prevPeriod = $period->previousMonthly(Period::all());

        return [
            'altas' => $altas,
            'bajas' => $bajas,
            'bajas_pendientes' => $bajasPendientes,
            'activos' => $activos,
            'sin_sucursal' => $sinSucursal,
            'mes_actual' => strtoupper($period->label),
            'mes_anterior' => $prevPeriod ? strtoupper($prevPeriod->label) : null,
            'empleados_mes_actual' => $activos,
            'empleados_mes_anterior' => $mesAnteriorLista,
        ];
    }

    /**
     * Estatus OPERATIVO de un colaborador — auditoría 07-sep-2026 (frente 5),
     * alcance acotado explícitamente por decisión del usuario: SOLO alimenta el
     * badge de Histórico y la columna "ESTADO ACTIVO/BAJA" del Excel de
     * colaboradores (buildEmployeesHistoricoExport()). NUNCA toca:
     *   - Rotación oficial (buildRotationData()/buildRotationDetail() arriba,
     *     'altas'/'bajas'/'activos'/'plantilla') — sigue siendo 100% derivada de
     *     period_employee_rosters (presencia en NOI), sin cambios.
     *   - IMSS patronal (ImssFromNoiFiscalService, $3,500 × colaborador activo en
     *     el roster NOI) — tampoco se toca.
     *
     * Regla de negocio corregida (la que SÍ aplica aquí): un colaborador está
     * OPERATIVAMENTE ACTIVO si generó ingreso real (recuperación o colocación) O
     * tuvo gasto operativo automático atribuible > 0 este periodo — nunca solo
     * por aparecer en nómina (NOI puede traer un pago/finiquito atrasado que no
     * refleja actividad real del periodo — ver PersonIdentityResolverService::
     * evaluateNoiCandidateEvidence(), que documenta el mismo riesgo para otro
     * propósito). La cartera/mora del colaborador NUNCA se toca ni se pone en
     * cero por este estatus — sigue mostrándose íntegra en el resto del snapshot.
     *
     * Transición (activo→inactivo = UNA baja operativa; inactivo→inactivo = NO
     * es una baja nueva) se resuelve comparando SOLO contra el periodo mensual
     * anterior, calculado bajo demanda (nunca persistido) con una instancia
     * NUEVA del builder — nunca $this, para no pisar $this->dataIds del periodo
     * que se está construyendo (ver advertencia de estado en
     * findEmployeeGestorRowByEmployeeId()).
     *
     * @param  Period  $period  Periodo.
     * @param  int  $employeeId  Colaborador.
     * @param  array  $row  Fila canónica del colaborador.
     * @param  array  $expenseDetail  Detalle de OPEX.
     * @return array Estatus operativo (activo/baja) y motivo.
     */
    private function buildOperationalStatus(Period $period, int $employeeId, array $row, array $expenseDetail): array
    {
        $hasIncome = round((float) ($row['recuperacion'] ?? 0), 2) > 0 || round((float) ($row['colocacion'] ?? 0), 2) > 0;
        $hasExpense = round((float) ($expenseDetail['automatic_total'] ?? 0), 2) > 0;
        $isActiveNow = $hasIncome || $hasExpense;

        $prevPeriod = $period->previousMonthly(Period::all());
        $wasActivePrev = null;

        if ($prevPeriod) {
            $prevBuilder = app(self::class);
            $prevRow = $prevBuilder->findEmployeeGestorRowByEmployeeId($prevPeriod, $employeeId);
            if ($prevRow) {
                $prevExpenseIds = ! empty($prevRow['_employee_ids']) ? $prevRow['_employee_ids'] : [$employeeId];
                // Estatus operativo del periodo ANTERIOR — nunca lleva ajuste manual
                // (ese es efímero de ESTA request/reporte, no aplica a un periodo distinto).
                $prevExpenseDetail = $prevBuilder->buildEmployeeExpenseDetail($prevExpenseIds, $employeeId);
                $wasActivePrev = round((float) ($prevRow['recuperacion'] ?? 0), 2) > 0
                    || round((float) ($prevRow['colocacion'] ?? 0), 2) > 0
                    || round((float) ($prevExpenseDetail['automatic_total'] ?? 0), 2) > 0;
            } else {
                $wasActivePrev = false;
            }
        }

        $transition = 'sin_periodo_anterior';
        if ($wasActivePrev !== null) {
            $transition = match (true) {
                $isActiveNow && $wasActivePrev => 'activo_continua',
                $isActiveNow && ! $wasActivePrev => 'alta_operativa',
                ! $isActiveNow && $wasActivePrev => 'baja_operativa',
                default => 'inactivo_continua',
            };
        }

        return [
            'is_active' => $isActiveNow,
            'has_income' => $hasIncome,
            'has_operational_expense' => $hasExpense,
            'was_active_previous_period' => $wasActivePrev,
            'transition' => $transition,
            'note' => 'Estatus operativo (ingreso real o gasto atribuible este periodo) — independiente del estatus de nómina NOI (Rotación/IMSS arriba), que no cambia.',
        ];
    }

    // ── IMSS — DETALLE PARA PESTAÑA EXCEL / AUDITORÍA ───────────────────────
    //
    // Expone el desglose completo del cálculo derivado (roster NOI fiscal × $3,500):
    // resumen por sucursal, lista de colaboradores incluidos/excluidos y totales
    // globales. Usado por la hoja Excel "IMSS" (RadiographyWorkbookBuilder) y
    // disponible para UI/PDF si se requiere mostrar el detalle completo.
    /**
     * Detalle de IMSS derivado: colaboradores activos que aparecen en la nómina fiscal,
     * por sucursal, multiplicados por la cuota mensual fija
     * (ImssFromNoiFiscalService::MONTHLY_FEE).
     *
     * @param  Period  $period  Periodo.
     * @return array Detalle de IMSS por sucursal y colaborador.
     */
    private function buildImssDetail(Period $period): array
    {
        $fee = ImssFromNoiFiscalService::MONTHLY_FEE;

        $rows = DB::table('period_employee_rosters as per')
            ->leftJoin('employees as e', 'per.employee_id', '=', 'e.id')
            ->where('per.period_id', $period->id)
            ->where('per.is_active_for_period', true)
            ->where('per.appears_in_nomina_fiscal', true)
            ->orderBy('per.branch_name')
            ->orderBy('per.nombre_original')
            ->get(['per.branch_id', 'per.branch_name', 'per.is_branch_operativa', 'per.nombre_original', 'e.employee_code']);

        $porSucursal = [];
        $colaboradores = [];
        $totalIncluidos = 0;
        $totalExcluidos = 0;
        $montoIncluido = 0.0;
        $montoExcluido = 0.0;

        foreach ($rows as $r) {
            $branchName = $r->branch_name ?: 'SIN SUCURSAL';
            $incluido = (bool) $r->branch_id && (bool) $r->is_branch_operativa;
            $motivo = $incluido
                ? 'Sucursal operativa — incluida en el reporte'
                : (! $r->branch_id
                    ? 'Empleado sin sucursal resuelta (ver period_employee_rosters)'
                    : 'No operativa (Corporativo/Tulancingo/otra unidad fuera de las 13 sucursales oficiales)');
            $importe = $incluido ? $fee : 0.0;

            $key = (int) ($r->branch_id ?? 0);
            $porSucursal[$key] ??= [
                'sucursal' => $branchName,
                'colaboradores' => 0,
                'cuota' => $fee,
                'imss' => 0.0,
                'incluido' => $incluido,
                'motivo' => $motivo,
            ];
            $porSucursal[$key]['colaboradores']++;
            $porSucursal[$key]['imss'] += $importe;

            $colaboradores[] = [
                'sucursal' => $branchName,
                'clave' => $r->employee_code ?: '—',
                'nombre' => $r->nombre_original,
                'fuente' => 'NOI Nómina Fiscal',
                'incluido' => $incluido,
                'motivo' => $motivo,
                'importe' => $importe,
            ];

            if ($incluido) {
                $totalIncluidos++;
                $montoIncluido += $importe;
            } else {
                $totalExcluidos++;
                $montoExcluido += $fee;
            }
        }

        return [
            'fuente' => 'derived_noi_fiscal',
            'cuota_por_colaborador' => $fee,
            'por_sucursal' => array_values($porSucursal),
            'colaboradores' => $colaboradores,
            'resumen' => [
                'total_incluidos' => $totalIncluidos,
                'monto_incluido' => $montoIncluido,
                'total_excluidos' => $totalExcluidos,
                'monto_excluido' => $montoExcluido,
                'total_detectados_fiscal' => $totalIncluidos + $totalExcluidos,
            ],
        ];
    }

    // ── HELPERS ──────────────────────────────────────────────────────────────

    /**
     * Nombres normalizados de las sucursales operativas financieras
     * (BranchResolverService::operativeFinancialBranches()). Se cachea en una variable
     * estática, compartida por todas las instancias del proceso.
     *
     * @return array<int,string> Nombres en minúsculas sin acentos.
     */
    private function resolveRealBranchNormalizedNames(): array
    {
        // Sin caché estática: la lista oficial se configura en el módulo Sucursales
        // (BranchLifecycleService ya la memoriza).
        $names = null;
        if ($names === null) {
            try {
                $resolver = app(BranchResolverService::class);
                // Solo las 13 sucursales financieras operativas — excluye AGUASCALIENTES,
                // CHIHUAHUA, DURANGO y CORPORATIVO de cartera/mora/colocación/recuperación.
                $names = array_map(
                    fn ($n) => $this->normalizeText($n),
                    $resolver->operativeFinancialBranches()
                );
                $names = array_values(array_unique($names));
            } catch (\Throwable $e) {
                $names = [];
            }
        }

        return $names;
    }

    /**
     * Minúsculas y sin acentos/ñ.
     *
     * @param  string  $value  Texto original.
     * @return string Texto normalizado.
     */
    private function normalizeText(string $value): string
    {
        $value = trim(mb_strtolower($value));

        return str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'],
            ['a', 'e', 'i', 'o', 'u', 'u', 'n'],
            $value,
        );
    }

    /**
     * Busca una sucursal por id con caché en memoria de la instancia.
     *
     * @param  int|null  $id  Id de la sucursal.
     * @return Branch|null Sucursal o null.
     */
    private function resolveBranch(?int $id): ?Branch
    {
        if (! $id) {
            return null;
        }
        if (! array_key_exists($id, $this->branchCache)) {
            $this->branchCache[$id] = Branch::query()->find($id);
        }

        return $this->branchCache[$id];
    }

    // ── MORA DETALLADA ───────────────────────────────────────────────────────

    /**
     * Definición única de tramos de mora: al corriente, 1-30, 31-60, 61-90, 91-120 y 120+ días.
     *
     * @return array<int,array{key:string,label:string,min:int,max:int}> Tramos.
     */
    private function moraBucketDefs(): array
    {
        return [
            ['key' => 'al_corriente', 'label' => 'Al corriente',  'min' => 0,   'max' => 0],
            ['key' => 'mora_1_30',    'label' => 'Mora 1-30',     'min' => 1,   'max' => 30],
            ['key' => 'mora_31_60',   'label' => 'Mora 31-60',    'min' => 31,  'max' => 60],
            ['key' => 'mora_61_90',   'label' => 'Mora 61-90',    'min' => 61,  'max' => 90],
            ['key' => 'mora_91_120',  'label' => 'Mora 91-120',   'min' => 91,  'max' => 120],
            ['key' => 'mora_120_plus', 'label' => 'Mora 120+',     'min' => 121, 'max' => 99999],
        ];
    }

    /**
     * Cartera y vencida por producto y tramo de mora (foto de cierre, solo sucursales operativas).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas por producto.
     */
    private function buildMoraByProduct(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();
        $defs = $this->moraBucketDefs();

        $rows = DB::table('fact_portfolios as po')
            ->leftJoin('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->whereNotNull('po.product_name')
            ->when(! empty($realBranchNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNames))
            ->selectRaw('
                po.product_name as product,
                po.days_past_due,
                COUNT(*) as contratos,
                SUM(po.balance) as balance,
                SUM(CASE WHEN po.days_past_due > 0 THEN
                    COALESCE(po.capital_due, 0) + COALESCE(po.interes_atrasado, 0) + COALESCE(po.impuesto_atrasado, 0)
                    + COALESCE(po.saldo_interes_moratorio, 0) + COALESCE(po.saldo_impuesto_interes_moratorio, 0)
                ELSE 0 END) as vencida_5col
            ')
            ->groupBy('po.product_name', 'po.days_past_due')
            ->get();

        $byProduct = [];
        foreach ($rows as $row) {
            $product = $row->product;
            $dpd = (int) $row->days_past_due;
            $bal = (float) $row->balance;
            $vencida5 = (float) $row->vencida_5col;
            $cnt = (int) $row->contratos;

            foreach ($defs as $def) {
                if ($dpd >= $def['min'] && $dpd <= $def['max']) {
                    $amount = $def['key'] === 'al_corriente' ? $bal : $vencida5;
                    $byProduct[$product]['contratos'] = ($byProduct[$product]['contratos'] ?? 0) + $cnt;
                    $byProduct[$product][$def['key']] = ($byProduct[$product][$def['key']] ?? 0.0) + $amount;
                    $byProduct[$product]['balance_total'] = ($byProduct[$product]['balance_total'] ?? 0.0) + $bal;
                    break;
                }
            }
        }

        $result = [];
        foreach ($byProduct as $product => $data) {
            $vencida = array_sum(array_filter($data, fn ($v, $k) => ! in_array($k, ['al_corriente', 'contratos', 'balance_total'], true), ARRAY_FILTER_USE_BOTH));
            $cartera = (float) ($data['balance_total'] ?? 0);
            $row = [
                'product' => $product,
                'contratos' => (int) ($data['contratos'] ?? 0),
                'cartera' => $cartera,
                'vencida' => $vencida,
                'mora_pct' => $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0,
            ];
            foreach ($defs as $def) {
                $row[$def['key']] = $data[$def['key']] ?? 0.0;
            }
            $result[] = $row;
        }

        usort($result, fn ($a, $b) => $b['cartera'] <=> $a['cartera']);

        return $result;
    }

    /**
     * Cartera y vencida por gestor y tramo de mora (foto de cierre, solo sucursales operativas).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas por gestor.
     */
    private function buildMoraByGestor(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();
        $defs = $this->moraBucketDefs();

        $rows = DB::table('fact_portfolios as po')
            ->leftJoin('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->where(fn ($q) => $q->whereNotNull('po.promoter_name')->orWhereNotNull('po.promoter_code'))
            ->when(! empty($realBranchNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNames))
            ->selectRaw('
                COALESCE(po.promoter_name, po.promoter_code, \'Sin nombre\') as gestor,
                b.name as sucursal,
                po.days_past_due,
                COUNT(*) as contratos,
                SUM(po.balance) as balance,
                SUM(CASE WHEN po.days_past_due > 0 THEN
                    COALESCE(po.capital_due, 0) + COALESCE(po.interes_atrasado, 0) + COALESCE(po.impuesto_atrasado, 0)
                    + COALESCE(po.saldo_interes_moratorio, 0) + COALESCE(po.saldo_impuesto_interes_moratorio, 0)
                ELSE 0 END) as vencida_5col
            ')
            ->groupBy('po.promoter_name', 'po.promoter_code', 'b.name', 'po.days_past_due')
            ->get();

        $byGestor = [];
        foreach ($rows as $row) {
            $key = $row->gestor.'|||'.($row->sucursal ?? '');
            $dpd = (int) $row->days_past_due;
            $bal = (float) $row->balance;
            $vencida5 = (float) $row->vencida_5col;
            $cnt = (int) $row->contratos;

            if (! isset($byGestor[$key])) {
                $byGestor[$key] = ['gestor' => $row->gestor, 'sucursal' => $row->sucursal, 'contratos' => 0, 'balance_total' => 0.0];
            }

            foreach ($defs as $def) {
                if ($dpd >= $def['min'] && $dpd <= $def['max']) {
                    $amount = $def['key'] === 'al_corriente' ? $bal : $vencida5;
                    $byGestor[$key][$def['key']] = ($byGestor[$key][$def['key']] ?? 0.0) + $amount;
                    $byGestor[$key]['contratos'] += $cnt;
                    $byGestor[$key]['balance_total'] += $bal;
                    break;
                }
            }
        }

        $result = [];
        foreach ($byGestor as $data) {
            $vencida = array_sum(array_filter($data, fn ($v, $k) => ! in_array($k, ['al_corriente', 'contratos', 'balance_total', 'gestor', 'sucursal'], true), ARRAY_FILTER_USE_BOTH));
            $cartera = (float) ($data['balance_total'] ?? 0);
            $row = [
                'gestor' => $data['gestor'],
                'sucursal' => $data['sucursal'],
                'contratos' => (int) ($data['contratos'] ?? 0),
                'cartera' => $cartera,
                'vencida' => $vencida,
                'mora_pct' => $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0,
            ];
            foreach ($defs as $def) {
                $row[$def['key']] = $data[$def['key']] ?? 0.0;
            }
            $result[] = $row;
        }

        usort($result, fn ($a, $b) => strcmp($a['sucursal'] ?? '', $b['sucursal'] ?? '') ?: $b['cartera'] <=> $a['cartera']);

        return $result;
    }

    /**
     * Cartera y vencida por sucursal × producto y tramo de mora (foto de cierre).
     *
     * @param  Period  $period  Periodo.
     * @return array<int,array> Filas sucursal × producto.
     */
    private function buildMoraByBranchProduct(Period $period): array
    {
        $realBranchNames = $this->resolveRealBranchNormalizedNames();
        $defs = $this->moraBucketDefs();

        $rows = DB::table('fact_portfolios as po')
            ->join('branches as b', 'po.branch_id', '=', 'b.id')
            ->whereIn('po.period_id', $this->closingDataIds)
            ->whereNotNull('po.product_name')
            ->when(! empty($realBranchNames), fn ($q) => $q->whereIn(DB::raw('LOWER(b.name)'), $realBranchNames))
            ->selectRaw('
                b.name as branch,
                po.product_name as product,
                po.days_past_due,
                COUNT(*) as contratos,
                SUM(po.balance) as balance,
                SUM(COALESCE(po.past_due_balance, 0)) as past_due_balance
            ')
            ->groupBy('b.id', 'b.name', 'po.product_name', 'po.days_past_due')
            ->get();

        $byBranchProduct = [];
        foreach ($rows as $row) {
            $key = $row->branch.'|||'.$row->product;
            $dpd = (int) $row->days_past_due;
            $bal = (float) $row->balance;
            $pdb = (float) $row->past_due_balance;
            $cnt = (int) $row->contratos;

            if (! isset($byBranchProduct[$key])) {
                $byBranchProduct[$key] = ['branch' => $row->branch, 'product' => $row->product, 'contratos' => 0, 'balance_total' => 0.0];
            }

            foreach ($defs as $def) {
                if ($dpd >= $def['min'] && $dpd <= $def['max']) {
                    $amount = $def['key'] === 'al_corriente' ? $bal : ($pdb > 0 ? $pdb : $bal);
                    $byBranchProduct[$key][$def['key']] = ($byBranchProduct[$key][$def['key']] ?? 0.0) + $amount;
                    $byBranchProduct[$key]['contratos'] += $cnt;
                    $byBranchProduct[$key]['balance_total'] += $bal;
                    break;
                }
            }
        }

        $result = [];
        foreach ($byBranchProduct as $data) {
            $vencida = array_sum(array_filter($data, fn ($v, $k) => ! in_array($k, ['al_corriente', 'contratos', 'balance_total', 'branch', 'product'], true), ARRAY_FILTER_USE_BOTH));
            $cartera = (float) ($data['balance_total'] ?? 0);
            $row = [
                'branch' => $data['branch'],
                'product' => $data['product'],
                'contratos' => (int) ($data['contratos'] ?? 0),
                'cartera' => $cartera,
                'vencida' => $vencida,
                'mora_pct' => $cartera > 0 ? round($vencida / $cartera * 100, 2) : 0,
            ];
            foreach ($defs as $def) {
                $row[$def['key']] = $data[$def['key']] ?? 0.0;
            }
            $result[] = $row;
        }

        usort($result, fn ($a, $b) => strcmp($a['branch'], $b['branch']) ?: $b['cartera'] <=> $a['cartera']);

        return $result;
    }

    // Alias delgado — delega en RadiographyStyleHelper::ebitdaCategory() para que
    // exista una única fuente de umbrales (Excel GLOBAL, hoja CATEGORÍA EBITDA, PDF
    // y este resumen JAMÁS se desalineen).
    /**
     * Categoría de desempeño EBITDA (delegada en RadiographyStyleHelper::ebitdaCategory()).
     *
     * @param  float  $ebitda  EBITDA.
     * @return string DIAMANTE, MASTER, SENIOR, JUNIOR o MANTENIDO.
     */
    private function ebitdaCategory(float $ebitda): string
    {
        return RadiographyStyleHelper::ebitdaCategory($ebitda);
    }

    // ── Efectividad de Cobranza ───────────────────────────────────────────────
    //
    // Clasifica los cobros del período por estatus del crédito:
    //   Vigente   → days_past_due = 0 (o sin cartera conocida)
    //   Atrasado  → days_past_due 1-90
    //   Vencido   → days_past_due > 90
    //
    // Fuentes: fact_recoveries (cobros) + fact_portfolios (DPD del crédito).
    // Se aplican las mismas exclusiones que en recuperacion_total:
    //   - is_savehearts = 1 (seguros)
    //   - transaction = 'CONDONACION'
    //   - Conceptos COBERTURA/SEGURO en is_savehearts=0

    /**
     * Nómina de UN colaborador, clasificada en las MISMAS categorías canónicas que
     * accumulateNomina() usa a nivel sucursal (BranchRadiographyCalculator::
     * classifyPercepcionConcept()) — Sueldo/Comisiones/Vacaciones/Prima vacacional/Bonos/
     * Bonos aceleradores/Otras percepciones. Deducciones se listan por concepto real (sin
     * categorizar, no se pidió desglose ahí). Es una partición exhaustiva de las mismas filas
     * que computeNoiPercepcionesDeduccionesForEmployee() ya suma, así SUM(categorías) ==
     * $percepDeducc['percepciones']/['deducciones'] por construcción, no por coincidencia.
     *
     * @param  array  $employeeIds  Ids de la persona.
     * @param  array  $percepDeducc  Percepciones/deducciones/neto.
     * @return array Nómina clasificada del colaborador.
     */
    public function buildEmployeePayrollDetail(array $employeeIds, array $percepDeducc): array
    {
        $categoryLabels = [
            'nomina_total' => 'Sueldo',
            'comisiones' => 'Comisiones',
            'vacaciones' => 'Vacaciones',
            'prima_vacacional' => 'Prima vacacional',
            'bonos' => 'Bonos',
            'bonos_aceleradores' => 'Bonos aceleradores',
            'otros_percepciones' => 'Otras percepciones',
        ];

        $categoryTotals = array_fill_keys(array_keys($categoryLabels), 0.0);
        DB::table('fact_noi_movements')
            ->whereIn('period_id', $this->dataIds)
            ->whereIn('employee_id', $employeeIds)
            ->where('concept_type', 'percepcion')
            ->selectRaw('concept, SUM(amount) as total')
            ->groupBy('concept')
            ->get()
            ->each(function ($r) use (&$categoryTotals) {
                $bucket = BranchRadiographyCalculator::classifyPercepcionConcept((string) ($r->concept ?? ''));
                $categoryTotals[$bucket] = ($categoryTotals[$bucket] ?? 0.0) + (float) $r->total;
            });

        $percepciones = [];
        foreach ($categoryLabels as $key => $label) {
            $percepciones[] = ['concepto' => $label, 'tipo' => 'Percepción', 'monto' => round($categoryTotals[$key], 2)];
        }

        $deducciones = DB::table('fact_noi_movements')
            ->whereIn('period_id', $this->dataIds)
            ->whereIn('employee_id', $employeeIds)
            ->where('concept_type', 'deduccion')
            ->selectRaw("COALESCE(concept, 'Sin concepto') as concept, SUM(amount) as total")
            ->groupBy('concept')
            ->get()
            ->map(fn ($r) => ['concepto' => (string) $r->concept, 'tipo' => 'Deducción', 'monto' => round((float) $r->total, 2)])
            ->values()->all();

        $percepcionesTotal = round(array_sum($categoryTotals), 2);
        $deduccionesTotal = round((float) array_sum(array_column($deducciones, 'monto')), 2);

        if (abs($percepcionesTotal - round((float) $percepDeducc['percepciones'], 2)) > 0.01
            || abs($deduccionesTotal - round((float) $percepDeducc['deducciones'], 2)) > 0.01) {
            Log::warning('RadiographySnapshotBuilder::buildEmployeePayrollDetail — categorías NOI no reconcilian.', [
                'employee_ids' => $employeeIds,
                'percepciones_categorias' => $percepcionesTotal, 'percepciones_noi' => $percepDeducc['percepciones'],
                'deducciones_categorias' => $deduccionesTotal,  'deducciones_noi' => $percepDeducc['deducciones'],
            ]);
        }

        return [
            'percepciones' => $percepciones,
            'deducciones' => $deducciones,
            'percepciones_total' => $percepcionesTotal,
            'deducciones_total' => $deduccionesTotal,
        ];
    }

    /**
     * $promoterName: acota a un colaborador (fact_recoveries SÍ tiene promoter_name — NO tiene
     * promoter_code, a diferencia de fact_placements/fact_portfolios, así que ese match no
     * aplica aquí). $branchId: acota a una sucursal. Sin ninguno → alcance general
     * (comportamiento previo, sin cambio). Nunca redefine la clasificación vigente/atrasado/
     * vencido ni las exclusiones — solo agrega un filtro de fila adicional.
     *
     * @param  Period  $period  Periodo.
     * @param  string|null  $promoterName  Colaborador para acotar (opcional).
     * @param  int|null  $branchId  Sucursal para acotar (opcional).
     * @return array Efectividad de cobranza.
     */
    public function buildEfectividadCobranza(Period $period, ?string $promoterName = null, ?int $branchId = null): array
    {
        $dataIds = $this->dataIds;

        // DPD autoritativo por contrato: estado de cierre, no flujo — usa closingDataIds
        // (último mes componente en periodos automáticos) para no mezclar el DPD de un
        // mismo contrato en distintos meses.
        $portfolioDpd = DB::table('fact_portfolios')
            ->whereIn('period_id', $this->closingDataIds)
            ->whereNotNull('contract')
            ->selectRaw('contract, MAX(days_past_due) as dpd')
            ->groupBy('contract')
            ->pluck('dpd', 'contract')
            ->all();

        // Recoveries del período, con las mismas exclusiones que recuperacion_total
        $recoveries = DB::table('fact_recoveries as r')
            ->leftJoin('branches as b', 'r.branch_id', '=', 'b.id')
            ->whereIn('r.period_id', $dataIds)
            ->where(function ($q) {
                $q->where('r.is_savehearts', '!=', 1)
                    ->where('r.transaction', '!=', 'CONDONACION')
                    ->where(function ($q2) {
                        $q2->whereRaw("NOT (r.is_savehearts = 0 AND (
                          UPPER(COALESCE(r.concept,'')) LIKE '%COBERTURA%'
                          OR UPPER(COALESCE(r.operation,'')) LIKE '%COBERTURA%'
                          OR UPPER(COALESCE(r.concept,'')) LIKE '%SEGURO%'
                          OR UPPER(COALESCE(r.operation,'')) LIKE '%SEGURO%'
                      ))");
                    });
            })
            ->when($promoterName, fn ($q) => $q->whereRaw('UPPER(TRIM(r.promoter_name)) = ?', [mb_strtoupper(trim($promoterName))]))
            ->when($branchId, fn ($q) => $q->where('r.branch_id', $branchId))
            ->whereNotNull('r.contract')
            ->select(
                'r.contract',
                'r.days_past_due as recovery_dpd',
                'b.name as sucursal',
                DB::raw('COALESCE(r.capital, 0) as capital'),
                DB::raw('COALESCE(r.interest, 0) as interes'),
                DB::raw('COALESCE(r.tax, 0) as impuesto'),
                DB::raw('COALESCE(r.charges_due, 0) as moratorios'),
                DB::raw('COALESCE(r.total_amount, 0) as total'),
            )
            ->get();

        $empty = fn () => ['capital' => 0.0, 'interes' => 0.0, 'impuesto' => 0.0, 'moratorios' => 0.0, 'total' => 0.0, 'contratos' => 0];
        $buckets = [
            'vigente' => $empty(),
            'atrasado' => $empty(),
            'vencido' => $empty(),
        ];

        $contractsSeen = ['vigente' => [], 'atrasado' => [], 'vencido' => []];

        foreach ($recoveries as $row) {
            $contract = (string) $row->contract;
            // Prefer recovery's own DPD, fall back to portfolio DPD
            $dpd = $row->recovery_dpd !== null
                ? (int) $row->recovery_dpd
                : ($portfolioDpd[$contract] ?? null);

            // DPD null → tratar como vigente (sin evidencia de atraso).
            // Estos registros quedan en auditoría audit-efectividad-cobranza.
            $status = match (true) {
                $dpd === null => 'vigente',
                $dpd === 0 => 'vigente',
                $dpd <= 90 => 'atrasado',
                default => 'vencido',
            };

            $buckets[$status]['capital'] += (float) $row->capital;
            $buckets[$status]['interes'] += (float) $row->interes;
            $buckets[$status]['impuesto'] += (float) $row->impuesto;
            $buckets[$status]['moratorios'] += (float) $row->moratorios;
            $buckets[$status]['total'] += (float) $row->total;
            if (! isset($contractsSeen[$status][$contract])) {
                $contractsSeen[$status][$contract] = true;
                $buckets[$status]['contratos']++;
            }
        }

        $total = $empty();
        foreach ($buckets as $b) {
            $total['capital'] += $b['capital'];
            $total['interes'] += $b['interes'];
            $total['impuesto'] += $b['impuesto'];
            $total['moratorios'] += $b['moratorios'];
            $total['total'] += $b['total'];
            $total['contratos'] += $b['contratos'];
        }

        // ── % real de efectividad (a petición explícita, 2026-08-26) ────────────
        // El desglose vigente/atrasado/vencido de arriba es una COMPOSICIÓN del dinero
        // cobrado, no una tasa de desempeño — no dice qué tan bien se cobró lo que
        // había que cobrar. Efectividad real = lo que SÍ se recuperó de cartera en
        // mora ÷ lo que estaba en mora para empezar (cartera vencida — DPD>0 — al
        // CIERRE del mes anterior, misma fórmula que BranchRadiographyCalculator::
        // accumulateMora(), nunca una fórmula nueva). Null (no 0%) cuando no hay mes
        // anterior con datos — un 0% ahí sería engañoso, no "efectividad nula".
        $recuperadoDeMora = $buckets['atrasado']['total'] + $buckets['vencido']['total'];

        $allPeriods = Period::all();
        $closingPeriod = $period->isAutoGenerated() ? $period->resolveLastMonthlyComponent($allPeriods) : $period;
        $prevMonthly = $closingPeriod?->previousMonthly($allPeriods);

        $carteraMoraPrevia = null;
        if ($prevMonthly) {
            $prevDataIds = $this->resolveDataIdsPublic($prevMonthly);
            $carteraMoraPrevia = (float) DB::table('fact_portfolios')
                ->whereIn('period_id', $prevDataIds)
                ->where('days_past_due', '>', 0)
                ->when($promoterName, fn ($q) => $q->whereRaw('UPPER(TRIM(promoter_name)) = ?', [mb_strtoupper(trim($promoterName))]))
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->selectRaw('SUM(
                    COALESCE(capital_due, 0)
                    + COALESCE(interes_atrasado, 0)
                    + COALESCE(impuesto_atrasado, 0)
                    + COALESCE(saldo_interes_moratorio, 0)
                    + COALESCE(saldo_impuesto_interes_moratorio, 0)
                ) as total')
                ->value('total') ?? 0.0;
        }

        $efectividad = [
            'recuperado_de_mora' => round($recuperadoDeMora, 2),
            'cartera_mora_periodo_anterior' => $carteraMoraPrevia !== null ? round($carteraMoraPrevia, 2) : null,
            'periodo_anterior_label' => $prevMonthly?->label,
            'efectividad_pct' => ($carteraMoraPrevia !== null && $carteraMoraPrevia > 0)
                ? round($recuperadoDeMora / $carteraMoraPrevia * 100, 2)
                : null,
        ];

        return array_merge($buckets, ['total' => $total, 'efectividad' => $efectividad]);
    }
    /**
     * Panel de cuadre mensual (17-dic-2026): qué fuentes de gasto entraron, qué quedó sin
     * sucursal, qué del Excel de caja no tiene gemelo en el PDF y el reparto del OPEX entre la
     * plantilla de cada sucursal, con la comprobación repartido + se queda + sin personal = OPEX.
     *
     * @return array<string, mixed>
     */
    private function buildCuadreMensual(): array
    {
        $dataIds = $this->dataIds;
        if ($dataIds === []) {
            return [];
        }
        $p = $this->proration->forDataIds($dataIds);

        $fuentes = DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'ru.id', '=', 'e.report_upload_id')
            ->join('data_sources as ds', 'ds.id', '=', 'ru.data_source_id')
            ->whereIn('e.period_id', $dataIds)
            ->whereIn('ds.code', ['gastos_lendus', 'gastos_lendus_excel', 'gastos_erp'])
            ->selectRaw('ds.code, COUNT(*) as filas, SUM(COALESCE(NULLIF(e.paid_amount,0), e.amount)) as monto,
                SUM(CASE WHEN e.branch_id IS NULL THEN 1 ELSE 0 END) as sin_sucursal_filas,
                SUM(CASE WHEN e.branch_id IS NULL THEN COALESCE(NULLIF(e.paid_amount,0), e.amount) ELSE 0 END) as sin_sucursal_monto,
                SUM(CASE WHEN e.twin_expense_id IS NULL THEN 1 ELSE 0 END) as sin_gemelo')
            ->groupBy('ds.code')
            ->get()
            ->keyBy('code');
        $nombre = ['gastos_lendus' => 'Caja Lendus (PDF)', 'gastos_lendus_excel' => 'Caja Lendus (Excel)', 'gastos_erp' => 'ERP'];
        $fuentesOut = [];
        foreach ($nombre as $code => $label) {
            $f = $fuentes[$code] ?? null;
            $fuentesOut[] = [
                'fuente' => $label,
                'cargada' => $f !== null,
                'filas' => (int) ($f->filas ?? 0),
                'monto' => round((float) ($f->monto ?? 0), 2),
                'sin_sucursal_filas' => (int) ($f->sin_sucursal_filas ?? 0),
                'sin_sucursal_monto' => round((float) ($f->sin_sucursal_monto ?? 0), 2),
                // Caja: filas del PDF/Excel que no encontraron su par (misma fecha y monto).
                'sin_gemelo' => $code === 'gastos_erp' ? null : (int) ($f->sin_gemelo ?? 0),
            ];
        }

        $sucursales = [];
        foreach ($p['branches'] as $suc => $b) {
            if (abs($b['opex']) < 0.005 && $b['headcount'] === 0) {
                continue;
            }
            $sucursales[] = Arr::except($b, ['people', 'no_prorrateable_detalle']) + ['sucursal' => $suc];
        }

        return [
            'fuentes' => $fuentesOut,
            'sucursales' => $sucursales,
            'totales' => $p['totals'],
            'fondeo_empresas' => $this->branchCalculator->fondeoEmpresas($dataIds),
        ];
    }
}
