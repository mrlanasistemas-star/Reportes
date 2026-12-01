<?php

use App\Models\EstadoResultados\EstadoResultadosAmortizationUpload;
use App\Models\EstadoResultados\EstadoResultadosCredit;
use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\FinancialExpenses\AmortizationUploadService;
use App\Services\EstadoResultados\FinancialExpenses\CreditRecognitionPolicy;
use App\Services\EstadoResultados\FinancialExpenses\FinancialExpenseService;
use App\Services\EstadoResultados\Import\EstadoResultadosImportException;
use App\Services\EstadoResultados\Support\Treatment as T;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/**
 * Financiamientos LEROM / BBVA (01-dic-2026): tabla PROPORCIONAL de LEROM, política de
 * reconocimiento por crédito, conciliación de pagos por fecha (un cargo por varias cuotas,
 * parciales, otros periodos, ambiguos), cobertura de fondos ≠ pago, prorrateo a centavos y
 * EBT sin doble conteo. Datos 100 % SINTÉTICOS: las tablas se construyen en memoria con
 * PhpSpreadsheet usando sólo las cifras de referencia del pedido (9,009.00 = 8,332.41 +
 * 583.27 + 93.32; 180 cuotas 24/03/2026 → 04/12/2026). Ningún archivo real.
 */
beforeEach(function () {
    foreach (['CORDOBA', 'ATLIXCO', 'TULA', 'ORIZABA', 'CORPORATIVO'] as $b) {
        F::branch($b);
    }
});

/** Días hábiles 24/03/2026 → 04/12/2026 sin 4 festivos sintéticos = 180 cuotas. */
function erfLeromDates(): array
{
    $skip = ['2026-04-17', '2026-05-01', '2026-09-16', '2026-11-16'];
    $out = [];
    for ($d = new DateTimeImmutable('2026-03-24'); $d <= new DateTimeImmutable('2026-12-04'); $d = $d->modify('+1 day')) {
        if ((int) $d->format('N') <= 5 && ! in_array($d->format('Y-m-d'), $skip, true)) {
            $out[] = $d->format('Y-m-d');
        }
    }

    return $out;
}

/**
 * Tabla proporcional LEROM con el formato del documento: título, «Total pagado por nosotros»,
 * «Total del contrato» (fórmula), «Proporción aplicada» (fórmula), encabezados y renglón TOTAL.
 */
function erfLeromXlsx(?float $totalPaid = null): string
{
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet()->setTitle('Amortización');
    $ws->setCellValue('A1', 'Acreedor de prueba — Tabla de amortización proporcional');
    $ws->setCellValue('A2', 'Total pagado por nosotros');
    $ws->setCellValue('B2', $totalPaid ?? 1621620);
    $ws->setCellValue('A3', 'Total del contrato (180 pagos × $14,922.37)');
    $ws->setCellValue('B3', '=180*14922.37');
    $ws->setCellValue('A4', 'Proporción aplicada');
    $ws->setCellValue('B4', '=B2/B3');
    $ws->fromArray(['Pago', 'Fecha', 'Amortización Capital', 'Importe Comisión', 'IVA Comisión', 'Pago Total', 'Saldo Insoluto'], null, 'A6');
    $r = 7;
    foreach (erfLeromDates() as $i => $date) {
        $ws->fromArray([$i + 1, ExcelDate::PHPToExcel(new DateTime($date)), 8332.41, 583.27, 93.32, 9009, 9009 * (179 - $i)], null, 'A'.$r, true);
        $r++;
    }
    $ws->fromArray(['TOTAL', null, '=SUM(C7:C186)', '=SUM(D7:D186)', '=SUM(E7:E186)', '=SUM(F7:F186)'], null, 'A'.$r);
    $dir = storage_path('framework/testing/er');
    is_dir($dir) || mkdir($dir, 0775, true);
    $path = $dir.'/'.uniqid('erf_lerom_', true).'.xlsx';
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
}

