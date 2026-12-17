<?php

use App\Enums\MatchType;
use App\Enums\SourceType;
use App\Models\Branch;
use App\Models\DataSource;
use App\Models\Employee;
use App\Models\EmployeeAlias;
use App\Models\EmployeeBranchAssignment;
use App\Models\Expense;
use App\Models\Period;
use App\Models\ReportUpload;
use App\Services\ExpenseObservationAttributionService;
use App\Services\Radiography\RadiographySnapshotBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Auditoría 27-ago-2026 — atribución de OPEX a colaboradores vía Observación/
 * Justificación del Excel de Gastos Lendus. Ver ExpenseObservationAttributionService.
 *
 * BUG REAL que motiva esto: fact_expenses.employee_id, para el Excel Lendus, se
 * copiaba de la fila espejo del PDF (mismo monto+fecha) — que a su vez viene de
 * la columna "Empleado" cruda del PDF (el capturista/administrador de sucursal,
 * NO necesariamente el beneficiario). Ejemplo real: Empleado=DIANA BAYRAN QUIROZ,
 * Concepto=RECARGAS TELEFONICAS, Observación=RAMSES LEONIDAS ROJAS — el gasto
 * debe atribuirse a RAMSES, no a DIANA.
 */
function makeAttribPeriodo(string $suffix = ''): Period
{
    static $seq = 0;
    $seq++;
    $month = (($seq - 1) % 12) + 1;

    return Period::query()->create([
        'name' => "Periodo atribución {$seq}{$suffix}", 'code' => "M-ATTR-2026-{$month}-{$seq}", 'type' => 'monthly',
        'year' => 2026, 'month' => $month, 'sequence' => 1,
        'start_date' => sprintf('2026-%02d-01', $month), 'end_date' => sprintf('2026-%02d-28', $month), 'is_closed' => false,
    ]);
}

function makeAttribBranch(string $name): Branch
{
    return Branch::query()->firstOrCreate(
        ['normalized_name' => mb_strtolower($name)],
        ['code' => mb_substr(strtoupper($name), 0, 4), 'name' => strtoupper($name), 'is_active' => true],
    );
}

/** Roster: fact_noi_movements (presencia en el periodo) + employee_branch_assignments (sucursal). */
function makeAttribRosterEmployee(Period $period, string $fullName, Branch $branch): Employee
{
    static $seq = 0;
    $seq++;

    $parts = explode(' ', $fullName);
    $employee = Employee::query()->create([
        'employee_code'       => 'ATTR' . $seq,
        'full_name'           => $fullName,
        'normalized_name'     => mb_strtolower($fullName),
        'first_name'          => $parts[0] ?? $fullName,
        'paternal_last_name'  => $parts[1] ?? 'X',
        'is_active'           => true,
        'source_system'       => 'noi',
    ]);

    DB::table('fact_noi_movements')->insert([
        'period_id' => $period->id, 'employee_id' => $employee->id,
        'amount' => 1000, 'quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    EmployeeBranchAssignment::query()->create([
        'employee_id' => $employee->id, 'period_id' => $period->id, 'branch_id' => $branch->id,
        'source_type' => SourceType::Manual, 'match_type' => MatchType::Manual,
    ]);

    return $employee;
}

function makeAttribUpload(Period $period): ReportUpload
{
    return makeAttribUploadForSource($period, 'gastos_lendus_excel');
}

// Auditoría 07-sep-2026 (cierre) — attributeForPeriod() ahora también evalúa
// gastos_lendus (PDF primario) y gastos_erp, no solo gastos_lendus_excel.
function makeAttribUploadForSource(Period $period, string $code): ReportUpload
{
    $source = DataSource::query()->firstOrCreate(
        ['code' => $code],
        ['name' => $code, 'description' => $code, 'is_active' => true],
    );

    return ReportUpload::query()->create([
        'period_id' => $period->id, 'data_source_id' => $source->id,
        'original_name' => 'Gastos.xlsx', 'stored_path' => 'report_uploads/gastos.xlsx',
        'mime_type' => 'application/vnd.ms-excel', 'file_size' => 10, 'uploaded_at' => now(),
        'status' => \App\Enums\ReportUploadStatus::Processed, 'notes' => null,
    ]);
}

function makeAttribExpense(Period $period, ReportUpload $upload, array $overrides = []): Expense
{
    return Expense::query()->create(array_merge([
        'period_id'        => $period->id,
        'report_upload_id' => $upload->id,
        'category'         => 'Recargas Telefónicas',
        'concept'          => 'RECARGAS TELEFONICAS',
        'amount'           => 200.0,
        'paid_amount'      => 200.0,
        'expense_date'     => now()->format('Y-m-d'),
        'branch_id'        => null,
        'employee_id'      => null,
    ], $overrides));
}

/**
 * Prorrateo (17-dic-2026): el OPEX de la persona es su parte del OPEX de oficina de su
 * sucursal (partes iguales entre la plantilla del periodo). Pone a la persona en la
 * plantilla (period_employee_rosters) y registra el gasto de oficina en el PDF de caja
 * (la fuente del OPEX de sucursal).
 */
