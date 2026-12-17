<?php

use App\Models\Branch;
use App\Models\DataSource;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Period;
use App\Models\ReportUpload;
use App\Services\Expenses\LendusCajaTwinService;
use App\Services\Expenses\OpexProrationService;
use App\Services\OpexClassificationService;
use App\Services\Radiography\BranchRadiographyCalculator;
use App\Support\LendusCajaClassifier as C;
use App\Support\OpexProration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
 * Caja de Lendus (17-dic-2026): manda el Concepto; la observación sólo detalla los
 * genéricos (GASTOS EMERGENTES); LEROM/BBVA es pago de crédito y sale de OPEX; el PDF da
 * la sucursal y su gemelo del Excel la clasificación. Datos sintéticos.
 */

it('concepto específico: la observación ya no cambia la categoría', function () {
    expect(C::classify('EMERGENTES', 'FORMATERIA DE EXPEDIENTES', 'IMPRESION DE FORMATO PAGARE Y POLIZA')['category'])->toBe('Formatería')
        ->and(C::classify('PROTOCOLARES', 'RECARGAS TELEFONICAS', 'APOYO A SUC TLAXCALA')['category'])->toBe('Recargas Telefónicas')
        ->and(C::classify('PROTOCOLARES', 'NOMINA', 'SUC CORDOBA')['category'])->toBe('Nómina y Capital Humano')
        ->and(C::classify('PAGOS Y SERVICIOS', 'PAGO FINIQUITO', 'X')['category'])->toBe('Nómina y Capital Humano');
});

it('gastos emergentes: el detalle sale de la observación y luego de la justificación', function () {
    expect(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'HAWAIANAS Y PEGOTES DE COBRANZA SUC TLAXCALA')['category'])->toBe('Pegotes')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'IMPRESION DE FORMATO PAGARE Y POLIZA')['category'])->toBe('Formatería')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'COMPRA DE IMPRESORA PARA COORDINACION')['category'])->toBe('Mobiliario y Equipo')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'PINTURA SUCURSAL CUERNAVACA Y MANO DE OBRA')['category'])->toBe('Mantenimiento')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'LICENCIA DE FUNCIONAMIENTO')['category'])->toBe('Trámites Gubernamentales')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'SAUL VALERIO VALENTIN', 'COMPRA DE CHAPAS')['category'])->toBe('Mantenimiento')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'SAUL VALERIO VALENTIN')['category'])->toBe('Gastos Operativos');
});

it('LEROM, BBVA y PAGO DE PRESTAMOS son pago de crédito, fuera de OPEX', function () {
    $opex = app(OpexClassificationService::class);

    foreach ([C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'LEROM '), C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'PRESTAMO BBVA'), C::classify('PAGOS Y SERVICIOS', 'PAGO DE PRESTAMOS')] as $c) {
        expect($c['category'])->toBe(C::CREDITO_CAT)
            ->and($opex->classify($c['category'], 'X')['type'])->toBe(OpexClassificationService::TYPE_CREDITO)
            ->and($opex->classify($c['category'], 'X')['is_opex'])->toBeFalse();
    }
    // El PDF trunca «PAGO DE PRESTAMOS» a «PAGO DE».
    expect($opex->classify('Gastos Operativos', 'PAGO DE')['type'])->toBe(OpexClassificationService::TYPE_CREDITO)
        ->and(C::classify('DEDUCCIONES', 'PAGO PRESTAMO Z')['category'])->toBe('Nómina y Capital Humano')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'PRESTAMO Z')['category'])->toBe('Nómina y Capital Humano');
});

it('préstamo entre sucursales sólo cuando el concepto u observación lo dicen', function () {
    expect(C::classify('PROTOCOLARES', 'FONDEO A SUCURSAL', 'FONDEO A CUERNAVACA')['allows_branch_transfer'])->toBeTrue()
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'FONDEO A SUC TULA')['category'])->toBe('Préstamos Intersucursales')
        ->and(C::classify('EMERGENTES', 'GASTOS EMERGENTES', 'HAWAIANAS SUC TULA')['allows_branch_transfer'])->toBeFalse();
});

function cajaSource(string $code): DataSource
{
    return DataSource::query()->firstOrCreate(['code' => $code], ['name' => $code, 'description' => 'x', 'is_active' => true]);
}