function erfImport(string $key, string $path, string $name = 'tabla.xlsx'): array
{
    return app(AmortizationUploadService::class)->importPath(EstadoResultadosCredit::query()->where('key', $key)->firstOrFail(), $path, $name, null);
}

/** Periodo con ingresos/OPEX sintéticos; todos los ajustes confirmados en $0 salvo los financieros abiertos. */
function erfPeriod(string $start, string $end, array $open = ['intereses_lerom', 'comisiones_financieras']): Period
{
    $p = F::period($start, $end);
    F::fakeRadiographyByPeriod([$p->id => ['CORDOBA' => [
        'interes_recuperado' => 1000000.00, 'gastos_operativos' => 400000.00, 'gastos_detalle' => ['Renta Oficina' => 400000.00], 'nomina_total' => 200000.00,
    ]]]);
    foreach (array_keys(AdjustmentService::CONCEPTS) as $concept) {
        if (! in_array($concept, $open, true)) {
            app(AdjustmentService::class)->save($p, 'CONSOLIDADO', $concept, AdjustmentService::CONFIRMADO_CERO, null, 'prueba', null);
        }
    }

    return $p;
}

function erfBank(Period $p, array $rows): void
{
    G::import($p, F::adminXlsx($rows));
    app(EstadoResultadosProcessor::class)->process($p);
}

function erfLerom(array $panel): array
{
    return collect($panel['credits'])->firstWhere('credit.key', 'lerom');
}

function erfAdj(array $d, string $key): array
{
    return collect($d['adjustments'])->firstWhere('key', $key);
}

function erfPolicy(string $commission, string $status = CreditRecognitionPolicy::PENDIENTE): void
{
    EstadoResultadosCredit::query()->where('key', 'lerom')->update(['commission_policy' => $commission, 'policy_status' => $status]);
}

// 1 ─ Importación de la tabla proporcional ───────────────────────────────────────────────
it('1) importa la tabla PROPORCIONAL LEROM: 180 cuotas 24/03→04/12, encabezado validado y la versión anterior se conserva', function () {
    // Tabla previa (contrato completo, CSV de 2 renglones): queda «sustituida», no se borra.
    $csv = storage_path('framework/testing/er/'.uniqid('erf_old_', true).'.csv');
    file_put_contents($csv, "Pago,Fecha,Amortización Capital,Importe Comisión,IVA Comisión,Pago Total,Saldo Insoluto\n"
        ."1,24/03/2026,13801.68,966.12,154.58,14922.37,14922.37\n2,25/03/2026,13801.68,966.12,154.58,14922.37,0\n");
    $old = erfImport('lerom', $csv, 'LEROM_tabla_amortizacion.csv')['upload'];

    $res = erfImport('lerom', erfLeromXlsx());
    $u = $res['upload'];
    $doc = $u->column_map['document'];
    expect($res['replaced']?->id)->toBe($old->id)
        ->and($old->fresh()->status)->toBe(EstadoResultadosAmortizationUpload::SUSTITUIDA)
        ->and(EstadoResultadosAmortizationUpload::query()->where('credit_id', $u->credit_id)->count())->toBe(2)
        ->and($u->rows_count)->toBe(180)
        ->and($u->first_payment_date->format('Y-m-d'))->toBe('2026-03-24')
        ->and($u->last_payment_date->format('Y-m-d'))->toBe('2026-12-04')
        ->and($u->total_payment)->toBe('1621620.00')
        ->and($u->total_principal)->toBe('1499833.80')
        ->and($u->total_commission)->toBe('104988.60')
        ->and($u->total_commission_vat)->toBe('16797.60')
        ->and($u->total_interest)->toBe('0.00') // la comisión NUNCA se guarda como interés
        ->and($doc)->toMatchArray(['kind' => 'proporcional', 'total_paid_by_us' => '1621620.00', 'contract_total' => '2686026.60', 'proportion' => '0.60372448'])
        ->and($doc['totals_row'])->toMatchArray(['capital' => '1499833.80', 'comision' => '104988.60', 'iva_comision' => '16797.60', 'pago' => '1621620.00'])
        ->and(collect($u->warnings)->pluck('code')->all())->not->toContain('total_no_cuadra');

    // El encabezado «Total pagado por nosotros» que no cuadra con los renglones rechaza TODO el archivo.
    expect(fn () => erfImport('lerom', erfLeromXlsx(1700000)))->toThrow(EstadoResultadosImportException::class);
    expect(EstadoResultadosCredit::query()->where('key', 'lerom')->first()->currentUpload->id)->toBe($u->id);

    // El panel expone la versión vigente con su encabezado y el historial con la anterior.
    $panel = app(FinancialExpenseService::class)->panel(erfPeriod('2026-03-30', '2026-04-26'));
    expect(erfLerom($panel)['upload']['document']['kind'])->toBe('proporcional')
        ->and(collect(erfLerom($panel)['history'])->pluck('status')->all())->toBe(['vigente', 'sustituida']);
});

