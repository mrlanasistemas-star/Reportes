<?php

use App\Models\EstadoResultados\EstadoResultadosMovement;
use App\Models\EstadoResultados\EstadoResultadosTaxRow;
use App\Models\EstadoResultados\EstadoResultadosTaxRule;
use App\Models\EstadoResultados\EstadoResultadosTaxUpload;
use App\Models\Period;
use App\Services\EstadoResultados\AdjustmentService;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use App\Services\EstadoResultados\Import\EstadoResultadosImportException;
use App\Services\EstadoResultados\Import\EstadoResultadosUploadService;
use App\Services\EstadoResultados\Reporting\EstadoResultadosApprovalService;
use App\Services\EstadoResultados\Reporting\EstadoResultadosReportResolver;
use App\Services\EstadoResultados\Taxes\TaxCategory;
use App\Services\EstadoResultados\Taxes\TaxImportService;
use App\Services\EstadoResultados\Taxes\TaxService;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\EstadoResultadosFixtures as F;
use Tests\Support\EstadoResultadosGovernanceFixtures;

/**
 * Importador de impuestos pagados (01-dic-2026) — pruebas 17 a 20 del pedido y cuadre de la
 * utilidad neta. Archivos 100 % SINTÉTICOS construidos con PhpSpreadsheet (nunca el archivo real).
 */
beforeEach(function () {
    F::branch('CORDOBA');
    F::branch('CORPORATIVO');
});

/**
 * Resumen de impuestos sintético con la forma del real: título, fila en blanco, encabezados en la
 * fila 3, fila en blanco y renglones. Fechas como número de serie de Excel.
 *
 * @param  list<array{0:?string,1:string,2:string,3:float|int,4:float|int,5:float|int,6:float|int}>  $rows  [MES, IMPUESTO, FECHA DE PAGO, IMPUESTO PAGADO, ACTUALIZACIÓN, RECARGOS, TOTAL PAGADO]
 */
