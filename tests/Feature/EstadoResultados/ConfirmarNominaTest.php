<?php

use App\Models\Expense;
use App\Models\Period;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Import\CorporatePayrollUploadService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures as G;

/** er:confirmar (22-dic-2026): nómina de banco que ya está en el NOI, traspasos y gastos médicos. Datos sintéticos. */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
    F::fakeRadiography();
    Storage::fake('local');
});

/** Concentrado con una pestaña por quincena. */
function cnNoi(Period $period, string $variant, array $halves): void
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    foreach ($halves as $n => $employees) {
        $ws = $book->createSheet();
        $ws->setTitle('Septiembre '.($n + 1));
        $rows = [['Nombre del trabajador', 'Concepto', 'Acumulado']];
        foreach ($employees as $name => $concepts) {
            foreach ($concepts as $concept => $amount) {
                $rows[] = [$name, $concept, $amount];
            }
        }
        $ws->fromArray($rows, null, 'A1');
    }
    $path = tempnam(sys_get_temp_dir(), 'cnnoi').'.xlsx';
    (new Xlsx($book))->save($path);
    app(CorporatePayrollUploadService::class)->importPath($period, $path, $variant.'.xlsx', null, null, $variant);
}

it('no resta dos veces la nómina que ya está en el NOI, confirma traspasos y deja abierto lo dudoso', function () {
    $period = F::period();
    $period->forceFill(['year' => 2026, 'month' => 9])->save();
    cnNoi($period, 'fiscal', [
        ['ANA LOPEZ PEREZ' => ['P001 SUELDO' => 4791.22, 'P107 MONTO MAXIMO DIARIO' => 315.04, 'D111 SUBSIDIO' => 237.45], 'LUIS GARCIA RUIZ' => ['P001 SUELDO' => 4883.12, 'D001 ISR' => 97.11, 'D111 SUBSIDIO' => 237.45]],
        ['ANA LOPEZ PEREZ' => ['P001 SUELDO' => 4791.22]],
    ]);
    cnNoi($period, 'noi', [
        ['ANA LOPEZ PEREZ' => ['P001 SUELDO' => 60000, 'P107 MONTO MAXIMO DIARIO' => 4000], 'LUIS GARCIA RUIZ' => ['P001 SUELDO' => 41000, 'D004 PRESTAMO' => 1000]],
        ['ANA LOPEZ PEREZ' => ['P001 SUELDO' => 50000]],
    ]);
    F::erp($period, 'CORPORATIVO', 'REQ-1', '709.86', '2026-09-03', 'Nómina y Capital Humano', 'GASTOS MEDICOS');
    Expense::query()->update(['observations' => 'Folio: REQ-1 consulta de ANA LOPEZ PEREZ']);
    G::import($period, F::adminXlsx([
        ['2026-09-15', 4791.22, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-15', 4786.01, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-15', 2333.00, null, 'S/R', 'PAGO NOM', 'CORPORATIVO'],
        ['2026-09-15', 101000.00, null, 'S/R', 'PAGO NOM CORPORATIVO+COMISION PROYECTO 7', 'CORPORATIVO'],
        ['2026-09-29', 56560.00, null, 'S/R', 'PAGO NOM CORPORATIVO COMISION PROYECTO 7', 'CORPORATIVO'],
        ['2026-09-16', 20000.00, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO'],
        ['2026-09-17', 64750.00, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO'],
    ]));
    app(EstadoResultadosProcessor::class)->process($period);
    $build = fn () => app(EstadoResultadosDatasetBuilder::class)->build($period->fresh());
    $payroll = fn (array $d) => round(array_sum(array_map(fn ($m) => $m['treatment'] === 'nomina_corporativa' ? (float) $m['impact']['amount'] : 0, $d['movements'])), 2);

    $before = $build();
    $medical = collect($before['movements'])->firstWhere('concept', 'GASTOS MEDICOS');
    expect($medical['treatment'])->toBe('opex_corporativo');

    Artisan::call('er:confirmar');
    expect(DB::table('estado_resultados_classifications')->count())->toBe(0);
    Artisan::call('er:confirmar', ['--aplicar' => true]);
    $out = Artisan::output();
    $after = $build();

    // Se quitan las dos nóminas fiscales y las dispersiones de la 1a quincena y de la 2a (12 % arriba del NOI ⇒ se queda).
    expect(round($payroll($before) - $payroll($after), 2))->toBe(4791.22 + 4786.01 + 101000.00)
        ->and($out)->toContain('110,577.23')->toContain('56,560.00')->toContain('64,750.00');
    $by = collect($after['movements'])->keyBy(fn ($m) => (string) $m['cargo']);
    expect($by['101000.00']['amounts']['pending'])->toBe('1000.00')->and($by['101000.00']['considered'])->toBe('100000.00')
        ->and($by['2333.00']['treatment'])->toBe('nomina_corporativa')->and($by['2333.00']['override'])->not->toBeNull()
        ->and($by['20000.00']['override'])->not->toBeNull()->and($by['64750.00']['override'])->toBeNull()
        ->and(collect($after['checks'])->where('ok', false)->count())->toBe(collect($before['checks'])->where('ok', false)->count());

    $rows = DB::table('estado_resultados_classifications')->count();
    Artisan::call('er:confirmar', ['--aplicar' => true]); // repetirlo no cambia nada
    expect(DB::table('estado_resultados_classifications')->count())->toBe($rows);
});

it('un traspaso no cerrado a otra cuenta propia (según la referencia del banco) sí se confirma', function () {
    $period = F::period();
    G::import($period, F::adminXlsx([
        ['2026-09-16', 64750.00, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO'],
        ['2026-09-17', 65625.25, null, 'S/R', 'TRASPASO ENTRE CUENTAS PROPIAS', 'CORPORATIVO'],
    ]));
    DB::table('estado_resultados_movements')->where('cargo', 64750)->update(['bank_reference' => 'TRASPASO CUENTAS PROPIAS/ 0003936052 CUENTA: 0100009999 BNET']);
    app(EstadoResultadosProcessor::class)->process($period);
    Artisan::call('er:confirmar', ['--aplicar' => true]);
    expect(Artisan::output())->toContain('65,625.25')->not->toContain('64,750.00')
        ->and(DB::table('estado_resultados_classifications')->pluck('treatment')->all())->toBe(['transferencia_interna']);
});