// 2 ─ Capital / comisión / IVA / pago total por rango exacto del periodo ────────────────
it('2) cada cuota es 8,332.41 + 583.27 + 93.32 = 9,009.00; el periodo 30/03–26/04 toma las cuotas 5 a 23 (no el mes calendario)', function () {
    erfImport('lerom', erfLeromXlsx());
    $lerom = erfLerom(app(FinancialExpenseService::class)->panel(erfPeriod('2026-03-30', '2026-04-26')));

    expect($lerom['rows'][0])->toMatchArray(['number' => 5, 'date' => '2026-03-30', 'payment' => '9009.00', 'principal' => '8332.41', 'commission' => '583.27', 'commission_vat' => '93.32', 'interest' => '0.00'])
        ->and(end($lerom['rows'])['number'])->toBe(23)
        ->and($lerom['totals'])->toMatchArray(['count' => 19, 'payment' => '171171.00', 'principal' => '158315.79', 'commission' => '11082.13', 'commission_vat' => '1773.08', 'interest' => '0.00'])
        ->and($lerom['settlement']['scheduled'])->toMatchArray(['payment' => '171171.00', 'principal' => '158315.79', 'commission' => '11082.13', 'vat' => '1773.08'])
        ->and($lerom['settlement']['checks']['breakdown'])->toMatchArray(['difference' => '0.00', 'ok' => true]);
});

// 3 ─ Último pago de diciembre ──────────────────────────────────────────────────────────
it('3) el último pago (04/12/2026) cae en el periodo de diciembre: cobertura parcial, saldo 0 y nada después; el periodo siguiente no se da por liquidado', function () {
    erfImport('lerom', erfLeromXlsx());
    $lerom = erfLerom(app(FinancialExpenseService::class)->panel(erfPeriod('2026-11-30', '2026-12-27')));
    expect($lerom['coverage']['status'])->toBe('parcial')
        ->and($lerom['totals'])->toMatchArray(['count' => 5, 'payment' => '45045.00', 'commission' => '2916.35'])
        ->and(end($lerom['rows']))->toMatchArray(['number' => 180, 'date' => '2026-12-04', 'balance' => '0.00'])
        ->and($lerom['status'])->toMatchArray(['next_payment' => null, 'remaining_payments' => 0, 'document_balance' => '0.00']);

    $next = erfPeriod('2026-12-28', '2027-01-24');
    $after = erfLerom(app(FinancialExpenseService::class)->panel($next));
    expect($after['coverage']['status'])->toBe('fuera_de_calendario')
        ->and($after['status']['status'])->toBe('posible_liquidacion')
        ->and(erfAdj(app(EstadoResultadosDatasetBuilder::class)->build($next), 'comisiones_financieras')['state'])->toBe(AdjustmentService::SIN_INFORMACION);
});