function erTaxXlsx(array $rows, ?array $headers = null): string
{
    $book = new Spreadsheet;
    $ws = $book->getActiveSheet()->setTitle('RESUMEN');
    $ws->setCellValue('A1', 'EMPRESA SINTÉTICA - IMPUESTOS PAGADOS');
    $ws->fromArray($headers ?? ['MES', 'IMPUESTO', 'FECHA DE PAGO', 'IMPUESTO PAGADO', 'ACTUALIZACIÓN', 'RECARGOS', 'TOTAL PAGADO'], null, 'A3');
    $r = 5;
    $serial = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? Date::PHPToExcel(new DateTime($d)) : $d;
    foreach ($rows as $row) {
        $row[0] = $serial($row[0]);
        $row[2] = $serial($row[2]);
        $ws->fromArray($row, null, 'A'.$r++);
    }
    $dir = storage_path('framework/testing/er');
    is_dir($dir) || mkdir($dir, 0775, true);
    $path = $dir.'/'.uniqid('impuestos_', true).'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

/** Retenciones como en el formato real (MES = fecha de pago): 2 en el periodo y 1 fuera. */
function erTaxRetentions(): array
{
    return [
        ['2026-09-03', 'RETENCIÓN IVA ', '2026-09-03', 1000, 0, 20, 1020],
        ['2026-09-03', 'RETENCIÓN ISR SUELDOS Y SALARIOS', '2026-09-03', 500, 0, 10, 510],
        ['2026-09-03', 'RETENCIÓN ISR SERVICIO PROFESIONAL / RESICO', '2026-09-03', 300, 2, 6, 308],
        ['2026-10-20', 'RETENCIÓN ISR ARRENDAMIENTO', '2026-10-20', 800, 0, 0, 800],
    ];
}

/** Periodo 01-sep..28-sep con ingresos 1,000,000 y OPEX 600,000; ajustes confirmados en $0 salvo el ISR. */
function erTaxPeriod(): Period
{
    $p = F::period('2026-09-01', '2026-09-28');
    F::fakeRadiographyByPeriod([$p->id => ['CORDOBA' => [
        'interes_recuperado' => 1000000.00, 'gastos_operativos' => 400000.00, 'gastos_detalle' => ['Renta Oficina' => 400000.00], 'nomina_total' => 200000.00,
    ]]]);
    foreach (array_keys(AdjustmentService::CONCEPTS) as $concept) {
        if ($concept !== 'isr') {
            app(AdjustmentService::class)->save($p, 'CONSOLIDADO', $concept, AdjustmentService::CONFIRMADO_CERO, null, 'prueba', null);
        }
    }

    return $p;
}

/** Vista previa + confirmación (modo indicado o el sugerido). */
function erTaxImport(Period $p, string $path, ?string $mode = null): array
{
    $svc = app(TaxImportService::class);
    $prev = $svc->preview($p, $path, 'impuestos.xlsx');
    $res = $svc->confirm($p, $prev['token'], $mode ?? $prev['suggested_mode'], 'impuestos.xlsx', null, null);

    return ['preview' => $prev] + $res;
}

/** Línea del estado (cualquier sección) por clave. */
function erTaxStatementLine(array $d, string $key): ?array
{
    return collect($d['statement'])->flatMap(fn ($b) => $b['lines'] ?? [])->firstWhere('key', $key);
}

function erTaxBuild(Period $p): array
{
    app(TaxService::class)->flush();

    return app(EstadoResultadosDatasetBuilder::class)->build($p);
}

it('valida encabezados, clasifica solo por catálogo y deja el periodo fiscal «desconocido» cuando MES repite la fecha de pago', function () {
    $p = erTaxPeriod();
    $prev = app(TaxImportService::class)->preview($p, erTaxXlsx(erTaxRetentions()), 'impuestos.xlsx');

    expect($prev['valid'])->toBeTrue()
        ->and($prev['file']['sheet'])->toBe('RESUMEN')
        ->and($prev['file']['header_row'])->toBe(3)
        ->and($prev['counts']['total'])->toBe(4)
        ->and($prev['counts']['pendientes'])->toBe(0)
        ->and($prev['counts']['fiscal_desconocido'])->toBe(4)
        ->and(collect($prev['rows'])->pluck('category')->all())->toBe([TaxCategory::IVA_RETENIDO, TaxCategory::ISR_RETENIDO, TaxCategory::ISR_RETENIDO, TaxCategory::ISR_RETENIDO])
        ->and(collect($prev['rows'])->where('in_this_period', true)->count())->toBe(3)
        ->and($prev['totals']['total'])->toBe('2638.00')
        ->and(EstadoResultadosTaxRow::query()->count())->toBe(0); // la vista previa no importa nada

    // MES con mes distinto y anterior al pago ⇒ periodo fiscal SUGERIDO (no inventado).
    $prev2 = app(TaxImportService::class)->preview($p, erTaxXlsx([['AGOSTO 2026', 'RETENCIÓN IVA', '2026-09-17', 100, 0, 0, 100]]), 'b.xlsx');
    expect($prev2['rows'][0]['fiscal_period'])->toBe('2026-08')->and($prev2['rows'][0]['fiscal_status'])->toBe('sugerido');

    // Encabezados incompletos ⇒ error explicado.
    expect(fn () => app(TaxImportService::class)->preview($p, erTaxXlsx([['x', 'IVA', '2026-09-01', 1, 0, 0, 1]], ['MES', 'IMPUESTO', 'FECHA DE PAGO', 'IMPUESTO PAGADO', 'TOTAL PAGADO']), 'c.xlsx'))
        ->toThrow(EstadoResultadosImportException::class, 'No se encontraron los encabezados');
});

it('rechaza el archivo COMPLETO si un renglón no cuadra (impuesto + actualización + recargos ≠ total) y muestra la diferencia', function () {
    $p = erTaxPeriod();
    $rows = erTaxRetentions();
    $rows[1][6] = 600; // 500 + 0 + 10 = 510 ≠ 600
    $svc = app(TaxImportService::class);
    $prev = $svc->preview($p, erTaxXlsx($rows), 'impuestos.xlsx');
    $bad = collect($prev['rows'])->firstWhere('valid', false);

    expect($prev['valid'])->toBeFalse()
        ->and($prev['counts']['con_error'])->toBe(1)
        ->and($bad['difference'])->toBe('-90.00')
        ->and($prev['errors'][0]['row'])->toBe(6)
        ->and($prev['errors'][0]['message'])->toContain('No cuadra');
    expect(fn () => $svc->confirm($p, $prev['token'], 'sustituir', 'x.xlsx', null, null))->toThrow(EstadoResultadosImportException::class, 'no se importó nada');
    expect(EstadoResultadosTaxUpload::query()->count())->toBe(0)->and(EstadoResultadosTaxRow::query()->count())->toBe(0);

    // Dentro de la tolerancia explícita ($1.00 por defecto) sí se acepta.
    $rows[1][6] = 510.60;
    expect($svc->preview($p, erTaxXlsx($rows), 'ok.xlsx')['valid'])->toBeTrue();
});

it('17 · las retenciones de ISR/IVA no tocan OPEX, EBT ni el ISR propio: quedan como obligaciones fiscales informativas', function () {
    $p = erTaxPeriod();
    $before = erTaxBuild($p);
    erTaxImport($p, erTaxXlsx(erTaxRetentions()));
    $after = erTaxBuild($p);
    $t = $after['taxes'];

    expect($after['results']['opex_total'])->toBe($before['results']['opex_total'])
        ->and($after['results']['ebt'])->toBe($before['results']['ebt'])
        ->and($after['results']['isr'])->toBeNull()          // sin ISR propio ⇒ pendiente, nunca $0
        ->and($after['results']['utilidad_neta'])->toBeNull()
        ->and($t['kpis']['retenciones'])->toBe('1800.00')     // 1000 IVA + 500 + 300 ISR
        ->and($t['kpis']['iva_retenido'])->toBe('1000.00')
        ->and($t['kpis']['isr_retenido'])->toBe('800.00')
        ->and($t['kpis']['total_paid'])->toBe('1838.00')     // sólo los 3 pagos con fecha en el periodo
        ->and($t['isr']['state'])->toBe('sin_isr_propio')
        ->and($t['isr']['recognized'])->toBeNull()
        ->and($t['pending_classification'])->toBe(0)
        ->and(collect($after['adjustments'])->firstWhere('key', 'isr')['state'])->toBe(AdjustmentService::SIN_INFORMACION);
});

it('17 · un entero de retenciones que el banco ya trae como gasto se marca «doble reconocimiento» y no se suma otra vez', function () {
    $p = erTaxPeriod();
    // Pago SAT del 03-sep por la SUMA de las 3 retenciones del día (una sola línea de captura).
    app(EstadoResultadosUploadService::class)
        ->importPath($p, F::adminXlsx([['2026-09-04', 1838.00, null, 'S/R', 'PAGO REFERENCIADO SAT', 'CORPORATIVO', 'SAT']]), 'admin.xlsx', 'administrativa', null);
    app(EstadoResultadosProcessor::class)->process($p);
    $mov = EstadoResultadosMovement::query()->where('period_id', $p->id)->firstOrFail();
    app(ClassificationService::class)->classify($p, [['fingerprint' => $mov->fingerprint, 'source' => 'banco', 'current' => (string) $mov->auto_treatment]], 'opex_corporativo', 'prueba', null);
    erTaxImport($p, erTaxXlsx(erTaxRetentions()));
    $t = erTaxBuild($p)['taxes'];

    expect($t['double_recognition']['count'])->toBe(3)
        ->and($t['double_recognition']['amount'])->toBe('1838.00')
        ->and(collect($t['rows'])->pluck('evidence_status')->unique()->values()->all())->toBe(['doble_reconocimiento'])
        ->and($t['rows'][0]['evidence']['grouped'])->toBeTrue()
        ->and(collect($t['differences'])->pluck('key')->all())->toContain('doble_reconocimiento');
});

it('18 · ISR propio: sin criterio aprobado queda pendiente; aprobado reconoce SÓLO el impuesto (no el total) y Utilidad neta = EBT − ISR', function () {
    $p = erTaxPeriod();
    $rows = array_merge(erTaxRetentions(), [['2026-09-17', 'ISR PROPIO PAGO PROVISIONAL', '2026-09-17', 5000, 50, 100, 5150]]);
    erTaxImport($p, erTaxXlsx($rows));

    $d = erTaxBuild($p);
    expect($d['results']['isr'])->toBeNull()
        ->and($d['taxes']['isr']['state'])->toBe('pendiente_criterio')
        ->and($d['taxes']['isr']['candidate'])->toBe('5000.00')
        ->and(collect($d['statement'])->firstWhere('key', 'isr')['lines'][0]['hint'] ?? '')->toContain('pendiente de aprobar');

    config(['estado_resultados.impuestos.isr_criterio_aprobado' => true]);
    $d = erTaxBuild($p);
    $isrAdj = collect($d['adjustments'])->firstWhere('key', 'isr');
    expect($d['results']['isr'])->toBe('5000.00')                  // ni 5,150 (total) ni retenciones
        ->and($isrAdj['origin'])->toBe(TaxService::ORIGIN)
        ->and($d['taxes']['isr']['state'])->toBe('reconocido')
        ->and($d['taxes']['kpis']['isr_propio_reconocido'])->toBe('5000.00')
        ->and($d['taxes']['kpis']['total_paid'])->toBe('6988.00')
        ->and(bcsub($d['results']['ebt'], '5000.00', 2))->toBe($d['results']['utilidad_neta'])
        ->and(collect($d['checks'])->firstWhere('key', 'utilidad_formula')['ok'] ?? true)->toBeTrue();

    // La captura manual en Ajustes gana; se muestra la diferencia contra el archivo.
    app(AdjustmentService::class)->save($p, 'CONSOLIDADO', 'isr', AdjustmentService::CAPTURADO, '4800.00', 'contador', null);
    $d = erTaxBuild($p);
    expect($d['results']['isr'])->toBe('4800.00')
        ->and($d['taxes']['isr']['state'])->toBe('manual')
        ->and($d['taxes']['isr']['difference'])->toBe('-200.00');
});

it('18 · criterio «periodo fiscal»: sin mes fiscal no se reconoce; al fijarlo entra en el periodo de ese mes', function () {
    config(['estado_resultados.impuestos.isr_criterio_aprobado' => true, 'estado_resultados.impuestos.isr_criterio' => 'periodo_fiscal']);
    $sep = erTaxPeriod();
    $oct = F::monthPeriod(2026, 10, '2026-09-29', '2026-10-26');
    F::fakeRadiographyByPeriod([$sep->id => ['CORDOBA' => ['interes_recuperado' => 1000000.00]], $oct->id => ['CORDOBA' => ['interes_recuperado' => 500000.00]]]);
    $res = erTaxImport($sep, erTaxXlsx([['2026-10-17', 'ISR PERSONAS MORALES PROVISIONAL', '2026-10-17', 3000, 0, 0, 3000]]));
    expect(erTaxBuild($sep)['results']['isr'])->toBeNull();

    $row = EstadoResultadosTaxRow::query()->firstOrFail();
    expect(fn () => app(TaxImportService::class)->setFiscalPeriod([$row->id], '2026-11', null))->toThrow(InvalidArgumentException::class);
    // F::period() usa year=2026, month=9: el mes fiscal 2026-09 cae en septiembre aunque se pagó en octubre.
    app(TaxImportService::class)->setFiscalPeriod([$row->id], '2026-09', null);
    expect(erTaxBuild($sep)['results']['isr'])->toBe('3000.00')
        ->and($row->fresh()->fiscal_period_status)->toBe(EstadoResultadosTaxRow::FISCAL_FIJADO)
        ->and($res['upload']->status)->toBe(EstadoResultadosTaxUpload::VIGENTE);
});

it('19 · actualizaciones y recargos van aparte: nunca al ISR; como gasto financiero sólo si el criterio lo indica', function () {
    config(['estado_resultados.impuestos.isr_criterio_aprobado' => true]);
    $p = erTaxPeriod();
    erTaxImport($p, erTaxXlsx(array_merge(erTaxRetentions(), [
        ['2026-09-17', 'ISR PROPIO PAGO PROVISIONAL', '2026-09-17', 5000, 50, 100, 5150],
        ['2026-09-18', 'RECARGOS', '2026-09-18', 70, 0, 0, 70],
    ])));
    $d = erTaxBuild($p);
    $k = $d['taxes']['kpis'];
    expect($k['actualizaciones'])->toBe('52.00')          // 2 + 50
        ->and($k['recargos'])->toBe('206.00')              // 20 + 10 + 6 + 100 + renglón RECARGOS 70
        ->and($d['results']['isr'])->toBe('5000.00')
        ->and(erTaxStatementLine($d, 'fin_impuestos_accesorios'))->toBeNull(); // informativo: sin línea
    $ebtInformativo = $d['results']['ebt'];

    config(['estado_resultados.impuestos.accesorios' => 'gasto_financiero']);
    $d2 = erTaxBuild($p);
    expect(bcsub($ebtInformativo, $d2['results']['ebt'], 2))->toBe('258.00') // 52 + 206
        ->and(erTaxStatementLine($d2, 'fin_impuestos_accesorios')['amount'] ?? null)->toBe('-258.00') // gasto (signo de la sección)
        ->and($d2['results']['isr'])->toBe('5000.00');
});

it('20 · subir el mismo archivo dos veces no duplica; «agregar» descarta lo ya cargado y «sustituir» conserva historial y hereda el mes fiscal', function () {
    $p = erTaxPeriod();
    $path = erTaxXlsx(erTaxRetentions());
    $first = erTaxImport($p, $path);
    $again = erTaxImport($p, $path);
    expect($first['idempotent'])->toBeFalse()->and($first['inserted'])->toBe(4)
        ->and($again['preview']['idempotent'])->toBeTrue()
        ->and($again['idempotent'])->toBeTrue()
        ->and(EstadoResultadosTaxUpload::query()->count())->toBe(1)
        ->and(app(TaxService::class)->activeRows()->count())->toBe(4);

    // Fijar mes fiscal a un renglón.
    $iva = EstadoResultadosTaxRow::query()->where('concept_normalized', 'RETENCION IVA')->firstOrFail();
    app(TaxImportService::class)->setFiscalPeriod([$iva->id], '2026-08', null);

    // Archivo parcial con un renglón repetido + uno nuevo ⇒ «agregar»: el repetido no suma.
    $partial = erTaxImport($p, erTaxXlsx([erTaxRetentions()[0], ['2026-09-20', 'RETENCIÓN IVA', '2026-09-20', 400, 0, 0, 400]]));
    expect($partial['preview']['suggested_mode'])->toBe('agregar')
        ->and($partial['preview']['counts']['ya_cargados'])->toBe(1)
        ->and($partial['duplicates'])->toBe(1)
        ->and($partial['inserted'])->toBe(1);
    app(TaxService::class)->flush();
    expect(app(TaxService::class)->activeRows()->count())->toBe(5)
        ->and(erTaxBuild($p)['taxes']['totals']['total'])->toBe('2238.00'); // 1838 + 400, sin repetir 1020

    // Archivo completo (trae todo) ⇒ «sustituir»: lo anterior queda como historial; el mes fiscal se hereda.
    $full = erTaxImport($p, erTaxXlsx(array_merge(erTaxRetentions(), [['2026-09-20', 'RETENCIÓN IVA', '2026-09-20', 400, 0, 0, 400]])));
    expect($full['preview']['suggested_mode'])->toBe('sustituir')
        ->and($full['replaced'])->toBe(2)
        ->and(EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::SUSTITUIDA)->count())->toBe(2)
        ->and(EstadoResultadosTaxRow::query()->count())->toBe(11); // historial conservado
    app(TaxService::class)->flush();
    $active = app(TaxService::class)->activeRows();
    expect($active->count())->toBe(5)
        ->and($active->firstWhere('concept_normalized', 'RETENCION IVA')->fiscal_period)->toBe('2026-08')
        ->and(erTaxBuild($p)['taxes']['totals']['total'])->toBe('2238.00');
});

