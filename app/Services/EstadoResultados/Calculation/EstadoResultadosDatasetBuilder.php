<?php

namespace App\Services\EstadoResultados\Calculation;

use App\Models\EstadoResultados\EstadoResultadosConceptRule;
use App\Models\EstadoResultados\EstadoResultadosExport;
use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\EstadoResultados\EstadoResultadosReconciliationLink;
use App\Models\EstadoResultados\EstadoResultadosRun;
use App\Models\EstadoResultados\EstadoResultadosUpload;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Classification\ConceptTypeService;
use App\Services\EstadoResultados\Classification\ErpOutsideClassifier;
use App\Services\EstadoResultados\Control\ConciliationIndicators;
use App\Services\EstadoResultados\Control\MovementControlService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\FinancialExpenses\FinancialExpenseService;
use App\Services\EstadoResultados\Import\CorporatePayrollUploadService;
use App\Services\EstadoResultados\Import\EstadoResultadosUploadService;
use App\Services\EstadoResultados\Import\MovementPeriodAllocator;
use App\Services\EstadoResultados\Reconciliation\CorporatePayrollRepository;
use App\Services\EstadoResultados\Reconciliation\ErpExpenseRepository;
use App\Services\EstadoResultados\Reconciliation\EstadoResultadosExpenseReconciler as R;
use App\Services\EstadoResultados\Reconciliation\NoiPayrollRepository;
use App\Services\EstadoResultados\Reconciliation\RefundApplicationRegistry;
use App\Services\EstadoResultados\Reconciliation\RefundConciliation;
use App\Services\EstadoResultados\Sources\SourceChecklist;
use App\Services\EstadoResultados\Sources\UploadModuleInspector;
use App\Services\EstadoResultados\Support\Dimensions;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\OtherBrands;
use App\Services\EstadoResultados\Support\RadiographySummary;
use App\Services\EstadoResultados\Support\Treatment as T;
use App\Services\EstadoResultados\Taxes\TaxCategory;
use App\Services\EstadoResultados\Taxes\TaxService;
use App\Services\Radiography\BranchRadiographyCalculator;
use App\Services\Radiography\BranchRadiographyCalculator as Radio;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FUENTE ÚNICA DE VERDAD del Estado de Resultados.
 *
 * Construye el dataset canónico que consumen, sin recalcular nada, la web
 * (Inertia/JSON), el Excel y el PDF. Toda cifra sale de aquí como cadena con
 * 2 decimales (redondeo de presentación) calculada internamente con BigDecimal.
 * El dataset lleva un hash (sha256) de sus cifras: Web = Excel = PDF se puede
 * comprobar comparando el hash impreso en los tres.
 *
 * Fórmulas VIGENTES (modelo de un solo EBITDA, MODEL['version'] = 2026-11-06.ebitda-unico; ver buildScope()):
 *   INGRESOS OPERATIVOS = Σ INCOME_FIELDS de la fila de Radiografía
 *   OPEX TOTAL          = OPEX suc. + Nómina suc. + OPEX corporativo + Nómina corporativa + DG (los tres
 *                         últimos sólo en el consolidado)
 *   EBITDA              = INGRESOS − OPEX TOTAL
 *   EBIT                = EBITDA − (Depreciación + Amortización)
 *   EBT                 = EBIT + Resultado financiero neto (ingresos financieros − gastos financieros)
 *   UTILIDAD NETA       = EBT − ISR (ISR «sin información» ⇒ ISR y utilidad null = pendiente)
 *
 * Fórmulas del modelo ANTERIOR (3 EBITDA), que hoy sólo se calculan como `controls`/compatibilidad:
 *   INGRESOS            = Σ componentes de ingreso real (BranchRadiographyCalculator::ingresoEbitdaBaseFor)
 *   EBITDA SUCURSALES   = INGRESOS − OPEX sucursales − Nómina y Capital Humano sucursales
 *   EBITDA CORPORATIVO  = EBITDA SUCURSALES − OPEX corporativo − Nómina corporativa
 *   EBITDA FINAL        = EBITDA CORPORATIVO − Gastos DG operativos (incluye remuneración DG)
 *   EBIT                = EBITDA FINAL − Depreciación − Amortización
 *   EBT                 = EBIT − Resultado financiero neto (gastos financieros − ingresos financieros)
 *   UTILIDAD NETA       = EBT − ISR
 *
 * Partición de importes (cada peso de cada fuente queda en EXACTAMENTE un destino):
 *   bruto = conciliado (lo reconoce el ERP/Radiografía) + reconocido (línea del ER)
 *         + excluido con justificación + pendiente + fuera del periodo
 *
 * Lo consumen EstadoResultadosReportResolver (web/Excel/PDF), EstadoResultadosApprovalService
 * (snapshots al aprobar) y las comparativas. Sólo lee BD (no escribe), salvo lo que hagan los
 * servicios que invoca (p. ej. caché de la base de Radiografía).
 */
class EstadoResultadosDatasetBuilder
{
    /** Clave del alcance consolidado. */
    public const CONSOLIDADO = 'CONSOLIDADO';

    /**
     * Modelo financiero del dataset (meta.model). Un snapshot aprobado SIN meta.model es del
     * modelo anterior de 3 EBITDA (results.ebitda_sucursales/_corporativo/_final y
     * resultado_financiero_neto como GASTO neto positivo).
     */
    public const MODEL = [
        'version' => '2026-11-06.ebitda-unico',
        'steps' => ['ingresos_operativos', 'opex_total', 'ebitda', 'depreciacion_amortizacion', 'ebit', 'resultado_financiero_neto', 'ebt', 'isr', 'utilidad_neta'],
        'sign' => 'resultado_financiero_neto: gastos negativos, ingresos positivos; EBT = EBIT + resultado financiero neto',
    ];

    /** Campos de la fila de Radiografía que forman los ingresos operativos (criterio gerencial). */
    private const INCOME_FIELDS = [
        'interes_recuperado' => 'Intereses cobrados',
        'impuesto_recuperado' => 'IVA / impuesto cobrado (criterio gerencial)',
        'charges' => 'Multas / moratorios',
        'cargos_adicionales' => 'Cargos adicionales',
        'comision_apertura' => 'Comisión por apertura / cargos al inicio',
        'excedente_recuperado' => 'Excedentes recuperados',
        'seguro_crece_reconocido' => 'Seguro CRECE reconocido (30%)',
    ];

    /*
     * Estado POR CONSTRUCCIÓN: se fija al inicio de cada buildScope() desde el contexto
     * preparado en prepare(); nunca sobrevive como caché entre llamadas a build().
     */

    /** @var list<string> totales (cargos+abonos) de las cargas activas — para la validación de partición */
    private array $activeUploadTotals = [];

    /** @var list<array<string,mixed>> resumen de integridad de las cargas activas */
    private array $activeUploads = [];

    /** Control total por archivo (MovementControlService::fileControl): partición de cada carga que aporta. */
    private array $fileControl = ['uploads' => [], 'totals' => []];

    /** NOI del periodo (mismo universo que Radiografía). */
    private array $noiData = [];

    /** Σ importe aplicado según la tabla de vínculos (para el control conciliados ↔ vínculos). */
    private string $linkedApplied = '0.00';

    /** Firma del ERP vigente (para detectar procesamiento desactualizado). */
    private ?string $currentErpSignature = null;

    /** Última corrida OK (validación de integridad). */
    private ?EstadoResultadosRun $lastOkRun = null;

    /** NOI de corporativo vigente (fuente propia del ER): carga y colaboradores. */
    private array $corpData = ['upload' => null, 'employees' => []];

    /**
     * @param  RadiographyBaseProvider  $base  base de Radiografía (nivel sucursales)
     * @param  ErpExpenseRepository  $erp  gastos ERP del universo
     * @param  ErpOutsideClassifier  $erpClassifier  clasificación de ERP fuera de Radiografía
     * @param  ClassificationService  $classifications  clasificaciones manuales vigentes
     * @param  AdjustmentService  $adjustments  ajustes contables tipificados
     * @param  NoiPayrollRepository  $noi  NOI de sucursales (evidencia)
     * @param  CorporatePayrollRepository  $corpPayroll  NOI de corporativo (fuente propia del ER)
     * @param  UploadModuleInspector  $inspector  diagnóstico de fuentes de Carga de archivos
     */
    public function __construct(
        private readonly RadiographyBaseProvider $base,
        private readonly ErpExpenseRepository $erp,
        private readonly ErpOutsideClassifier $erpClassifier,
        private readonly ClassificationService $classifications,
        private readonly AdjustmentService $adjustments,
        private readonly NoiPayrollRepository $noi,
        private readonly CorporatePayrollRepository $corpPayroll,
        private readonly UploadModuleInspector $inspector,
    ) {}

    /**
     * Alcances disponibles: consolidado + sucursales operativas de Radiografía.
     *
     * @param  Period  $period  periodo
     * @return list<array{key:string,label:string}>
     */
    public function scopes(Period $period): array
    {
        return $this->scopesFromBase($this->base->for($period));
    }

    /**
     * Dataset canónico de UN alcance (consolidado o sucursal).
     *
     * @param  Period  $period  periodo
     * @param  string  $scope  CONSOLIDADO o nombre de sucursal de Radiografía
     * @return array dataset (meta, results, controls, statement, checks, validation, movements…)
     *
     * @throws \InvalidArgumentException si el alcance no existe en el periodo
     */
    public function build(Period $period, string $scope = self::CONSOLIDADO): array
    {
        $ctx = $this->prepare($period);
        if ($scope !== self::CONSOLIDADO && ! isset($ctx['base']['branches'][$scope])) {
            throw new \InvalidArgumentException('Alcance no válido: '.$scope);
        }

        return $this->buildScope($ctx, $scope);
    }

    /**
     * Construye VARIOS alcances con UNA sola lectura de insumos (Radiografía, ERP, NOI,
     * movimientos, vínculos, clasificaciones): todos los datasets salen de la MISMA foto
     * de datos y la parte independiente del alcance se calcula una sola vez. El callback
     * recibe cada dataset y puede soltarlo (no se acumulan en memoria).
     *
     * @param  Period  $period  periodo
     * @param  list<string>|null  $scopeKeys  null = todos los alcances del periodo
     * @param  callable(string, array, array): void  $each  ($scopeKey, $dataset, $scope)
     * @return list<array{key:string,label:string}> alcances construidos, en orden
     */
    public function buildEach(Period $period, ?array $scopeKeys, callable $each): array
    {
        $ctx = $this->prepare($period);
        $scopes = $this->scopesFromBase($ctx['base']);
        if ($scopeKeys !== null) {
            $scopes = array_values(array_filter($scopes, fn ($s) => in_array($s['key'], $scopeKeys, true)));
        }
        foreach ($scopes as $s) {
            $each($s['key'], $this->buildScope($ctx, $s['key']), $s);
        }

        return $scopes;
    }

    /**
     * Reutiliza la base de Radiografía dentro de $fn (una foto de datos por operación:
     * p. ej. alcances + dataset de una misma petición). Fuera de una sesión cada build()
     * recalcula todo: no hay caché que pueda quedar viejo entre llamadas.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function session(callable $fn): mixed
    {
        return $this->base->session($fn);
    }

    /**
     * Lista de alcances a partir de la base: consolidado primero y luego cada sucursal.
     *
     * @param  array  $base  base de Radiografía (RadiographyBaseProvider::for)
     * @return list<array{key:string,label:string}>
     */
    private function scopesFromBase(array $base): array
    {
        $out = [['key' => self::CONSOLIDADO, 'label' => 'Consolidado MR LANA']];
        foreach (array_keys($base['branches']) as $name) {
            $out[] = ['key' => $name, 'label' => 'Sucursal '.$name];
        }

        return $out;
    }

    /**
     * Lectura de insumos + cálculos que NO dependen del alcance (una vez por foto de datos).
     *
     * @param  Period  $period  periodo
     * @return array<string,mixed> contexto: base, items, public_items, conciliation, sources_shared, file_control…
     */
    private function prepare(Period $period): array
    {
        $base = $this->base->for($period);
        $ctx = $this->items($period, $base['data_ids']);
        $ctx['base'] = $base;
        $ctx['period'] = $period;
        $ctx['public_items'] = array_map(fn ($i) => $this->publicItem($i), $ctx['items']);
        $ctx['conciliation'] = $this->conciliationSummary($ctx['items']);
        $ctx['cuadre'] = $this->cuadre($ctx['items']);
        $ctx['sources_shared'] = $this->sourcesShared($period, $base, $ctx['current_erp_signature']);

        return $ctx;
    }

    /**
     * Arma el dataset de un alcance a partir del contexto ya preparado.
     *
     * Pasos: fija el estado por construcción desde $ctx; ingresos (Radiografía); OPEX y nómina de
     * sucursales (Radiografía + complementarios de bancos); OPEX corporativo, nómina corporativa y
     * DG (sólo consolidado); EBITDA único; D&A y EBIT; resultado financiero neto y EBT; ISR y
     * utilidad (pendiente si ISR no tiene información); controles del modelo anterior; statement,
     * conciliación contra Radiografía, checks y validación; hash sha256 de las cifras.
     *
     * @param  array  $ctx  contexto de prepare()
     * @param  string  $scope  alcance
     * @return array dataset canónico
     *
     * @throws \InvalidArgumentException si el alcance no existe
     */
    private function buildScope(array $ctx, string $scope): array
    {
        $period = $ctx['period'];
        $base = $ctx['base'];
        $this->activeUploadTotals = $ctx['active_upload_totals'];
        $this->activeUploads = $ctx['active_uploads'];
        $this->fileControl = $ctx['file_control'];
        $this->noiData = $ctx['noi'];
        $this->linkedApplied = $ctx['linked_applied'];
        $this->currentErpSignature = $ctx['current_erp_signature'];
        $this->lastOkRun = $ctx['sources_shared']['last_ok_run'];
        $this->corpData = $ctx['corp_payroll'];

        $consolidated = $scope === self::CONSOLIDADO;
        if (! $consolidated && ! isset($base['branches'][$scope])) {
            throw new \InvalidArgumentException('Alcance no válido: '.$scope);
        }
        $row = $consolidated ? $base['global'] : $base['branches'][$scope];

        $items = $ctx['items'];
        $scoped = array_values(array_filter($items, fn ($i) => $this->inScope($i, $scope)));
        $adj = $this->adjustments->forPeriod($period->id, $scope);

        // ── 01 Ingresos ─────────────────────────────────────────────────
        $incomeLines = [];
        foreach (self::INCOME_FIELDS as $field => $label) {
            $incomeLines[] = $this->line($field, $label, Money::of($row[$field] ?? 0), 'Radiografía · Recuperación');
        }
        $ingresos = $this->sumLines($incomeLines);

        // ── 02 OPEX sucursales (Radiografía, mismo desglose gastos_detalle) ──
        $opexLines = [];
        $detalle = (array) ($row['gastos_detalle'] ?? []);
        arsort($detalle);
        foreach ($detalle as $concept => $amount) {
            $opexLines[] = $this->line('opex_'.md5((string) $concept), (string) $concept, Money::of($amount), 'Radiografía · ERP + Lendus');
        }
        $opexRadio = $this->sumLines($opexLines);
        $opexComp = $this->sumTreatment($scoped, [T::OPEX_SUCURSAL]);
        // 01-dic-2026: devoluciones de requisiciones que reducen gasto ERP de sucursales (línea propia).
        $opexRefundItems = array_values(array_filter($scoped, fn ($i) => $i['treatment_source'] === 'reembolso' && $i['treatment'] === T::OPEX_SUCURSAL));
        $opexRefunds = $this->sumTreatment($opexRefundItems, [T::OPEX_SUCURSAL]);
        // 02-dic-2026: lo clasificado con un tipo de gasto va en su propia línea (nombre del tipo).
        $opexTyped = $this->typedLines($scoped, [T::OPEX_SUCURSAL], 'opex_tipo_', 'No está en Radiografía: genera diferencia explicada en la conciliación.');
        array_push($opexLines, ...$opexTyped['lines']);
        if (! $opexComp->minus($opexRefunds)->minus($opexTyped['total'])->isZero() || $this->countTreatment($scoped, [T::OPEX_SUCURSAL]) > count($opexRefundItems) + $opexTyped['count']) {
            $opexLines[] = $this->line('opex_complementario', 'OPEX complementario de sucursales (bancos, clasificado manualmente)', $opexComp->minus($opexRefunds)->minus($opexTyped['total']), 'Estados de cuenta · clasificación', 'No está en Radiografía: genera diferencia explicada en la conciliación.');
        }
        if ($opexRefundItems !== []) {
            $opexLines[] = $this->line('opex_devoluciones_req', 'Devoluciones de requisiciones (reducen gasto ERP)', $opexRefunds, 'Estados de cuenta · devoluciones', 'El ERP registró el gasto bruto: la devolución lo reduce una sola vez. No es ingreso.');
        }
        $opexSuc = $opexRadio->plus($opexComp);

        // ── 03 Nómina y Capital Humano sucursales ───────────────────────
        $nominaLines = [];
        foreach (Radio::nominaBreakdownFor($row) as $label => $amount) {
            $nominaLines[] = $this->line('nom_'.md5((string) $label), (string) $label, Money::of($amount), 'Radiografía · NOI + IMSS + gasto de empleados');
        }
        $nominaRadio = $this->sumLines($nominaLines);
        $nominaComp = $this->sumTreatment($scoped, [T::NOMINA_SUCURSAL]);
        $nominaTyped = $this->typedLines($scoped, [T::NOMINA_SUCURSAL], 'nom_tipo_', 'No está en Radiografía: genera diferencia explicada en la conciliación.');
        array_push($nominaLines, ...$nominaTyped['lines']);
        if (! $nominaComp->minus($nominaTyped['total'])->isZero() || $this->countTreatment($scoped, [T::NOMINA_SUCURSAL]) > $nominaTyped['count']) {
            $nominaLines[] = $this->line('nomina_complementaria', 'Nómina complementaria de sucursales (bancos, clasificada manualmente)', $nominaComp->minus($nominaTyped['total']), 'Estados de cuenta · clasificación', 'No está en Radiografía: genera diferencia explicada en la conciliación.');
        }
        $nominaSuc = $nominaRadio->plus($nominaComp);

        // Control (NO es un nivel del ER): EBITDA de sucursales = Ingresos − OPEX y nómina de sucursales.
        // Se concilia contra Radiografía a $0.00 en las validaciones.
        $ebitdaSuc = $ingresos->minus($opexSuc)->minus($nominaSuc);

        // ── 02 OPEX: Corporativo es CATEGORÍA de OPEX (sólo consolidado; nunca se asigna a una
        //    sucursal). Dirección General y socios YA NO son OPEX (25-nov-2026): lo que toman se
        //    resta al final, debajo de la Utilidad neta (withdrawals()).
        $corpLines = [];
        $nomCorpLines = [];
        if ($consolidated) {
            foreach ($this->groupBySourceCategory($scoped, [T::OPEX_CORPORATIVO]) as $key => [$label, $amount, $source]) {
                $corpLines[] = $this->line('corp_'.md5($key), $label, $amount, $source);
            }
            foreach ($this->groupBySourceCategory($scoped, [T::NOMINA_CORPORATIVA]) as $key => [$label, $amount, $source]) {
                $nomCorpLines[] = $this->line('nomcorp_'.md5($key), $label, $amount, $source);
            }
        }
        $opexCorp = $this->sumLines($corpLines);
        $nominaCorp = $this->sumLines($nomCorpLines);
        $withdrawals = $this->withdrawals($scoped, $consolidated, $consolidated ? app(BranchRadiographyCalculator::class)->fondeoEmpresas($ctx['base']['data_ids'] ?? [], true) : []);
        $dg = $withdrawals['total_raw'];
        $opexTotal = $opexSuc->plus($nominaSuc)->plus($opexCorp)->plus($nominaCorp);

        // ── 03 EBITDA (único) ──────────────────────────────────────────
        $ebitda = $ingresos->minus($opexTotal);

        // ── 04 D&A · 05 EBIT ───────────────────────────────────────────
        $daLines = [
            $this->adjLine($adj['depreciacion']),
            $this->adjLine($adj['amortizacion']),
        ];
        $da = $this->sumLines($daLines);
        $ebit = $ebitda->minus($da);

        // ── 06 Resultado financiero y no operativo NETO (gastos −, ingresos +) · 07 EBT ──
        $finBancos = $this->sumTreatment($scoped, [T::GASTO_FINANCIERO]);
        // 02-dic-2026: interés/comisión de pagos de crédito repartidos por regla del catálogo (línea propia; sólo si hay).
        $finCreditos = $this->sumTreatment(array_filter($scoped, fn ($i) => ($i['credit_split'] ?? null) !== null), [T::GASTO_FINANCIERO]);
        // 02-dic-2026: gastos e ingresos financieros clasificados con un tipo: una línea por tipo.
        $finTyped = $this->typedLines($scoped, [T::GASTO_FINANCIERO], 'fin_tipo_');
        $ingTyped = $this->typedLines($scoped, [T::INGRESO_NO_OPERATIVO], 'ing_tipo_');
        $finBancos = $finBancos->minus($finCreditos)->minus($finTyped['total']);
        $ingNoOpBancos = $this->sumTreatment($scoped, [T::INGRESO_NO_OPERATIVO])->minus($ingTyped['total']);
        $finExpense = [
            $this->adjLine($adj['intereses_bbva']),
            $this->adjLine($adj['intereses_lerom']),
            $this->adjLine($adj['otros_intereses']),
            // Comisiones financieras (LEROM): línea separada. Entra según la POLÍTICA DEL CRÉDITO que la
            // alimenta (01-dic-2026, CreditRecognitionPolicy); sin crédito, el global de respaldo.
            ...(FinancialExpenseService::commissionInResult($adj['comisiones_financieras']) ? [$this->adjLine($adj['comisiones_financieras'])] : []),
            $this->adjLine($adj['otros_gastos_financieros']),
            ...(! $finCreditos->isZero() ? [$this->line('fin_creditos_reglas', 'Intereses y comisiones de pagos de crédito (reglas automáticas)', $finCreditos, 'Estados de cuenta · catálogo de conceptos (reparto interés/capital)')] : []),
            ...$finTyped['lines'],
            $this->line('fin_bancos', 'Otros gastos financieros desde bancos (comisiones bancarias)', $finBancos, 'Estados de cuenta · clasificación'),
        ];
        // 01-dic-2026: actualizaciones y recargos fiscales SÓLO si el criterio lo pide (default informativo ⇒ sin línea).
        if ($consolidated && ($taxAccessories = app(TaxService::class)->accessoriesExpense($period)) !== null) {
            $finExpense[] = $this->line('fin_impuestos_accesorios', 'Actualizaciones y recargos fiscales', $taxAccessories, 'Archivo de impuestos pagados');
        }
        $finIncome = [
            $this->adjLine($adj['ingresos_financieros']),
            ...$ingTyped['lines'],
            $this->line('ing_no_operativo_bancos', 'Ingresos no operativos clasificados desde bancos', $ingNoOpBancos, 'Estados de cuenta · clasificación'),
        ];
        $finGastos = $this->sumLines($finExpense);
        $finIngresos = $this->sumLines($finIncome);
        $finNeto = $finIngresos->minus($finGastos);
        $ebt = $ebit->plus($finNeto);

        // ── 08 ISR · 09 Utilidad neta (sin dato de ISR → PENDIENTE: nunca se asume $0) ──
        $isrLines = [$this->adjLine($adj['isr'])];
        $isrPending = $adj['isr']['state'] === AdjustmentService::SIN_INFORMACION;
        $isr = $isrPending ? null : $this->sumLines($isrLines);
        $utilidad = $isr === null ? null : $ebt->minus($isr);

        $completeness = $this->completeness($adj);

        // ── 10 Retiros DG y otras marcas · 11 Resultado después de retiros (sólo consolidado). Con ISR
        //    pendiente se calcula sobre el EBT y se etiqueta «antes de ISR». ──────────────────
        $afterBase = $utilidad ?? $ebt;
        $afterRetiros = $consolidated ? $afterBase->minus($dg) : null;
        $withdrawals = $this->withdrawalsSummary($withdrawals, $consolidated, $isrPending, $afterBase, $afterRetiros);

        $results = [
            'ingresos_operativos' => $ingresos, 'opex_total' => $opexTotal, 'ebitda' => $ebitda,
            'depreciacion_amortizacion' => $da, 'ebit' => $ebit, 'resultado_financiero_neto' => $finNeto,
            'ebt' => $ebt, 'isr' => $isr, 'utilidad_neta' => $utilidad,
            'retiros_dg_socios' => $consolidated ? $dg : null, 'resultado_despues_retiros' => $afterRetiros,
        ];
        // Claves del modelo anterior (3 EBITDA) SÓLO como controles/compatibilidad: no son niveles del ER.
        $ebitdaCorp = $ebitdaSuc->minus($opexCorp)->minus($nominaCorp);
        $controls = [
            'ingresos' => $ingresos, 'opex_sucursales' => $opexSuc, 'nomina_sucursales' => $nominaSuc,
            'ebitda_sucursales' => $ebitdaSuc, 'opex_corporativo' => $opexCorp, 'nomina_corporativa' => $nominaCorp,
            // 25-nov-2026: «dg» = retiros de DG y socios (fuera del EBITDA); ebitda_final ya no los resta.
            'ebitda_corporativo' => $ebitdaCorp, 'dg' => $dg, 'ebitda_final' => $ebitdaCorp, 'retiros_dg_socios' => $dg,
            'gastos_financieros' => $finGastos, 'ingresos_financieros' => $finIngresos,
            'resultado_financiero_neto_gasto' => $finGastos->minus($finIngresos),
        ];

        // Importe que cada categoría financiera EXCLUSIVA recibe desde movimientos (banco/ERP).
        $categoryTotals = [
            'opex_sucursales' => $opexComp, 'nomina_sucursales' => $nominaComp, 'opex_corporativo' => $opexCorp,
            'nomina_corporativa' => $nominaCorp, 'retiros_dg' => $dg, 'financiero' => $finBancos->plus($finCreditos)->plus($ingNoOpBancos),
        ];

        $opexCategories = [
            ['key' => 'opex_sucursales', 'label' => 'Gastos operativos de sucursales', 'lines' => $opexLines, 'total' => $opexSuc, 'applies' => true],
            ['key' => 'nomina_sucursales', 'label' => 'Nómina y capital humano de sucursales', 'lines' => $nominaLines, 'total' => $nominaSuc, 'applies' => true],
            ['key' => 'opex_corporativo', 'label' => 'Gastos corporativos', 'lines' => $corpLines, 'total' => $opexCorp, 'applies' => $consolidated],
            ['key' => 'nomina_corporativa', 'label' => 'Nómina corporativa', 'lines' => $nomCorpLines, 'total' => $nominaCorp, 'applies' => $consolidated],
        ];
        $statement = $this->statement($consolidated, $incomeLines, $opexCategories, $daLines, $finExpense, $finIncome, $isrLines, $results, $completeness, $withdrawals);
        if ($consolidated) {
            $statement = $this->withTaxesPaid($statement, $period);
        }

        $radiografiaEbitda = Money::of(Radio::ebitdaFinalFor($row));
        $reconciliation = $this->radiographyReconciliation($row, $base, $consolidated, $ingresos, $opexRadio, $nominaRadio, $opexComp, $nominaComp, $ebitdaSuc, $radiografiaEbitda);

        $conciliation = $ctx['conciliation']; // no depende del alcance
        $checks = $this->checks($row, $incomeLines, $statement, $results, $controls, $items, $scoped, $ingresos, $opexRadio, $nominaRadio, $radiografiaEbitda, $consolidated, $categoryTotals);
        $validation = $this->validation($period, $items, $scoped, $checks, $reconciliation, $consolidated);

        $str = fn ($v) => $v === null ? null : Money::str2($v);
        $dataset = [
            'meta' => [
                'period' => [
                    'id' => $period->id, 'code' => $period->code, 'label' => $period->label,
                    'start' => $period->start_date->format('Y-m-d'), 'end' => $period->end_date->format('Y-m-d'),
                ],
                'scope' => ['key' => $scope, 'label' => $consolidated ? 'Consolidado MR LANA' : 'Sucursal '.$scope, 'consolidated' => $consolidated],
                'currency' => 'MXN',
                'rules_version' => (string) config('estado_resultados.rules_version'),
                'model' => self::MODEL,
                'tolerance_days' => (int) config('estado_resultados.conciliacion.tolerancia_dias', 3),
                'recognition' => Dimensions::criterion(),
                'dimensions_version' => Dimensions::VERSION,
                'generated_at' => now('America/Mexico_City')->format('d/m/Y H:i'),
            ],
            'results' => array_map($str, $results),
            'controls' => array_map($str, $controls),
            // + claves del modelo anterior SÓLO por compatibilidad (exportes/UI en migración).
            'margins' => $this->margins($results) + [
                'ebitda_sucursales' => Money::pct($controls['ebitda_sucursales'], $ingresos),
                'ebitda_corporativo' => $consolidated ? Money::pct($controls['ebitda_corporativo'], $ingresos) : null,
                'ebitda_final' => $consolidated ? Money::pct($controls['ebitda_final'], $ingresos) : null,
            ],
            'completeness' => $completeness,
            'statement' => $statement,
            'waterfall' => $this->waterfall($results, $controls, $consolidated),
            // 25-nov-2026: retiros de Dirección General y socios (debajo de la Utilidad neta).
            'withdrawals' => $withdrawals,
            'radiography_reconciliation' => $reconciliation,
            'checks' => $checks,
            'conciliation' => $conciliation,
            // 25-nov-2026: cuadre de gastos e ingresos (cada peso en un destino, sin repetir ni omitir).
            'cuadre' => $ctx['cuadre'],
            'movements' => $ctx['public_items'],
            'outside' => $this->outside($items, $adj),
            'indicators' => $this->indicators($row, $base, $results, $controls, $consolidated, $scope),
            'adjustments' => array_values($adj),
            'sources' => $this->sources($ctx['sources_shared'], $items, $adj),
            'treatments' => T::catalog(),
            'reconciliation_labels' => R::LABELS,
            'validation' => $validation,
            'dimensions' => Dimensions::catalog(),
            // 01-dic-2026: impuestos pagados (sólo consolidado; mismo bloque en web, PDF y Excel).
            'taxes' => $consolidated ? app(TaxService::class)->summary($period, $adj['isr']) : null,
        ];
        // Indicador «impuestos por clasificar»: suma los renglones del archivo de impuestos pendientes (01-dic-2026).
        $dataset['conciliation']['indicadores'] = ConciliationIndicators::withTaxes($dataset['conciliation']['indicadores'] ?? [], $dataset['taxes'] ?? null);
        $dataset['meta']['dataset_hash'] = $this->hash($dataset);

        return $dataset;
    }