// 4 ─ BBVA por mensualidades (sin 36 fijo ni % fijo) ─────────────────────────────────────
it('4) BBVA: cada periodo reconoce sólo el interés de la mensualidad con fecha en su rango; sin 36 meses ni tasa fija; una tabla nueva sustituye', function () {
    $csv = storage_path('framework/testing/er/'.uniqid('erf_bbva_', true).'.csv');
    // 5 mensualidades con interés VARIABLE (no sale de un % fijo) e IVA separado.
    file_put_contents($csv, "Periodo,Fecha,Pago a Capital,Interés del Periodo,IVA,Pago Mensual Total,Saldo Insoluto\n"
        ."1,02/06/2026,0,7724.00,1235.84,8959.84,500000\n2,02/07/2026,90000,6100.50,976.08,97076.58,410000\n"
        ."3,03/08/2026,95000,5210.25,833.64,101043.89,315000\n4,02/09/2026,100000,3999.99,640.00,104639.99,215000\n5,02/10/2026,215000,2725.10,436.02,218161.12,0\n");
    $u = erfImport('bbva', $csv, 'bbva.csv')['upload'];
    expect($u->rows_count)->toBe(5)->and($u->last_payment_date->format('Y-m-d'))->toBe('2026-10-02');

    $jun = erfPeriod('2026-05-25', '2026-06-21', ['intereses_bbva']);
    $jul = erfPeriod('2026-06-22', '2026-07-19', ['intereses_bbva']);
    $dJun = app(EstadoResultadosDatasetBuilder::class)->build($jun);
    $dJul = app(EstadoResultadosDatasetBuilder::class)->build($jul);
    expect(erfAdj($dJun, 'intereses_bbva'))->toMatchArray(['state' => 'capturado', 'amount' => '7724.00'])
        ->and(erfAdj($dJul, 'intereses_bbva')['amount'])->toBe('6100.50')
        ->and(bcsub($dJul['results']['ebit'], $dJul['results']['ebt'], 2))->toBe('6100.50'); // ni capital 90,000 ni IVA 976.08

    $bbva = collect(app(FinancialExpenseService::class)->panel($jul)['credits'])->firstWhere('credit.key', 'bbva');
    expect($bbva['settlement']['scheduled'])->toMatchArray(['count' => 1, 'payment' => '97076.58', 'principal' => '90000.00', 'interest' => '6100.50', 'vat' => '976.08'])
        ->and($bbva['settlement']['interest'])->toMatchArray(['scheduled' => '6100.50', 'recognized' => '6100.50', 'basis' => 'programado']);

    // Tabla definitiva corregida: sustituye a la anterior (que se conserva) y el interés cambia.
    file_put_contents($csv, str_replace('6100.50,976.08,97076.58', '6200.00,992.00,97192.00', (string) file_get_contents($csv)));
    $res = erfImport('bbva', $csv, 'bbva_definitiva.csv');
    expect($res['replaced']->id)->toBe($u->id)
        ->and(erfAdj(app(EstadoResultadosDatasetBuilder::class)->build($jul), 'intereses_bbva')['amount'])->toBe('6200.00');
});