it('lo que ninguna regla reconoce queda pendiente; clasificarlo con «recordar» crea la regla y el siguiente archivo se clasifica solo', function () {
    $p = erTaxPeriod();
    erTaxImport($p, erTaxXlsx([['2026-09-10', 'ISR', '2026-09-10', 900, 0, 0, 900], erTaxRetentions()[0]]));
    $t = erTaxBuild($p)['taxes'];
    expect($t['pending_classification'])->toBe(1)->and($t['pending_classification_total'])->toBe(1);

    $ids = EstadoResultadosTaxRow::query()->pluck('id')->all();
    $res = app(TaxImportService::class)->classify($ids, TaxCategory::ISR_PROPIO, true, null);
    expect($res['classified'])->toBe(1)
        ->and($res['skipped_with_rule'])->toBe(1) // la retención ya tenía regla: no se toca
        ->and(EstadoResultadosTaxRule::query()->count())->toBe(1)
        ->and(erTaxBuild($p)['taxes']['pending_classification'])->toBe(0);

    $prev = app(TaxImportService::class)->preview($p, erTaxXlsx([['2026-09-25', 'isr', '2026-09-25', 10, 0, 0, 10]]), 'n.xlsx');
    expect($prev['rows'][0]['category'])->toBe(TaxCategory::ISR_PROPIO);
});