    // ───────────────────────────────────────────────────────────────────
    // Items (movimientos bancarios + ERP fuera de Radiografía)
    // ───────────────────────────────────────────────────────────────────

    /**
     * Construye la lista interna de items del periodo: movimientos bancarios repartidos al periodo
     * (de cargas activas, incluidas las subidas en otro periodo), filas ERP fuera de Radiografía
     * (con su pago bancario vinculado y cruce con NOI) y, si hay carga, el NOI de corporativo.
     * Aplica clasificaciones manuales vigentes, reembolsos vinculados (reducen la línea del gasto),
     * impacto, partición del importe, dimensiones y estado de control de cada item.
     *
     * @param  Period  $period  periodo
     * @param  list<int>  $dataIds  universo de period_id de Radiografía
     * @return array{items: list<array<string,mixed>>, noi: array, current_erp_signature: string,
     *               active_upload_totals: list<string>, active_uploads: list<array>, linked_applied: string}
     */
    private function items(Period $period, array $dataIds): array
    {
        $overrides = $this->classifications->effectiveOverrides($period->id);
        $erpRows = $this->erp->forDataIds($dataIds);
        $noiData = $this->noi->forDataIds($dataIds);
        $currentErpSignature = ErpExpenseRepository::signature($erpRows);

        $uploads = EstadoResultadosUpload::query()->active()->where('period_id', $period->id)->orderBy('id')->get()->keyBy('id');
        // 20-nov-2026: conciliación archivo ↔ importado POR MOVIMIENTO REPARTIDO (no por el periodo
        // donde se subió la carga). Lado archivo = Σ por archivo que aporta (leído − lo guardado en
        // otros periodos); la diferencia contra lo importado = filas leídas no guardadas.
        $fileControl = app(MovementControlService::class)->fileControl($period);
        $activeUploadTotals = array_map(fn ($u) => $u['period_share']['total'], $fileControl['uploads']);
        $activeUploads = $fileControl['uploads'];
        // Movimientos del periodo POR FECHA: pueden venir de archivos subidos en otro periodo
        // (estados de cuenta por mes calendario vs. periodos de 4 semanas; 17-nov-2026).
        $movements = EstadoResultadosMovement::query()
            ->where('period_id', $period->id)
            ->whereIn('upload_id', EstadoResultadosUpload::query()->active()->select('id'))
            ->orderBy('movement_date')->orderBy('account_slot')->orderBy('source_row')
            ->get();
        $foreignUploadIds = $movements->pluck('upload_id')->unique()->diff($uploads->keys())->values()->all();
        $movementUploads = $foreignUploadIds === [] ? $uploads
            : $uploads->union(EstadoResultadosUpload::query()->whereIn('id', $foreignUploadIds)->get()->keyBy('id'));
        // La copia «duplicado» comparte huella con la que sí cuenta: el índice por huella apunta a la vigente.
        $movByFp = $movements->toBase()->reject(fn ($m) => $m->placement === MovementPeriodAllocator::DUPLICADO)->keyBy('fingerprint')
            ->union($movements->toBase()->filter(fn ($m) => $m->placement === MovementPeriodAllocator::DUPLICADO)->keyBy('fingerprint'));
        $fpCounts = $movements->countBy('fingerprint');

        // Lectura tolerante: antes de aplicar la migración 2026_11_06_0000A1 no hay vínculos (se ve como "sin procesar").
        $links = Schema::hasTable('estado_resultados_reconciliation_links')
            ? EstadoResultadosReconciliationLink::query()->where('period_id', $period->id)->orderBy('id')->get()
            : collect();
        $linksByMovement = $links->groupBy('movement_fingerprint');
        $erpLinks = $links->where('link_kind', 'conciliacion')->groupBy('target_fingerprint');
        $linkedApplied = Money::str2(Money::sum($links->where('link_kind', 'conciliacion')->filter(fn ($l) => $movByFp->has($l->movement_fingerprint))->pluck('applied_amount')->all()));

        // Devoluciones de requisiciones: decisión y evidencia por movimiento (registro anti-doble-aplicación).
        $refundApps = app(RefundApplicationRegistry::class)->forPeriod($period->id);

        $recognitionIds = $movements->pluck('recognition_period_id')->filter()->unique()->all();
        $periodCodes = $recognitionIds ? Period::query()->whereIn('id', $recognitionIds)->pluck('code', 'id')->all() : [];
        $periodCodes[$period->id] = $period->code;

        // Control total (20-nov-2026): para cada copia «duplicado», el archivo y la fila que sí cuentan.
        $controlSvc = app(MovementControlService::class);
        $dupWinners = $controlSvc->winnersFor($movements->filter(fn ($m) => $m->placement === MovementPeriodAllocator::DUPLICADO)->pluck('id')->map(fn ($v) => (int) $v)->all());
        $winnerPeriods = $controlSvc->periodLabels(array_merge(array_column($dupWinners, 'period_id'), $movementUploads->pluck('period_id')->all()));

        $items = [];
        foreach ($movements as $m) {
            // Copia apartada de un movimiento que ya trae otro archivo (p. ej. archivo 1 y 2 de la misma
            // cuenta): llave propia en el dataset para no repetir huella; no hereda clasificación ni vínculos.
            $parkedCopy = $m->placement === MovementPeriodAllocator::DUPLICADO && ($fpCounts[$m->fingerprint] ?? 0) > 1;
            $itemFp = $parkedCopy ? $m->fingerprint.'~dup'.$m->id : $m->fingerprint;
            $processed = $m->processed_at !== null;
            $auto = $processed ? (string) $m->auto_treatment : T::PENDIENTE;
            $ov = $overrides[$itemFp] ?? null;
            $treatment = $ov['treatment'] ?? $auto;
            $detail = (array) ($m->reconciliation_detail ?? []); // el cast JSON se decodifica en cada acceso: una sola vez
            $erpMatches = (array) ($detail['erp'] ?? []);
            $applied = $processed ? Money::str2($m->applied_amount ?? 0) : '0.00';
            $mLinks = $parkedCopy ? collect() : $linksByMovement->get($m->fingerprint, collect());
            $conciliacion = $mLinks->where('link_kind', 'conciliacion');
            $hint = match (true) {
                $mLinks->contains('link_kind', 'evidencia_noi') => 'noi',
                $conciliacion->isNotEmpty() => $conciliacion->every(fn ($l) => ($l->evidence['erp_universe'] ?? null) === 'radiografia') ? 'radiografia' : 'erp',
                $treatment === T::CUBIERTO_RADIOGRAFIA => 'radiografia',
                default => null,
            };
            $upload = $movementUploads[$m->upload_id] ?? null;
            $recPeriodId = $m->recognition_period_id !== null ? (int) $m->recognition_period_id : ($m->in_period ? $period->id : null);

            $items[] = [
                'fingerprint' => $itemFp,
                'source' => 'banco',
                'account_slot' => $m->account_slot,
                'account_label' => $upload->account_label ?? null,
                'file' => $upload->original_name ?? null,
                'source_row' => (int) $m->source_row,
                // Control total: carga de origen, dónde lo dejó el reparto por fecha y, si es copia, cuál cuenta.
                'upload_id' => (int) $m->upload_id,
                'upload_period_label' => $upload ? ($winnerPeriods[(int) $upload->period_id] ?? null) : null,
                'placement' => $m->placement,
                'placement_label' => $m->placement !== null ? (MovementControlService::PLACEMENT_LABELS[$m->placement] ?? $m->placement) : null,
                'duplicate_of' => isset($dupWinners[$m->id]) ? $dupWinners[$m->id] + ['period_label' => $winnerPeriods[$dupWinners[$m->id]['period_id']] ?? null] : null,
                'date' => $m->movement_date->format('Y-m-d'),
                'reference' => $m->bank_reference,
                'folio' => $m->folio_raw,
                'uuid' => $m->uuid,
                'beneficiary' => $m->beneficiary,
                'concept' => $m->concept,
                'category' => $m->concept_gasto,
                'observations' => $m->observations,
                'sucursal_raw' => $m->sucursal_raw,
                'branch_name' => $m->branch_name,
                'branch_kind' => $m->branch_kind,
                'cargo' => Money::str2($m->cargo),
                'abono' => Money::str2($m->abono),
                'in_period' => (bool) $m->in_period,
                'erp' => $erpMatches,
                'reconciliation_status' => $processed ? $m->reconciliation_status : 'sin_procesar',
                'reconciliation_message' => $detail['message'] ?? null,
                'reconciliation_delta_days' => $detail['delta_days'] ?? null,
                'auto_treatment' => $auto,
                'suggested_treatment' => $m->suggested_treatment,
                'rule_code' => $processed ? $m->rule_code : 'sin_procesar',
                'rule_reason' => $processed ? $m->reason : 'El periodo tiene archivos cargados sin procesar: presione "Procesar conciliación".',
                // Catálogo de conceptos: regla que clasificó el movimiento en el último procesamiento.
                'concept_rule_id' => $processed && $m->concept_rule_id ? (int) $m->concept_rule_id : null,
                'concept_label' => $processed && $m->concept_rule_id ? $m->concept_label : null,
                'treatment' => $treatment,
                'override' => $ov,
                'needs_review' => $treatment === T::PENDIENTE,
                'transfer_pair' => $m->transfer_pair_key,
                'detail_lines' => count((array) $m->detail_lines),
                'linked_bank' => [],
                // ── Dimensiones / trazabilidad (nuevas) ───────────────────
                'applied' => $applied,
                'match_type' => $processed ? $m->match_type : null,
                'match_group' => $processed ? $m->match_group : null,
                'reversal_pair' => $processed ? $m->reversal_pair_key : null,
                'refund_of' => $processed ? $m->refund_target_fingerprint : null,
                'refund_status' => $processed ? $m->refund_status : null,
                'refund' => $processed && ! $parkedCopy ? ($refundApps[$m->fingerprint] ?? null) : null,
                'noi_employee_id' => $processed && $m->noi_employee_id ? (int) $m->noi_employee_id : null,
                'recognizing_hint' => $hint,
                'import_status' => $upload?->control_ok === true ? 'importado' : ($upload?->control_ok === false ? 'control_no_cuadra' : 'sin_control'),
                'recognition' => [
                    'period_id' => $recPeriodId,
                    'period_code' => $recPeriodId !== null ? ($periodCodes[$recPeriodId] ?? null) : null,
                    'basis' => 'fecha_bancaria',
                    'out_of_period' => $processed ? $m->out_of_period_kind : (! $m->in_period ? (EstadoResultadosProcessor::parkedKind($m) ?? ($m->movement_date->format('Y-m-d') < $period->start_date->format('Y-m-d') ? 'fecha_anterior_al_periodo' : 'fecha_posterior_al_periodo')) : null),
                ],
                'dates' => [
                    'operation' => $m->operation_date?->format('Y-m-d') ?? $m->movement_date->format('Y-m-d'),
                    'bank' => $m->movement_date->format('Y-m-d'),
                    'erp_capture' => $m->erp_capture_date?->format('Y-m-d'),
                    'erp_payment' => $m->erp_payment_date?->format('Y-m-d'),
                    'accrual' => $m->accrual_date?->format('Y-m-d'),
                ],
                'links' => $mLinks->map(fn ($l) => $this->publicLink($l, false))->values()->all(),
            ];
        }

        $legacyErpPayments = [];
        foreach ($movements as $m) {
            if ($m->auto_treatment !== T::CONCILIADO_ERP) {
                continue;
            }
            foreach (array_unique(array_column((array) ($m->reconciliation_detail['erp'] ?? []), 'fingerprint')) as $erpFp) {
                $legacyErpPayments[$erpFp][] = $m; // en el MISMO orden de los movimientos
            }
        }

        foreach ($erpRows as $e) {
            if ($e['universe'] === 'radiografia') {
                continue; // ya dentro del EBITDA de sucursales
            }
            $c = $this->erpClassifier->classify($e);
            $noiLink = null;
            // ERP + NOI: una requisición de nómina que nombra a un colaborador NOI podría ya estar en Nómina sucursales.
            // Un gasto médico nombra al colaborador, pero no es su sueldo: nunca choca con el NOI.
            if ($c['rule'] !== ErpOutsideClassifier::RULE_MEDICAL
                && ($c['treatment'] === T::NOMINA_CORPORATIVA || str_contains(mb_strtoupper((string) $e['category']), 'NÓMINA') || str_contains(mb_strtoupper((string) $e['category']), 'NOMINA'))) {
                $match = NoiPayrollRepository::match($noiData, trim(($e['concept'] ?? '').' '.($e['observations'] ?? '')), true);
                if ($match['status'] !== 'ninguno') {
                    $noiLink = $match['employee'];
                    $c = ['treatment' => T::PENDIENTE, 'suggested' => T::NOMINA_CORPORATIVA, 'rule' => 'erp_nomina_colaborador_noi', 'review' => true,
                        'reason' => 'La requisición ERP de nómina nombra a '.$noiLink['name'].', colaborador NOI del periodo cuya nómina ya está en Nómina sucursales (Radiografía). Confirme que no es el mismo pago antes de sumarlo (NOI, ERP y banco nunca se cuentan dos veces).'];
                }
            }
            $ov = $overrides[$e['fingerprint']] ?? null;
            $treatment = $ov['treatment'] ?? $c['treatment'];
            $bankLinks = $erpLinks->get($e['fingerprint'], collect())->filter(fn ($l) => $movByFp->has($l->movement_fingerprint));
            $paid = Money::sum($bankLinks->pluck('applied_amount')->all());
            if ($bankLinks->isEmpty()) {
                // Compatibilidad: procesamientos previos a la tabla de vínculos (índice precalculado:
                // antes se recorrían TODOS los movimientos por cada fila ERP — O(ERP × movimientos)).
                foreach ($legacyErpPayments[$e['fingerprint']] ?? [] as $m) {
                    $paid = $paid->plus(Money::of($m->cargo));
                    $bankLinks->push((object) ['movement_fingerprint' => $m->fingerprint, 'applied_amount' => $m->cargo, 'link_kind' => 'conciliacion', 'target_type' => 'erp', 'target_fingerprint' => $e['fingerprint'], 'match_type' => '1:1', 'group_key' => null, 'movement_pending' => 0, 'target_pending' => 0, 'delta_days' => null, 'evidence' => []]);
                }
            }
            $erpPending = Money::of($e['amount'])->minus($paid);
            $status = match (true) {
                $bankLinks->isEmpty() => 'erp',
                $erpPending->isGreaterThan(0) => 'erp_pago_parcial',
                default => 'erp_con_pago_bancario',
            };
            $linkedBank = $bankLinks->map(function ($l) use ($movByFp) {
                $bm = $movByFp->get($l->movement_fingerprint);

                return ['row' => $bm?->source_row, 'account' => $bm?->account_slot, 'amount' => Money::str2($l->applied_amount), 'date' => $bm?->movement_date?->format('Y-m-d'), 'fingerprint' => $l->movement_fingerprint, 'match_type' => $l->match_type];
            })->values()->all();
            $bankDates = array_filter(array_column($linkedBank, 'date'));

            $items[] = [
                'fingerprint' => $e['fingerprint'],
                'source' => 'erp',
                'account_slot' => 'erp',
                'account_label' => 'ERP de gastos',
                'file' => null,
                'source_row' => $e['id'],
                'date' => $e['date'],
                'reference' => null,
                'folio' => $e['folio'],
                'uuid' => null,
                'beneficiary' => null,
                'concept' => $e['concept'],
                'category' => $e['category'],
                'marca' => $e['marca'] ?? null,
                'observations' => $e['observations'],
                'sucursal_raw' => $e['sucursal_raw'],
                'branch_name' => $e['branch_name'] ?? ($e['universe'] === 'corporativo' ? 'CORPORATIVO' : null),
                'branch_kind' => $e['universe'] === 'corporativo' ? 'corporativo' : 'desconocida',
                'cargo' => $e['amount'],
                'abono' => '0.00',
                'in_period' => true,
                'erp' => [],
                'reconciliation_status' => $status === 'erp_pago_parcial' ? 'erp_con_pago_bancario' : $status,
                'reconciliation_message' => match ($status) {
                    'erp' => 'Registro ERP sin pago bancario identificado en los archivos complementarios.',
                    'erp_pago_parcial' => 'Registro ERP con pago bancario PARCIAL: pagado $'.number_format((float) Money::str2($paid), 2).', saldo pendiente de pago $'.number_format((float) Money::str2($erpPending), 2).'. Se reconoce una sola vez, desde aquí.',
                    default => 'Registro ERP conciliado con '.count($linkedBank).' pago(s) bancario(s): se cuenta una sola vez, desde aquí.',
                },
                'auto_treatment' => $c['treatment'],
                'suggested_treatment' => $c['suggested'],
                'rule_code' => $c['rule'],
                'rule_reason' => $c['reason'],
                'treatment' => $treatment,
                'override' => $ov,
                'needs_review' => $treatment === T::PENDIENTE,
                'transfer_pair' => null,
                'detail_lines' => 0,
                'linked_bank' => $linkedBank,
                'erp_universe' => $e['universe'],
                'applied' => '0.00',
                'match_type' => null,
                'match_group' => null,
                'reversal_pair' => null,
                'refund_of' => null,
                'refund_status' => null,
                'noi_employee_id' => $noiLink['employee_id'] ?? null,
                'recognizing_hint' => null,
                'import_status' => 'erp',
                'erp_payment_status' => $status,
                'erp_payment' => ['amount' => Money::str2($e['amount']), 'applied' => Money::str2($paid), 'pending' => Money::str2($erpPending)],
                'recognition' => ['period_id' => $period->id, 'period_code' => $period->code, 'basis' => 'periodo_erp', 'out_of_period' => null],
                'dates' => [
                    'operation' => $e['fecha_captura'] ?? $e['date'],
                    'bank' => $bankDates !== [] ? min($bankDates) : null,
                    'erp_capture' => $e['fecha_captura'] ?? null,
                    'erp_payment' => $e['fecha_pago'] ?? null,
                    'accrual' => null,
                ],
                'links' => array_merge(
                    $bankLinks->map(fn ($l) => $this->publicLink($l, true))->values()->all(),
                    $noiLink ? [['kind' => 'evidencia_noi', 'kind_label' => Dimensions::LINK_KINDS['evidencia_noi'], 'target_type' => 'noi', 'target' => (string) $noiLink['employee_id'],
                        'match_type' => null, 'group_key' => null, 'applied' => '0.00', 'movement_pending' => '0.00', 'target_pending' => '0.00', 'delta_days' => null,
                        'evidence' => ['employee' => $noiLink['name'], 'branch' => $noiLink['branch'], 'operative' => $noiLink['operative'], 'noi_total' => $noiLink['total']]]] : [],
                ),
            ];
        }

        $corp = $this->corpPayroll->forPeriod($period->id);
        if ($corp['upload'] !== null) {
            $this->appendCorporatePayroll($items, $corp, $noiData, $overrides, $period);
        }

        // Reembolsos vinculados: reducen la MISMA línea del gasto reembolsado (si está reconocido).
        $byFp = [];
        foreach ($items as $idx => $i) {
            $byFp[$i['fingerprint']] = $idx;
        }
        foreach ($items as &$i) {
            $i['treatment_source'] = $i['override'] ? 'manual' : (($i['concept_rule_id'] ?? null) ? 'catalogo' : 'regla');
            // Devolución de requisición (01-dic-2026): reduce el gasto de la sucursal de su requisición.
            if (($i['refund']['target_branch'] ?? null) && $i['treatment'] === T::OPEX_SUCURSAL) {
                $i['branch_name'] = $i['refund']['target_branch'];
            }
            if (! $i['override'] && $i['rule_code'] === 'devolucion_req_aplicada' && $i['refund_of'] !== null) {
                $i['treatment_source'] = 'reembolso';
                $target = isset($byFp[$i['refund_of']]) ? $items[$byFp[$i['refund_of']]] : null;
                if ($target !== null && T::affectsStatement($target['treatment']) && $target['treatment'] !== T::INGRESO_NO_OPERATIVO) {
                    $i['treatment'] = $target['treatment'];
                    $i['branch_name'] = $target['branch_name'] ?? $i['branch_name'];
                } elseif ($target !== null) {
                    // La requisición está en el periodo pero no se reconoce (pendiente/fuera): no se reduce.
                    $i['treatment'] = T::PENDIENTE;
                    $i['needs_review'] = true;
                    $i['treatment_source'] = 'regla';
                    $i['rule_reason'] .= ' El gasto vinculado no está reconocido en el ER (pendiente o fuera de él): la devolución queda pendiente.';
                }

                continue;
            }
            if ($i['override'] || $i['rule_code'] !== 'reembolso_vinculado' || $i['refund_of'] === null) {
                continue;
            }
            $target = isset($byFp[$i['refund_of']]) ? $items[$byFp[$i['refund_of']]] : null;
            if ($target && $target['in_period'] && T::affectsStatement($target['treatment']) && $target['treatment'] !== T::INGRESO_NO_OPERATIVO) {
                $i['treatment'] = $target['treatment'];
                $i['needs_review'] = false;
                $i['treatment_source'] = 'reembolso';
                $i['rule_reason'] .= ' Reduce: '.T::label($target['treatment']).' (folio '.($target['folio'] ?? '—').').';
                if ($i['branch_name'] === null || $target['source'] === 'erp') {
                    $i['branch_name'] = $target['branch_name'];
                }
            } else {
                $i['rule_reason'] .= ' El gasto vinculado no está reconocido en el ER (pendiente o fuera de él): el reembolso queda pendiente.';
            }
        }
        unset($i);

        $creditSplits = ConceptCatalogService::available() ? app(ConceptCatalogService::class)->splits() : [];
        $typeCtx = $this->conceptTypeContext();
        foreach ($items as &$i) {
            // «Ya considerado» parcial (25-nov-2026): esa parte queda fuera del ER y el resto toma el tratamiento.
            $this->applyConsidered($i);
            // Pago de crédito con reparto interés/capital definido en el catálogo (02-dic-2026).
            $this->applyCreditSplit($i, $creditSplits);
            // Tipo de gasto/ingreso (02-dic-2026): la línea del ER se agrupa por tipo.
            $i['concept_type'] = $this->conceptTypeOf($i, $typeCtx);
            $i['impact'] = $this->impact($i);
            $i['amounts'] = $this->allocation($i);
            $i['parts'] = $this->parts($i);
            $i['dimensions_raw'] = Dimensions::derive([
                'source' => $i['source'],
                'in_period' => $i['in_period'],
                'treatment' => $i['treatment'],
                'reconciliation_status' => $i['source'] === 'erp' ? $i['erp_payment_status'] : $i['reconciliation_status'],
                'applied' => $i['applied'],
                'classifiable' => $i['amounts']['classifiable'],
                'has_override' => $i['override'] !== null,
                'recognizing_hint' => $i['recognizing_hint'],
                'import' => $i['import_status'],
            ]);
            // Control total: estado (completado/pendiente/repetido/fuera) y señales de concepto a revisar.
            $i['control'] = $controlSvc->itemControl($i);
            // Indicadores de la pantalla de conciliación (devoluciones, aportaciones, acreedores…).
            $i['conciliation_tags'] = ConciliationIndicators::tags($i);
        }
        unset($i);

        return [
            'items' => $items,
            'file_control' => $fileControl,
            'corp_payroll' => $corp,
            'noi' => $noiData,
            'current_erp_signature' => $currentErpSignature,
            'active_upload_totals' => $activeUploadTotals,
            'active_uploads' => $activeUploads,
            'linked_applied' => $linkedApplied,
        ];
    }