// 5 ─ Aportaciones sin pago al acreedor ─────────────────────────────────────────────────
it('5) aportaciones de sucursales SIN cargo al acreedor: cobertura de fondos, pero ninguna cuota pagada y el estado lo dice', function () {
    erfImport('lerom', erfLeromXlsx());
    $p = erfPeriod('2026-03-30', '2026-04-26');
    erfBank($p, [
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'CORDOBA'],
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'ATLIXCO'],
    ]);
    $lerom = erfLerom(app(FinancialExpenseService::class)->panel($p));

    expect(collect($lerom['creditor_payments']['rows'])->pluck('paid_state')->unique()->all())->toBe(['sin_pago'])
        ->and($lerom['settlement'])->toMatchArray(['paid_reconciled' => '0.00', 'paid_observed' => '0.00', 'funds_coverage' => '8190.00'])
        ->and($lerom['settlement']['contributions']['total'])->toBe('8190.00')
        ->and($lerom['application']['rule'])->toBe('indicador_cobertura_fondos')
        ->and($lerom['status']['status'])->toBe('pago_no_localizado')
        ->and($lerom['status']['reason'])->toContain('aportaron $8,190.00')->toContain('no prueba el pago')
        // La comisión se reconoce por calendario (política pendiente) ⇒ PRELIMINAR, con todo pendiente de pago.
        ->and($lerom['recognized'])->toMatchArray(['commission' => '11082.13', 'preliminary' => true])
        ->and($lerom['settlement']['commission'])->toMatchArray(['scheduled' => '11082.13', 'paid' => '0.00', 'pending' => '11082.13']);
});

// 6 ─ Pago al acreedor sin aportaciones ─────────────────────────────────────────────────
it('6) cargos al acreedor SIN aportaciones: un cargo semanal paga 5 cuotas (las más antiguas) y el costo queda sin asignar', function () {
    erfImport('lerom', erfLeromXlsx());
    $p = erfPeriod('2026-03-30', '2026-04-26');
    erfBank($p, [
        ['2026-04-06', 45045.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],
        ['2026-04-13', 45045.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],
    ]);
    expect(EstadoResultadosMovement::query()->where('cargo', 45045)->pluck('auto_treatment')->unique()->all())->toBe([T::CAPITAL_DEUDA]);
    $lerom = erfLerom(app(FinancialExpenseService::class)->panel($p));
    $rows = collect($lerom['creditor_payments']['rows']);

    expect($rows->take(10)->pluck('paid_state')->unique()->all())->toBe(['pagada'])
        ->and($rows->slice(10)->pluck('paid_state')->unique()->all())->toBe(['sin_pago'])
        ->and($rows[0]['group'])->toMatchArray(['size' => 5, 'amount' => '45045.00', 'numbers' => [5, 6, 7, 8, 9]])
        ->and($rows[5]['group']['numbers'])->toBe([10, 11, 12, 13, 14])
        ->and($rows->take(10)->pluck('detected_payment')->unique()->all())->toBe(['9009.00'])
        ->and($lerom['settlement'])->toMatchArray(['paid_reconciled' => '90090.00', 'paid_observed' => '90090.00', 'principal_amortized' => '83324.10'])
        ->and($lerom['settlement']['contributions']['total'])->toBe('0.00')
        ->and($lerom['settlement']['commission']['paid'])->toBe('5832.70')
        ->and($lerom['status']['status'])->toBe('pago_incompleto');

    $alloc = collect(app(FinancialExpenseService::class)->allocation($p)['credits'])->firstWhere('credit_key', 'lerom');
    expect($alloc['branches'])->toBe([])
        ->and($alloc['unassigned']['amount'])->toBe('11082.13')
        ->and($alloc['unassigned']['reason'])->toContain('No hay aportaciones')
        ->and($alloc['check']['ok'])->toBeTrue();
});