it('periodo aprobado: la versión no cambia y el panel muestra la diferencia contra lo vigente', function () {
    $g = EstadoResultadosGovernanceFixtures::class;
    $g::fakePdfRenderer();
    F::fakeRadiography();
    $p = $g::readyPeriod();
    app(EstadoResultadosApprovalService::class)->approve($p, $g::admin());
    $resolver = app(EstadoResultadosReportResolver::class);
    $frozen = $resolver->unredacted($p, 'CONSOLIDADO');

    erTaxImport($p, erTaxXlsx(erTaxRetentions()));
    app(TaxService::class)->flush();
    $still = $resolver->unredacted($p, 'CONSOLIDADO');
    $panel = app(TaxService::class)->panel($p);

    expect($still['meta']['dataset_hash'])->toBe($frozen['meta']['dataset_hash'])
        ->and($panel['locked']['version'])->toBe(1)
        ->and($panel['approved']['has_taxes'])->toBeTrue()
        ->and($panel['approved']['total_paid'])->toBe('0.00')
        ->and(collect($panel['approved']['differences'])->pluck('key')->all())->toContain('total')
        ->and($panel['summary']['totals']['total'])->toBe('1838.00');
});

it('rutas: subir exige «cargar», clasificar exige «ajustes», guardar regla exige «catalogo»; flujo vista previa → confirmar por HTTP', function () {
    $g = EstadoResultadosGovernanceFixtures::class;
    $p = erTaxPeriod();
    $file = fn () => new UploadedFile(erTaxXlsx(erTaxRetentions()), 'IMPUESTOS 2026.xlsx', null, null, true);

    $viewer = $g::userWith([]);
    $this->actingAs($viewer)->getJson("/estado-resultados/{$p->id}/impuestos")->assertOk()->assertJsonPath('summary.has_file', false);
    $this->actingAs($viewer)->postJson("/estado-resultados/{$p->id}/impuestos/vista-previa", ['file' => $file()])->assertForbidden();

    $loader = $g::userWith(['cargar', 'ajustes']);
    $prev = $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/vista-previa", ['file' => $file()])->assertOk()->json();
    $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/confirmar", ['token' => $prev['token'], 'mode' => 'sustituir', 'name' => 'IMPUESTOS 2026.xlsx'])
        ->assertOk()->assertJsonPath('inserted', 4);
    $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/confirmar", ['token' => $prev['token'], 'mode' => 'sustituir'])
        ->assertOk()->assertJsonPath('idempotent', true);
    $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/confirmar", ['token' => '../../etc/passwd', 'mode' => 'sustituir'])->assertStatus(422);

    $ids = EstadoResultadosTaxRow::query()->pluck('id')->all();
    $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/clasificar", ['rows' => $ids, 'category' => 'isr_propio', 'remember' => true])->assertForbidden();
    $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/clasificar", ['rows' => $ids, 'category' => 'isr_propio'])
        ->assertOk()->assertJsonPath('skipped_with_rule', 4);
    $this->actingAs($loader)->postJson("/estado-resultados/{$p->id}/impuestos/periodo-fiscal", ['rows' => $ids, 'fiscal_period' => '2026-13'])->assertStatus(422);
    $this->actingAs($loader)->getJson("/estado-resultados/{$p->id}/impuestos")->assertOk()
        ->assertJsonPath('summary.totals.total', '1838.00')
        ->assertJsonPath('all_totals.count', 4);
});