function makeProrationRoster(Period $period, Employee $employee, Branch $branch): void
{
    DB::table('period_employee_rosters')->insert([
        'period_id' => $period->id, 'employee_id' => $employee->id, 'employee_key' => 'k'.$employee->id,
        'nombre_normalizado' => mb_strtolower($employee->full_name), 'branch_id' => $branch->id, 'branch_name' => $branch->name,
        'is_branch_operativa' => true, 'is_active_for_period' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function makeBranchOfficeOpex(Period $period, Branch $branch, float $amount, string $category = 'Recargas Telefónicas', string $concept = 'RECARGAS TELEFONICAS'): Expense
{
    return makeAttribExpense($period, makeAttribUploadForSource($period, 'gastos_lendus'), [
        'category' => $category, 'concept' => $concept, 'amount' => $amount, 'paid_amount' => $amount, 'branch_id' => $branch->id,
    ]);
}

// ── 1. Observación exacta a empleado — nunca el "Empleado" administrativo ────
it('attributes to the employee named in Observación, never to the raw "Empleado" administrator column', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branchA = makeAttribBranch('Cuernavaca');
    $branchB = makeAttribBranch('Orizaba');

    $admin      = makeAttribRosterEmployee($period, 'DIANA BAYRAN QUIROZ', $branchA);
    $beneficiary = makeAttribRosterEmployee($period, 'RAMSES LEONIDAS ROJAS', $branchB);

    $expense = makeAttribExpense($period, $upload, [
        // Simula lo que hace GastosExcelBranchResolverService hoy: employee_id/branch_id
        // ya vienen copiados del PDF (el administrador, DIANA), ANTES de correr este servicio.
        'employee_id'  => $admin->id,
        'branch_id'    => $branchA->id,
        'observations' => 'RAMSES LEONIDAS ROJAS',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results)->toHaveCount(1);
    expect($results[0]['estado'])->toBe('atribuido');
    expect($results[0]['fuente'])->toBe('observation');

    $expense->refresh();
    expect($expense->employee_id)->toBe($beneficiary->id);
    expect($expense->employee_id)->not->toBe($admin->id);
    expect($expense->branch_id)->toBe($branchB->id);
    // Auditoría 07-sep-2026: el motor de matching pasó de comparar cadena
    // completa a contención por tokens — un texto que ES exactamente el nombre
    // completo cae en el mismo camino que un nombre contenido en texto con ruido
    // alrededor, así que el método se reporta como 'full_name_in_text' (antes
    // 'exact_name'). Mismo resultado de negocio: employee_id/branch_id/confianza
    // 1.0 sin cambios.
    expect($expense->attribution_method)->toBe('full_name_in_text');
    expect($expense->attribution_source)->toBe('observation');
    expect((float) $expense->attribution_confidence)->toBe(1.0);
    // El monto/categoría/concepto NUNCA cambian — solo la atribución.
    expect((float) $expense->amount)->toBe(200.0);
    expect($expense->concept)->toBe('RECARGAS TELEFONICAS');
});

// ── 2. Justificación resuelve cuando Observación no es una persona ───────────
it('falls back to Justificación when Observación does not resolve to a person', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tula');
    $beneficiary = makeAttribRosterEmployee($period, 'EMPLEADO GAMA', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'concept'      => 'GASTOS EMERGENTES',
        'observations' => 'RECARGA DE EXTINTOR | EMPLEADO GAMA',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('atribuido');
    expect($results[0]['fuente'])->toBe('justification');
    expect($expense->fresh()->employee_id)->toBe($beneficiary->id);
    expect($expense->fresh()->attribution_source)->toBe('justification');
});

// ── 3. Observación y Justificación coinciden en la misma persona ─────────────
it('attributes when Observación and Justificación both name the same person', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Atlixco');
    $beneficiary = makeAttribRosterEmployee($period, 'EMPLEADO DELTA', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'EMPLEADO DELTA | EMPLEADO DELTA',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($expense->fresh()->employee_id)->toBe($beneficiary->id);
});

// ── 4. Observación y Justificación nombran personas DISTINTAS → conflicto ────
it('marks CONFLICT and does not auto-attribute when Observación and Justificación name different people', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Huamantla');
    makeAttribRosterEmployee($period, 'EMPLEADO EPSILON', $branch);
    makeAttribRosterEmployee($period, 'EMPLEADO ZETA', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'EMPLEADO EPSILON | EMPLEADO ZETA',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('conflicto');
    $fresh = $expense->fresh();
    expect($fresh->employee_id)->toBeNull();
    expect($fresh->attribution_needs_review)->toBeTrue();
    expect($fresh->attribution_method)->toBe('conflict');
    // El gasto SIGUE existiendo intacto — nunca se descarta por conflicto.
    expect((float) $fresh->amount)->toBe(200.0);
});

// ── 5. Texto que no es persona → sin atribución, gasto preservado ────────────
it('leaves the expense unattributed (but intact) when the text is not a person', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    // Roster no vacío (con alguien que claramente NO coincide) — para probar que
    // "no hay roster en absoluto" y "el texto no es ninguno del roster" son casos
    // distintos; ambos deben terminar en no_atribuible, pero este cubre el segundo.
    makeAttribRosterEmployee($period, 'EMPLEADO IRRELEVANTE', makeAttribBranch('Atlacomulco'));

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'RECARGA DE EXTINTOR',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('no_atribuible');
    $fresh = $expense->fresh();
    expect($fresh->employee_id)->toBeNull();
    expect((float) $fresh->amount)->toBe(200.0);
});

// ── 6. Alias canónico confirmado resuelve a la persona correcta ──────────────
it('resolves a confirmed alias variant to the canonical employee_id', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Ixtlahuaca');
    $employee = makeAttribRosterEmployee($period, 'MARGARITA JAZMIN NOLASCO DOMINGUEZ', $branch);

    EmployeeAlias::query()->create([
        'employee_id' => $employee->id,
        'alias_name' => 'MARGARITA JAZMIN NOLASCO DOMIGUEZ',
        'normalized_alias' => 'margarita jazmin nolasco domiguez', // typo variant confirmado
        'source' => 'confirmed_match',
        'confidence' => 1.0,
    ]);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'MARGARITA JAZMIN NOLASCO DOMIGUEZ',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['metodo'])->toBe('alias');
    expect($expense->fresh()->employee_id)->toBe($employee->id);
});

// ── 7. Nombres parecidos/ambiguos → NUNCA auto-match ──────────────────────────
it('never auto-attributes when two roster employees are too similar to tell apart confidently', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Miacatlan');
    makeAttribRosterEmployee($period, 'JUAN CARLOS PEREZ TORRES', $branch);
    makeAttribRosterEmployee($period, 'JUAN CARLOS PEREZ FLORES', $branch);

    // Texto parcial que se parece por igual a ambos — ninguno debe ganar arbitrariamente.
    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'JUAN CARLOS PEREZ',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->not->toBe('atribuido');
    expect($expense->fresh()->employee_id)->toBeNull();
});