function cajaUpload(Period $p, string $code): ReportUpload
{
    return ReportUpload::query()->create([
        'period_id' => $p->id, 'data_source_id' => cajaSource($code)->id, 'original_name' => 'x', 'stored_path' => 'x',
        'mime_type' => 'x', 'file_size' => 1, 'uploaded_at' => now(), 'status' => 'processed',
    ]);
}

function cajaRow(ReportUpload $u, ?Branch $b, string $cat, string $concept, float $amount, string $date, ?string $obs = null): Expense
{
    return Expense::query()->create([
        'period_id' => $u->period_id, 'report_upload_id' => $u->id, 'branch_id' => $b?->id, 'category' => $cat, 'concept' => $concept,
        'amount' => $amount, 'paid_amount' => $amount, 'expense_date' => $date, 'observations' => $obs,
    ]);
}

it('el gemelo del Excel clasifica el renglón del PDF: crédito sale de OPEX y el resto conserva su total', function () {
    $p = Period::query()->create(['name' => 'Caja prueba', 'code' => 'M-CAJA-1', 'type' => 'monthly', 'year' => 2026, 'month' => 6, 'sequence' => 951,
        'start_date' => '2026-06-01', 'end_date' => '2026-06-28', 'is_closed' => false]);
    $tula = Branch::query()->firstOrCreate(['normalized_name' => 'tula'], ['code' => 'TULA', 'name' => 'TULA', 'is_active' => true]);
    $pdf = cajaUpload($p, 'gastos_lendus');
    $xls = cajaUpload($p, 'gastos_lendus_excel');

    // PDF: montos redondeados, concepto truncado. Excel: centavos y concepto completo.
    cajaRow($pdf, $tula, 'Gastos Operativos', 'GASTOS', 4095, '2026-06-03');
    cajaRow($pdf, $tula, 'Gastos Operativos', 'GASTOS', 2175, '2026-06-04');
    cajaRow($pdf, $tula, 'Gastos Operativos', 'PAGO DE', 6305, '2026-06-05');
    cajaRow($pdf, $tula, 'Recargas Telefónicas', 'RECARGAS', 1000, '2026-06-06');
    cajaRow($xls, null, C::CREDITO_CAT, 'GASTOS EMERGENTES', 4095.00, '2026-06-03', 'LEROM');
    cajaRow($xls, null, 'Pegotes', 'GASTOS EMERGENTES', 2175.30, '2026-06-04', 'HAWAIANAS Y PEGOTES SUC TLAXCALA');
    cajaRow($xls, null, C::CREDITO_CAT, 'PAGO DE PRESTAMOS', 6305.12, '2026-06-05');
    cajaRow($xls, null, 'Recargas Telefónicas', 'RECARGAS TELEFONICAS', 1000.00, '2026-06-06');

    $stats = app(LendusCajaTwinService::class)->pairForPeriods([$p->id]);
    expect($stats['paired'])->toBe(4)
        ->and(Expense::query()->where('report_upload_id', $xls->id)->whereNull('branch_id')->count())->toBe(0);

    // Sólo la parte de gastos (buildBranches completo usa funciones JSON de MySQL).
    $calc = app(BranchRadiographyCalculator::class);
    $map = $calc->buildBranchMap();
    $summaries = [];
    foreach (array_unique($map['operative']) as $suc) {
        $summaries[$suc] = $calc->emptyBranchSummary($suc);
    }
    $unassigned = [];
    // Closure normal (no flecha): la flecha capturaría $summaries por valor.
    (function () use ($p, $map, &$summaries, &$unassigned) {
        $this->accumulateGastos([$p->id], array_keys($map['operative']), $map['operative'], $summaries, $map['corporativo'], $unassigned);
    })->call($calc);
    $branch = $summaries['TULA'];

    expect(round($branch['pagos_creditos'], 2))->toBe(10400.0)
        ->and(round($branch['gastos_operativos'], 2))->toBe(3175.0)
        ->and(round($branch['gastos_detalle']['Emergentes · Pegotes'] ?? 0, 2))->toBe(2175.0)
        ->and(round($branch['gastos_lendus_cargado'], 2))->toBe(13575.0);
});