    /**
     * NOI de corporativo (fuente propia del ER) → un item por colaborador, categoría Nómina corporativa.
     *
     * Regla de NO doble conteo (se documenta en el dataset y se marca en validación):
     *  1. Colaborador del NOI de corporativo que también está en el NOI de sucursales de Carga de
     *     archivos (misma llave de nombre): Radiografía ya suma TODO ese NOI al consolidado ⇒ el item
     *     queda «Ya incluido en Radiografía» y NO se suma (se puede reclasificar con motivo).
     *  2. Pago de banco/ERP clasificado como Nómina corporativa que NOMBRA a un colaborador del NOI de
     *     corporativo: es el pago de un costo ya reconocido ⇒ pasa a «Requiere revisión» con sugerencia
     *     «Ya incluido en el NOI de corporativo» (no suma hasta que una persona lo confirme).
     *  3. Resto de nómina corporativa desde banco/ERP (sin nombre): se conserva, pero se lista como
     *     diferencia que bloquea la aprobación hasta confirmarla manualmente (no es el mismo pago).
     *
     * @param  list<array<string,mixed>>  $items  items del periodo (se modifican por referencia)
     * @param  array  $corp  NOI de corporativo (CorporatePayrollRepository::forPeriod)
     * @param  array  $noiData  NOI de sucursales del universo
     * @param  array  $overrides  clasificaciones manuales vigentes por huella
     * @param  Period  $period  periodo
     */
    private function appendCorporatePayroll(array &$items, array $corp, array $noiData, array $overrides, Period $period): void
    {
        // 02-dic-2026: «NOI fiscal» + «NOI» se suman por colaborador; el item guarda el desglose.
        $files = implode(' + ', array_map(fn ($u) => $u->original_name, array_values(array_filter($corp['uploads'] ?? ['noi' => $corp['upload']]))));
        $corpIndex = ['employees' => [], 'ambiguous_keys' => []];
        foreach ($corp['employees'] as $emp) {
            if (str_contains($emp['key'], ' ')) {
                $corpIndex['employees'][$emp['key']] = ['employee_id' => 0, 'name' => $emp['name'], 'branch' => 'CORPORATIVO', 'operative' => false, 'total' => $emp['percepciones']];
            }
        }

        // (2) Pagos de banco/ERP que nombran a un colaborador del NOI de corporativo.
        foreach ($items as &$i) {
            if ($i['override'] !== null || $i['treatment'] !== T::NOMINA_CORPORATIVA || ! in_array($i['source'], ['banco', 'erp'], true)) {
                continue;
            }
            $text = trim(implode(' ', array_filter([$i['beneficiary'] ?? null, $i['concept'] ?? null, $i['observations'] ?? null])));
            $match = NoiPayrollRepository::match($corpIndex, $i['beneficiary'] ?? null);
            if ($match['status'] === 'ninguno') {
                $match = NoiPayrollRepository::match($corpIndex, $text, true);
            }
            if ($match['status'] === 'ninguno') {
                continue;
            }
            $i['treatment'] = T::PENDIENTE;
            $i['needs_review'] = true;
            $i['suggested_treatment'] = T::CUBIERTO_NOI_CORPORATIVO;
            $i['rule_code'] = 'nomina_corporativa_en_noi_corporativo';
            $i['rule_reason'] = 'El pago nombra a '.$match['employee']['name'].', colaborador del NOI de corporativo cuyo costo ya se reconoce desde ese NOI. Confirme si es el mismo pago (entonces «Ya incluido en el NOI de corporativo») o un pago adicional antes de sumarlo: la nómina nunca se cuenta dos veces.';
        }
        unset($i);

        $end = $period->end_date->format('Y-m-d');
        foreach ($corp['employees'] as $emp) {
            $fp = 'noicorp:'.sha1($emp['key']);
            $inBranchNoi = str_contains($emp['key'], ' ') ? NoiPayrollRepository::match($noiData, $emp['name']) : ['status' => 'ninguno', 'employee' => null];
            $overlap = $inBranchNoi['status'] !== 'ninguno' ? $inBranchNoi['employee'] : null;
            $auto = $overlap ? T::CUBIERTO_RADIOGRAFIA : T::NOMINA_CORPORATIVA;
            $ov = $overrides[$fp] ?? null;
            $treatment = $ov['treatment'] ?? $auto;
            $items[] = [
                'fingerprint' => $fp,
                'source' => 'noi_corp',
                'account_slot' => 'noi_corporativo',
                'account_label' => 'NOI de corporativo',
                'file' => $files,
                'source_row' => 0,
                'date' => $end,
                'reference' => $emp['code'] ? 'Clave '.$emp['code'] : null,
                'folio' => null,
                'uuid' => null,
                'beneficiary' => $emp['name'],
                'concept' => 'Nómina NOI de corporativo · '.$emp['name'],
                'category' => 'Nómina corporativa (NOI de corporativo)',
                'observations' => $emp['lines'].' concepto(s) · percepciones $'.number_format((float) $emp['percepciones'], 2)
                    .' (NOI fiscal $'.number_format((float) ($emp['percepciones_fiscal'] ?? '0'), 2).' + NOI $'.number_format((float) ($emp['percepciones_noi'] ?? $emp['percepciones']), 2).')'
                    .' · deducciones $'.number_format((float) $emp['deducciones'], 2).' (las deducciones no se suman: el costo es la percepción)',
                'sucursal_raw' => 'CORPORATIVO',
                'branch_name' => 'CORPORATIVO',
                'branch_kind' => 'corporativo',
                'cargo' => $emp['percepciones'],
                'abono' => '0.00',
                'in_period' => true,
                'erp' => [],
                'reconciliation_status' => 'noi_corporativo',
                'reconciliation_message' => $overlap
                    ? 'También está en el NOI de sucursales de Carga de archivos ('.($overlap['branch'] ?? 'sin sucursal').', $'.number_format((float) $overlap['total'], 2).'): Radiografía ya lo suma; no se cuenta otra vez.'
                    : 'Costo de nómina del NOI de corporativo (Σ percepciones). Se reconoce una sola vez, desde aquí.',
                'auto_treatment' => $auto,
                'suggested_treatment' => null,
                'rule_code' => $overlap ? 'nomina_corporativa_ya_en_noi_sucursales' : 'nomina_noi_corporativo',
                'rule_reason' => $overlap
                    ? 'El colaborador '.$emp['name'].' también aparece en el NOI de sucursales del periodo; Radiografía ya incluye ese NOI en el consolidado. Sumarlo desde el NOI de corporativo lo duplicaría.'
                    : 'Percepciones del colaborador en el NOI de corporativo: categoría Nómina corporativa del OPEX.',
                'treatment' => $treatment,
                'override' => $ov,
                'needs_review' => $treatment === T::PENDIENTE,
                'transfer_pair' => null,
                'detail_lines' => (int) $emp['lines'],
                'payroll_split' => ['fiscal' => $emp['percepciones_fiscal'] ?? '0.00', 'noi' => $emp['percepciones_noi'] ?? $emp['percepciones']],
                'linked_bank' => [],
                'applied' => '0.00',
                'match_type' => null,
                'match_group' => null,
                'reversal_pair' => null,
                'refund_of' => null,
                'refund_status' => null,
                'noi_employee_id' => $overlap['employee_id'] ?? null,
                'recognizing_hint' => $overlap ? 'noi' : null,
                'import_status' => 'noi_corporativo',
                'recognition' => ['period_id' => $period->id, 'period_code' => $period->code, 'basis' => 'periodo_noi', 'out_of_period' => null],
                'dates' => ['operation' => $end, 'bank' => null, 'erp_capture' => null, 'erp_payment' => null, 'accrual' => $end],
                'links' => [],
            ];
        }
    }

    /**
     * Vínculo de conciliación en formato público. Con $inverse=true se presenta desde el lado
     * ERP (el destino es el movimiento bancario).
     *
     * @param  object  $l  fila de estado_resultados_reconciliation_links (o equivalente legado)
     * @param  bool  $inverse  invertir origen/destino
     * @return array<string, mixed>
     */
    private function publicLink(object $l, bool $inverse): array
    {
        $evidence = is_array($l->evidence ?? null) ? $l->evidence : (json_decode((string) ($l->evidence ?? ''), true) ?: []);

        return [
            'kind' => $l->link_kind,
            'kind_label' => Dimensions::LINK_KINDS[$l->link_kind] ?? $l->link_kind,
            'target_type' => $inverse ? 'banco' : $l->target_type,
            'target' => $inverse ? $l->movement_fingerprint : $l->target_fingerprint,
            'match_type' => $l->match_type,
            'group_key' => $l->group_key,
            'applied' => Money::str2($l->applied_amount),
            'movement_pending' => Money::str2($l->movement_pending ?? 0),
            'target_pending' => Money::str2($l->target_pending ?? 0),
            'delta_days' => $l->delta_days !== null ? (int) $l->delta_days : null,
            'evidence' => $evidence,
        ];
    }

    /**
     * «Ya considerado» parcial: toma el importe de la clasificación manual vigente y lo deja en el
     * item (considered, del lado del cargo si lo hay; si no, del abono). Nunca más que lo
     * clasificable (bruto − conciliado con ERP): si una conciliación posterior lo redujo, se topa y
     * se marca considered_capped (el resto nunca queda negativo ni se pierde un centavo).
     *
     * @param  array  $i  item interno (por referencia)
     */
    private function applyConsidered(array &$i): void
    {
        $ov = $i['override'] ?? null;
        $i['considered'] = '0.00';
        $i['considered_reason'] = $ov['considered_reason'] ?? null;
        $i['considered_treatment'] = null;
        $i['considered_capped'] = false;
        if ($ov === null || ($ov['considered_amount'] ?? null) === null || ! $i['in_period'] || $i['source'] === 'noi_corp') {
            return;
        }
        $max = Money::of($i['cargo'])->plus(Money::of($i['abono']))->minus(Money::of($i['applied'] ?? '0'));
        $amount = Money::of($ov['considered_amount']);
        if ($amount->isGreaterThan($max)) {
            $amount = $max->isNegative() ? BigDecimal::zero() : $max;
            $i['considered_capped'] = true;
        }
        if (! $amount->isPositive()) {
            return;
        }
        $i['considered'] = Money::str2($amount);
        $i['considered_treatment'] = T::consideredTreatment($i['considered_reason']);
    }

    /**
     * Pago de crédito clasificado por una regla del catálogo con reparto interés/capital
     * (02-dic-2026): la parte de interés/comisión pasa a «Gasto financiero» (EBT) y el capital
     * queda fuera del ER con el MISMO mecanismo que «Ya considerado» parcial (cada peso en un solo
     * destino, Σ = bruto). Lo manual siempre gana: con clasificación manual no se reparte.
     *
     * @param  array  $i  item interno (por referencia)
     * @param  array<int, array{mode:string, value:string, name:string}>  $splits  ConceptCatalogService::splits()
     */
    private function applyCreditSplit(array &$i, array $splits): void
    {
        $i['credit_split'] = null;
        $ruleId = $i['concept_rule_id'] ?? null;
        if ($ruleId === null || ! isset($splits[$ruleId]) || $i['override'] !== null || ! $i['in_period']
            || $i['source'] !== 'banco' || $i['treatment'] !== T::CAPITAL_DEUDA || ! Money::of($i['cargo'])->isPositive()) {
            return;
        }
        $classifiable = Money::of($i['cargo'])->minus(Money::of($i['applied'] ?? '0'));
        $financial = Money::of(ConceptCatalogService::financialPart($splits[$ruleId], Money::str2($classifiable)));
        if (! $financial->isPositive()) {
            return;
        }
        $capital = $classifiable->minus($financial);
        $split = $splits[$ruleId];
        $i['treatment'] = T::GASTO_FINANCIERO;
        $i['needs_review'] = false;
        $i['considered'] = Money::str2($capital->isPositive() ? $capital : BigDecimal::zero());
        $i['considered_reason'] = null;
        $i['considered_treatment'] = $capital->isPositive() ? T::CAPITAL_DEUDA : null;
        $i['considered_capped'] = false;
        $i['credit_split'] = [
            'rule_id' => $ruleId, 'rule_name' => $split['name'], 'mode' => $split['mode'], 'value' => $split['value'],
            'label' => ConceptCatalogService::splitLabel($split['mode'], $split['value']),
            'financial' => Money::str2($financial), 'capital' => Money::str2($capital->isPositive() ? $capital : BigDecimal::zero()),
        ];
        $i['rule_reason'] = rtrim((string) $i['rule_reason']).' Reparto del pago: $'.number_format((float) Money::str2($financial), 2)
            .' de interés/comisión a «Gasto financiero» (EBT) y $'.number_format((float) $i['credit_split']['capital'], 2).' de capital (fuera del ER).';
    }

    /**
     * Destinos del importe BRUTO de un item para el cuadre (Σ partes = bruto, al centavo):
     *  - fuera de periodo: todo a «Fuera del periodo»;
     *  - parte conciliada con un ERP que TAMBIÉN está en el dataset (fuera de Radiografía): es el
     *    mismo gasto que ya cuenta desde la fila ERP ⇒ overlap (el cuadre la descuenta: no se repite);
     *  - resto conciliado (ERP de Radiografía) ⇒ «Conciliado con ERP»;
     *  - «Ya considerado» parcial ⇒ su tratamiento; reconocido / pendiente / excluido ⇒ el tratamiento vigente.
     *
     * @param  array  $i  item interno con amounts
     * @return list<array{key:string, amount:string, side:string, overlap?:bool}>
     */
    private function parts(array $i): array
    {
        $a = $i['amounts'];
        $side = Money::of($i['cargo'])->isPositive() ? 'cargo' : 'abono';
        if (! $i['in_period']) {
            return [['key' => T::FUERA_PERIODO, 'amount' => $a['gross'], 'side' => $side]];
        }
        $out = [];
        $push = function (string $key, BigDecimal|string $amount, bool $overlap = false) use (&$out, $side) {
            if (Money::of($amount)->isPositive()) {
                $out[] = ['key' => $key, 'amount' => Money::str2($amount), 'side' => $side] + ($overlap ? ['overlap' => true] : []);
            }
        };
        $conciliated = Money::of($a['conciliated']);
        if ($conciliated->isPositive()) {
            $outsideErp = Money::sum(array_map(fn ($l) => $l['applied'], array_filter((array) ($i['links'] ?? []),
                fn ($l) => ($l['kind'] ?? null) === 'conciliacion' && ($l['evidence']['erp_universe'] ?? null) !== 'radiografia')));
            $overlap = $outsideErp->isGreaterThan($conciliated) ? $conciliated : $outsideErp;
            $push(T::CONCILIADO_ERP, $overlap, true);
            $push(T::CONCILIADO_ERP, $conciliated->minus($overlap));
        }
        if (($i['considered_treatment'] ?? null) !== null) {
            $push($i['considered_treatment'], $a['considered']);
        }
        $push($i['treatment'], $a['recognized']);
        $push(T::PENDIENTE, $a['pending']);
        $push($i['treatment'], Money::of($a['excluded'])->minus(Money::of($a['considered'] ?? '0')));

        return $out;
    }