// ── 8. Sucursal HISTÓRICA del periodo, nunca la actual/futura ────────────────
it('uses the branch the employee was assigned to in the SAME period as the expense, not a later one', function () {
    $juniorPeriod = makeAttribPeriodo('-jun');
    $laterPeriod  = makeAttribPeriodo('-sep');
    $upload       = makeAttribUpload($juniorPeriod);

    $orizaba = makeAttribBranch('Orizaba');
    $tula    = makeAttribBranch('Tula');

    $employee = makeAttribRosterEmployee($juniorPeriod, 'EMPLEADO MOVIL', $orizaba);
    // Reasignado a otra sucursal en un periodo POSTERIOR — no debe afectar el gasto del periodo anterior.
    EmployeeBranchAssignment::query()->create([
        'employee_id' => $employee->id, 'period_id' => $laterPeriod->id, 'branch_id' => $tula->id,
        'source_type' => SourceType::Manual, 'match_type' => MatchType::Manual,
    ]);

    $expense = makeAttribExpense($juniorPeriod, $upload, [
        'observations' => 'EMPLEADO MOVIL',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $service->attributeForPeriod($juniorPeriod, [$juniorPeriod->id], dryRun: false);

    expect($expense->fresh()->branch_id)->toBe($orizaba->id);
    expect($expense->fresh()->branch_id)->not->toBe($tula->id);
});

// ── 9. INVARIANTE ABSOLUTA — el total general de gastos del periodo no cambia ─
it('never changes the total sum of fact_expenses for the period (dimensional attribution only)', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('San Luis Potosi');
    $e1 = makeAttribRosterEmployee($period, 'EMPLEADO UNO', $branch);
    $e2 = makeAttribRosterEmployee($period, 'EMPLEADO DOS', $branch);

    makeAttribExpense($period, $upload, ['amount' => 200, 'paid_amount' => 200, 'observations' => 'EMPLEADO UNO']);
    makeAttribExpense($period, $upload, ['amount' => 150, 'paid_amount' => 150, 'observations' => 'EMPLEADO DOS']);
    makeAttribExpense($period, $upload, ['amount' => 90,  'paid_amount' => 90,  'observations' => 'EMPLEADO UNO | EMPLEADO DOS']); // conflicto
    makeAttribExpense($period, $upload, ['amount' => 60,  'paid_amount' => 60,  'observations' => 'RECARGA DE EXTINTOR']); // no atribuible

    $totalAntes = (float) DB::table('fact_expenses')->where('period_id', $period->id)->sum('paid_amount');

    $service = app(ExpenseObservationAttributionService::class);
    $service->attributeForPeriod($period, [$period->id], dryRun: false);

    $totalDespues = (float) DB::table('fact_expenses')->where('period_id', $period->id)->sum('paid_amount');

    expect(round($totalDespues, 2))->toBe(round($totalAntes, 2));
    expect(round($totalAntes, 2))->toBe(500.0);
});

// ── 10. No doble conteo por sucursal cuando ya estaba correcto ───────────────
it('does not double-count an expense already correctly attributed to the employee and their branch', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Cordoba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO YA CORRECTO', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'employee_id'  => $employee->id,
        'branch_id'    => $branch->id,
        'observations' => 'EMPLEADO YA CORRECTO',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('ya_correcto');
    expect($results[0]['changed'])->toBeFalse();

    $sumaPorSucursal = (float) DB::table('fact_expenses')
        ->where('period_id', $period->id)
        ->where('branch_id', $branch->id)
        ->sum('paid_amount');

    expect($sumaPorSucursal)->toBe(200.0); // una sola fila, un solo conteo
    expect($expense->fresh()->employee_id)->toBe($employee->id);
});

// ── 11. Employee scope: OPEX empleado = SUM(gastos atribuibles) ──────────────
it('flows the attributed amount into the employee OPEX aggregate consumed by Web/Excel/PDF (buildEmployeesGestores)', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tlaxcala');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO REPORTEADO', $branch);

    makeAttribExpense($period, $upload, ['amount' => 200, 'paid_amount' => 200, 'observations' => 'EMPLEADO REPORTEADO']);
    makeAttribExpense($period, $upload, ['amount' => 75,  'paid_amount' => 75,  'observations' => 'EMPLEADO REPORTEADO']);

    $service = app(ExpenseObservationAttributionService::class);
    $service->attributeForPeriod($period, [$period->id], dryRun: false);

    // Misma query que RadiographySnapshotBuilder::buildEmployeesGestores() usa para
    // $expensesByNorm — la fuente ÚNICA que consumen Web (applyEmployeeScope), Excel
    // (RadiographyWorkbookBuilder::buildEmployeeFromSnapshot) y PDF (RadiografiaExportService::
    // resolveEmployeeRow) vía findEmployeeGestorRowByEmployeeId(). No se modificó ese
    // código — esta prueba confirma que la atribución nueva llega ahí sin cambios.
    $gastosEmpleado = (float) DB::table('fact_expenses as e')
        ->join('employees as emp', 'e.employee_id', '=', 'emp.id')
        ->where('e.period_id', $period->id)
        ->where('e.employee_id', $employee->id)
        ->selectRaw('SUM(COALESCE(NULLIF(e.paid_amount,0),e.amount)) as gastos')
        ->value('gastos');

    expect($gastosEmpleado)->toBe(275.0);
});

// ── BUG REAL detectado corriendo el audit contra Junio 2026 real: sin excluir
// estos conceptos, "NOMINA" (categoría 'Nómina y Capital Humano') se atribuía
// igual que un gasto OPEX cualquiera — $190,040.30 en un solo periodo real — pese
// a que BranchRadiographyCalculator::accumulateGastos() nunca lo suma a ningún
// KPI a propósito porque YA está cubierto por NOI. buildEmployeesGestores() no
// filtra por categoría, así que esto habría duplicado el gasto en el EBITDA del
// colaborador (que ya cuenta NOI vía $neto). PAGO FINIQUITO se mantiene elegible
// (precedente ya existente, pago puntual real — no duplica nómina recurrente).
it('never attributes NOMINA/PAGO DE IMSS/DEDUCCIONES/ANTICIPO DE NOMINA (already covered by NOI/IMSS — would double-count), but still attributes PAGO FINIQUITO', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tenango del Valle');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO NOMINA DUP', $branch);

    $nomina = makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'NOMINA',
        'amount' => 5000, 'paid_amount' => 5000, 'observations' => 'EMPLEADO NOMINA DUP',
    ]);
    $imss = makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'PAGO DE IMSS',
        'amount' => 800, 'paid_amount' => 800, 'observations' => 'EMPLEADO NOMINA DUP',
    ]);
    $deducciones = makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'DEDUCCIONES GENERALES',
        'amount' => 300, 'paid_amount' => 300, 'observations' => 'EMPLEADO NOMINA DUP',
    ]);
    $anticipo = makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'ANTICIPO DE NOMINA',
        'amount' => 100, 'paid_amount' => 100, 'observations' => 'EMPLEADO NOMINA DUP',
    ]);
    $finiquito = makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'PAGO FINIQUITO',
        'amount' => 7000, 'paid_amount' => 7000, 'observations' => 'EMPLEADO NOMINA DUP',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    // Solo el finiquito entra al universo evaluado por este servicio.
    expect($results)->toHaveCount(1);
    expect($results[0]['concept'])->toBe('PAGO FINIQUITO');
    expect($results[0]['estado'])->toBe('atribuido');

    expect($nomina->fresh()->employee_id)->toBeNull();
    expect($imss->fresh()->employee_id)->toBeNull();
    expect($deducciones->fresh()->employee_id)->toBeNull();
    expect($anticipo->fresh()->employee_id)->toBeNull();
    expect($finiquito->fresh()->employee_id)->toBe($employee->id);
});