// 7 ─ Pagos parciales, varios movimientos por cuota y redondeo ──────────────────────────
it('7) pago parcial, dos cargos para una cuota y redondeo: con base «al pago» sólo cuenta lo pagado completo', function () {
    erfImport('lerom', erfLeromXlsx());
    erfPolicy(CreditRecognitionPolicy::PAGADO);
    $p = erfPeriod('2026-03-30', '2026-04-26');
    erfBank($p, [
        ['2026-04-08', 5000.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],   // parcial
        ['2026-04-09', 4000.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],   // 4,000 + 5,009 = cuota
        ['2026-04-09', 5009.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],
        ['2026-04-10', 9009.40, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],   // redondeo dentro de tolerancia
    ]);
    $lerom = erfLerom(app(FinancialExpenseService::class)->panel($p));
    $by = collect($lerom['creditor_payments']['rows'])->keyBy('scheduled_date');

    expect($by['2026-04-08'])->toMatchArray(['status' => 'parcial', 'paid_state' => 'parcial', 'detected_payment' => '5000.00', 'difference' => '-4009.00'])
        ->and($by['2026-04-09'])->toMatchArray(['status' => 'conciliado', 'paid_state' => 'pagada', 'detected_payment' => '9009.00'])
        ->and($by['2026-04-09']['movements'])->toHaveCount(2)
        ->and($by['2026-04-10'])->toMatchArray(['status' => 'conciliado', 'paid_state' => 'pagada', 'difference' => '0.40'])
        ->and($lerom['recognized'])->toMatchArray(['commission' => '1166.54']) // 2 × 583.27; la parcial no
        ->and($lerom['settlement']['commission'])->toMatchArray(['scheduled' => '11082.13', 'paid' => '1166.54', 'recognized' => '1166.54', 'pending' => '9915.59', 'basis' => 'pagado'])
        ->and($lerom['settlement']['paid_reconciled'])->toBe('23018.40');

    $d = app(EstadoResultadosDatasetBuilder::class)->build($p);
    expect(erfAdj($d, 'comisiones_financieras'))->toMatchArray(['state' => 'capturado', 'amount' => '1166.54']);
});