    /** Subgrupo de «Fuera del ER» para el cuadre. */
    public const CUADRE_OUTSIDE = [
        'ya_considerado' => ['label' => 'Ya considerado', 'treatments' => [T::CUBIERTO_RADIOGRAFIA, T::CUBIERTO_NOI_CORPORATIVO, T::YA_CONSIDERADO, T::CONCILIADO_ERP]],
        'internos' => ['label' => 'Internos', 'treatments' => [T::TRANSFERENCIA_INTERNA, T::REVERSO, T::DUPLICADO]],
        'capital' => ['label' => 'Capital e inversión', 'treatments' => [T::CAPEX, T::CAPITAL_DEUDA]],
        'balance' => ['label' => 'Balance y terceros', 'treatments' => [T::BALANCE, T::RECUPERABLE, T::PUENTE_TERCEROS]],
        'periodo' => ['label' => 'Otro periodo', 'treatments' => [T::FUERA_PERIODO]],
    ];

    /**
     * Cuadre de gastos e ingresos del periodo (todos los items: banco + ERP fuera de Radiografía +
     * NOI de corporativo). Universo = Σ bruto − pagos del banco que son el mismo gasto de una fila
     * ERP del dataset (se cuentan una vez). Cada peso del universo cae en UNA categoría
     * (tratamiento); la diferencia Σ categorías − universo debe ser \.00.
     *
     * @param  array  $items  items internos con parts
     * @return array<string, mixed>
     */
    private function cuadre(array $items): array
    {
        $imported = BigDecimal::zero();
        $overlap = BigDecimal::zero();
        $cats = [];
        $sides = ['cargo' => BigDecimal::zero(), 'abono' => BigDecimal::zero()];
        foreach ($items as $i) {
            $imported = $imported->plus(Money::of($i['amounts']['gross']));
            $seen = [];
            foreach ($i['parts'] as $p) {
                $amount = Money::of($p['amount']);
                if ($p['overlap'] ?? false) {
                    $overlap = $overlap->plus($amount);

                    continue;
                }
                $k = $p['key'];
                $cats[$k] ??= ['key' => $k, 'count' => 0, 'cargos' => BigDecimal::zero(), 'abonos' => BigDecimal::zero()];
                if (! isset($seen[$k])) {
                    $cats[$k]['count']++;
                    $seen[$k] = true;
                }
                $cats[$k][$p['side'] === 'cargo' ? 'cargos' : 'abonos'] = $cats[$k][$p['side'] === 'cargo' ? 'cargos' : 'abonos']->plus($amount);
                $sides[$p['side']] = $sides[$p['side']]->plus($amount);
            }
        }
        $kindOf = fn (string $t) => match (true) {
            $t === T::PENDIENTE => 'pendiente',
            in_array($t, T::WITHDRAWALS, true) => 'retiros',
            T::group($t) === 'er' => 'er',
            default => 'fuera',
        };
        $outsideOf = function (string $t): ?string {
            foreach (self::CUADRE_OUTSIDE as $key => $g) {
                if (in_array($t, $g['treatments'], true)) {
                    return $key;
                }
            }

            return T::group($t) === 'fuera' ? 'balance' : null;
        };
        $byKind = ['er' => BigDecimal::zero(), 'retiros' => BigDecimal::zero(), 'fuera' => BigDecimal::zero(), 'pendiente' => BigDecimal::zero()];
        $outside = array_map(fn ($g) => BigDecimal::zero(), self::CUADRE_OUTSIDE);
        $categories = [];
        foreach ($cats as $k => $cat) {
            $total = $cat['cargos']->plus($cat['abonos']);
            $kind = $kindOf($k);
            $byKind[$kind] = $byKind[$kind]->plus($total);
            $sub = $kind === 'fuera' ? $outsideOf($k) : null;
            if ($sub !== null) {
                $outside[$sub] = $outside[$sub]->plus($total);
            }
            $categories[] = [
                'key' => $k, 'label' => T::label($k), 'kind' => $kind, 'outside' => $sub, 'line' => T::line($k),
                'assignable' => T::isAssignable($k), 'count' => $cat['count'],
                'cargos' => Money::str2($cat['cargos']), 'abonos' => Money::str2($cat['abonos']), 'total' => Money::str2($total),
            ];
        }
        $universe = $imported->minus($overlap);
        $sum = Money::sum(array_column($categories, 'total'));
        $diff = $sum->minus($universe);

        return [
            'imported' => Money::str2($imported),
            'overlap' => Money::str2($overlap),
            'universe' => Money::str2($universe),
            'ingresos' => Money::str2($sides['abono']),
            'gastos' => Money::str2($sides['cargo']),
            'by_kind' => array_map(fn ($v) => Money::str2($v), $byKind),
            'outside' => array_map(fn ($k) => ['key' => $k, 'label' => self::CUADRE_OUTSIDE[$k]['label'], 'amount' => Money::str2($outside[$k])], array_keys(self::CUADRE_OUTSIDE)),
            'sum_categories' => Money::str2($sum),
            'difference' => Money::str2($diff),
            'ok' => Money::isZeroCents($diff),
            'categories' => $categories,
        ];
    }

    /** Parte «ya considerada» del lado del cargo (si el movimiento tiene cargo) o del abono. */
    private function consideredSide(array $item, string $side): BigDecimal
    {
        $amount = Money::of($item['considered'] ?? '0');
        $onCargo = Money::of($item['cargo'])->isPositive();

        return ($side === 'cargo') === $onCargo ? $amount : BigDecimal::zero();
    }

    /** Porción de cargo que NO quedó cubierta por la conciliación con ERP ni «ya considerada» (lo único clasificable). */
    private function classifiableCargo(array $item): BigDecimal
    {
        return Money::of($item['cargo'])->minus(Money::of($item['applied'] ?? '0'))->minus($this->consideredSide($item, 'cargo'));
    }

    /** Porción de abono que no quedó «ya considerada». */
    private function classifiableAbono(array $item): BigDecimal
    {
        return Money::of($item['abono'])->minus($this->consideredSide($item, 'abono'));
    }

    /** Importe con el que un item afecta su línea (gasto: cargo − abono; ingreso: abono − cargo), sin la parte conciliada ni la ya considerada. */
    private function signedAmount(array $item): BigDecimal
    {
        $cargo = $this->classifiableCargo($item);
        $abono = $this->classifiableAbono($item);

        return $item['treatment'] === T::INGRESO_NO_OPERATIVO ? $abono->minus($cargo) : $cargo->minus($abono);
    }

    /**
     * Cómo afecta el item al estado: suma a la línea de su tratamiento sólo si el tratamiento tiene
     * línea, está dentro del periodo y queda importe no conciliado; si todo está conciliado con
     * ERP no suma (se reconoce una sola vez, desde el ERP).
     *
     * @param  array  $item  item interno
     * @return array{included:bool, line:?string, amount:string, text:string}
     */
    private function impact(array $item): array
    {
        $t = $item['treatment'];
        $line = T::line($t);
        $classifiable = $this->classifiableCargo($item)->plus($this->classifiableAbono($item));
        if ($line !== null && $item['in_period'] && ! Money::isZeroCents($classifiable)) {
            return [
                'included' => true,
                'line' => $line,
                'amount' => Money::str2($this->signedAmount($item)),
                'text' => 'Suma a: '.T::label($t).($item['treatment_source'] === 'reembolso' ? ' (reembolso: reduce la línea)' : ''),
            ];
        }

        return [
            'included' => false,
            'line' => null,
            'amount' => '0.00',
            'text' => $line !== null && $item['in_period']
                ? 'No suma: el importe ya está conciliado con el ERP (se reconoce una sola vez, desde el ERP).'
                : 'No suma: '.T::label($t),
        ];
    }

    /**
     * Partición del importe BRUTO (cargo + abono) del item: cada peso queda en exactamente un destino.
     *
     * @return array{gross:string, conciliated:string, recognized:string, excluded:string, pending:string, out_of_period:string, classifiable:string}
     */
    private function allocation(array $item): array
    {
        $gross = Money::of($item['cargo'])->plus(Money::of($item['abono']));
        $parts = ['conciliated' => BigDecimal::zero(), 'recognized' => BigDecimal::zero(), 'excluded' => BigDecimal::zero(), 'pending' => BigDecimal::zero(), 'out_of_period' => BigDecimal::zero()];
        $considered = Money::of($item['considered'] ?? '0');
        $classifiable = $gross->minus(Money::of($item['applied'] ?? '0'))->minus($considered);
        if (! $item['in_period']) {
            $parts['out_of_period'] = $gross;
            $considered = BigDecimal::zero();
        } else {
            $parts['conciliated'] = Money::of($item['applied'] ?? '0');
            // La parte «ya considerada» queda fuera del ER (excluida con justificación).
            $parts['excluded'] = $considered;
            $dest = match (true) {
                $item['impact']['included'] => 'recognized',
                $item['treatment'] === T::PENDIENTE => 'pending',
                default => 'excluded',
            };
            $parts[$dest] = $parts[$dest]->plus($classifiable);
        }

        return ['gross' => Money::str2($gross)] + array_map(fn ($v) => Money::str2($v), $parts)
            + ['classifiable' => Money::str2($classifiable), 'considered' => Money::str2($considered)];
    }

    /**
     * ¿El item pertenece al alcance? Consolidado: todos. Sucursal: sólo OPEX/nómina de sucursal
     * cuya sucursal coincide (sin distinguir mayúsculas).
     *
     * @param  array  $item  item interno
     * @param  string  $scope  alcance
     */
    private function inScope(array $item, string $scope): bool
    {
        if ($scope === self::CONSOLIDADO) {
            return true;
        }

        return in_array($item['treatment'], [T::OPEX_SUCURSAL, T::NOMINA_SUCURSAL], true)
            && mb_strtoupper((string) $item['branch_name']) === mb_strtoupper($scope);
    }

    /**
     * Σ importe con signo (signedAmount) de los items dentro del periodo con esos tratamientos.
     *
     * @param  array  $items  items
     * @param  list<string>  $treatments  tratamientos a sumar
     */
    private function sumTreatment(array $items, array $treatments): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($items as $i) {
            if ($i['in_period'] && in_array($i['treatment'], $treatments, true)) {
                $total = $total->plus($this->signedAmount($i));
            }
        }