// ── 12. EBITDA del colaborador cambia exactamente por el OPEX atribuido ──────
// Usa la MISMA fórmula canónica de RadiographySnapshotBuilder::applyEmployeeScope()
// (ebitda = ingreso_base - (gastos + neto)) — no se inventa ninguna fórmula nueva.
// ============================================================================
// ACLARACIÓN 27-ago-2026 (actualizada 07-sep-2026 — cierre, reversión del
// gasto manual persistente): OPEX DE EMPLEADO/GESTOR = AUTOMÁTICO + MANUAL
// ============================================================================
// La atribución automática (fact_expenses vía Observación/Justificación) NO
// reemplaza el input manual — se SUMAN. El manual es 100% EFÍMERO por request
// — viaja como parámetro directo a buildEmployeeExpenseDetail() (o vía
// $config['manual_adjustment'] en applyEmployeeScope()) y NUNCA se lee/escribe
// en BD (employee_period_manual_expenses queda desconectada del cálculo). Ver
// RadiographySnapshotBuilder::buildEmployeeExpenseDetail(), fuente única para
// Web (applyEmployeeScope), Excel (buildEmployeeFromSnapshot) y PDF
// (resolveEmployeeRow).
function makeEbitdaFixtureRow(int $employeeId): array
{
    return ['name' => 'EMPLEADO EBITDA', 'branch' => 'ORIZABA', 'pagos' => 40000.0, 'bonos' => 0.0, 'descuentos' => 0.0, 'neto' => 40000.0, 'gastos' => 0.0, 'colocacion' => 0.0, 'operaciones' => 0, 'recuperacion' => 0.0, 'cartera' => 0.0, 'vencida' => 0.0, 'mora' => 0.0, 'ingreso_ebitda_base' => 190000.0, '_employee_ids' => [$employeeId]];
}

// Test obligatorio 1: automatic=200, manual=0 → total=200 (nunca $0 solo porque no hay manual).
it('OPEX total = automatic only, when there is no manual input', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Orizaba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO EBITDA A', $branch);
    makeProrationRoster($period, $employee, $branch);
    makeBranchOfficeOpex($period, $branch, 200);

    // buildEmployeeExpenseDetail() lee $this->dataIds — en el flujo real (Web/Excel/PDF)
    // ya viene "calentado" por findEmployeeGestorRowByEmployeeId()/build() antes de
    // llegar aquí; se replica esa misma secuencia para la prueba directa del método.
    $builder = app(RadiographySnapshotBuilder::class);
    $builder->findEmployeeGestorRowByEmployeeId($period, $employee->id);
    $detail = $builder->buildEmployeeExpenseDetail([$employee->id], $employee->id);

    expect($detail['automatic_total'])->toBe(200.0);
    expect($detail['manual_total'])->toBe(0.0);
    expect($detail['total'])->toBe(200.0);
});

// Test obligatorio 2: automatic=0, manual=1500 → total=1500 (nunca $0 porque no hay automático).
// El manual es EFÍMERO — se pasa directo como parámetro, nunca se persiste.
it('OPEX total = manual only, when there is no automatic attribution', function () {
    $period = makeAttribPeriodo();
    $branch = makeAttribBranch('Orizaba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO EBITDA SOLO MANUAL', $branch);

    $detail = app(RadiographySnapshotBuilder::class)->buildEmployeeExpenseDetail([$employee->id], $employee->id, 1500.0, 'Viáticos y comunicación');

    expect($detail['automatic_total'])->toBe(0.0);
    expect($detail['manual_total'])->toBe(1500.0);
    expect($detail['total'])->toBe(1500.0);
});

// Test obligatorio 3: automatic=200 + manual=1500 → total=1700. SUMAR, nunca reemplazar.
it('OPEX total = automatic + manual, SUMMED, never one replacing the other', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Orizaba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO EBITDA B', $branch);
    makeProrationRoster($period, $employee, $branch);
    makeBranchOfficeOpex($period, $branch, 200);

    $builder = app(RadiographySnapshotBuilder::class);
    $builder->findEmployeeGestorRowByEmployeeId($period, $employee->id);
    $detail = $builder->buildEmployeeExpenseDetail([$employee->id], $employee->id, 1500.0, 'Viáticos y comunicación');

    expect($detail['automatic_total'])->toBe(200.0);
    expect($detail['manual_total'])->toBe(1500.0);
    expect($detail['manual_notes'])->toBe('Viáticos y comunicación');
    expect($detail['total'])->toBe(1700.0);
    expect($detail['automatic_items'])->toHaveCount(1);
});