// 8 ─ Pagos en periodos diferentes ──────────────────────────────────────────────────────
it('8) un cargo que paga cuotas del periodo anterior no cambia el periodo actual; si cuadra con ambos periodos queda ambiguo (no se fuerza)', function () {
    erfImport('lerom', erfLeromXlsx());
    $abr = erfPeriod('2026-03-30', '2026-04-26');
    $may = erfPeriod('2026-04-27', '2026-05-24');
    // 01/04: 36,036 = 4 cuotas del periodo (30/03–02/04) Y también las 4 de marzo (24–27/03) ⇒ ambiguo.
    erfBank($abr, [['2026-04-01', 36036.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO']]);
    // 27/04 (inicio de mayo): 45,045 = la última semana de abril (20–24/04) ⇒ otro periodo.
    erfBank($may, [['2026-04-27', 45045.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO']]);

    $a = erfLerom(app(FinancialExpenseService::class)->panel($abr));
    expect($a['creditor_payments']['unscheduled'][0])->toMatchArray(['kind' => 'ambiguo', 'amount' => '36036.00'])
        ->and(collect($a['creditor_payments']['rows'])->pluck('paid_state')->unique()->all())->toBe(['sin_pago'])
        ->and($a['creditor_payments']['rows'][0]['ambiguous'])->toBeTrue();

    $m = erfLerom(app(FinancialExpenseService::class)->panel($may));
    expect($m['creditor_payments']['unscheduled'][0])->toMatchArray(['kind' => 'otro_periodo', 'numbers' => [19, 20, 21, 22, 23]])
        ->and($m['settlement'])->toMatchArray(['paid_reconciled' => '0.00', 'paid_other_period' => '45045.00'])
        ->and($m['rows'][0]['number'])->toBe(24)
        ->and($m['creditor_payments']['totals']['unreconciled_amount'])->toBe($m['totals']['payment']); // el cargo de otro periodo no se cuenta como «sin conciliar»
});

// 9 ─ Prorrateo exacto a centavos ───────────────────────────────────────────────────────
it('9) prorrateo del costo reconocido por aportaciones confirmadas: cuadra al centavo, lo pendiente queda sin asignar y nadie sin aportación recibe costo', function () {
    erfImport('lerom', erfLeromXlsx());
    $p = erfPeriod('2026-03-30', '2026-04-26');
    erfBank($p, [
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'CORDOBA'],
        ['2026-04-10', null, 4095.00, null, 'DEPOSITO LEROM', 'CORDOBA'],
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'ATLIXCO'],
        ['2026-04-03', null, 2000.00, null, 'DEPOSITO LEROM', 'TULA'],
        ['2026-04-03', null, 1000.00, null, 'DEPOSITO LEROM', null], // sin sucursal ⇒ sin asignar
    ]);
    $alloc = collect(app(FinancialExpenseService::class)->allocation($p)['credits'])->firstWhere('credit_key', 'lerom');
    $by = collect($alloc['branches'])->keyBy('branch');
    $sum = fn (string $k) => collect($alloc['branches'])->reduce(fn ($s, $b) => bcadd($s, $b[$k], 2), '0');

    // Pesos en centavos: 819000 / 409500 / 200000 / 100000 (sin asignar) sobre 11,082.13.
    $expected = FinancialExpenseService::largestRemainder(1108213, ['ATLIXCO' => 409500, 'CORDOBA' => 819000, 'TULA' => 200000, FinancialExpenseService::SIN_ASIGNAR => 100000]);
    expect($by->keys()->all())->toBe(['ATLIXCO', 'CORDOBA', 'TULA'])
        ->and($by['CORDOBA']['assigned'])->toBe(bcdiv((string) $expected['CORDOBA'], '100', 2))
        ->and($by['ATLIXCO']['assigned'])->toBe(bcdiv((string) $expected['ATLIXCO'], '100', 2))
        ->and($by['TULA']['assigned'])->toBe(bcdiv((string) $expected['TULA'], '100', 2))
        ->and($alloc['unassigned']['amount'])->toBe(bcdiv((string) $expected[FinancialExpenseService::SIN_ASIGNAR], '100', 2))
        ->and(bcadd($sum('assigned'), $alloc['unassigned']['amount'], 2))->toBe('11082.13')
        ->and(bcadd($sum('due'), $alloc['unassigned']['due'], 2))->toBe('171171.00')
        ->and($alloc['check']['ok'])->toBeTrue()
        ->and($alloc['debt_service']['ok'])->toBeTrue()
        ->and($by->has('ORIZABA'))->toBeFalse();
});

// 10 ─ Comisión LEROM según la política aprobada / configurada ──────────────────────────
it('10) la comisión LEROM entra al EBT según la POLÍTICA DEL CRÉDITO (no el global a ciegas): programado preliminar, excluir informativa, aprobada sin preliminar', function () {
    erfImport('lerom', erfLeromXlsx());
    $p = erfPeriod('2026-03-30', '2026-04-26');
    $build = fn () => app(EstadoResultadosDatasetBuilder::class)->build($p);
    $finLine = fn (array $d) => collect(collect($d['statement']['sections'] ?? $d['statement'])->firstWhere('key', 'financiero')['lines'] ?? [])->firstWhere('key', 'adj_comisiones_financieras');

    // a) Sembrado por la migración: devengo por calendario, pendiente de aprobar ⇒ entra, PRELIMINAR.
    config(['estado_resultados.gastos_financieros.comisiones_en_resultado_financiero' => false]);
    $d = $build();
    expect(CreditRecognitionPolicy::for(EstadoResultadosCredit::query()->where('key', 'lerom')->first()))
        ->toMatchArray(['commission' => 'programado', 'status' => 'pendiente_aprobar', 'source' => 'credito'])
        ->and(erfAdj($d, 'comisiones_financieras'))->toMatchArray(['state' => 'capturado', 'amount' => '11082.13', 'in_result' => true, 'preliminary' => true])
        ->and(erfAdj($d, 'comisiones_financieras')['notes'])->toContain('PRELIMINAR')
        ->and($d['controls']['gastos_financieros'])->toBe('11082.13');

    // b) Política «excluir» aunque el global esté activo ⇒ informativa: no toca el EBT.
    config(['estado_resultados.gastos_financieros.comisiones_en_resultado_financiero' => true]);
    erfPolicy(CreditRecognitionPolicy::EXCLUIR);
    $x = $build();
    $panel = erfLerom(app(FinancialExpenseService::class)->panel($p));
    expect(erfAdj($x, 'comisiones_financieras')['in_result'])->toBeFalse()
        ->and($x['controls']['gastos_financieros'])->toBe('0.00')
        ->and(bcsub($d['results']['ebt'], $x['results']['ebt'], 2))->toBe('-11082.13')
        ->and($panel['recognized'])->toMatchArray(['commission' => '0.00', 'commission_informative' => '11082.13']);

    // c) «Al pago» sin estados de cuenta ⇒ sigue SIN INFORMACIÓN (nunca un $0 confirmado).
    erfPolicy(CreditRecognitionPolicy::PAGADO);
    expect(erfAdj($build(), 'comisiones_financieras')['state'])->toBe(AdjustmentService::SIN_INFORMACION);

    // d) Aprobada + todas las cuotas del rango pagadas y conciliadas ⇒ ya no es preliminar.
    erfPolicy(CreditRecognitionPolicy::PROGRAMADO, CreditRecognitionPolicy::APROBADA);
    $w = erfPeriod('2026-05-04', '2026-05-07'); // sin traslape con el periodo de abril
    erfBank($w, array_map(fn ($day) => ['2026-05-'.$day, 9009.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'], ['04', '05', '06', '07']));
    $dw = app(EstadoResultadosDatasetBuilder::class)->build($w);
    expect(erfAdj($dw, 'comisiones_financieras'))->toMatchArray(['amount' => '2333.08', 'preliminary' => false])
        ->and(erfAdj($dw, 'comisiones_financieras')['notes'])->not->toContain('PRELIMINAR')
        ->and(erfLerom(app(FinancialExpenseService::class)->panel($w))['recognized']['preliminary'])->toBeFalse();
});

// 11 ─ Gasto financiero sin doble contabilización ──────────────────────────────────────
it('11) sin doble conteo: aportaciones ≠ ingreso, pago al acreedor = capital de deuda, y el EBT baja SÓLO la comisión reconocida (una vez, en el consolidado)', function () {
    $p = erfPeriod('2026-03-30', '2026-04-26');
    erfBank($p, [
        ['2026-04-03', null, 4095.00, null, 'DEPOSITO LEROM', 'CORDOBA'],
        ['2026-04-06', 45045.00, null, 'S/R', 'PAGO CREDITO LEROM', 'CORPORATIVO'],
    ]);
    $before = app(EstadoResultadosDatasetBuilder::class)->build($p);
    erfImport('lerom', erfLeromXlsx());
    $d = app(EstadoResultadosDatasetBuilder::class)->build($p);
    $panel = app(FinancialExpenseService::class)->panel($p);

    expect(EstadoResultadosMovement::query()->where('abono', 4095)->value('auto_treatment'))->toBe(T::TRANSFERENCIA_INTERNA)
        ->and($d['results']['ingresos_operativos'])->toBe($before['results']['ingresos_operativos'])
        ->and($d['results']['ebitda'])->toBe($before['results']['ebitda'])
        ->and($d['results']['ebit'])->toBe($before['results']['ebit'])
        ->and(bcsub($before['results']['ebt'], $d['results']['ebt'], 2))->toBe('11082.13') // ni 45,045 ni capital ni IVA
        ->and($panel['summary'])->toMatchArray(['financial_cost' => '11082.13', 'ebt_effect' => '-11082.13', 'paid_reconciled' => '45045.00', 'principal_informative' => '158315.79', 'vat_separated' => '1773.08'])
        ->and($panel['allocation']['recognized'])->toBe('11082.13'); // el prorrateo distribuye, no vuelve a reconocer

    // La sucursal no recibe el gasto financiero en su propio ER (sólo el consolidado).
    $branch = app(EstadoResultadosDatasetBuilder::class)->build($p, 'CORDOBA');
    expect($branch['controls']['gastos_financieros'])->toBe('0.00');
});