        return $total;
    }

    /**
     * Número de items dentro del periodo con esos tratamientos (para mostrar líneas en $0).
     *
     * @param  array  $items  items
     * @param  list<string>  $treatments  tratamientos
     */
    private function countTreatment(array $items, array $treatments): int
    {
        return count(array_filter($items, fn ($i) => $i['in_period'] && in_array($i['treatment'], $treatments, true)));
    }

    /**
     * Agrupa los items con esos tratamientos en líneas por origen: ERP por categoría, NOI de
     * corporativo, bancos por concepto del catálogo, o «pagos complementarios». Ordenado de mayor
     * a menor importe.
     *
     * @param  array  $items  items
     * @param  list<string>  $treatments  tratamientos
     * @return array<string, array{0:string,1:BigDecimal,2:string}> clave ⇒ [etiqueta, importe, fuente]
     */
    private function groupBySourceCategory(array $items, array $treatments): array
    {
        $groups = [];
        foreach ($items as $i) {
            if (! $i['in_period'] || ! in_array($i['treatment'], $treatments, true)) {
                continue;
            }
            if ($i['source'] === 'erp') {
                $key = 'erp|'.($i['category'] ?: 'Sin categoría');
                $label = 'ERP · '.($i['category'] ?: 'Sin categoría');
                $source = 'ERP de gastos (sucursal CORPORATIVO)';
            } elseif ($i['source'] === 'noi_corp') {
                $key = 'noi_corp';
                $label = 'NOI de corporativo (percepciones del personal de Corporativo)';
                $source = 'NOI de corporativo (Estado de Resultados → Fuentes)';
            } elseif (($i['concept_type'] ?? null) !== null) {
                // Tipo de gasto/ingreso (02-dic-2026): una línea por tipo, con el nombre del tipo.
                [$key, $label, $source] = $this->typeLineKey($i['concept_type']);
            } elseif (($i['treatment_source'] ?? null) === 'catalogo' && ($i['concept_label'] ?? null)) {
                // Catálogo de conceptos: cada concepto del usuario es su propia línea.
                $key = 'banco|concepto:'.$i['concept_rule_id'];
                $label = 'Bancos · '.$i['concept_label'];
                $source = 'Estados de cuenta · Catálogo de conceptos';
            } else {
                $key = 'banco';
                $label = 'Pagos complementarios (estados de cuenta)';
                $source = 'Estados de cuenta complementarios';
            }
            $groups[$key] ??= [$label, BigDecimal::zero(), $source];
            $groups[$key][1] = $groups[$key][1]->plus($this->signedAmount($i));
        }
        uasort($groups, fn ($a, $b) => $b[1]->compareTo($a[1]));

        return $groups;
    }

    /**
     * Tipos de gasto/ingreso vigentes y a qué tipo apunta cada regla del catálogo (02-dic-2026).
     * Sin la migración de tipos: vacío (todo como antes).
     *
     * @return array{types: array<int, array<string,mixed>>, rules: array<int,int>}
     */
    private function conceptTypeContext(): array
    {
        if (! ConceptTypeService::available() || ! Schema::hasColumn('estado_resultados_concept_rules', 'concept_type_id')) {
            return ['types' => [], 'rules' => []];
        }

        return [
            'types' => app(ConceptTypeService::class)->lookup(),
            // Con borradas: un movimiento procesado por una regla luego borrada conserva su tipo hasta reprocesar.
            'rules' => EstadoResultadosConceptRule::withTrashed()->whereNotNull('concept_type_id')->pluck('concept_type_id', 'id')
                ->map(fn ($v) => (int) $v)->all(),
        ];
    }

    /**
     * Tipo de gasto/ingreso de un movimiento bancario: el de su clasificación manual (si la tiene;
     * lo manual gana aunque no tenga tipo) o el de la regla del catálogo que lo clasificó. Los pagos
     * de crédito repartidos conservan su línea propia.
     *
     * @param  array  $i  item interno
     * @param  array{types: array<int, array<string,mixed>>, rules: array<int,int>}  $ctx  conceptTypeContext()
     * @return array{id:int, name:string, kind:string}|null
     */
    private function conceptTypeOf(array $i, array $ctx): ?array
    {
        if ($ctx['types'] === [] || $i['source'] !== 'banco' || ($i['credit_split'] ?? null) !== null) {
            return null;
        }
        $id = match (true) {
            $i['override'] !== null => $i['override']['concept_type_id'] ?? null,
            ($i['treatment_source'] ?? null) === 'catalogo' && ($i['concept_rule_id'] ?? null) !== null => $ctx['rules'][(int) $i['concept_rule_id']] ?? null,
            default => null,
        };
        $type = $id !== null ? ($ctx['types'][(int) $id] ?? null) : null;

        return $type === null ? null : ['id' => $type['id'], 'name' => $type['name'], 'kind' => $type['kind']];
    }

    /**
     * Clave, etiqueta y fuente de la línea del ER de un tipo de gasto/ingreso.
     *
     * @param  array{id:int, name:string}  $type  tipo del movimiento
     * @return array{0:string, 1:string, 2:string}
     */
    private function typeLineKey(array $type): array
    {
        return ['banco|tipo:'.$type['id'], $type['name'], 'Estados de cuenta · tipo «'.$type['name'].'»'];
    }

    /**
     * Líneas del ER por tipo de gasto/ingreso para esos tratamientos (sólo movimientos con tipo),
     * de mayor a menor importe, con su total y número de movimientos (el resto queda en la línea
     * genérica de siempre).
     *
     * @param  array  $items  items del alcance
     * @param  list<string>  $treatments  tratamientos
     * @param  string  $prefix  prefijo de la clave de línea
     * @param  string|null  $hint  ayuda de la línea
     * @return array{lines: list<array<string,mixed>>, total: BigDecimal, count: int}
     */
    private function typedLines(array $items, array $treatments, string $prefix, ?string $hint = null): array
    {
        $groups = [];
        $total = BigDecimal::zero();
        $count = 0;
        foreach ($items as $i) {
            if (! $i['in_period'] || ($i['concept_type'] ?? null) === null || ! in_array($i['treatment'], $treatments, true)) {
                continue;
            }
            [$key, $label, $source] = $this->typeLineKey($i['concept_type']);
            $amount = $this->signedAmount($i);
            $groups[$key] ??= [$label, BigDecimal::zero(), $source];
            $groups[$key][1] = $groups[$key][1]->plus($amount);
            $total = $total->plus($amount);
            $count++;
        }
        uasort($groups, fn ($a, $b) => $b[1]->compareTo($a[1]));

        return [
            'lines' => array_values(array_map(fn ($k, $g) => $this->line($prefix.md5($k), $g[0], $g[1], $g[2], $hint), array_keys($groups), $groups)),
            'total' => $total,
            'count' => $count,
        ];
    }

    // ───────────────────────────────────────────────────────────────────
    // Estructura del estado
    // ───────────────────────────────────────────────────────────────────

    /**
     * Línea interna del estado (importe aún en BigDecimal; statement() lo formatea).
     *
     * @param  string  $key  clave estable de la línea
     * @param  string  $label  etiqueta
     * @param  BigDecimal  $amount  importe
     * @param  string  $source  fuente mostrada
     * @param  string|null  $hint  ayuda/explicación
     * @param  string|null  $state  estado del ajuste (si aplica)
     * @return array<string, mixed>
     */
    private function line(string $key, string $label, BigDecimal $amount, string $source, ?string $hint = null, ?string $state = null): array
    {
        return ['key' => $key, 'label' => $label, 'amount_raw' => $amount, 'source' => $source, 'hint' => $hint, 'state' => $state];
    }

    /**
     * Línea de un ajuste contable: importe sólo si está «capturado» (sin información y confirmado
     * cero valen 0); la ayuda explica el estado, el origen (tabla de amortización) y la diferencia
     * contra la tabla cuando hay captura manual.
     *
     * @param  array  $adj  ajuste de AdjustmentService::forPeriod
     * @param  string  $prefix  prefijo para la etiqueta
     * @return array<string, mixed>
     */
    private function adjLine(array $adj, string $prefix = ''): array
    {
        $amount = $adj['state'] === AdjustmentService::CAPTURADO ? Money::of($adj['amount']) : BigDecimal::zero();
        $hint = match ($adj['state']) {
            AdjustmentService::SIN_INFORMACION => 'Sin información: no se asume $0. Capture el importe o confirme $0 en Ajustes.',
            AdjustmentService::CONFIRMADO_CERO => 'Confirmado en $0.00'.($adj['updated_by'] ? ' por '.$adj['updated_by'] : '').'.',
            default => 'Capturado'.($adj['updated_by'] ? ' por '.$adj['updated_by'] : '').($adj['notes'] ? ' · '.$adj['notes'] : ''),
        };
        // Intereses de crédito alimentados por la tabla de amortización (sólo el interés; el capital no entra).
        $fromTable = ($adj['origin'] ?? null) === 'tabla_amortizacion';
        if ($fromTable) {
            $hint = (string) ($adj['notes'] ?? 'Interés según la tabla de amortización.');
        } elseif (isset($adj['amortization']['difference']) && $adj['amortization']['difference'] !== null && ! Money::isZeroCents($adj['amortization']['difference'])) {
            $hint .= ' · Difiere de la tabla de amortización en $'.number_format((float) $adj['amortization']['difference'], 2).' (tabla: $'.number_format((float) ($adj['amortization']['amount'] ?? $adj['amortization']['interest']), 2).').';
        }

        // 01-dic-2026: ISR propio desde el archivo de impuestos (o candidato pendiente de criterio).
        $fromTaxes = ($adj['origin'] ?? null) === TaxService::ORIGIN;
        if ($fromTaxes) {
            $hint = (string) ($adj['notes'] ?? 'ISR propio del archivo de impuestos.');
        } elseif (isset($adj['taxes']) && $adj['state'] === AdjustmentService::SIN_INFORMACION && ($adj['taxes']['count'] ?? 0) > 0 && ! ($adj['taxes']['approved'] ?? false)) {
            $hint .= ' · El archivo de impuestos trae ISR propio por $'.number_format((float) $adj['taxes']['amount'], 2).': criterio de reconocimiento pendiente de aprobar.';
        } elseif (isset($adj['taxes']['difference']) && $adj['taxes']['difference'] !== null && ! Money::isZeroCents($adj['taxes']['difference'])) {
            $hint .= ' · Difiere del ISR propio del archivo de impuestos en $'.number_format((float) $adj['taxes']['difference'], 2).'.';
        }

        // 02-dic-2026: D&A desde el calendario de los activos registrados (pestaña «Activos (D&A)»).
        $fromAssets = ($adj['origin'] ?? null) === 'activos';
        if ($fromAssets) {
            $hint = (string) ($adj['notes'] ?? 'Desde Activos.');
        } elseif (isset($adj['assets']['difference']) && ! Money::isZeroCents($adj['assets']['difference'])) {
            $hint .= ' · Difiere de Activos en $'.number_format((float) $adj['assets']['difference'], 2).' (activos: $'.number_format((float) $adj['assets']['amount'], 2).').';
        }

        // De qué activos sale la cifra: nombre, costo ÷ vida útil y en qué mes va cada uno.
        $details = $fromAssets ? array_map(fn ($i) => [
            'label' => $i['name'],
            'amount' => $i['amount'],
            'note' => '$'.number_format((float) $i['base'], 2).' ÷ '.$i['useful_life_months'].' meses'.($i['month_index'] !== null ? ' · mes '.$i['month_index'].' de '.$i['useful_life_months'] : ''),
        ], $adj['assets']['items'] ?? []) : [];

        return ['details' => $details] + $this->line('adj_'.$adj['key'], $prefix.$adj['label'], $amount, $fromTable ? 'Tabla de amortización' : ($fromTaxes ? 'Archivo de impuestos' : ($fromAssets ? 'Activos (D&A)' : 'Ajuste contable')), $hint, $adj['state']);
    }

    /**
     * Σ amount_raw de un conjunto de líneas.
     *
     * @param  array  $lines  líneas de line()/adjLine()
     */
    private function sumLines(array $lines): BigDecimal
    {
        $t = BigDecimal::zero();
        foreach ($lines as $l) {
            $t = $t->plus($l['amount_raw']);
        }

        return $t;
    }

    /**
     * Completitud de los subtotales por debajo del EBITDA: EBIT depende de D&A; EBT además de
     * intereses/gastos/ingresos financieros; utilidad neta además del ISR. Lista los ajustes
     * «sin información» de cada uno.
     *
     * @param  array  $adj  ajustes del periodo/alcance
     * @return array{ebit:array, ebt:array, utilidad_neta:array} cada uno {complete:bool, missing:list<string>}
     */
    private function completeness(array $adj): array
    {
        $missing = fn (array $keys) => array_values(array_map(fn ($k) => $adj[$k]['label'], array_filter($keys, fn ($k) => $adj[$k]['state'] === AdjustmentService::SIN_INFORMACION)));
        $ebit = $missing(['depreciacion', 'amortizacion']);
        $ebt = array_merge($ebit, $missing(['intereses_bbva', 'intereses_lerom', 'otros_intereses', 'otros_gastos_financieros', 'ingresos_financieros']));
        $neta = array_merge($ebt, $missing(['isr']));

        return [
            'ebit' => ['complete' => $ebit === [], 'missing' => $ebit],
            'ebt' => ['complete' => $ebt === [], 'missing' => $ebt],
            'utilidad_neta' => ['complete' => $neta === [], 'missing' => $neta],
        ];
    }

    /**
     * Estado de Resultados en 9 pasos (modelo aprobado 06-nov-2026, EBITDA único):
     *   1 Ingresos operativos · 2 OPEX (categorías reales) · 3 EBITDA · 4 D&A · 5 EBIT ·
     *   6 Resultado financiero y no operativo NETO (gastos −, ingresos +) · 7 EBT · 8 ISR · 9 Utilidad neta.
     * Cada bloque lleva `step` (1-9). La sección `opex` trae `categories[]` (cada una con
     * sus líneas y total) y, como `lines`, un renglón por categoría (Σ lines = total).
     */
    /**
     * 18-dic-2026: debajo del ISR se muestra lo que se PAGÓ de impuestos en el periodo (archivo de
     * impuestos, por fecha de pago): ISR propio, ISR retenido a empleados (sueldos), ISR retenido a
     * honorarios/arrendamiento, IVA retenido y recargos/actualizaciones. Informativo: sólo el ISR
     * propio entra a la línea ISR; las retenciones son dinero de terceros.
     *
     * @param  list<array<string,mixed>>  $blocks
     * @return list<array<string,mixed>>
     */
    private function withTaxesPaid(array $blocks, Period $period): array
    {
        try {
            $taxes = app(TaxService::class);
            if (! $taxes->hasData()) {
                return $blocks;
            }
            $sum = ['isr_propio' => BigDecimal::zero(), 'isr_empleados' => BigDecimal::zero(), 'isr_terceros' => BigDecimal::zero(),
                'iva_retenido' => BigDecimal::zero(), 'otros' => BigDecimal::zero(), 'accesorios' => BigDecimal::zero()];
            foreach ($taxes->rowsForPeriod($period) as $r) {
                $cat = $taxes->categoryOf($r)['category'];
                $principal = Money::of($r->principal);
                $sum['accesorios'] = $sum['accesorios']->plus(Money::of($r->update_amount))->plus(Money::of($r->surcharge));
                $k = match (true) {
                    $cat === TaxCategory::ISR_PROPIO => 'isr_propio',
                    $cat === TaxCategory::ISR_RETENIDO => preg_match('/SUELDOS|SALARIOS|ASIMILADOS/u', (string) $r->concept_normalized) ? 'isr_empleados' : 'isr_terceros',
                    $cat === TaxCategory::IVA_RETENIDO => 'iva_retenido',
                    in_array($cat, [TaxCategory::ACTUALIZACIONES, TaxCategory::RECARGOS], true) => 'accesorios',
                    default => 'otros',
                };
                $sum[$k] = $sum[$k]->plus($principal);
            }
        } catch (\Throwable) {
            return $blocks;
        }
        $labels = ['isr_propio' => 'ISR propio pagado', 'isr_empleados' => 'ISR retenido a empleados (sueldos)', 'isr_terceros' => 'ISR retenido honorarios / arrendamiento',
            'iva_retenido' => 'IVA retenido', 'otros' => 'Otros impuestos', 'accesorios' => 'Recargos y actualizaciones'];
        $sub = [];
        $total = BigDecimal::zero();
        foreach ($labels as $k => $label) {
            if ($k === 'isr_propio' || ! $sum[$k]->isZero()) {
                $sub[] = ['key' => 'impuestos_'.$k, 'label' => $label, 'amount' => Money::str2($sum[$k])];
            }
            $total = $total->plus($sum[$k]);
        }
        $sub[] = ['key' => 'impuestos_total', 'label' => 'Total pagado al SAT en el periodo', 'amount' => Money::str2($total)];
        foreach ($blocks as &$b) {
            if (($b['key'] ?? null) === 'isr') {
                $b['subtotals'] = array_merge($b['subtotals'] ?? [], $sub);
                $b['note'] = trim(($b['note'] ?? '').' ISR = ISR propio + ISR retenido (empleados, honorarios, arrendamiento) pagado en el periodo. IVA y recargos se muestran pero no entran al ISR.');
            }
        }
        unset($b);

        return $blocks;
    }

    private function statement(bool $consolidated, array $income, array $opexCategories, array $da, array $finExp, array $finInc, array $isr, array $r, array $completeness, array $withdrawals = []): array
    {
        $base = $r['ingresos_operativos'];
        $str = fn (?BigDecimal $v) => $v === null ? null : Money::str2($v);
        $pct = fn (?BigDecimal $v) => $v === null ? null : Money::pct($v, $base);
        $fmt = function (array $lines) use ($base) {
            return array_values(array_map(fn ($l) => [
                'key' => $l['key'], 'label' => $l['label'], 'amount' => Money::str2($l['amount_raw']),
                'pct' => Money::pct($l['amount_raw'], $base), 'source' => $l['source'], 'hint' => $l['hint'], 'state' => $l['state'],
            ] + (($l['details'] ?? []) !== [] ? ['details' => $l['details']] : []), $lines));
        };
        $section = fn (string $key, int $step, string $number, string $title, string $kind, array $lines, string $totalLabel, ?BigDecimal $total, ?string $note = null, ?string $state = null) => [
            'type' => 'section', 'key' => $key, 'step' => $step, 'number' => $number, 'title' => $title, 'kind' => $kind,
            'applies' => true, 'note' => $note, 'state' => $state,
            'lines' => $fmt($lines),
            'total' => ['label' => $totalLabel, 'amount' => $str($total), 'pct' => $pct($total)],
        ];
        $result = fn (string $key, int $step, string $label, ?BigDecimal $amount, string $formula, ?array $complete = null, ?string $note = null) => [
            'type' => 'result', 'key' => $key, 'step' => $step, 'level' => $step, 'label' => $label, 'amount' => $str($amount),
            'pct' => $pct($amount), 'formula' => $formula, 'note' => $note,
            'complete' => ($complete['complete'] ?? true) && $amount !== null, 'missing' => $complete['missing'] ?? [],
        ];
        $na = $consolidated ? null : 'Corporativo y Dirección General sólo se presentan en el consolidado (nunca se asignan a una sucursal).';

        $categories = [];
        $summaryLines = [];
        foreach ($opexCategories as $c) {
            if (! $c['applies']) {
                continue; // sucursal: Corporativo y DG no existen en su OPEX (nunca se asignan)
            }
            $categories[] = [
                'key' => $c['key'], 'label' => $c['label'], 'applies' => $c['applies'], 'note' => $c['applies'] ? null : $na,
                'lines' => $fmt($c['lines']),
                'total' => ['label' => 'Total '.mb_strtolower($c['label']), 'amount' => Money::str2($c['total']), 'pct' => Money::pct($c['total'], $base)],
            ];
            $summaryLines[] = $this->line($c['key'], $c['label'], $c['total'], 'Categoría de OPEX');
        }
        $opex = $section('opex', 2, '02', 'OPEX · GASTOS OPERATIVOS', 'expense', $summaryLines, 'TOTAL OPEX', $r['opex_total'], $na);
        $opex['categories'] = $categories;

        // Resultado financiero: gastos en NEGATIVO, ingresos en positivo → Σ líneas = resultado neto con signo.
        $finLines = array_merge(
            array_map(fn ($l) => ['amount_raw' => $l['amount_raw']->negated()] + $l, $finExp),
            $finInc,
        );
        $fin = $section('financiero', 6, '06', 'RESULTADO FINANCIERO Y NO OPERATIVO', 'financial', $finLines, 'RESULTADO FINANCIERO NETO', $r['resultado_financiero_neto'],
            'Gastos financieros con signo negativo; ingresos financieros / no operativos con signo positivo.');
        $finExpTotal = $this->sumLines($finExp);
        $finIncTotal = $this->sumLines($finInc);
        $fin['subtotals'] = [
            ['key' => 'gastos_financieros', 'label' => 'Gastos financieros', 'amount' => Money::str2($finExpTotal->negated())],
            ['key' => 'ingresos_financieros', 'label' => 'Ingresos financieros / no operativos', 'amount' => Money::str2($finIncTotal)],
        ];

        $isrPending = $r['isr'] === null;

        $blocks = [
            $section('ingresos', 1, '01', 'INGRESOS OPERATIVOS', 'income', $income, 'TOTAL INGRESOS OPERATIVOS', $r['ingresos_operativos']),
            $opex,
            $result('ebitda', 3, 'EBITDA', $r['ebitda'], 'Ingresos operativos − OPEX'),
            $section('da', 4, '04', 'DEPRECIACIÓN Y AMORTIZACIÓN CONTABLE', 'expense', $da, 'TOTAL D&A', $r['depreciacion_amortizacion']),
            $result('ebit', 5, 'EBIT', $r['ebit'], 'EBITDA − Depreciación y amortización', $completeness['ebit']),
            $fin,
            $result('ebt', 7, 'EBT · UTILIDAD ANTES DE IMPUESTOS', $r['ebt'], 'EBIT + Resultado financiero neto', $completeness['ebt']),
            $section('isr', 8, '08', 'IMPUESTO SOBRE LA RENTA', 'expense', $isr, 'TOTAL ISR', $r['isr'],
                $isrPending ? 'ISR PENDIENTE: sin información no se asume $0. Captúralo o confírmalo en $0 en Ajustes.' : null, $isrPending ? 'pendiente' : null),
            $result('utilidad_neta', 9, 'UTILIDAD NETA', $r['utilidad_neta'], 'EBT − ISR', $completeness['utilidad_neta'],
                $isrPending ? 'Pendiente: falta el ISR del periodo.' : null),
        ];
        if (! $consolidated || ($withdrawals['applies'] ?? false) !== true) {
            return $blocks; // sucursal: DG y socios nunca se asignan a una sucursal
        }

        // ── 10 Retiros DG y otras marcas (después de la utilidad) · 11 Resultado después de retiros ──
        $wLines = array_map(fn ($g) => $this->line('retiro_'.md5($g['key']), $g['label'], Money::of($g['amount']), $g['category'],
            $g['count'].' movimiento(s)'), $withdrawals['by_concept']);
        $retiros = $section('retiros', 10, '10', 'RETIROS DG Y PRÉSTAMOS A OTRAS MARCAS', 'expense', $wLines, 'TOTAL RETIROS DG Y OTRAS MARCAS', $r['retiros_dg_socios'],
            'Lo que tomaron Dirección General y los socios, más lo que se le prestó a otras marcas. No es OPEX: no cambia el EBITDA.');
        $retiros['withdrawal'] = true;
        $blocks[] = $retiros;
        $after = $result('resultado_despues_retiros', 11, $withdrawals['result_label'], $r['resultado_despues_retiros'], $withdrawals['formula'], null, $withdrawals['explain']);
        $after['negative'] = $withdrawals['negative'];
        $after['base'] = $withdrawals['base'];
        $blocks[] = $after;

        return $blocks;
    }

    /**
     * Retiros DG y préstamos a otras marcas del alcance (25-nov-2026): movimientos en periodo con
     * tratamiento de retiro (T::WITHDRAWALS) que suman al ER (bancos sin la parte conciliada + ERP de
     * DG). Sucursal: no aplica (DG y socios nunca se asignan a una sucursal).
     *
     * @param  array  $scoped  items del alcance
     * @param  bool  $consolidated  alcance consolidado
     * @return array{total_raw:BigDecimal, items:list<array<string,mixed>>, by_concept:list<array<string,mixed>>}
     */
    private function withdrawals(array $scoped, bool $consolidated, array $fondeoEmpresas = []): array
    {
        $rows = [];
        $groups = [];
        $total = BigDecimal::zero();
        // 17-dic-2026: gasto del ERP de Kinich / Itzamarketing (otras razones sociales). No es
        // gasto de sucursal: se resta al final, junto a los retiros, como «Préstamos a otras marcas».
        // Sólo las filas con sucursal: las de Corporativo ya vienen como movimiento (no se restan dos veces).
        foreach ($fondeoEmpresas as $empresa => $monto) {
            if (abs((float) $monto) < 0.005) {
                continue;
            }
            $amount = BigDecimal::of((string) round((float) $monto, 2));
            $total = $total->plus($amount);
            $key = 'Préstamos a otras marcas · '.$empresa;
            $groups[$key] = ['key' => $key, 'label' => $key, 'category' => 'Préstamos a otras marcas', 'count' => 1, 'amount' => $amount];
        }
        if ($consolidated) {
            foreach ($scoped as $i) {
                if (! $i['in_period'] || ! in_array($i['treatment'], T::WITHDRAWALS, true) || ! ($i['impact']['included'] ?? false)) {
                    continue;
                }
                $amount = $this->signedAmount($i);
                $total = $total->plus($amount);
                // 18-dic-2026: UNA sola categoría «Gastos DG»; el detalle sale de la observación
                // (si trae), si no del tipo de gasto o del concepto.
                $obs = trim((string) preg_replace('/\s*\|?\s*FOLIO\s*:.*$/iu', '', (string) ($i['observations'] ?? '')));
                if (preg_match('/^(FACTURA|(NO )?DEDUCIBLE|CONCILIADO|COMPROBADO)\b/iu', $obs)) {
                    $obs = ''; // dato fiscal o de comprobación: no dice en qué se usó
                }
                // El concepto que eligió el usuario en el catálogo («Renta …», «Camioneta …») manda.
                $chosen = ($i['treatment_source'] ?? null) === 'catalogo' ? trim((string) ($i['concept_label'] ?? '')) : '';
                // Igual el tipo que alguien eligió a mano (p. ej. el nombre de la persona).
                $typed = $chosen === '' && $i['override'] !== null ? trim((string) ($i['concept_type']['name'] ?? '')) : '';
                $detail = $chosen !== '' ? $chosen : ($typed !== '' ? $typed
                    : ($obs !== '' ? self::withdrawalGroup($obs) : self::withdrawalGroup((string) $i['concept'])));
                $detail = (string) preg_replace('/\bGASTO\b/u', 'GASTOS', $detail);
                $category = 'Gastos DG';
                if ($i['treatment'] === T::PRESTAMO_MARCAS) {
                    $category = 'Préstamos a otras marcas';
                    $detail = self::brandDetail($i, $obs);
                }
                $key = $category.' · '.($detail !== '' ? $detail : 'Sin detalle');
                $groups[$key] ??= ['key' => $key, 'label' => $key, 'category' => $category, 'count' => 0, 'amount' => BigDecimal::zero()];
                $groups[$key]['count']++;
                $groups[$key]['amount'] = $groups[$key]['amount']->plus($amount);
                $concept = ConceptCatalogService::normalize((string) $i['concept'].' '.(string) ($i['observations'] ?? ''));
                $rows[] = [
                    'fingerprint' => $i['fingerprint'],
                    'source' => $i['source'],
                    'date' => $i['date'],
                    'concept' => $typed !== '' ? $typed : $i['concept'],
                    'observations' => $typed !== '' ? 'En el banco: '.trim($i['concept'].' '.($i['observations'] ?? '')) : ($i['observations'] ?? null),
                    'group' => $key,
                    'account_slot' => $i['account_slot'],
                    'account_label' => $i['account_label'],
                    'folio' => $i['folio'],
                    'branch_name' => $i['branch_name'],
                    'beneficiary' => $i['beneficiary'],
                    // Quién se lo llevó: el beneficiario del banco; si no viene, DG (concepto con «DG») o socios.
                    'who' => trim((string) $i['beneficiary']) !== '' ? (string) $i['beneficiary']
                        : (preg_match('/\bDG\b|DIRECCION GENERAL/', $concept) ? 'Dirección General' : 'Socios'),
                    'cargo' => $i['cargo'],
                    'abono' => $i['abono'],
                    'amount' => Money::str2($amount),
                    'treatment' => $i['treatment'],
                    'treatment_label' => T::label($i['treatment']),
                    'rule_code' => $i['rule_code'],
                    'reason' => $i['override']['reason'] ?? $i['rule_reason'] ?? null,
                    'manual' => $i['override'] !== null,
                ];
            }
        }
        usort($rows, fn ($a, $b) => [$a['date'], $a['concept']] <=> [$b['date'], $b['concept']]);
        uasort($groups, fn ($a, $b) => $b['amount']->compareTo($a['amount']));

        return [
            'total_raw' => $total,
            'items' => $rows,
            'by_concept' => array_values(array_map(fn ($g) => ['amount' => Money::str2($g['amount']), 'pct' => Money::pct($g['amount'], $total)] + $g, $groups)),
        ];
    }

    /**
     * «Marca · en qué se usó» de un préstamo a otra marca. ERP: su categoría (p. ej. «Registro de
     * marca»); banco: la observación o el concepto, si dicen algo más que «PAGO».
     *
     * @param  array  $i  item interno
     * @param  string  $obs  observación sin folio ni datos fiscales
     */
    private static function brandDetail(array $i, string $obs): string
    {
        $brand = $i['marca'] ?? OtherBrands::of($i['beneficiary'] ?? null, $i['concept'] ?? null, $i['observations'] ?? null)
            ?? (trim((string) ($i['beneficiary'] ?? '')) ?: 'Otra marca');
        $use = $i['source'] === 'erp' ? (string) ($i['category'] ?? '') : self::withdrawalGroup($obs !== '' ? $obs : (string) $i['concept']);

        return in_array($use, ['', 'PAGO', 'PRESTAMO', 'DEVOLUCION', 'SIN CONCEPTO'], true) ? $brand : $brand.' · '.$use;
    }

    /**
     * Concepto agrupado de un retiro: normalizado, sin fechas, números ni folios
     * («GASTOS DG 12/04/2026» → «GASTOS DG»).
     *
     * @param  string  $concept  concepto del movimiento
     */
    public static function withdrawalGroup(string $concept): string
    {
        $c = ConceptCatalogService::normalize($concept);
        $c = preg_replace('/\b\d{1,4}([\/.\-]\d{1,4}){1,2}\b|\b\d+\b|#|\bNO\.?\s*$/', ' ', $c) ?? $c;
        $c = trim(preg_replace('/\s+/', ' ', $c) ?? $c, ' -.,/');

        return $c !== '' ? $c : 'SIN CONCEPTO';
    }

    /**
     * Bloque público `withdrawals` del dataset: total, efecto en el resultado, agrupado por concepto
     * y la lista completa de movimientos.
     *
     * @param  array  $w  resultado de withdrawals()
     * @param  bool  $consolidated  alcance consolidado
     * @param  bool  $isrPending  ISR sin información (el resultado se calcula sobre el EBT)
     * @param  BigDecimal  $base  Utilidad neta (o EBT con ISR pendiente)
     * @param  BigDecimal|null  $after  resultado después de retiros (null en sucursal)
     * @return array<string, mixed>
     */
    private function withdrawalsSummary(array $w, bool $consolidated, bool $isrPending, BigDecimal $base, ?BigDecimal $after): array
    {
        $negative = $after !== null && $after->isNegative();
        $byCategory = collect($w['by_concept'])->groupBy('category')->map(fn ($g, $category) => [
            'label' => (string) $category, 'amount' => Money::str2(Money::sum($g->pluck('amount')->all())), 'count' => (int) $g->sum('count'),
        ])->sortByDesc(fn ($g) => (float) $g['amount'])->values()->all();
        $baseLabel = $isrPending ? 'EBT (utilidad antes de impuestos)' : 'Utilidad neta';

        return [
            'applies' => $consolidated,
            'note' => $consolidated ? null : 'Los retiros de Dirección General y socios sólo se presentan en el consolidado.',
            'total' => Money::str2($w['total_raw']),
            'count' => count($w['items']),
            'base' => $isrPending ? 'ebt' : 'utilidad_neta',
            'base_label' => $baseLabel,
            'base_amount' => Money::str2($base),
            'result' => $after === null ? null : Money::str2($after),
            'result_label' => $isrPending ? 'RESULTADO DESPUÉS DE RETIROS (ANTES DE ISR)' : 'RESULTADO DESPUÉS DE RETIROS',
            'formula' => ($isrPending ? 'EBT' : 'Utilidad neta').' − Retiros DG y otras marcas',
            'negative' => $negative,
            'explain' => $negative
                ? 'En rojo: Dirección General, los socios y otras marcas tomaron más de lo que dejó el periodo (tomaron dinero del flujo siguiente).'
                : ($isrPending ? 'Calculado sobre el EBT porque el ISR está pendiente.' : null),
            'rule' => 'Lo que toman Dirección General y los socios, y lo que se presta a otras marcas, no es OPEX: no cambia el EBITDA; se resta al final, después de la Utilidad neta.',
            'by_category' => $byCategory,
            'by_concept' => $w['by_concept'],
            'items' => $w['items'],
        ];
    }

    /**
     * Márgenes sobre ingresos operativos (null si los ingresos son 0 o el resultado está pendiente).
     *
     * @param  array  $r  resultados (BigDecimal o null)
     * @return array{ebitda:?string, ebit:?string, ebt:?string, neto:?string}
     */
    private function margins(array $r): array
    {
        $base = $r['ingresos_operativos'];
        $m = fn (?BigDecimal $v) => $v === null ? null : Money::pct($v, $base);

        return ['ebitda' => $m($r['ebitda']), 'ebit' => $m($r['ebit']), 'ebt' => $m($r['ebt']), 'neto' => $m($r['utilidad_neta']),
            'despues_retiros' => $m($r['resultado_despues_retiros'] ?? null)];
    }

    /**
     * Pasos de la gráfica de cascada (ingresos → OPEX por categoría → EBITDA → D&A → EBIT →
     * resultado financiero → EBT → ISR → utilidad). Gastos en negativo; Corporativo/DG sólo en el
     * consolidado; un paso sin dato queda pending (importe null).
     *
     * @param  array  $r  resultados del modelo
     * @param  array  $c  controles (desglose de OPEX)
     * @param  bool  $consolidated  alcance consolidado
     * @return list<array<string, mixed>>
     */
    private function waterfall(array $r, array $c, bool $consolidated): array
    {
        $neg = fn (?BigDecimal $v) => $v?->negated();
        $steps = [
            ['key' => 'ingresos_operativos', 'label' => 'Ingresos operativos', 'amount' => $r['ingresos_operativos'], 'type' => 'total', 'step' => 1],
            ['key' => 'opex_sucursales', 'label' => 'Gastos operativos sucursales', 'amount' => $neg($c['opex_sucursales']), 'type' => 'delta', 'step' => 2, 'group' => 'opex'],
            ['key' => 'nomina_sucursales', 'label' => 'Nómina sucursales', 'amount' => $neg($c['nomina_sucursales']), 'type' => 'delta', 'step' => 2, 'group' => 'opex'],
        ];
        if ($consolidated) {
            $steps[] = ['key' => 'opex_corporativo', 'label' => 'Gastos corporativos', 'amount' => $neg($c['opex_corporativo']), 'type' => 'delta', 'step' => 2, 'group' => 'opex'];
            $steps[] = ['key' => 'nomina_corporativa', 'label' => 'Nómina corporativa', 'amount' => $neg($c['nomina_corporativa']), 'type' => 'delta', 'step' => 2, 'group' => 'opex'];
        }
        $steps[] = ['key' => 'ebitda', 'label' => 'EBITDA', 'amount' => $r['ebitda'], 'type' => 'subtotal', 'step' => 3];
        $steps[] = ['key' => 'depreciacion_amortizacion', 'label' => 'Depreciación y amortización', 'amount' => $neg($r['depreciacion_amortizacion']), 'type' => 'delta', 'step' => 4];
        $steps[] = ['key' => 'ebit', 'label' => 'EBIT', 'amount' => $r['ebit'], 'type' => 'subtotal', 'step' => 5];
        $steps[] = ['key' => 'resultado_financiero_neto', 'label' => 'Resultado financiero neto', 'amount' => $r['resultado_financiero_neto'], 'type' => 'delta', 'step' => 6];
        $steps[] = ['key' => 'ebt', 'label' => 'EBT', 'amount' => $r['ebt'], 'type' => 'subtotal', 'step' => 7];
        $steps[] = ['key' => 'isr', 'label' => 'ISR', 'amount' => $neg($r['isr']), 'type' => 'delta', 'step' => 8];
        $steps[] = ['key' => 'utilidad_neta', 'label' => 'Utilidad neta', 'amount' => $r['utilidad_neta'], 'type' => 'total', 'step' => 9];
        if ($consolidated) {
            // 25-nov-2026: los retiros de DG y socios van DESPUÉS de la utilidad (con ISR pendiente, sobre el EBT).
            $steps[] = ['key' => 'retiros_dg_socios', 'label' => 'Retiros DG y otras marcas', 'amount' => $neg($r['retiros_dg_socios']), 'type' => 'delta', 'step' => 10, 'group' => 'retiros'];
            $steps[] = ['key' => 'resultado_despues_retiros', 'label' => $r['isr'] === null ? 'Resultado después de retiros (antes de ISR)' : 'Resultado después de retiros',
                'amount' => $r['resultado_despues_retiros'], 'type' => 'total', 'step' => 11, 'base' => $r['isr'] === null ? 'ebt' : 'utilidad_neta'];
        }

        return array_map(fn ($s) => ['amount' => $s['amount'] === null ? null : Money::str2($s['amount']), 'level' => $s['step'], 'pending' => $s['amount'] === null] + $s, $steps);
    }

    // ───────────────────────────────────────────────────────────────────
    // Conciliación con Radiografía, conciliación bancaria, validaciones
    // ───────────────────────────────────────────────────────────────────

    /**
     * Conciliación del EBITDA de sucursales del ER contra el EBITDA canónico de Radiografía.
     * La base (sin complementarios) debe cuadrar a $0.00; la diferencia total se explica por los
     * complementarios clasificados manualmente; cualquier resto se reporta como NO explicado.
     * En el consolidado informa la nómina de colaboradores sin sucursal operativa.
     *
     * @param  array  $row  fila de Radiografía del alcance (global o sucursal)
     * @param  array  $base  base completa (para «unassigned»)
     * @param  bool  $consolidated  alcance consolidado
     * @param  BigDecimal  $ingresos  ingresos operativos del ER
     * @param  BigDecimal  $opexRadio  OPEX de sucursales tomado de Radiografía
     * @param  BigDecimal  $nominaRadio  nómina de sucursales tomada de Radiografía
     * @param  BigDecimal  $opexComp  OPEX complementario de bancos
     * @param  BigDecimal  $nominaComp  nómina complementaria de bancos
     * @param  BigDecimal  $ebitdaSuc  EBITDA de sucursales del ER (control)
     * @param  BigDecimal  $radiografiaEbitda  EBITDA final de Radiografía
     * @return array<string, mixed>
     */
    private function radiographyReconciliation(array $row, array $base, bool $consolidated, BigDecimal $ingresos, BigDecimal $opexRadio, BigDecimal $nominaRadio, BigDecimal $opexComp, BigDecimal $nominaComp, BigDecimal $ebitdaSuc, BigDecimal $radiografiaEbitda): array
    {
        $erBase = $ingresos->minus($opexRadio)->minus($nominaRadio);
        $diffBase = $erBase->minus($radiografiaEbitda);
        $diff = $ebitdaSuc->minus($radiografiaEbitda);

        $explanations = [];
        if (! Money::isZeroCents($opexComp)) {
            $explanations[] = ['label' => 'OPEX complementario de sucursales clasificado manualmente (no existe en Radiografía)', 'amount' => Money::str2($opexComp->negated())];
        }
        if (! Money::isZeroCents($nominaComp)) {
            $explanations[] = ['label' => 'Nómina complementaria de sucursales clasificada manualmente (no existe en Radiografía)', 'amount' => Money::str2($nominaComp->negated())];
        }
        if (! Money::isZeroCents($diffBase)) {
            $explanations[] = ['label' => 'Diferencia NO explicada entre las líneas del ER y el EBITDA canónico de Radiografía', 'amount' => Money::str2($diffBase)];
        }

        $informative = [];
        if ($consolidated) {
            $un = $base['unassigned'];
            $unNomina = Money::of(Radio::nominaTotalFor(array_intersect_key($un, array_flip(['nomina_total', 'comisiones', 'bonos', 'bonos_aceleradores', 'vacaciones', 'prima_vacacional', 'otros_percepciones', 'imss_patronal', 'gastos_empleados_nomina']))));
            if (! $unNomina->isZero()) {
                $informative[] = 'Incluye '.'$'.number_format((float) Money::str2($unNomina), 2).' de nómina de colaboradores sin sucursal operativa: Radiografía los suma al GLOBAL y el ER respeta ese mismo universo.';
            }
        }

        return [
            'er_ebitda_sucursales' => Money::str2($ebitdaSuc),
            'radiografia_ebitda' => Money::str2($radiografiaEbitda),
            'er_ebitda_base_radiografia' => Money::str2($erBase),
            'difference' => Money::str2($diff),
            'difference_base' => Money::str2($diffBase),
            'ok' => Money::isZeroCents($diff),
            'base_ok' => Money::isZeroCents($diffBase),
            'explanations' => $explanations,
            'informative' => $informative,
            'components' => [
                ['label' => 'Ingresos operativos', 'er' => Money::str2($ingresos), 'radiografia' => Money::str2(Radio::ingresoEbitdaBaseFor($row))],
                ['label' => 'OPEX sucursales (Radiografía)', 'er' => Money::str2($opexRadio), 'radiografia' => Money::str2($row['gastos_operativos'] ?? 0)],
                ['label' => 'Nómina y Capital Humano (Radiografía)', 'er' => Money::str2($nominaRadio), 'radiografia' => Money::str2(Radio::nominaTotalFor($row))],
            ],
        ];
    }

    /**
     * Resumen de la conciliación bancaria del periodo (independiente del alcance): conteos e
     * importes de leídos, en periodo, conciliados con ERP, nuevos sin ERP, traspasos, excluidos,
     * pendientes, incluidos (banco y ERP), reversos y reembolsos; desglose por tratamiento, por
     * estado de conciliación y por tipo de emparejamiento.
     *
     * @param  array  $items  items internos
     * @return array<string, mixed>
     */
    private function conciliationSummary(array $items): array
    {
        $bank = array_values(array_filter($items, fn ($i) => $i['source'] === 'banco'));
        $inPeriod = array_values(array_filter($bank, fn ($i) => $i['in_period']));
        $sum = fn (array $list, string $field) => Money::sum(array_column($list, $field));
        $where = fn (array $list, callable $fn) => array_values(array_filter($list, $fn));
        $amount = fn (array $list) => Money::sum(array_map(fn ($i) => Money::of($i['cargo'])->plus(Money::of($i['abono'])), $list));
        $part = fn (array $list, string $key) => Money::sum(array_map(fn ($i) => $i['amounts'][$key], $list));

        $cargosIn = $where($inPeriod, fn ($i) => (float) $i['cargo'] > 0);
        $conciliados = $where($inPeriod, fn ($i) => in_array($i['reconciliation_status'], R::CONCILIADOS, true));
        $nuevos = $where($cargosIn, fn ($i) => in_array($i['reconciliation_status'], [R::FOLIO_SIN_ERP, R::SIN_FOLIO], true));
        $transfers = $where($inPeriod, fn ($i) => $i['treatment'] === T::TRANSFERENCIA_INTERNA);
        $fuera = $where($inPeriod, fn ($i) => T::group($i['treatment']) === 'fuera' && ! in_array($i['treatment'], [T::CONCILIADO_ERP, T::TRANSFERENCIA_INTERNA], true));
        $pend = $where($items, fn ($i) => $i['in_period'] && $i['treatment'] === T::PENDIENTE);
        $includedBank = $where($inPeriod, fn ($i) => $i['impact']['included']);
        $erp = $where($items, fn ($i) => $i['source'] === 'erp');
        $includedErp = $where($erp, fn ($i) => $i['impact']['included']);
        $reversals = $where($inPeriod, fn ($i) => $i['treatment'] === T::REVERSO);
        $refunds = $where($inPeriod, fn ($i) => $i['treatment_source'] === 'reembolso');

        $byTreatment = [];
        foreach ($items as $i) {
            if (! $i['in_period'] && $i['source'] === 'banco') {
                $key = T::FUERA_PERIODO;
            } else {
                $key = $i['treatment'];
            }
            $consCargo = $this->consideredSide($i, 'cargo');
            $consAbono = $this->consideredSide($i, 'abono');
            foreach (array_filter([[$key, Money::of($i['cargo'])->minus($consCargo), Money::of($i['abono'])->minus($consAbono)],
                ($i['considered_treatment'] ?? null) !== null ? [$i['considered_treatment'], $consCargo, $consAbono] : null]) as [$k, $cargo, $abono]) {
                $byTreatment[$k] ??= ['key' => $k, 'label' => T::label($k), 'group' => T::group($k), 'count' => 0, 'cargos' => BigDecimal::zero(), 'abonos' => BigDecimal::zero()];
                $byTreatment[$k]['count']++;
                $byTreatment[$k]['cargos'] = $byTreatment[$k]['cargos']->plus($cargo);
                $byTreatment[$k]['abonos'] = $byTreatment[$k]['abonos']->plus($abono);
            }
        }
        $byTreatment = array_values(array_map(fn ($t) => ['cargos' => Money::str2($t['cargos']), 'abonos' => Money::str2($t['abonos'])] + $t, $byTreatment));
        usort($byTreatment, fn ($a, $b) => [$a['group'], $a['label']] <=> [$b['group'], $b['label']]);

        $byStatus = [];
        foreach ($bank as $i) {
            $byStatus[$i['reconciliation_status']] = ($byStatus[$i['reconciliation_status']] ?? 0) + 1;
        }
        ksort($byStatus);

        $byMatch = [];
        foreach ($conciliados as $i) {
            $type = $i['match_type'] ?? (R::MATCH_TYPES[$i['reconciliation_status']] ?? '1:1');
            $byMatch[$type] ??= ['key' => $type, 'count' => 0, 'applied' => BigDecimal::zero()];
            $byMatch[$type]['count']++;
            $byMatch[$type]['applied'] = $byMatch[$type]['applied']->plus(Money::of($i['applied']));
        }
        ksort($byMatch);

        return [
            'movimientos_leidos' => count($bank),
            'movimientos_en_periodo' => count($inPeriod),
            'fuera_periodo' => count($bank) - count($inPeriod),
            'total_cargos' => Money::str2($sum($inPeriod, 'cargo')),
            'total_abonos' => Money::str2($sum($inPeriod, 'abono')),
            'candidatos' => count($cargosIn),
            'conciliados_erp' => ['count' => count($conciliados), 'amount' => Money::str2($part($conciliados, 'conciliated'))],
            'nuevos' => ['count' => count($nuevos), 'amount' => Money::str2($amount($nuevos))],
            'transferencias' => ['count' => count($transfers), 'amount' => Money::str2($amount($transfers))],
            'fuera_er' => ['count' => count($fuera), 'amount' => Money::str2($amount($fuera))],
            'pendientes' => ['count' => count($pend), 'amount' => Money::str2($part($pend, 'pending'))],
            'incorporado_bancos' => Money::str2(Money::sum(array_map(fn ($i) => $i['impact']['amount'], $includedBank))),
            'incorporado_erp_fuera_radiografia' => Money::str2(Money::sum(array_map(fn ($i) => $i['impact']['amount'], $includedErp))),
            'erp_fuera_radiografia' => ['count' => count($erp), 'amount' => Money::str2($sum($erp, 'cargo'))],
            'por_tratamiento' => $byTreatment,
            'por_estado' => $byStatus,
            // ── Nuevas claves ─────────────────────────────────────────────
            'por_tipo_emparejamiento' => array_values(array_map(fn ($m) => ['key' => $m['key'], 'count' => $m['count'], 'applied' => Money::str2($m['applied'])], $byMatch)),
            'parciales' => [
                'count' => count($where($conciliados, fn ($i) => $i['reconciliation_status'] === R::PARCIAL)),
                'excedente_pendiente' => Money::str2($part($where($conciliados, fn ($i) => $i['reconciliation_status'] === R::PARCIAL), 'pending')),
            ],
            'erp_saldo_pendiente_pago' => Money::str2(Money::sum(array_map(fn ($i) => $i['erp_payment']['pending'], $where($erp, fn ($i) => $i['erp_payment_status'] === 'erp_pago_parcial')))),
            'reversos' => ['count' => count($reversals), 'amount' => Money::str2($amount($reversals))],
            'reembolsos_vinculados' => ['count' => count($refunds), 'amount' => Money::str2($sum($refunds, 'abono'))],
            // 01-dic-2026: devoluciones de requisiciones + indicadores de la pantalla de conciliación.
            'devoluciones' => RefundConciliation::summary($items),
            'indicadores' => ConciliationIndicators::build($items),
        ];
    }

    /**
     * Validaciones matemáticas del dataset (cada una: esperado, actual, diferencia y ok a $0.00):
     * ingresos = Σ componentes = Radiografía; OPEX/nómina de sucursales = Radiografía; control de
     * EBITDA de sucursales; fórmulas OPEX/EBITDA/EBIT/EBT/utilidad; total de cada sección y
     * categoría = Σ líneas; complementarios incorporados, partición de importes, huella única,
     * exclusividad de categorías, conciliados sin doble gasto, etc. Nunca compensa diferencias.
     *
     * @param  array  $row  fila de Radiografía del alcance
     * @param  array  $income  líneas de ingresos
     * @param  array  $statement  bloques del estado ya formateados
     * @param  array  $r  resultados (BigDecimal)
     * @param  array  $c  controles (BigDecimal)
     * @param  array  $items  todos los items
     * @param  array  $scoped  items del alcance
     * @param  BigDecimal  $ingresos  ingresos operativos
     * @param  BigDecimal  $opexRadio  OPEX de Radiografía
     * @param  BigDecimal  $nominaRadio  nómina de Radiografía
     * @param  BigDecimal  $radiografiaEbitda  EBITDA final de Radiografía
     * @param  bool  $consolidated  alcance consolidado
     * @param  array  $categoryTotals  importe que cada categoría exclusiva recibe desde movimientos
     * @return list<array{key:string, label:string, expected:string, actual:string, difference:string, ok:bool, explain:?string}>
     */
    private function checks(array $row, array $income, array $statement, array $r, array $c, array $items, array $scoped, BigDecimal $ingresos, BigDecimal $opexRadio, BigDecimal $nominaRadio, BigDecimal $radiografiaEbitda, bool $consolidated, array $categoryTotals = []): array
    {
        $checks = [];
        $add = function (string $key, string $label, BigDecimal $expected, BigDecimal $actual, ?string $explain = null) use (&$checks) {
            $diff = $actual->minus($expected);
            $checks[] = [
                'key' => $key, 'label' => $label, 'expected' => Money::str2($expected), 'actual' => Money::str2($actual),
                'difference' => Money::str2($diff), 'ok' => Money::isZeroCents($diff), 'explain' => $explain,
            ];
        };

        $add('ingresos_componentes', 'Total ingresos operativos = Σ componentes de ingreso', $this->sumLines($income), $r['ingresos_operativos']);
        $add('ingresos_radiografia', 'Total ingresos operativos = Ingreso base EBITDA de Radiografía', Money::of(Radio::ingresoEbitdaBaseFor($row)), $ingresos);
        $add('opex_radiografia', 'Gastos operativos de sucursales (Σ desglose) = gastos_operativos de Radiografía', Money::of($row['gastos_operativos'] ?? 0), $opexRadio);
        $add('nomina_radiografia', 'Nómina de sucursales (Σ desglose) = Nómina y Capital Humano de Radiografía', Money::of(Radio::nominaTotalFor($row)), $nominaRadio);
        // CONTROL (no es un nivel del ER): la base de sucursales concilia a $0.00 con el EBITDA de Radiografía.
        $add('ebitda_sucursales_radiografia', 'Control: Ingresos − OPEX y nómina de sucursales (base Radiografía) = EBITDA de Radiografía',
            $radiografiaEbitda, $ingresos->minus($opexRadio)->minus($nominaRadio),
            'Control de conciliación con Radiografía. Lo clasificado manualmente desde bancos se explica aparte en la conciliación.');
        $add('opex_total_formula', 'OPEX total = Σ categorías de OPEX (sucursales, nómina, corporativo, nómina corporativa)',
            Money::sum([$c['opex_sucursales'], $c['nomina_sucursales'], $c['opex_corporativo'], $c['nomina_corporativa']]), $r['opex_total']);
        $add('ebitda_formula', 'EBITDA = Ingresos operativos − OPEX', $r['ingresos_operativos']->minus($r['opex_total']), $r['ebitda']);
        $add('ebit_formula', 'EBIT = EBITDA − Depreciación y amortización', $r['ebitda']->minus($r['depreciacion_amortizacion']), $r['ebit']);
        $add('ebt_formula', 'EBT = EBIT + Resultado financiero neto (con signo)', $r['ebit']->plus($r['resultado_financiero_neto']), $r['ebt']);
        if ($r['isr'] !== null) {
            $add('utilidad_formula', 'Utilidad neta = EBT − ISR', $r['ebt']->minus($r['isr']), $r['utilidad_neta']);
        }
        if ($r['resultado_despues_retiros'] !== null) {
            $add('retiros_formula', 'Resultado después de retiros = '.($r['isr'] === null ? 'EBT' : 'Utilidad neta').' − Retiros DG y otras marcas',
                ($r['utilidad_neta'] ?? $r['ebt'])->minus($r['retiros_dg_socios']), $r['resultado_despues_retiros'],
                'Los retiros de Dirección General y socios no tocan el EBITDA.');
        }

        foreach ($statement as $block) {
            if ($block['type'] !== 'section' || $block['total']['amount'] === null) {
                continue;
            }
            $add('seccion_'.$block['key'], 'Total '.$block['title'].' = Σ de sus líneas', Money::sum(array_column($block['lines'], 'amount')), Money::of($block['total']['amount']), 'Comparado a 2 decimales de presentación.');
            foreach ((array) ($block['categories'] ?? []) as $cat) {
                $add('categoria_'.$cat['key'], 'Total '.$cat['label'].' = Σ de sus líneas', Money::sum(array_column($cat['lines'], 'amount')), Money::of($cat['total']['amount']), 'Comparado a 2 decimales de presentación.');
            }
        }

        // Complementarios incorporados = Σ porción NO conciliada de los movimientos incluidos (la parte conciliada la reconoce el ERP).
        $bankIncluded = array_filter($scoped, fn ($i) => $i['source'] === 'banco' && $i['impact']['included']);
        $fromAllocation = function (array $i): BigDecimal {
            // Abono sin la parte «ya considerada» (si el movimiento es un abono): classifiable ya la descuenta.
            $abono = Money::of($i['abono'])->minus(Money::of($i['cargo'])->isPositive() ? BigDecimal::zero() : Money::of($i['amounts']['considered'] ?? '0'));
            $cargoNoConciliado = Money::of($i['amounts']['classifiable'])->minus($abono);

            return $i['treatment'] === T::INGRESO_NO_OPERATIVO ? $abono->minus($cargoNoConciliado) : $cargoNoConciliado->minus($abono);
        };
        $add('complementarios_incorporados', 'Importe incorporado desde complementarios = Σ porción no conciliada de los movimientos incluidos',
            Money::sum(array_map($fromAllocation, $bankIncluded)),
            Money::sum(array_map(fn ($i) => $i['impact']['amount'], $bankIncluded)),
            'Si difiere, alguna parte ya conciliada con el ERP se estaría sumando otra vez.');

        // Cada peso de cada cargo/abono en periodo queda en exactamente un tratamiento (sin exclusiones silenciosas).
        $bank = array_filter($items, fn ($i) => $i['source'] === 'banco');
        $byTreatment = [];
        foreach ($bank as $i) {
            $byTreatment[$i['treatment']] = ($byTreatment[$i['treatment']] ?? BigDecimal::zero())->plus(Money::of($i['cargo']))->plus(Money::of($i['abono']));
        }
        $uploadTotals = BigDecimal::zero();
        foreach ($this->activeUploadTotals as $t) {
            $uploadTotals = $uploadTotals->plus(Money::of($t));
        }
        $add('particion_bancos', 'Σ cargos+abonos importados (archivos) = Σ por tratamiento (nada excluido en silencio)',
            $uploadTotals,
            Money::sum($byTreatment));

        // ── Invariantes de no duplicidad (nuevos) ─────────────────────────
        // Cada importe va a UNA sola categoría exclusiva: Σ impactos de los items = Σ de las líneas que alimentan.
        if ($categoryTotals !== []) {
            $add('exclusividad_categorias', 'Σ importes reconocidos por movimiento = Σ líneas del ER que alimentan (cada peso en una sola categoría)',
                Money::sum(array_map(fn ($i) => $i['impact']['amount'], array_filter($scoped, fn ($i) => $i['impact']['included'] && ($consolidated || in_array($i['treatment'], [T::OPEX_SUCURSAL, T::NOMINA_SUCURSAL, T::GASTO_FINANCIERO, T::INGRESO_NO_OPERATIVO], true))))),
                Money::sum($categoryTotals),
                'Si difiere, algún importe se está contando en dos líneas o en ninguna.');
        }
        $fps = array_column($items, 'fingerprint');
        $dup = count($fps) - count(array_unique($fps));
        $add('huella_unica', 'Cada huella (movimiento/ERP) aparece una sola vez', BigDecimal::zero(), BigDecimal::of($dup), 'Número de huellas repetidas en el dataset.');

        $allGross = Money::sum(array_map(fn ($i) => $i['amounts']['gross'], $items));
        $allParts = Money::sum(array_map(fn ($i) => Money::sum([$i['amounts']['conciliated'], $i['amounts']['recognized'], $i['amounts']['excluded'], $i['amounts']['pending'], $i['amounts']['out_of_period']]), $items));
        $add('particion_total', 'Σ importes de las fuentes = conciliado + reconocido + excluido + pendiente + fuera de periodo', $allGross, $allParts, 'Ningún importe desaparece sin explicación.');

        $add('conciliados_sin_doble_gasto', 'Σ importe aplicado en vínculos ERP = Σ porción conciliada de los movimientos (nunca se reconoce otra vez)',
            Money::of($this->linkedApplied),
            Money::sum(array_map(fn ($i) => $i['amounts']['conciliated'], array_filter($items, fn ($i) => $i['source'] === 'banco'))),
            'La parte conciliada de un pago la reconoce el ERP; el banco nunca crea un segundo gasto.');

        // Clasificación manual contradictoria: un pago conciliado con ERP reclasificado para sumar. No se
        // suma (sería doble conteo), pero tampoco se oculta: queda como diferencia hasta corregirlo.
        $contradictory = array_filter($items, fn ($i) => $i['source'] === 'banco' && $i['override'] !== null && $i['in_period']
            && T::affectsStatement($i['treatment']) && ! Money::isZeroCents($i['amounts']['conciliated']) && Money::isZeroCents($i['amounts']['classifiable']));
        $add('conciliados_reclasificados', 'Pagos conciliados con ERP reclasificados manualmente para sumar (importe que NO se suma otra vez)',
            BigDecimal::zero(),
            Money::sum(array_map(fn ($i) => $i['amounts']['conciliated'], $contradictory)),
            'La parte conciliada ya la reconoce el ERP. Revierta la clasificación manual o revise la conciliación.');

        return $checks;
    }

    /**
     * Calidad financiera del periodo: totales por destino, particiones, diferencias por
     * importe/fecha/folio, diferencia contra Radiografía, integridad de fuentes y
     * eliminaciones internas. Las diferencias se MUESTRAN; nunca se compensan.
     *
     * @param  Period  $period  periodo
     * @param  array  $items  todos los items
     * @param  array  $scoped  items del alcance
     * @param  array  $checks  resultado de checks()
     * @param  array  $radiography  resultado de radiographyReconciliation()
     * @param  bool  $consolidated  alcance consolidado
     * @return array<string, mixed> bloque validation del dataset (status, integrity, unresolved, failed_checks, file_control…)
     */
    private function validation(Period $period, array $items, array $scoped, array $checks, array $radiography, bool $consolidated): array
    {
        $bank = array_values(array_filter($items, fn ($i) => $i['source'] === 'banco'));
        $erp = array_values(array_filter($items, fn ($i) => $i['source'] === 'erp'));
        $total = fn (array $list, string $key) => Money::str2(Money::sum(array_map(fn ($i) => $i['amounts'][$key], $list)));
        $countWith = fn (array $list, string $key) => count(array_filter($list, fn ($i) => ! Money::isZeroCents($i['amounts'][$key])));
        $bucket = fn (array $list, string $key) => ['count' => $countWith($list, $key), 'amount' => $total($list, $key)];

        // Lado archivo POR MOVIMIENTO REPARTIDO: lo leído de cada archivo que aporta, menos lo que
        // el reparto por fecha guardó en otros periodos (MovementControlService::fileControl).
        $srcCargos = Money::sum(array_map(fn ($u) => $u['period_share']['cargos'], $this->activeUploads));
        $srcAbonos = Money::sum(array_map(fn ($u) => $u['period_share']['abonos'], $this->activeUploads));
        $impCargos = Money::sum(array_column($bank, 'cargo'));
        $impAbonos = Money::sum(array_column($bank, 'abono'));

        $partition = function (array $list) use ($total) {
            $gross = Money::of($total($list, 'gross'));
            $parts = Money::sum([$total($list, 'conciliated'), $total($list, 'recognized'), $total($list, 'excluded'), $total($list, 'pending'), $total($list, 'out_of_period')]);

            return ['total' => Money::str2($gross), 'sum_parts' => Money::str2($parts), 'difference' => Money::str2($parts->minus($gross)), 'ok' => Money::isZeroCents($parts->minus($gross))];
        };

        $diffItem = fn (array $i, ?string $difference = null) => [
            'fingerprint' => $i['fingerprint'], 'date' => $i['date'], 'folio' => $i['folio'], 'concept' => $i['concept'],
            'account_slot' => $i['account_slot'], 'bank_amount' => $i['cargo'],
            'erp_amounts' => array_values(array_map(fn ($e) => $e['amount'], (array) $i['erp'])),
            'difference' => $difference, 'delta_days' => $i['reconciliation_delta_days'] ?? null,
            'status' => $i['reconciliation_status'], 'status_label' => R::LABELS[$i['reconciliation_status']] ?? $i['reconciliation_status'],
            'message' => $i['reconciliation_message'],
        ];
        $byStatus = fn (array $statuses) => array_values(array_filter($bank, fn ($i) => $i['in_period'] && in_array($i['reconciliation_status'], $statuses, true)));
        $group = function (array $list, callable $map) {
            $rows = array_map($map, $list);

            return ['count' => count($rows), 'amount' => Money::str2(Money::sum(array_column($rows, 'bank_amount'))), 'items' => $rows];
        };
        $byAmount = $group($byStatus([R::FOLIO_MONTO_DIFERENTE]), function ($i) use ($diffItem) {
            $erpSum = Money::sum(array_map(fn ($e) => $e['amount'], (array) $i['erp']));

            return $diffItem($i, Money::str2(Money::of($i['cargo'])->minus($erpSum)));
        });
        $byDate = $group($byStatus([R::FOLIO_FECHA_DIFERENTE]), fn ($i) => $diffItem($i));
        $byFolio = $group($byStatus([R::FOLIO_SIN_ERP, R::FOLIO_OTRO_PERIODO, R::FOLIO_YA_CONCILIADO, R::FOLIO_AMBIGUO, R::POSIBLE_DUPLICADO_ERP]), fn ($i) => $diffItem($i) + ['out_of_period' => $i['recognition']['out_of_period']]);

        // ── Eliminaciones internas (consolidación) ────────────────────────
        $inPeriodBank = array_values(array_filter($bank, fn ($i) => $i['in_period']));
        $transfers = array_values(array_filter($inPeriodBank, fn ($i) => $i['treatment'] === T::TRANSFERENCIA_INTERNA));
        $paired = array_values(array_filter($transfers, fn ($i) => $i['transfer_pair'] !== null));
        $unpairedTraspasos = array_values(array_filter($transfers, fn ($i) => $i['transfer_pair'] === null && $i['rule_code'] === 'traspaso_cuentas_propias'));
        $internalFlows = array_values(array_filter($transfers, fn ($i) => $i['rule_code'] !== 'traspaso_cuentas_propias'));
        $gross = fn (array $list) => Money::str2(Money::sum(array_map(fn ($i) => $i['amounts']['gross'], $list)));
        $reversals = array_values(array_filter($inPeriodBank, fn ($i) => $i['treatment'] === T::REVERSO));

        // ── Integridad de fuentes ─────────────────────────────────────────
        $lastRun = $this->lastOkRun;
        $currentSig = $this->currentErpSignature;
        $uploadsOk = array_reduce($this->activeUploads, fn ($ok, $u) => $ok && $u['control_ok'] !== false, true);
        $importOk = Money::isZeroCents($srcCargos->minus($impCargos)) && Money::isZeroCents($srcAbonos->minus($impAbonos));
        $stale = $lastRun !== null && $currentSig !== null && $lastRun->erp_signature !== $currentSig;

        $partitions = ['bank' => $partition($bank), 'erp' => $partition($erp), 'all' => $partition($items)];
        // Cada validación fallida trae los movimientos (o archivos) que la explican, no sólo el importe.
        $control = app(MovementControlService::class);
        $failedChecks = array_values(array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'difference' => $c['difference']]
            + $control->itemsForCheck($c['key'], $items, $scoped, $this->fileControl, $this->linkedApplied), array_filter($checks, fn ($c) => ! $c['ok'])));
        if (! $importOk && ! in_array('particion_bancos', array_column($failedChecks, 'key'), true)) {
            $failedChecks[] = ['key' => 'import_matches_source', 'label' => 'Lo importado del periodo = lo que los archivos aportan al periodo',
                'difference' => Money::str2($impCargos->plus($impAbonos)->minus($srcCargos->plus($srcAbonos)))]
                + $control->itemsForCheck('import_matches_source', $items, $scoped, $this->fileControl);
        }

        /*
         * Cada partida sin resolver declara si BLOQUEA la aprobación (`blocking`) y cuánto sigue
         * abierto (`open_count` / `open_amount`):
         *  - pendientes, diferencia de Radiografía y validaciones con diferencia: bloquean siempre.
         *  - diferencias banco↔ERP (importe, fecha, folio) y traspasos sin contraparte: una partida
         *    queda RESUELTA sólo con una clasificación MANUAL (persona, motivo y bitácora) distinta de
         *    «Requiere revisión»; las reglas automáticas no la resuelven. Bloquean mientras quede alguna abierta.
         *  - saldo ERP sin pago bancario (pagos parciales): INFORMATIVA. El gasto ya se reconoce una sola
         *    vez desde el ERP por el periodo de importación (config estado_resultados.reconocimiento.reglas.erp);
         *    el saldo por pagar es un pasivo, no cambia el resultado.
         */
        $unresolved = [];
        // `listed` = movimientos que componen la partida (para «Ver movimientos»); `extra` = archivos/nota.
        $addUnresolved = function (string $key, string $label, int $count, string $amount, bool $blocking = true, ?array $openItems = null, ?callable $openAmount = null, ?array $listed = null, array $extra = []) use (&$unresolved, $control) {
            if ($count > 0 || ! Money::isZeroCents($amount)) {
                $openCount = $openItems === null ? $count : count($openItems);
                $open = $openItems === null ? $amount : Money::str2(Money::sum(array_map($openAmount, $openItems)));
                $unresolved[] = ['key' => $key, 'label' => $label, 'count' => $count, 'amount' => $amount,
                    'blocking' => $blocking && ($openCount > 0 || ! Money::isZeroCents($open)), 'open_count' => $openCount, 'open_amount' => $open,
                    'items' => $extra['items'] ?? $control->refs($listed ?? $openItems ?? []),
                    'open_items' => $openItems === null ? null : $control->refs($openItems),
                    'files' => $extra['files'] ?? [], 'note' => $extra['note'] ?? null];
            }
        };
        $isOpen = fn (array $i) => ($i['override'] ?? null) === null || $i['treatment'] === T::PENDIENTE;
        $cargo = fn (array $i) => $i['cargo'];
        $pendingItems = array_values(array_filter($items, fn ($i) => ! Money::isZeroCents($i['amounts']['pending'])));
        $addUnresolved('pendientes', 'Movimientos pendientes de clasificar (no suman ni se excluyen)', count($pendingItems), $total($pendingItems, 'pending'), true, null, null, $pendingItems);
        $addUnresolved('diferencia_importe', 'Mismo folio con importe diferente al ERP', $byAmount['count'], $byAmount['amount'], true, array_values(array_filter($byStatus([R::FOLIO_MONTO_DIFERENTE]), $isOpen)), $cargo, $byStatus([R::FOLIO_MONTO_DIFERENTE]));
        $addUnresolved('diferencia_fecha', 'Mismo folio e importe con fecha fuera de tolerancia', $byDate['count'], $byDate['amount'], true, array_values(array_filter($byStatus([R::FOLIO_FECHA_DIFERENTE]), $isOpen)), $cargo, $byStatus([R::FOLIO_FECHA_DIFERENTE]));
        $addUnresolved('diferencia_folio', 'Folio sin ERP, de otro periodo, ya conciliado o ambiguo', $byFolio['count'], $byFolio['amount'], true,
            array_values(array_filter($byStatus([R::FOLIO_SIN_ERP, R::FOLIO_OTRO_PERIODO, R::FOLIO_YA_CONCILIADO, R::FOLIO_AMBIGUO, R::POSIBLE_DUPLICADO_ERP]), $isOpen)), $cargo,
            $byStatus([R::FOLIO_SIN_ERP, R::FOLIO_OTRO_PERIODO, R::FOLIO_YA_CONCILIADO, R::FOLIO_AMBIGUO, R::POSIBLE_DUPLICADO_ERP]));
        $erpPartial = array_values(array_filter($erp, fn ($i) => $i['erp_payment_status'] === 'erp_pago_parcial'));
        $addUnresolved('erp_saldo_pendiente', 'Saldo ERP sin pago bancario identificado (pagos parciales)', count($erpPartial), Money::str2(Money::sum(array_map(fn ($i) => $i['erp_payment']['pending'], $erpPartial))), false, null, null, $erpPartial);
        $addUnresolved('traspasos_sin_contraparte', 'Traspasos entre cuentas sin contraparte en la otra cuenta', count($unpairedTraspasos), $gross($unpairedTraspasos), true,
            array_values(array_filter($unpairedTraspasos, $isOpen)), fn ($i) => $i['amounts']['gross'], $unpairedTraspasos);
        if ($this->corpData['upload'] !== null) {
            // NOI de corporativo: posibles dobles conteos (regla en appendCorporatePayroll()).
            $corpBankErp = array_values(array_filter($items, fn ($i) => in_array($i['source'], ['banco', 'erp'], true) && $i['in_period'] && $i['treatment'] === T::NOMINA_CORPORATIVA));
            $addUnresolved('noi_corporativo_doble_conteo', 'Nómina corporativa desde bancos/ERP además del NOI de corporativo: confirma con una clasificación manual que no es el mismo pago', count($corpBankErp), Money::str2(Money::sum(array_map(fn ($i) => $i['impact']['amount'], $corpBankErp))), true,
                array_values(array_filter($corpBankErp, fn ($i) => ($i['override'] ?? null) === null)), fn ($i) => $i['impact']['amount'], $corpBankErp);
            $corpInBranch = array_values(array_filter($items, fn ($i) => $i['source'] === 'noi_corp' && $i['rule_code'] === 'nomina_corporativa_ya_en_noi_sucursales' && $i['treatment'] === T::CUBIERTO_RADIOGRAFIA));
            $addUnresolved('noi_corporativo_en_noi_sucursales', 'Colaboradores del NOI de corporativo que ya están en el NOI de sucursales (Radiografía ya los suma: no se cuentan otra vez)', count($corpInBranch), $total($corpInBranch, 'gross'), false, null, null, $corpInBranch);
        }
        if (! ($radiography['base_ok'] ?? true)) {
            $addUnresolved('radiografia_no_explicada', 'Diferencia NO explicada contra Radiografía', 1, (string) $radiography['difference_base']);
        }
        foreach ($failedChecks as $fc) {
            $addUnresolved('control_'.$fc['key'], 'Validación con diferencia: '.$fc['label'], 1, $fc['difference'], true, null, null, null,
                ['items' => $fc['items'] ?? [], 'files' => $fc['files'] ?? [], 'note' => $fc['note'] ?? null]);
        }

        $noi = $this->noiData;
        $noiLinked = array_values(array_filter($bank, fn ($i) => $i['noi_employee_id'] !== null));

        return [
            // Lo ya confirmado o informativo sigue listado, pero no impide cerrar el mes.
            'status' => $failedChecks === [] && $partitions['all']['ok'] && $importOk ? (! in_array(true, array_column($unresolved, 'blocking'), true) ? 'ok' : 'con_pendientes') : 'con_diferencias',
            'scope_note' => $consolidated ? null : 'Las validaciones de partición cubren todos los movimientos del periodo (no sólo los de la sucursal).',
            'criterion' => Dimensions::criterion(),
            'totals' => [
                'source' => ['count' => array_sum(array_map(fn ($u) => $u['period_share']['count'], $this->activeUploads)), 'cargos' => Money::str2($srcCargos), 'abonos' => Money::str2($srcAbonos), 'total' => Money::str2($srcCargos->plus($srcAbonos))],
                'imported' => ['count' => count($bank), 'cargos' => Money::str2($impCargos), 'abonos' => Money::str2($impAbonos), 'total' => Money::str2($impCargos->plus($impAbonos))],
                'erp_outside' => ['count' => count($erp), 'total' => $total($erp, 'gross')],
                'conciliated' => $bucket($items, 'conciliated'),
                'recognized' => $bucket($items, 'recognized'),
                'excluded_justified' => $bucket($items, 'excluded'),
                // Parte de «excluido» que es «Ya considerado» parcial (informativo: ya está dentro de excluded_justified).
                'considered' => $bucket($items, 'considered'),
                'pending' => $bucket($items, 'pending'),
                'out_of_period' => $bucket($items, 'out_of_period'),
            ],
            'partition' => $partitions,
            'differences' => ['by_amount' => $byAmount, 'by_date' => $byDate, 'by_folio' => $byFolio],
            'radiography' => [
                'er' => $radiography['er_ebitda_sucursales'], 'radiografia' => $radiography['radiografia_ebitda'],
                'difference' => $radiography['difference'], 'base_difference' => $radiography['difference_base'],
                'ok' => $radiography['ok'], 'base_ok' => $radiography['base_ok'], 'explained' => $radiography['explanations'],
            ],
            'integrity' => [
                'status' => $uploadsOk && $importOk && ! $stale ? 'ok' : 'con_incidencias',
                'import_matches_source' => $importOk,
                'uploads' => array_map(fn ($u) => array_intersect_key($u, array_flip(['upload_id', 'slot', 'file', 'hash', 'control_ok', 'control_cargos', 'control_abonos', 'read_cargos', 'read_abonos', 'movements', 'own', 'upload_period'])), $this->activeUploads),
                'erp_signature' => $currentSig,
                'erp_signature_last_run' => $lastRun?->erp_signature,
                'erp_stale' => $stale,
                'input_signature_last_run' => $lastRun?->input_signature,
                'rules_version_last_run' => $lastRun?->rules_version,
                'recognition_version_last_run' => $lastRun?->recognition_version,
            ],
            'eliminations' => [
                'transfers' => ['pairs' => count(array_unique(array_column($paired, 'transfer_pair'))), 'count' => count($paired), 'amount' => $gross($paired)],
                'unpaired_transfers' => ['count' => count($unpairedTraspasos), 'amount' => $gross($unpairedTraspasos), 'items' => array_map(fn ($i) => ['fingerprint' => $i['fingerprint'], 'date' => $i['date'], 'account_slot' => $i['account_slot'], 'cargo' => $i['cargo'], 'abono' => $i['abono'], 'concept' => $i['concept']], $unpairedTraspasos)],
                'internal_flows' => ['count' => count($internalFlows), 'amount' => $gross($internalFlows)],
                'reversals' => ['pairs' => count(array_unique(array_filter(array_column($reversals, 'reversal_pair')))), 'count' => count($reversals), 'amount' => $gross($reversals)],
                'corporate_allocation' => 'Sin asignación automática de costos corporativos a sucursales: Corporativo y DG sólo se presentan en el consolidado.',
            ],
            'noi' => [
                'employees' => $noi['employees_count'] ?? 0,
                'total' => $noi['total'] ?? '0.00',
                'unassigned_total' => $noi['unassigned_total'] ?? '0.00',
                'unassigned_employees' => $noi['unassigned_employees'] ?? 0,
                'linked_payments' => ['count' => count($noiLinked), 'amount' => Money::str2(Money::sum(array_column($noiLinked, 'cargo')))],
                'recognizing_rule' => 'La nómina de un colaborador NOI la reconoce el NOI (Nómina sucursales, vía Radiografía). El pago bancario y la requisición ERP que lo nombran son evidencia; nunca un segundo gasto.',
            ],
            'unresolved' => $unresolved,
            'failed_checks' => $failedChecks,
            // Control total (20-nov-2026): partición completa de cada archivo que aporta al periodo.
            'file_control' => $this->fileControl,
        ];
    }

    /**
     * Lo que queda FUERA del resultado (CAPEX, capital de deuda, traspasos, personales,
     * recuperables, balance, puente, cubierto por Radiografía, conciliado ERP, duplicados, fuera
     * de periodo y pendientes) agrupado por tratamiento en orden fijo, más los flujos manuales de
     * CAPEX y capital de deuda capturados en Ajustes.
     *
     * @param  array  $items  items
     * @param  array  $adj  ajustes del alcance
     * @return array{groups:list<array>, manual_flows:list<array>}
     */
    private function outside(array $items, array $adj): array
    {
        $groups = [];
        $add = function (string $t, BigDecimal $cargo, BigDecimal $abono) use (&$groups) {
            $groups[$t] ??= ['key' => $t, 'label' => T::label($t), 'explain' => T::explain($t), 'count' => 0, 'cargos' => BigDecimal::zero(), 'abonos' => BigDecimal::zero()];
            $groups[$t]['count']++;
            $groups[$t]['cargos'] = $groups[$t]['cargos']->plus($cargo);
            $groups[$t]['abonos'] = $groups[$t]['abonos']->plus($abono);
        };
        foreach ($items as $i) {
            $t = (! $i['in_period']) ? T::FUERA_PERIODO : $i['treatment'];
            // «Ya considerado» parcial: esa parte va a su grupo y el resto sigue a su tratamiento.
            $consCargo = $this->consideredSide($i, 'cargo');
            $consAbono = $this->consideredSide($i, 'abono');
            if ($i['in_period'] && ($i['considered_treatment'] ?? null) !== null) {
                $add($i['considered_treatment'], $consCargo, $consAbono);
            }
            if (T::group($t) !== 'fuera' && $t !== T::PENDIENTE) {
                continue;
            }
            $add($t, Money::of($i['cargo'])->minus($consCargo), Money::of($i['abono'])->minus($consAbono));
        }
        $order = [T::CAPEX, T::CAPITAL_DEUDA, T::TRANSFERENCIA_INTERNA, T::RECUPERABLE, T::BALANCE, T::PUENTE_TERCEROS, T::CUBIERTO_RADIOGRAFIA, T::CUBIERTO_NOI_CORPORATIVO, T::YA_CONSIDERADO, T::CONCILIADO_ERP, T::DUPLICADO, T::REVERSO, T::FUERA_PERIODO, T::PENDIENTE];
        $out = [];
        foreach ($order as $k) {
            if (isset($groups[$k])) {
                $g = $groups[$k];
                $out[] = ['cargos' => Money::str2($g['cargos']), 'abonos' => Money::str2($g['abonos'])] + $g;
            }
        }

        return [
            'groups' => $out,
            'manual_flows' => [
                ['key' => 'capex', 'label' => $adj['capex']['label'], 'state' => $adj['capex']['state'], 'amount' => $adj['capex']['amount'], 'effect' => $adj['capex']['effect']],
                ['key' => 'capital_deuda', 'label' => $adj['capital_deuda']['label'], 'state' => $adj['capital_deuda']['state'], 'amount' => $adj['capital_deuda']['amount'], 'effect' => $adj['capital_deuda']['effect']],
            ],
        ];
    }

    /**
     * Indicadores informativos del alcance: márgenes y pesos de nómina/OPEX sobre ingresos,
     * cartera y mora (consolidado: cartera global sin filtro; sucursal: su fila), y rotación de
     * personal (fact_rotacion derivado de NOI). No afectan el resultado.
     *
     * @param  array  $row  fila de Radiografía del alcance
     * @param  array  $base  base completa
     * @param  array  $r  resultados
     * @param  array  $c  controles
     * @param  bool  $consolidated  alcance consolidado
     * @param  string  $scope  alcance
     * @return array<string, mixed>
     */
    private function indicators(array $row, array $base, array $r, array $c, bool $consolidated, string $scope): array
    {
        $ing = $r['ingresos_operativos'];
        $pct = fn (?BigDecimal $v) => $v === null ? null : Money::pct($v, $ing);
        $nominaTotal = $c['nomina_sucursales']->plus($c['nomina_corporativa']);
        $cartera = $consolidated ? Money::of($base['cartera']['valor_cartera'] ?? 0) : Money::of($row['valor_cartera'] ?? 0);
        $mora = $consolidated
            ? Money::of($base['cartera']['cartera_vencida'] ?? 0)
            : Money::sum([$row['mora_0_30'] ?? 0, $row['mora_31_60'] ?? 0, $row['mora_61_90'] ?? 0, $row['mora_91_120'] ?? 0, $row['mora_120_plus'] ?? 0]);
        $rot = $base['rotacion'];
        $rotScope = $consolidated ? $rot : ($rot['por_sucursal'][mb_strtoupper($scope)] ?? null);

        return [
            'financial' => [
                ['key' => 'margen_ebitda', 'label' => 'Margen EBITDA', 'value' => $pct($r['ebitda']), 'unit' => '%'],
                ['key' => 'margen_ebit', 'label' => 'Margen EBIT', 'value' => $pct($r['ebit']), 'unit' => '%'],
                ['key' => 'margen_ebt', 'label' => 'Margen antes de impuestos', 'value' => $pct($r['ebt']), 'unit' => '%'],
                ['key' => 'margen_neto', 'label' => 'Margen neto', 'value' => $pct($r['utilidad_neta']), 'unit' => '%'],
                ['key' => 'opex_ingreso', 'label' => 'OPEX / ingreso', 'value' => $pct($r['opex_total']), 'unit' => '%'],
                ['key' => 'nomina_ingreso', 'label' => 'Nómina / ingreso', 'value' => $pct($nominaTotal), 'unit' => '%'],
                ['key' => 'corporativo_ingreso', 'label' => 'Corporativo / ingreso', 'value' => $consolidated ? $pct($c['opex_corporativo']->plus($c['nomina_corporativa'])) : null, 'unit' => '%'],
                ['key' => 'dg_ingreso', 'label' => 'Retiros DG y otras marcas / ingreso', 'value' => $consolidated ? $pct($c['dg']) : null, 'unit' => '%'],
            ],
            // Informativos: NO entran a la fórmula del Estado de Resultados.
            'informative' => [
                ['key' => 'cartera', 'label' => 'Valor de cartera', 'value' => Money::str2($cartera), 'unit' => 'MXN'],
                ['key' => 'mora', 'label' => 'Cartera vencida (mora)', 'value' => Money::str2($mora), 'unit' => 'MXN'],
                ['key' => 'mora_pct', 'label' => 'Mora % sobre cartera', 'value' => Money::pct($mora, $cartera), 'unit' => '%'],
                ['key' => 'colocacion', 'label' => 'Colocación', 'value' => Money::str2($row['colocacion'] ?? 0), 'unit' => 'MXN'],
                ['key' => 'creditos_colocados', 'label' => 'Créditos colocados', 'value' => (string) (int) ($row['creditos_colocados'] ?? 0), 'unit' => 'n'],
                ['key' => 'recuperacion', 'label' => 'Recuperación total', 'value' => Money::str2($row['recuperacion_total'] ?? 0), 'unit' => 'MXN'],
                ['key' => 'capital_recuperado', 'label' => 'Capital recuperado (no es ingreso)', 'value' => Money::str2($row['capital_recuperado'] ?? 0), 'unit' => 'MXN'],
                ['key' => 'excedentes', 'label' => 'Excedentes enviados a corporativo', 'value' => Money::str2($row['excedentes'] ?? 0), 'unit' => 'MXN'],
                ['key' => 'fondeo', 'label' => 'Préstamos intersucursales', 'value' => Money::str2($row['prestamos_fondea'] ?? 0), 'unit' => 'MXN'],
                ['key' => 'plantilla', 'label' => 'Plantilla (promedio)', 'value' => $rotScope ? (string) round((float) $rotScope['plantilla'], 2) : null, 'unit' => 'n'],
                ['key' => 'altas_bajas', 'label' => 'Altas / bajas', 'value' => $rotScope ? $rotScope['altas'].' / '.$rotScope['bajas'] : null, 'unit' => 'txt'],
                ['key' => 'rotacion', 'label' => 'Índice de rotación', 'value' => $rotScope && (float) $rotScope['plantilla'] > 0 ? (string) round($rotScope['bajas'] / $rotScope['plantilla'] * 100, 2) : null, 'unit' => '%'],
            ],
        ];
    }

    /**
     * Consultas de fuentes que NO dependen del alcance (una vez por foto de datos).
     *
     * @param  Period  $period  periodo
     * @param  array  $base  base de Radiografía
     * @param  string  $currentSig  firma ERP vigente (para detectar procesamiento desactualizado)
     * @return array<string, mixed> conteos ERP/NOI/IMSS, consolidado de Radiografía, última corrida, cargas…
     */
    private function sourcesShared(Period $period, array $base, string $currentSig): array
    {
        $dataIds = $base['data_ids'];
        $erpSource = DB::table('data_sources')->where('code', 'gastos_erp')->value('id');

        return [
            'period' => $period,
            'erp_count' => $erpSource ? DB::table('fact_expenses as e')->join('report_uploads as ru', 'ru.id', '=', 'e.report_upload_id')
                ->whereIn('e.period_id', $dataIds)->where('ru.data_source_id', $erpSource)->count() : 0,
            'noi_count' => DB::table('fact_noi_movements')->whereIn('period_id', $dataIds)->count(),
            'imss_count' => DB::table('fact_imss')->whereIn('period_id', $dataIds)->count(),
            'summary' => RadiographySummary::current($period->id),
            'last_run' => EstadoResultadosRun::query()->with('user:id,name')->where('period_id', $period->id)->latest('id')->first(),
            'last_ok_run' => EstadoResultadosRun::query()->where('period_id', $period->id)->where('status', 'ok')->latest('id')->first(),
            // Antes se volvía a leer TODO el ERP sólo para recalcular su firma: es la misma foto de items().
            'current_sig' => $currentSig,
            'uploads' => EstadoResultadosUpload::query()->with('uploader:id,name')->where('period_id', $period->id)->orderByDesc('id')->get(),
            // Diagnóstico de lo que el ER ve en Carga de archivos (sólo lectura) y del NOI de corporativo.
            'diagnosis' => $this->inspector->inspect($period, $dataIds),
            'payroll_history' => Schema::hasTable('estado_resultados_payroll_uploads')
                ? DB::table('estado_resultados_payroll_uploads as pu')->leftJoin('users as u', 'u.id', '=', 'pu.uploaded_by')
                    ->where('pu.period_id', $period->id)->orderByDesc('pu.id')->limit(20)
                    ->get(array_merge(['pu.id', 'pu.original_name', 'pu.status', 'pu.file_hash', 'pu.employees_count', 'pu.created_at', 'u.name as uploader'],
                        Schema::hasColumn('estado_resultados_payroll_uploads', 'variant') ? ['pu.variant'] : []))
                    ->map(fn ($r) => [
                        'id' => (int) $r->id, 'name' => (string) $r->original_name, 'status' => (string) $r->status, 'hash' => substr((string) $r->file_hash, 0, 12),
                        'variant' => (string) ($r->variant ?? 'noi'),
                        'movements' => (int) $r->employees_count, 'uploaded_by' => $r->uploader,
                        'uploaded_at' => $r->created_at ? Carbon::parse($r->created_at)->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
                    ])->all()
                : [],
            'unprocessed' => EstadoResultadosMovement::query()->where('period_id', $period->id)->whereNull('processed_at')->exists(),
            // Firma vigente del catálogo de conceptos (si difiere de la del último procesamiento: reprocesar).
            'catalog_signature' => app(ConceptCatalogService::class)->signature(),
            'exports' => EstadoResultadosExport::query()->with('user:id,name')
                ->where('period_id', $period->id)->latest('id')->limit(15)->get()
                ->map(fn ($e) => [
                    'format' => $e->format, 'scope' => $e->scope_key, 'hash' => substr($e->dataset_hash, 0, 12),
                    'user' => $e->user?->name, 'at' => $e->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                ])->all(),
        ];
    }

    /**
     * Bloque sources del dataset: estado de Radiografía, ERP, NOI, cada cuenta bancaria (archivo 1
     * obligatorio y 2 opcional, con ciclo de vida y avisos), procesamiento (última corrida, ERP
     * desactualizado, sin procesar), NOI de corporativo y la checklist de SourceChecklist.
     *
     * @param  array  $shared  resultado de sourcesShared()
     * @param  array  $items  items
     * @param  array  $adj  ajustes del alcance
     * @return array<string, mixed>
     */
    private function sources(array $shared, array $items, array $adj): array
    {
        ['erp_count' => $erpCount, 'noi_count' => $noiCount, 'imss_count' => $imssCount, 'summary' => $summary,
            'last_run' => $lastRun, 'current_sig' => $currentSig, 'uploads' => $uploads] = $shared;
        $slots = [];
        $uploadPayload = fn (EstadoResultadosUpload $active, int $pendingReview) => [
            'id' => $active->id, 'part' => (int) ($active->file_part ?? 1), 'name' => $active->original_name, 'account' => $active->account_label, 'hash' => $active->file_hash,
            'movements' => $active->movements_count, 'detail_lines' => $active->detail_lines_count, 'out_of_period' => $active->out_of_period_count,
            'total_cargos' => Money::str2($active->total_cargos), 'total_abonos' => Money::str2($active->total_abonos),
            'control_ok' => $active->control_ok, 'warnings' => $active->warnings ?? [],
            // Avisos clasificados (informativa | bloqueante) y ciclo de vida del archivo.
            'warnings_detail' => $active->warningsDetailed(),
            'blocking_warnings' => $active->blockingWarningsList(),
            'lifecycle' => $lifecycle = EstadoResultadosUpload::lifecycleFor((string) $active->status, $active->control_ok, $active->status === EstadoResultadosUpload::STATUS_PROCESSED, $pendingReview, count($active->blockingWarningsList())),
            'lifecycle_label' => EstadoResultadosUpload::lifecycleLabel($lifecycle),
            'first_date' => $active->first_movement_date?->format('Y-m-d'), 'last_date' => $active->last_movement_date?->format('Y-m-d'),
            'uploaded_by' => $active->uploader?->name, 'uploaded_at' => $active->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
        ];
        foreach (EstadoResultadosUploadService::SLOTS as $slot => $label) {
            // 20-nov-2026: cada cuenta tiene archivo 1 (obligatorio) y archivo 2 (opcional).
            $activeParts = [];
            foreach (array_keys(EstadoResultadosUploadService::PARTS) as $part) {
                $activeParts[$part] = $uploads->first(fn ($u) => $u->account_slot === $slot && (int) ($u->file_part ?? 1) === $part && $u->status !== EstadoResultadosUpload::STATUS_REPLACED);
            }
            $active = $activeParts[1] ?? null;
            $loaded = array_values(array_filter($activeParts));
            $pendingReview = count(array_filter($items, fn ($i) => $i['account_slot'] === $slot && $i['in_period'] && $i['treatment'] === T::PENDIENTE));
            // La cuenta está lista con el archivo 1; el archivo 2, si existe, también debe estar procesado y cuadrar.
            $status = match (true) {
                ! $active => 'pendiente',
                array_filter($loaded, fn ($u) => $u->status === EstadoResultadosUpload::STATUS_LOADED) !== [] => 'cargado',
                array_filter($loaded, fn ($u) => $u->control_ok === false) !== [] || $pendingReview > 0 => 'con_incidencias',
                default => 'procesado',
            };
            $parts = [];
            foreach (EstadoResultadosUploadService::PARTS as $part => $partLabel) {
                $u = $activeParts[$part];
                $parts[] = [
                    'part' => $part,
                    'label' => $partLabel,
                    'required' => $part !== EstadoResultadosUploadService::OPTIONAL_PART,
                    'status' => match (true) {
                        ! $u => $part === EstadoResultadosUploadService::OPTIONAL_PART ? 'opcional' : 'pendiente',
                        $u->status === EstadoResultadosUpload::STATUS_LOADED => 'cargado',
                        $u->control_ok === false || count($u->blockingWarningsList()) > 0 => 'con_incidencias',
                        default => 'procesado',
                    },
                    'upload' => $u ? $uploadPayload($u, $pendingReview) : null,
                ];
            }
            $slots[] = [
                'key' => $slot,
                'label' => $label,
                'status' => $status,
                // `upload` = archivo 1 (compatibilidad); `parts` = archivo 1 y archivo 2.
                'upload' => $active ? $uploadPayload($active, $pendingReview) : null,
                'parts' => $parts,
                'pending_review' => $pendingReview,
                'history' => $uploads->where('account_slot', $slot)->values()->map(fn ($u) => [
                    'id' => $u->id, 'part' => (int) ($u->file_part ?? 1), 'name' => $u->original_name, 'status' => $u->status, 'hash' => substr($u->file_hash, 0, 12),
                    'lifecycle' => $u->status === EstadoResultadosUpload::STATUS_REPLACED ? EstadoResultadosUpload::LIFECYCLE_REEMPLAZADO : ($u->lifecycle ?? null),
                    'movements' => $u->movements_count, 'uploaded_by' => $u->uploader?->name,
                    'uploaded_at' => $u->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                ])->all(),
            ];
        }

        $adjCounts = ['capturado' => 0, 'confirmado_cero' => 0, 'sin_informacion' => 0];
        foreach ($adj as $a) {
            $adjCounts[$a['state']]++;
        }
        // También cuenta lo que llegó por fecha desde archivos subidos en otro periodo.
        $hasBank = $uploads->contains(fn ($u) => $u->status !== EstadoResultadosUpload::STATUS_REPLACED)
            || array_filter($items, fn ($i) => ($i['source'] ?? null) === 'banco') !== [];
        $stale = $lastRun && $lastRun->status === 'ok' && $lastRun->erp_signature !== $currentSig;
        $staleCatalog = $lastRun && $lastRun->status === 'ok'
            && ($lastRun->summary['catalogo']['firma'] ?? ConceptCatalogService::EMPTY_SIGNATURE) !== ($shared['catalog_signature'] ?? ConceptCatalogService::EMPTY_SIGNATURE);
        $unprocessed = $shared['unprocessed'];
        $diag = $shared['diagnosis'] ?? [];

        $out = [
            'radiografia' => [
                'label' => 'Radiografía (base EBITDA sucursales)',
                'status' => $summary ? 'procesado' : 'con_incidencias',
                'detail' => $summary ? 'Radiografía generada; el nivel 1 usa sus mismas reglas.' : 'La Radiografía del periodo no está generada; el nivel 1 se calcula en vivo con las mismas reglas.',
            ],
            'erp' => [
                'label' => 'ERP de gastos',
                'status' => $erpCount > 0 ? ($stale ? 'con_incidencias' : 'procesado') : 'pendiente',
                'detail' => $erpCount > 0 ? "{$erpCount} requisiciones del periodo".($stale ? ' · el ERP cambió después del último procesamiento: vuelva a procesar.' : '') : ($diag['erp']['message'] ?? 'Sin ERP cargado para el periodo (se carga en Carga de archivos).'),
                'count' => $erpCount,
                'diagnosis' => $diag['erp'] ?? null,
            ],
            'nomina' => [
                'label' => 'Nómina (NOI + IMSS)',
                'status' => $noiCount > 0 ? 'procesado' : 'pendiente',
                'detail' => $noiCount > 0 ? "{$noiCount} movimientos NOI · {$imssCount} registros IMSS" : ($diag['nomina']['message'] ?? 'Sin NOI cargado para el periodo.'),
                'count' => $noiCount,
                'diagnosis' => $diag['nomina'] ?? null,
            ],
            'cuentas' => $slots,
            'ajustes' => [
                'label' => 'Ajustes contables',
                'status' => $adjCounts['sin_informacion'] === 0 ? 'procesado' : ($adjCounts['capturado'] + $adjCounts['confirmado_cero'] > 0 ? 'con_incidencias' : 'pendiente'),
                'detail' => "{$adjCounts['capturado']} capturados · {$adjCounts['confirmado_cero']} confirmados en $0 · {$adjCounts['sin_informacion']} sin información",
                'counts' => $adjCounts,
            ],
            'procesamiento' => [
                'label' => 'Conciliación y clasificación',
                'status' => ! $hasBank ? 'pendiente' : ($unprocessed || ! $lastRun ? 'cargado' : ($stale || $staleCatalog || $lastRun->status !== 'ok' ? 'con_incidencias' : 'procesado')),
                'last_run' => $lastRun ? [
                    'status' => $lastRun->status, 'user' => $lastRun->user?->name,
                    'at' => $lastRun->finished_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
                    'summary' => $lastRun->summary, 'error' => $lastRun->error, 'rules_version' => $lastRun->rules_version,
                ] : null,
                'stale_erp' => $stale,
                'stale_catalog' => $hasBank && $staleCatalog,
                'unprocessed' => $unprocessed,
            ],
            'exportaciones' => $shared['exports'],
        ];
        $out['noi_corporativo'] = $this->corporatePayrollSource($shared, $items);
        $out['checklist'] = SourceChecklist::build((string) $shared['period']->label, $out, $diag, array_values($adj),
            (bool) config('estado_resultados.fuentes.noi_corporativo_obligatorio', false));

        return $out;
    }

    /** Tarjeta del NOI de corporativo (fuente propia del ER) para Fuentes. */
    private function corporatePayrollSource(array $shared, array $items): array
    {
        $upload = $this->corpData['upload'];
        $slots = $this->corpData['uploads'] ?? ['fiscal' => null, 'noi' => $upload];
        $totalPerc = Money::str2(Money::sum(array_map(fn ($u) => (string) $u->total_percepciones, array_values(array_filter($slots)))));
        $employees = count($this->corpData['employees'] ?? []);
        $corpItems = array_values(array_filter($items, fn ($i) => $i['source'] === 'noi_corp'));
        $overlap = array_values(array_filter($corpItems, fn ($i) => $i['rule_code'] === 'nomina_corporativa_ya_en_noi_sucursales'));
        $recognized = Money::sum(array_map(fn ($i) => $i['impact']['amount'], array_filter($corpItems, fn ($i) => $i['impact']['included'])));
        $other = array_filter($items, fn ($i) => $i['source'] !== 'noi_corp' && $i['in_period'] && $i['treatment'] === T::NOMINA_CORPORATIVA);

        return [
            'key' => 'noi_corporativo',
            'label' => 'NOI de corporativo',
            'status' => $upload ? 'procesado' : 'pendiente',
            'required' => (bool) config('estado_resultados.fuentes.noi_corporativo_obligatorio', false),
            'detail' => $upload
                ? $employees.' colaborador(es) · percepciones $'.number_format((float) $totalPerc, 2).' (NOI fiscal + NOI) · reconocido en Nómina corporativa $'.number_format((float) Money::str2($recognized), 2)
                : 'Sin NOI de corporativo para el periodo (se sube aquí).',
            'upload' => CorporatePayrollUploadService::payload($upload),
            // Dos ranuras (02-dic-2026): cada una con su archivo vigente; el total es la suma.
            'uploads' => array_map(fn ($u) => CorporatePayrollUploadService::payload($u), $slots),
            'total_percepciones' => $totalPerc,
            'employees' => $employees,
            'recognized' => Money::str2($recognized),
            'overlap' => ['count' => count($overlap), 'amount' => Money::str2(Money::sum(array_column($overlap, 'cargo')))],
            'other_sources_amount' => Money::str2(Money::sum(array_map(fn ($i) => $i['impact']['amount'], $other))),
            'rule' => 'Costo = Σ percepciones del NOI de corporativo (NOI fiscal + NOI: los dos archivos se suman por colaborador; el mismo archivo no se acepta en las dos ranuras). No se suma otra vez: (1) un colaborador que ya está en el NOI de sucursales (Radiografía lo incluye); (2) un pago de banco/ERP que nombra a un colaborador del NOI de corporativo (queda por revisar); el resto de nómina corporativa de banco/ERP se marca para confirmar.',
            'history' => $shared['payroll_history'] ?? [],
        ];
    }

    /**
     * Item interno → movimiento público del dataset: agrega etiquetas de conciliación y
     * tratamiento, presenta las dimensiones (incluida la de reconocimiento) y retira los campos
     * internos (dimensions_raw, recognizing_hint, recognition, import_status).
     *
     * @param  array  $i  item interno
     * @return array<string, mixed>
     */
    private function publicItem(array $i): array
    {
        $i['reconciliation_label'] = R::LABELS[$i['reconciliation_status']] ?? match ($i['reconciliation_status']) {
            'erp' => 'Registro ERP',
            'erp_con_pago_bancario' => 'Registro ERP con pago bancario',
            'sin_procesar' => 'Sin procesar',
            'noi_corporativo' => 'NOI de corporativo',
            default => $i['reconciliation_status'],
        };
        $i['treatment_label'] = T::label($i['treatment']);
        $i['treatment_group'] = T::group($i['treatment']);
        $i['treatment_explain'] = T::explain($i['treatment']);
        $i['suggested_label'] = $i['suggested_treatment'] ? T::label($i['suggested_treatment']) : null;
        $i += ['concept_rule_id' => null, 'concept_label' => null, 'credit_split' => null, 'concept_type' => null];

        $rec = $i['recognition'];
        $i['dimensions'] = Dimensions::present($i['dimensions_raw'], [
            'key' => $rec['out_of_period'] ?? 'en_periodo',
            'label' => $rec['out_of_period'] ? Dimensions::OUT_OF_PERIOD[$rec['out_of_period']] : 'Se reconoce en este periodo',
            'period_id' => $rec['period_id'],
            'period_code' => $rec['period_code'],
            'basis' => $rec['basis'],
            'basis_label' => Dimensions::BASIS[$rec['basis']],
            'out_of_period' => $rec['out_of_period'],
            'out_of_period_label' => $rec['out_of_period'] ? Dimensions::OUT_OF_PERIOD[$rec['out_of_period']] : null,
        ]);
        unset($i['dimensions_raw'], $i['recognizing_hint'], $i['recognition'], $i['import_status']);

        return $i;
    }

    /** Hash de TODAS las cifras del dataset (excluye la hora de generación). */
    private function hash(array $dataset): string
    {
        $v = $dataset['validation'];
        $payload = [
            'period' => $dataset['meta']['period'],
            'scope' => $dataset['meta']['scope']['key'],
            'recognition' => [$dataset['meta']['recognition']['version'], $dataset['meta']['dimensions_version']],
            'model' => $dataset['meta']['model']['version'],
            'results' => $dataset['results'],
            'controls' => $dataset['controls'],
            'statement' => $dataset['statement'],
            'checks' => array_map(fn ($c) => [$c['key'], $c['actual'], $c['expected']], $dataset['checks']),
            'conciliation' => array_diff_key($dataset['conciliation'], ['por_estado' => true]),
            'movements' => array_map(fn ($m) => [
                $m['fingerprint'], $m['treatment'], $m['impact']['amount'], $m['dimensions']['inclusion']['key'],
                $m['dimensions']['category']['key'], $m['amounts']['conciliated'], $m['amounts']['pending'],
            ], $dataset['movements']),
            'adjustments' => array_map(fn ($a) => [$a['key'], $a['state'], $a['amount']], $dataset['adjustments']),
            'validation' => [
                $v['status'], $v['totals'], $v['partition'],
                array_map(fn ($d) => [$d['count'], $d['amount']], $v['differences']),
                $v['radiography'], $v['integrity']['status'], $v['eliminations']['transfers'], $v['eliminations']['reversals'],
                $v['unresolved'],
            ],
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