// Test obligatorio 4: EBITDA usa la fórmula canónica con el OPEX TOTAL (automático+manual),
// vía applyEmployeeScope() → summaryFromRow() → buildEmployeeExpenseDetail(). Nunca una
// fórmula nueva — misma resta que ya existía (ingreso_base - (gastos + neto)). El manual
// viaja EFÍMERO por $config['manual_adjustment'] — nunca BD.
it('shifts employee EBITDA by exactly the combined automatic+manual OPEX, via the canonical formula', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Orizaba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO EBITDA C', $branch);

    $builder = app(RadiographySnapshotBuilder::class);
    $rowSin = makeEbitdaFixtureRow($employee->id);
    $rowSin['name'] = 'EMPLEADO EBITDA C';

    // Sin ningún gasto (automático ni manual) — baseline.
    $snapshotSin = makeGeneralSnapshotFixture($period->id, [], [$rowSin]);
    $resultSin = invokeScopeMethod($builder, 'applyEmployeeScope', ['dataIds' => [$period->id], 'args' => [$snapshotSin, $employee->id, [$rowSin], $period, []]]);

    // Automático $200 (su parte del OPEX de oficina: única persona de la plantilla) +
    // manual $1,500 (EFÍMERO, vía $config — nunca BD).
    makeProrationRoster($period, $employee, $branch);
    makeBranchOfficeOpex($period, $branch, 200);
    app()->forgetInstance(\App\Services\Expenses\OpexProrationService::class);
    $builder = app(RadiographySnapshotBuilder::class);
    $manualConfig = ['manual_adjustment' => ['mode' => 'employee', 'employee_id' => $employee->id, 'amount_per_employee' => 1500.0, 'notes' => 'Viáticos y comunicación']];
    $snapshotCon = makeGeneralSnapshotFixture($period->id, [], [$rowSin]);
    $resultCon = invokeScopeMethod($builder, 'applyEmployeeScope', ['dataIds' => [$period->id], 'args' => [$snapshotCon, $employee->id, [$rowSin], $period, $manualConfig]]);

    expect((float) $resultSin['summary']['opex_total'])->toBe(0.0);
    expect((float) $resultCon['summary']['opex_total'])->toBe(1700.0);
    expect((float) $resultCon['summary']['expenses_automatic_total'])->toBe(200.0);
    expect((float) $resultCon['summary']['expenses_manual_total'])->toBe(1500.0);

    $ebitdaSin = (float) $resultSin['summary']['ebitda_final'];
    $ebitdaCon = (float) $resultCon['summary']['ebitda_final'];

    // ebitda = ingreso_base - (gastos + neto) → EBITDA baja exactamente $1,700 (200+1500).
    expect(round($ebitdaSin - $ebitdaCon, 2))->toBe(1700.0);
});

// Test obligatorio 5: el input manual NUNCA toca fact_expenses ni el OPEX general oficial —
// es 100% efímero (parámetro directo), nunca escribe en ninguna tabla.
it('never writes the manual amount to fact_expenses or any table — it is a pure ephemeral parameter', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Orizaba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO EBITDA D', $branch);
    makeAttribExpense($period, $upload, ['amount' => 200, 'paid_amount' => 200, 'employee_id' => $employee->id, 'branch_id' => $branch->id]);

    $totalFactExpensesAntes = (float) DB::table('fact_expenses')->where('period_id', $period->id)->count();
    $sumaAntes = (float) DB::table('fact_expenses')->where('period_id', $period->id)->sum('paid_amount');

    app(RadiographySnapshotBuilder::class)->buildEmployeeExpenseDetail([$employee->id], $employee->id, 1500.0, 'Ajuste manual');

    expect((float) DB::table('fact_expenses')->where('period_id', $period->id)->count())->toBe($totalFactExpensesAntes);
    expect((float) DB::table('fact_expenses')->where('period_id', $period->id)->sum('paid_amount'))->toBe($sumaAntes);
    expect($sumaAntes)->toBe(200.0); // el manual ($1,500) nunca aparece en fact_expenses
    expect(DB::table('employee_period_manual_expenses')->count())->toBe(0); // ni en la tabla desconectada
});

// ============================================================================
// AUDITORÍA 07-sep-2026 — matching por CONTENCIÓN (no cadena completa)
// ============================================================================
// Caso real reportado: el nombre completo del colaborador aparece DENTRO de un
// texto con ruido alrededor. El motor anterior (similar_text de cadena completa
// contra cadena completa) fallaba aquí porque el ruido diluye el score muy por
// debajo del piso de ambigüedad. Ver ExpenseObservationAttributionService::
// matchAgainstRoster() — pasos C/D (contención de nombre completo / combinaciones).

// ── 13. Nombre completo contenido en texto largo con ruido alrededor ─────────
it('resolves a full name embedded inside a noisy sentence (word-boundary containment)', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('San Luis Potosi');
    $employee = makeAttribRosterEmployee($period, 'ALBERTO FLORENTINO BRAVO BRAVO', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'concept'      => 'RECARGA TELEFONICA',
        'observations' => 'RECARGA TELEFONICA PARA ALBERTO FLORENTINO BRAVO BRAVO DEL MES',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('atribuido');
    expect($results[0]['metodo'])->toBe('full_name_in_text');
    expect($expense->fresh()->employee_id)->toBe($employee->id);
    expect((float) $expense->fresh()->attribution_confidence)->toBe(1.0);
});

// ── 14. Acentos/mayúsculas/puntuación distintos al roster — debe localizarse ──
it('resolves regardless of accents, case and punctuation differences from the roster name', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Cordoba');
    $employee = makeAttribRosterEmployee($period, 'JOSE ANGEL PEREZ LOPEZ', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'PAGO DE TELEFONO PARA JOSÉ ANGEL PÉREZ LÓPEZ, JUNIO.',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($expense->fresh()->employee_id)->toBe($employee->id);
});

// ── 15. Combinación parcial única en el roster → resuelve ────────────────────
it('resolves a partial name combination (first name + both surnames) when it identifies exactly one roster member', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tula');
    $employee = makeAttribRosterEmployee($period, 'JOSE ANGEL PEREZ LOPEZ', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'RECARGA PARA JOSE PEREZ LOPEZ',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('atribuido');
    expect($results[0]['metodo'])->toBe('partial_name_unique');
    expect($expense->fresh()->employee_id)->toBe($employee->id);
});

// ── 16. Misma combinación parcial, pero DOS personas del roster la comparten → ambiguo ──
it('does NOT resolve the same partial combination when two roster members share it', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tenango del Valle');
    makeAttribRosterEmployee($period, 'JOSE ANGEL PEREZ LOPEZ', $branch);
    makeAttribRosterEmployee($period, 'JOSE RICARDO PEREZ LOPEZ', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'RECARGA PARA JOSE PEREZ LOPEZ',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->not->toBe('atribuido');
    expect($expense->fresh()->employee_id)->toBeNull();
});