it('reparte en partes iguales al centavo: la suma da exacto el monto', function () {
    $s = OpexProration::split(1000.00, [1, 2, 3]);
    expect(array_sum(array_map(fn ($v) => (int) round($v * 100), $s)))->toBe(100000)
        ->and($s[1])->toBe(333.34)->and($s[2])->toBe(333.33)->and($s[3])->toBe(333.33)
        ->and(OpexProration::split(5.0, []))->toBe([]);
    expect(OpexProration::erpIsProrrateable('RENTAS OFICINAS'))->toBeTrue()
        ->and(OpexProration::erpIsProrrateable('GASOLINA OPERATIVA SUCURSALES'))->toBeTrue()
        ->and(OpexProration::erpIsProrrateable('SERVICIO TELEFONIA E INTERNET'))->toBeTrue()
        ->and(OpexProration::erpIsProrrateable('VIATICOS (SUPERVISION, CAPACITACION Y SEGUIMIENTO)'))->toBeFalse()
        ->and(OpexProration::erpIsProrrateable('FLYERS Y VINILES'))->toBeFalse()
        ->and(OpexProration::erpIsProrrateable('EQUIPO DE COMPUTO'))->toBeFalse()
        ->and(OpexProration::erpIsProrrateable('SERVICIO MOTOS'))->toBeFalse();
});

it('prorrateo: plantilla del periodo en partes iguales, ERP no prorrateable se queda en sucursal, Σ = OPEX', function () {
    $p = Period::query()->create(['name' => 'Prorrateo prueba', 'code' => 'M-PRO-1', 'type' => 'monthly', 'year' => 2026, 'month' => 7, 'sequence' => 952,
        'start_date' => '2026-07-01', 'end_date' => '2026-07-28', 'is_closed' => false]);
    $tula = Branch::query()->firstOrCreate(['normalized_name' => 'tula'], ['code' => 'TULA', 'name' => 'TULA', 'is_active' => true]);
    $cordoba = Branch::query()->firstOrCreate(['normalized_name' => 'cordoba'], ['code' => 'CORD', 'name' => 'CORDOBA', 'is_active' => true]);
    $pdf = cajaUpload($p, 'gastos_lendus');
    $erp = cajaUpload($p, 'gastos_erp');

    cajaRow($pdf, $tula, 'Recargas Telefónicas', 'RECARGAS TELEFONICAS', 1000, '2026-07-02');   // 5 gestores × $200
    cajaRow($pdf, $tula, 'Nómina y Capital Humano', 'NOMINA', 50000, '2026-07-02');            // no es OPEX
    cajaRow($erp, $tula, 'Renta Oficina', 'RENTAS OFICINAS', 9000, '2026-07-03');              // se reparte
    cajaRow($erp, $tula, 'Viáticos', 'VIATICOS (SUPERVISION, CAPACITACION Y SEGUIMIENTO)', 777, '2026-07-03'); // se queda
    cajaRow($pdf, $cordoba, 'Luz', 'SERVICIO LUZ', 500, '2026-07-02');                         // sin plantilla

    foreach (range(1, 5) as $i) {
        $e = Employee::query()->create(['employee_code' => "PR{$i}", 'full_name' => "PERSONA {$i}", 'normalized_name' => "persona {$i}", 'first_name' => 'P', 'paternal_last_name' => 'X', 'is_active' => true, 'source_system' => 'noi']);
        DB::table('period_employee_rosters')->insert(['period_id' => $p->id, 'employee_id' => $e->id, 'employee_key' => "k{$i}", 'nombre_normalizado' => "persona {$i}",
            'branch_id' => $tula->id, 'branch_name' => 'TULA', 'is_branch_operativa' => true, 'is_active_for_period' => $i <= 4 || false, 'created_at' => now(), 'updated_at' => now()]);
    }

    $r = app(OpexProrationService::class)->forDataIds([$p->id]);
    $t = $r['branches']['TULA'];

    // 4 activos (la 5ª persona está inactiva): (1000 + 9000) ÷ 4 = 2,500 c/u; viáticos se quedan.
    expect($t['opex'])->toBe(10777.0)
        ->and($t['no_prorrateable'])->toBe(777.0)
        ->and($t['headcount'])->toBe(4)
        ->and($t['por_persona'])->toBe(2500.0)
        ->and($t['cuadra'])->toBeTrue()
        ->and($r['branches']['CORDOBA']['sin_personal'])->toBe(500.0)
        ->and($r['totals']['cuadra'])->toBeTrue()
        ->and($r['totals']['repartido'] + $r['totals']['sin_personal'] + $r['totals']['no_prorrateable'])->toBe($r['totals']['opex']);
});