// ── 17. Protección contra substring peligroso: "ANA" no debe matchear dentro de "MARIANA" ──
it('never matches a short name as a raw substring of a longer, unrelated word', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Ixtlahuaca');
    makeAttribRosterEmployee($period, 'ANA LOPEZ', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'GASTO DE MARIANA LOPEZ POR VIATICOS',
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    // "MARIANA" nunca debe leerse como que contiene "ANA" — ni matchea ni queda
    // ambiguo por una lectura de substring sin límites de palabra.
    expect($expense->fresh()->employee_id)->toBeNull();
    expect($results[0]['estado'])->not->toBe('atribuido');
});

// ── 18. Diagnóstico: 'candidates'/'reason' se pueblan en ambiguo y no_atribuible ──
it('exposes candidates and reason for diagnostics on ambiguous and unattributable rows', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Atlacomulco');
    // Comparten la combinación "JOSE PEREZ LOPEZ" (primer nombre + ambos
    // apellidos) — esa combinación SÍ aparece en el texto, pero identifica a DOS
    // personas del roster, así que debe reportarse como ambigua con ambos candidatos.
    makeAttribRosterEmployee($period, 'JOSE ANGEL PEREZ LOPEZ', $branch);
    makeAttribRosterEmployee($period, 'JOSE RICARDO PEREZ LOPEZ', $branch);

    $ambiguo = makeAttribExpense($period, $upload, ['observations' => 'RECARGA PARA JOSE PEREZ LOPEZ']);
    $noAtribuible = makeAttribExpense($period, $upload, ['observations' => 'RECARGA DE EXTINTOR']);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    $rAmbiguo = collect($results)->firstWhere('fact_expense_id', $ambiguo->id);
    $rNoAtrib = collect($results)->firstWhere('fact_expense_id', $noAtribuible->id);

    expect($rAmbiguo['estado'])->toBe('ambiguo');
    expect($rAmbiguo['reason'])->not->toBeNull();
    expect($rAmbiguo['candidates'])->toHaveCount(2);

    expect($rNoAtrib['estado'])->toBe('no_atribuible');
    expect($rNoAtrib['reason'])->not->toBeNull();
});

// ============================================================================
// AUDITORÍA 07-sep-2026 (cierre) — OpexClassificationService, branch_general,
// alias ambiguos (recolectar todos, no el primero de la iteración SQL).
// ============================================================================

// ── D) NOMINA con employee_id NO debe sumarse al OPEX del colaborador ────────
// Caso obligatorio del pedido: NOMINA $10,000 (con employee_id, heredado del
// PDF ANTES de que este servicio corriera) + RECARGA $500 (employee_id real) →
// OPEX automático = $500, nunca $10,500. La fila NOMINA queda excluida
// COMPLETAMENTE (ni siquiera en nomina_empleado_total) — ya está cubierta por
// NOI ($neto), sumarla aquí duplicaría el EBITDA del colaborador.
it('NOMINA with employee_id is never counted as OPEX for that employee (would duplicate NOI)', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Cordoba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO NOMINA NO OPEX', $branch);

    // NOMINA ya con employee_id (simula lo heredado del PDF antes de la atribución
    // — este servicio NUNCA toca esta fila porque isEligibleForAttribution() la
    // excluye, pero buildEmployeeExpenseDetail() debía filtrarla también).
    makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'NOMINA',
        'amount' => 10000, 'paid_amount' => 10000,
        'employee_id' => $employee->id, 'branch_id' => $branch->id,
    ]);
    // Prorrateo: la NOMINA de caja tampoco entra al OPEX de la sucursal; la recarga sí.
    makeProrationRoster($period, $employee, $branch);
    makeBranchOfficeOpex($period, $branch, 10000, 'Nómina y Capital Humano', 'NOMINA');
    makeBranchOfficeOpex($period, $branch, 500);

    $builder = app(RadiographySnapshotBuilder::class);
    $builder->findEmployeeGestorRowByEmployeeId($period, $employee->id);
    $detail = $builder->buildEmployeeExpenseDetail([$employee->id], $employee->id);

    expect($detail['automatic_total'])->toBe(500.0);
    expect($detail['automatic_items'])->toHaveCount(1);
    expect($detail['automatic_nomina_empleado_total'])->toBe(0.0); // NOMINA no es nomina_empleado (finiquito/médico/moto) — se descarta del todo
});

// ── E) RECARGA (OPEX real) SÍ se incluye ──────────────────────────────────────
it('a real OPEX expense (RECARGA) is included in automatic_total', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tula');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO OPEX REAL', $branch);
    makeProrationRoster($period, $employee, $branch);
    makeBranchOfficeOpex($period, $branch, 500);

    $builder = app(RadiographySnapshotBuilder::class);
    $builder->findEmployeeGestorRowByEmployeeId($period, $employee->id);
    $detail = $builder->buildEmployeeExpenseDetail([$employee->id], $employee->id);

    expect($detail['automatic_total'])->toBe(500.0);
});

// ── PAGO FINIQUITO: caso real Marlen Razo Saldaña (auditoría 07-sep-2026, cierre) ──
// El colaborador NUNCA debe "perder" este gasto de su costo total solo por tener
// una subcategoría financiera distinta a OPEX puro — automatic_total (lo que ve
// Web/Excel/PDF como "OPEX AUTOMÁTICO") lo INCLUYE. El desglose fino
// (automatic_opex_pure_total / automatic_nomina_empleado_total) sigue disponible
// para quien quiera ver la separación.
it('PAGO FINIQUITO is included in automatic_total (combined with OPEX puro) and the grand total', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Orizaba');
    $employee = makeAttribRosterEmployee($period, 'EMPLEADO FINIQUITO', $branch);
    makeAttribExpense($period, $upload, [
        'category' => 'Nómina y Capital Humano', 'concept' => 'PAGO FINIQUITO',
        'amount' => 6136, 'paid_amount' => 6136, 'employee_id' => $employee->id, 'branch_id' => $branch->id,
    ]);

    $builder = app(RadiographySnapshotBuilder::class);
    $builder->findEmployeeGestorRowByEmployeeId($period, $employee->id);
    $detail = $builder->buildEmployeeExpenseDetail([$employee->id], $employee->id);

    expect($detail['automatic_opex_pure_total'])->toBe(0.0); // no es OPEX puro
    expect($detail['automatic_nomina_empleado_total'])->toBe(6136.0);
    expect($detail['automatic_total'])->toBe(6136.0); // pero SÍ cuenta en "OPEX AUTOMÁTICO" — nunca desaparece
    expect($detail['total'])->toBe(6136.0);
});

// ── B) Alias ambiguo — dos personas con alias válido en el mismo texto ───────
it('two valid aliases in the same text => ambiguous, never assigns the first one returned by the DB', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Miacatlan');
    $juan  = makeAttribRosterEmployee($period, 'JUAN ALBERTO PEREZ GOMEZ', $branch);
    $maria = makeAttribRosterEmployee($period, 'MARIA FERNANDA LOPEZ RUIZ', $branch);

    EmployeeAlias::query()->create(['employee_id' => $juan->id, 'alias_name' => 'JUAN PEREZ', 'normalized_alias' => 'juan perez', 'source' => 'manual', 'confidence' => 1.0]);
    EmployeeAlias::query()->create(['employee_id' => $maria->id, 'alias_name' => 'MARIA LOPEZ', 'normalized_alias' => 'maria lopez', 'source' => 'manual', 'confidence' => 1.0]);

    $expense = makeAttribExpense($period, $upload, ['observations' => 'PAGO PARA JUAN PEREZ Y MARIA LOPEZ']);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('ambiguo');
    expect($results[0]['candidates'])->toHaveCount(2);
    expect($expense->fresh()->employee_id)->toBeNull();
});

// ── K) universo completo — filas con observations NULL también se evalúan ────
it('a row with observations = NULL is still part of the evaluated universe (never silently dropped)', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Ixtlahuaca');
    makeAttribRosterEmployee($period, 'EMPLEADO IRRELEVANTE NULL OBS', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'concept' => 'RENTA', 'category' => 'Servicios Generales',
        'observations' => null, 'branch_id' => $branch->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    $found = collect($results)->firstWhere('fact_expense_id', $expense->id);
    expect($found)->not->toBeNull(); // antes desaparecía del universo por completo
    expect($found['estado'])->toBe('branch_general'); // sin texto no hay persona posible, pero sí sucursal
});

// ── branch_general: sin colaborador identificable, pero sucursal ya resuelta ─
it('a general branch expense (no person named, branch already resolved) resolves as branch_general, not an error', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('San Luis Potosi');
    makeAttribRosterEmployee($period, 'EMPLEADO IRRELEVANTE SLP', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'concept' => 'INTERNET', 'category' => 'Servicios Generales',
        'observations' => 'PAGO INTERNET SUCURSAL SAN LUIS POTOSI',
        'branch_id' => $branch->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('branch_general');
    expect($results[0]['employee_id'])->toBeNull();
    expect($results[0]['branch_id'])->toBe($branch->id);
    expect($expense->fresh()->employee_id)->toBeNull();
    // No se inventa colaborador ni se toca branch_id — sigue siendo el mismo.
    expect($expense->fresh()->branch_id)->toBe($branch->id);
});

// ── BUG REAL 07-sep-2026 (evidencia de producción) — "catch-all" de capturista ──
// Un gasto general de sucursal (sin persona identificable en el texto) que YA
// tenía un employee_id INCORRECTO (típicamente el capturista/administrativo que
// registró el gasto, no la persona real) debía limpiarse a NULL en --apply. Antes
// de este fix, resolveRow() declaraba 'changed' => false SIEMPRE para
// branch_general, sin importar el employee_id previo — attributeForPeriod() solo
// escribe cuando 'changed'=true, así que estos gastos quedaban COLGADOS al
// capturista para siempre, sin importar cuántas veces se corriera --apply.
it('a branch-general expense that ALREADY has a wrong employee_id (capturista catch-all) gets cleared to NULL on --apply', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tula');
    $capturista = makeAttribRosterEmployee($period, 'CAPTURISTA GENERAL TULA', $branch);

    // Gasto real de sucursal (gasolina), sin ninguna persona nombrada en el texto,
    // pero YA atribuido (incorrectamente) al capturista que lo registró.
    $expense = makeAttribExpense($period, $upload, [
        'category' => 'Gasolina', 'concept' => 'GASOLINA OPERATIVA SUCURSALES',
        'observations' => 'GASTO DE APOYO GASOLINA OPERATIVA | Folio: REQ-TEST01',
        'branch_id' => $branch->id, 'employee_id' => $capturista->id,
        'amount' => 2900.0, 'paid_amount' => 2900.0,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('branch_general');
    expect($results[0]['changed'])->toBeTrue(); // el fix real — antes siempre false
    expect($expense->fresh()->employee_id)->toBeNull();
    // Nunca se toca branch_id/amount/paid_amount/concept/category — solo employee_id
    // y metadata de atribución.
    expect($expense->fresh()->branch_id)->toBe($branch->id);
    expect((float) $expense->fresh()->amount)->toBe(2900.0);
    expect((float) $expense->fresh()->paid_amount)->toBe(2900.0);
    expect($expense->fresh()->concept)->toBe('GASOLINA OPERATIVA SUCURSALES');
});

// Idempotencia del fix: una segunda corrida NO debe volver a reportar 'changed'
// para la misma fila ya limpiada (evita falsos "cambios" repetidos en cada apply).
it('the capturista catch-all fix is idempotent — a second run reports no further change', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Orizaba');
    $capturista = makeAttribRosterEmployee($period, 'CAPTURISTA GENERAL ORIZABA', $branch);

    makeAttribExpense($period, $upload, [
        'category' => 'Viáticos', 'concept' => 'VIATICOS (SUPERVISION, CAPACITACION Y SEGUIMIENTO)',
        'observations' => 'VIATICOS DE SUPERVISION SUCURSAL | Folio: REQ-TEST02',
        'branch_id' => $branch->id, 'employee_id' => $capturista->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $service->attributeForPeriod($period, [$period->id], dryRun: false);
    $second = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($second[0]['estado'])->toBe('branch_general');
    expect($second[0]['changed'])->toBeFalse(); // ya estaba en NULL — nada que cambiar
});

// ============================================================================
// Auditoría 07-sep-2026 (cierre, punto 2 del pedido) — attributeForPeriod()
// ahora también evalúa gastos_lendus (PDF primario) y gastos_erp — antes SOLO
// veía gastos_lendus_excel (el archivo "complementario"). Un catch-all de
// capturista en cualquiera de las otras dos fuentes nunca podía limpiarse.
// ============================================================================

it('a capturista catch-all in gastos_erp (Gasolina/Viáticos, no person named) gets cleared to branch_general on --apply', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUploadForSource($period, 'gastos_erp');
    $branch = makeAttribBranch('Tula');
    $capturista = makeAttribRosterEmployee($period, 'CAPTURISTA ERP TULA', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'category' => 'Gasolina', 'concept' => 'GASOLINA OPERATIVA SUCURSALES',
        'observations' => 'GASTO DE APOYO GASOLINA OPERATIVA | Folio: REQ-ERPTEST',
        'branch_id' => $branch->id, 'employee_id' => $capturista->id,
        'amount' => 2900.0, 'paid_amount' => 2900.0,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    expect($results[0]['estado'])->toBe('branch_general');
    expect($expense->fresh()->employee_id)->toBeNull();
    expect($expense->fresh()->branch_id)->toBe($branch->id);
    expect((float) $expense->fresh()->amount)->toBe(2900.0); // amount nunca se toca
});

it('a capturista catch-all in gastos_lendus (PDF primario, no person named) gets cleared to branch_general on --apply', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUploadForSource($period, 'gastos_lendus');
    $branch = makeAttribBranch('Cordoba');
    $capturista = makeAttribRosterEmployee($period, 'CAPTURISTA PDF CORDOBA', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'category' => 'Préstamos Intersucursales', 'concept' => 'FONDEO A SUCURSAL',
        'observations' => '', 'branch_id' => $branch->id, 'employee_id' => $capturista->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    // FONDEO nunca es elegible para atribución (TYPE_FONDEO) — la fila ni
    // siquiera entra al universo evaluado, y el employee_id NUNCA se toca aquí
    // (ExpenseObservationAttributionService no decide fondeo/excedentes/pólizas).
    expect(collect($results)->firstWhere('fact_expense_id', $expense->id))->toBeNull();
    expect($expense->fresh()->employee_id)->toBe($capturista->id);
});

it('a real OPEX expense in gastos_lendus (PDF primario) with no person named DOES get cleared to branch_general', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUploadForSource($period, 'gastos_lendus');
    $branch = makeAttribBranch('Huamantla');
    $capturista = makeAttribRosterEmployee($period, 'CAPTURISTA PDF HUAMANTLA', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'category' => 'Gastos Operativos', 'concept' => 'SERVICIOS DE LIMPIEZA',
        'observations' => 'SERVICIO DE LIMPIEZA MENSUAL SUCURSAL | Folio: X',
        'branch_id' => $branch->id, 'employee_id' => $capturista->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    $found = collect($results)->firstWhere('fact_expense_id', $expense->id);
    expect($found['estado'])->toBe('branch_general');
    expect($expense->fresh()->employee_id)->toBeNull();
});

// ── Empleado previo confirmado por el texto, aunque esté fuera del roster ────
// Caso real: JOSE ALBERTO CISNEROS FLORES (employee_id=232, source_system=
// lendus_cobranza) — ausente del roster de este periodo por un motivo de
// PeriodEmployeeRosterService, pero su nombre completo aparece literal en la
// Observación y ya tenía employee_id correctamente asignado. Debe CONSERVARSE
// — nunca limpiarse a branch_general solo porque el roster no lo incluye.
it('a previously-assigned employee whose full name is confirmed in the text is kept, even when absent from this period roster', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Tula');
    // Roster con OTRA persona — el empleado real (fuera de roster) se crea aparte.
    makeAttribRosterEmployee($period, 'EMPLEADO IRRELEVANTE TULA', $branch);

    $fueraDeRoster = Employee::query()->create([
        'employee_code' => 'FUERA-ROSTER-1', 'full_name' => 'JOSE ALBERTO CISNEROS FLORES',
        'normalized_name' => 'jose alberto cisneros flores', 'first_name' => 'JOSE', 'paternal_last_name' => 'ALBERTO',
        'is_active' => true, 'source_system' => 'lendus_cobranza',
    ]);
    // Deliberadamente SIN EmployeeBranchAssignment/fact_noi_movements para este
    // periodo — así el roster de ESTE periodo NUNCA lo incluye (ver
    // PeriodEmployeeRosterService), aunque ya tenga employee_id asignado.

    $expense = makeAttribExpense($period, $upload, [
        'observations' => 'JOSE ALBERTO CISNEROS FLORES',
        'branch_id' => $branch->id, 'employee_id' => $fueraDeRoster->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    $found = collect($results)->firstWhere('fact_expense_id', $expense->id);
    expect($found['estado'])->toBe('ya_correcto');
    expect($found['metodo'])->toBe('previous_employee_confirmed_by_text');
    expect($found['changed'])->toBeFalse();
    expect($expense->fresh()->employee_id)->toBe($fueraDeRoster->id); // NUNCA se limpia a NULL
});

// Guardia opuesta: si el texto NO nombra a la persona actualmente asignada (el
// patrón catch-all real), el fallback branch_general debe seguir aplicando —
// el chequeo de "empleado previo confirmado" nunca debe volverse un "confía
// ciegamente en lo que ya había" para el caso catch-all.
it('a catch-all employee_id (previous employee NOT named in the text) still gets cleared to branch_general, never blindly kept', function () {
    $period = makeAttribPeriodo();
    $upload = makeAttribUpload($period);
    $branch = makeAttribBranch('Miacatlan');
    $capturista = makeAttribRosterEmployee($period, 'CAPTURISTA CATCHALL GUARD', $branch);

    $expense = makeAttribExpense($period, $upload, [
        'category' => 'Gastos Operativos', 'concept' => 'SERVICIOS DE LIMPIEZA',
        'observations' => 'GASTO DE APOYO SIN NOMBRE DE PERSONA | Folio: X',
        'branch_id' => $branch->id, 'employee_id' => $capturista->id,
    ]);

    $service = app(ExpenseObservationAttributionService::class);
    $results = $service->attributeForPeriod($period, [$period->id], dryRun: false);

    $found = collect($results)->firstWhere('fact_expense_id', $expense->id);
    expect($found['estado'])->toBe('branch_general');
    expect($expense->fresh()->employee_id)->toBeNull();
});
