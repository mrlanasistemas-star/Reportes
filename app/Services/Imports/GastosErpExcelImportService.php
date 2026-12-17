<?php

namespace App\Services\Imports;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ReportUpload;
use App\Services\BranchResolverService;
use App\Services\Radiography\BranchRadiographyCalculator;
use App\Support\ExpenseCategoryMapper;
use App\Support\ExpenseStatusNormalizer;
use App\Support\ReportUploadStorage;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Importador del reporte de requisiciones/gastos del ERP en Excel (fuente `gastos_erp`).
 *
 * Flujo: localiza el renglón de encabezados (celda "Folio" en las primeras 20
 * filas), mapea columnas por alias (con posiciones fijas de respaldo), borra los
 * gastos previos del upload y recorre las filas:
 * - Lee los dos formatos del ERP (ver requisitionsFromRows()): el clásico, una fila por
 *   requisición con «Total final requisición», y el de «Tipo de fila» (desde sep-2026), donde
 *   sólo la fila «Total efectuado» es gasto (monto = Pagado, o Importe si no hay Pagado).
 * - Omite filas vacías y de continuación (sin folio: el total ya está en la fila principal).
 * - Si no logra leer el monto de NINGUNA requisición, falla (antes quedaba «Procesado» con 0).
 * - Omite estatus no facturables (ExpenseStatusNormalizer::isBillable).
 * - Omite totales en cero o vacíos.
 * - Si existe la columna "fecha de pago", solo acepta pagos dentro del periodo;
 *   si no existe, usa la fecha de captura sin filtrar por fecha.
 * - Resuelve sucursal (CORPORATIVO es sucursal real; rutas se convierten a la
 *   sucursal oficial) y empleado solicitante por nombre normalizado.
 * - Clasifica la categoría con ExpenseCategoryMapper y guarda en fact_expenses.
 * Lo invoca ReportAnalysisService al procesar un upload de esta fuente.
 */
class GastosErpExcelImportService
{
    /**
     * @param  BranchResolverService  $branchResolver  Resuelve/crea sucursales oficiales a partir de nombres o rutas.
     */
    public function __construct(private readonly BranchResolverService $branchResolver) {}

    /**
     * Importa el Excel del upload a fact_expenses (amount = paid_amount = total final de la requisición).
     * Efectos: borra e inserta filas de fact_expenses del upload; puede crear sucursales
     * (findOrCreateBranchByName). Errores por fila se cuentan y no detienen la importación.
     *
     * @param  ReportUpload  $upload  Archivo subido a importar (aporta periodo y ruta).
     * @param  callable|null  $progress  Callback opcional que recibe estadísticas parciales cada 100 filas.
     * @return array<string,mixed> Estadísticas: leídas, insertadas, omitidas (por estatus/fecha/otras), errores, conteo por estatus, si usó fecha de pago y log.
     *
     * @throws \RuntimeException Si falta el archivo o no se encuentra el renglón de encabezados.
     */
    public function handle(ReportUpload $upload, ?callable $progress = null): array
    {
        if (! $upload->stored_path) {
            throw new \RuntimeException('El archivo no tiene stored_path.');
        }

        if (! ReportUploadStorage::exists($upload->stored_path)) {
            throw new \RuntimeException('El archivo físico no existe en storage/public.');
        }

        @ini_set('memory_limit', '512M');
        @ini_set('max_execution_time', '0');
        @set_time_limit(0);

        $absolutePath = ReportUploadStorage::path($upload->stored_path);

        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($absolutePath);
        $sheet = $spreadsheet->getActiveSheet();

        $allRows = $sheet->toArray(null, true, true, false);

        // Busca el renglón de encabezados (el que contiene la celda "Folio")
        $headerRowIndex = $this->detectHeaderRowIndex($allRows);
        if ($headerRowIndex === null) {
            throw new \RuntimeException('No se encontró la fila de encabezados en el archivo ERP (buscando "Folio").');
        }

        $headerRow = $allRows[$headerRowIndex];
        $colMap = $this->buildColumnMap($headerRow);

        Expense::query()->where('report_upload_id', $upload->id)->delete();

        // Filtro por fecha de pago: solo se incluyen filas cuya fecha_pago cae dentro del periodo.
        // Si el archivo ERP no tiene columna fecha_pago, se usa fecha_captura (sin filtro de fecha).
        $period = $upload->period;
        $hasFechaPago = isset($colMap['fecha_pago']);
        $periodStart = $hasFechaPago && $period?->start_date ? $period->start_date->format('Y-m-d') : null;
        $periodEnd = $hasFechaPago && $period?->end_date ? $period->end_date->format('Y-m-d') : null;

        $rowsRead = 0;
        $rowsInserted = 0;
        $rowsSkipped = 0;
        $rowsSkippedByStatus = 0;
        $rowsSkippedByDate = 0;
        $rowsErrors = 0;
        $statusCounts = [];

        // Dos formatos del ERP (ver requisitionsFromRows()): el clásico (una fila por
        // requisición con «Total final requisición») y el nuevo, desde sep-2026 (una fila por
        // artículo, otra por ajuste y otra «Total efectuado» con Importe/Pagado/Comprobado).
        $isRowTypeFormat = isset($colMap['tipo_fila']);
        [$requisitions, $rowsSkipped] = $this->requisitionsFromRows(array_slice($allRows, $headerRowIndex + 1), $colMap);
        $rowsWithoutAmount = 0;

        foreach ($requisitions as $req) {
            $rowsRead++;

            try {
                $rawStatus = $req['estatus'];
                $normStatus = $rawStatus ? ExpenseStatusNormalizer::normalize($rawStatus) : 'SIN ESTATUS';

                $statusCounts[$normStatus] = ($statusCounts[$normStatus] ?? 0) + 1;

                if ($rawStatus !== null && ! ExpenseStatusNormalizer::isBillable($rawStatus)) {
                    $rowsSkippedByStatus++;

                    continue;
                }

                $total = $req['total'];

                // Omite filas con total en cero o vacío
                if ($total === null || $total == 0.0) {
                    $rowsSkipped++;
                    if ($total === null) {
                        $rowsWithoutAmount++;
                    }

                    continue;
                }

                // Fecha del gasto: se prefiere fecha_pago; si no hay, fecha_captura
                $fechaPago = $hasFechaPago ? $this->toDate($req['fecha_pago_raw']) : null;
                $fechaCaptura = $this->toDate($req['fecha_captura_raw']);
                $primaryDate = $fechaPago ?? $fechaCaptura;

                // Filtra por fecha de pago cuando existe la columna fecha_pago
                if ($hasFechaPago && $periodStart && $periodEnd) {
                    if (! $fechaPago || $fechaPago < $periodStart || $fechaPago > $periodEnd) {
                        $rowsSkippedByDate++;

                        continue;
                    }
                }

                // Sucursal: la columna «Sucursal»; si ahí viene otra cosa (p. ej. el nombre del
                // supervisor por columnas recorridas) se toma de «Corporativo/Razón social».
                $branch = $this->resolveBranch($req['sucursal']);
                $branchFrom = 'sucursal';
                if (! $branch && $req['razon_social']) {
                    $branch = $this->resolveBranch($req['razon_social']);
                    $branchFrom = $branch ? 'razon_social' : 'sucursal';
                }
                $employee = $this->resolveEmployee($req['solicitante']);

                $notes = collect([$req['observaciones'], 'Folio: '.$req['folio']])
                    ->filter()
                    ->implode(' | ');

                // Guías / paquetería: cada artículo va a la sucursal a la que se envió (si el
                // artículo la nombra); lo que no nombra sucursal se queda donde venía. Σ = total.
                $parts = $this->splitShipmentByDestination($req, (float) $total, $branch);

                foreach ($parts as $part) {
                    Expense::query()->create([
                        'period_id' => $upload->period_id,
                        'report_upload_id' => $upload->id,
                        'employee_id' => $employee?->id,
                        'branch_id' => $part['branch']?->id,
                        'category' => ExpenseCategoryMapper::fromFields($req['concepto'], $req['observaciones']),
                        'concept' => $req['concepto'] ?? 'Sin concepto',
                        'amount' => $part['amount'],
                        'paid_amount' => $part['amount'],
                        'expense_date' => $primaryDate,
                        'observations' => $notes ?: null,
                        'raw_payload' => [
                            'estatus' => $rawStatus,
                            'folio' => $req['folio'],
                            'sucursal_raw' => $req['sucursal'],
                            'fecha_pago' => $fechaPago,
                            'fecha_captura' => $fechaCaptura,
                        ] + array_filter([
                            'razon_social' => $req['razon_social'],
                            'proveedor' => $req['proveedor'],
                            'formato' => $isRowTypeFormat ? 'filas_por_tipo' : 'clasico',
                            'monto_fuente' => $req['monto_fuente'],
                            'importe' => $req['importe'],
                            'comprobado' => $req['comprobado'],
                            'items' => $req['items'] ?: null,
                            'ajustes' => $req['ajustes'] ?: null,
                            'sucursal_desde' => $branchFrom !== 'sucursal' ? $branchFrom : null,
                            'guias_destino' => count($parts) > 1 ? ['total_folio' => $total, 'partes' => count($parts), 'articulos' => $part['items']] : null,
                        ], fn ($v) => $v !== null) + $req['breakdown'],
                    ]);
                }

                $rowsInserted++;
            } catch (\Throwable) {
                $rowsErrors++;
            }

            if ($progress && $rowsRead % 100 === 0) {
                $progress([
                    'rows_read' => $rowsRead,
                    'rows_inserted' => $rowsInserted,
                    'rows_skipped' => $rowsSkipped,
                    'rows_skipped_by_status' => $rowsSkippedByStatus,
                    'rows_skipped_by_date' => $rowsSkippedByDate,
                    'rows_with_errors' => $rowsErrors,
                    'log' => "Gastos ERP: {$rowsRead} requisiciones leídas…",
                ]);
            }
        }

        // Nunca más una carga «Procesada» con 0 gastos por no encontrar la columna del monto
        // (P10–P12 2026: el formato nuevo dejaba el respaldo de posición fija sobre
        // «Autorización», una fecha, y TODAS las requisiciones se descartaban en silencio).
        if ($rowsInserted === 0 && $rowsWithoutAmount > 0 && $rowsWithoutAmount === $rowsRead - $rowsSkippedByStatus) {
            throw new \RuntimeException(sprintf(
                'No se pudo leer el monto de ninguna de las %d requisiciones del ERP: el archivo no trae una columna de total reconocida (Total final requisición, o Tipo de fila + Pagado/Importe). Revisa el formato del archivo.',
                $rowsWithoutAmount,
            ));
        }

        return [
            'rows_read' => $rowsRead,
            'rows_inserted' => $rowsInserted,
            'rows_skipped' => $rowsSkipped,
            'rows_skipped_by_status' => $rowsSkippedByStatus,
            'rows_skipped_by_date' => $rowsSkippedByDate,
            'rows_with_errors' => $rowsErrors,
            'status_counts' => $statusCounts,
            'uses_fecha_pago' => $hasFechaPago,
            'log' => sprintf(
                'Gastos ERP importados. Leídas: %d, contabilizadas: %d, ignoradas por estatus: %d, ignoradas por fecha pago: %d, omitidas: %d, errores: %d.',
                $rowsRead, $rowsInserted, $rowsSkippedByStatus, $rowsSkippedByDate, $rowsSkipped, $rowsErrors
            ),
        ];
    }

    /**
     * Desglose del total de la requisición (aditivo, sólo informativo: no cambia amount ni
     * paid_amount). Lo usa el Estado de Resultados para saber si una devolución ya viene
     * descontada en el ERP. Sólo se agrega si el archivo trae esas columnas.
     *
     * @param  array  $row  fila del Excel
     * @param  array<string,int>  $colMap  mapa de columnas
     * @return array{total_items?: ?float, ajuste_neto?: float}
     */
    private function breakdown(array $row, array $colMap): array
    {
        if (! isset($colMap['total_items'], $colMap['ajuste_neto'])) {
            return [];
        }

        return [
            'total_items' => $this->toDecimal($row[$colMap['total_items']] ?? null),
            'ajuste_neto' => $this->toDecimal($row[$colMap['ajuste_neto']] ?? null) ?? 0.0,
        ];
    }

    /**
     * Convierte las filas de la hoja en requisiciones, para los dos formatos del ERP:
     *
     * - Clásico: una fila por requisición (con folio) y su «Total final requisición»; las
     *   filas sin folio son continuación y se omiten (el total ya está en la principal).
     * - Filas por tipo (desde sep-2026, columna «Tipo de fila»): cada requisición trae una fila
     *   «Item» por artículo, una «Ajuste aplicado» por ajuste y una «Total efectuado». SÓLO la
     *   fila «Total efectuado» se convierte en gasto (sumar también los artículos lo
     *   duplicaría); su monto ya incluye los ajustes. Monto = «Pagado» (lo que salió de la
     *   empresa) y, si viene vacío, «Importe». Artículos y ajustes se guardan como detalle, y
     *   el desglose total_items/ajuste_neto que usa el Estado de Resultados se arma con ellos.
     *   Si una requisición no trae fila «Total efectuado», su monto es la suma de artículos y
     *   ajustes (monto_fuente = suma_filas).
     *
     * @param  array<int, array>  $rows  Filas después del encabezado.
     * @param  array<string,int>  $colMap  Mapa de columnas.
     * @return array{0: list<array<string,mixed>>, 1: int} Requisiciones y filas omitidas.
     */
    private function requisitionsFromRows(array $rows, array $colMap): array
    {
        $cell = fn (array $row, string $field) => isset($colMap[$field]) ? ($row[$colMap[$field]] ?? null) : null;
        $base = fn (array $row, string $folio) => [
            'folio' => $folio,
            'estatus' => $this->str($cell($row, 'estatus')),
            'sucursal' => $this->str($cell($row, 'sucursal')),
            'solicitante' => $this->str($cell($row, 'solicitante')),
            'concepto' => $this->str($cell($row, 'concepto')),
            'observaciones' => $this->str($cell($row, 'observaciones')),
            'fecha_pago_raw' => $cell($row, 'fecha_pago'),
            'fecha_captura_raw' => $cell($row, 'fecha_captura'),
            'razon_social' => $this->str($cell($row, 'razon_social')),
            'proveedor' => $this->str($cell($row, 'proveedor')),
            'importe' => null,
            'comprobado' => null,
            'items' => [],
            'ajustes' => [],
            'breakdown' => [],
        ];

        $skipped = 0;

        if (! isset($colMap['tipo_fila'])) {
            $out = [];
            foreach ($rows as $row) {
                $folio = $this->isEmptyRow($row) ? null : $this->str($cell($row, 'folio'));
                if (! $folio) {
                    $skipped++;

                    continue;
                }
                $out[] = array_merge($base($row, $folio), [
                    'total' => $this->toDecimal($cell($row, 'total_final')),
                    'monto_fuente' => 'total_final',
                    'breakdown' => $this->breakdown($row, $colMap),
                ]);
            }

            return [$out, $skipped];
        }

        // Formato por tipo de fila: se agrupa por folio respetando el orden del archivo.
        $byFolio = [];
        foreach ($rows as $row) {
            $folio = $this->isEmptyRow($row) ? null : $this->str($cell($row, 'folio'));
            if (! $folio) {
                $skipped++;

                continue;
            }
            $tipo = $this->normalize((string) $cell($row, 'tipo_fila'));
            $req = $byFolio[$folio] ?? ($base($row, $folio) + ['total' => null, 'monto_fuente' => null, 'has_total_row' => false]);
            $importe = $this->toDecimal($cell($row, 'importe'));
            $desc = $this->str($cell($row, 'item'));

            if (str_starts_with($tipo, 'total')) {
                // La fila total trae observaciones y los montos finales: manda sobre las demás.
                $req = array_merge($req, array_filter($base($row, $folio), fn ($v) => $v !== null && $v !== []), [
                    'items' => $req['items'],
                    'ajustes' => $req['ajustes'],
                ]);
                $pagado = $this->toDecimal($cell($row, 'pagado'));
                $req['total'] = $pagado ?? $importe;
                $req['monto_fuente'] = $pagado !== null ? 'pagado' : 'importe';
                $req['importe'] = $importe;
                $req['comprobado'] = $this->toDecimal($cell($row, 'comprobado'));
                $req['has_total_row'] = true;
            } elseif (str_starts_with($tipo, 'ajuste')) {
                $req['ajustes'][] = ['detalle' => $desc, 'importe' => $importe];
            } else {
                $req['items'][] = ['descripcion' => $desc, 'importe' => $importe];
            }
            $byFolio[$folio] = $req;
        }

        $out = [];
        foreach ($byFolio as $req) {
            $itemsTotal = round(array_sum(array_map(fn ($i) => (float) ($i['importe'] ?? 0), $req['items'])), 2);
            $ajusteNeto = round(array_sum(array_map(fn ($a) => (float) ($a['importe'] ?? 0), $req['ajustes'])), 2);
            if (! $req['has_total_row'] && ($req['items'] !== [] || $req['ajustes'] !== [])) {
                $req['total'] = round($itemsTotal + $ajusteNeto, 2);
                $req['monto_fuente'] = 'suma_filas';
            }
            $req['breakdown'] = $req['items'] === [] ? [] : ['total_items' => $itemsTotal, 'ajuste_neto' => $ajusteNeto];
            unset($req['has_total_row']);
            $out[] = $req;
        }

        return [$out, $skipped];
    }

    /**
     * Busca, en las primeras 20 filas, la que contiene una celda "Folio".
     *
     * @param  array  $rows  Todas las filas de la hoja.
     * @return int|null Índice del renglón de encabezados o null si no se encontró.
     */
    private function detectHeaderRowIndex(array $rows): ?int
    {
        foreach (array_slice($rows, 0, 20, true) as $index => $row) {
            foreach ($row as $cell) {
                if (strtolower(trim((string) $cell)) === 'folio') {
                    return (int) $index;
                }
            }
        }

        return null;
    }

    /**
     * Mapea campos lógicos (folio, estatus, sucursal, solicitante, concepto,
     * observaciones, fechas, total final) a índices de columna por coincidencia exacta
     * de alias. Si faltan columnas clave usa posiciones fijas del formato conocido
     * del ERP (p. ej. total final = columna Z).
     *
     * @param  array  $headerRow  Celdas del renglón de encabezados.
     * @return array<string,int> Campo => índice de columna.
     */
    private function buildColumnMap(array $headerRow): array
    {
        $aliases = [
            'folio' => ['folio'],
            'estatus' => ['estatus', 'estado', 'status'],
            'sucursal' => ['sucursal', 'oficina', 'unidad'],
            'codigo_sucursal' => ['código sucursal', 'codigo sucursal', 'código sucursal'],
            'solicitante' => ['solicitante', 'empleado', 'responsable'],
            'concepto' => ['concepto'],
            'observaciones' => ['observaciones', 'observación', 'observacion'],
            'fecha_pago' => ['fecha pago', 'fecha de pago', 'fecha_pago', 'f. pago', 'fecha de pago real'],
            'fecha_captura' => ['fecha captura', 'fecha de captura', 'fecha_captura', 'fecha registro', 'fecha de registro'],
            'total_final' => ['total final requisición', 'total final requisicion', 'total final req.', 'total final', 'monto pagado empresa', 'monto pagado por empresa'],
            // Formato por tipo de fila (desde sep-2026): Item / Ajuste aplicado / Total efectuado.
            'tipo_fila' => ['tipo de fila'],
            'importe' => ['importe'],
            'pagado' => ['pagado'],
            'comprobado' => ['comprobado (aprobado)', 'comprobado'],
            'item' => ['item / descripción', 'item / descripcion', 'item/descripción', 'item/descripcion'],
            // Razón social que paga (PRODUCTOS Y SERVICIOS MR LANA, KINICH COOP…): sólo informativa.
            'razon_social' => ['corporativo', 'razón social', 'razon social', 'empresa'],
            'proveedor' => ['proveedor'],
            // Aditivo (01-dic-2026, Estado de Resultados): desglose para saber si el ERP ya descontó
            // una devolución (Total final = Total items + Ajuste neto). Sin posición fija de respaldo.
            'total_items' => ['total items req.', 'total items req', 'total items requisición', 'total items requisicion'],
            'ajuste_neto' => ['ajuste neto'],
        ];

        $map = [];
        foreach ($aliases as $field => $possibleNames) {
            foreach ($headerRow as $idx => $cell) {
                $norm = mb_strtolower(trim((string) $cell));
                if (in_array($norm, $possibleNames, true)) {
                    $map[$field] = $idx;
                    break;
                }
            }
        }

        // Respaldo: posición fija conocida si no se detectó el encabezado
        if (! isset($map['folio'])) {
            $map['folio'] = 0;
        }
        if (! isset($map['sucursal'])) {
            $map['sucursal'] = 4;
        }
        if (! isset($map['solicitante'])) {
            $map['solicitante'] = 6;
        }
        if (! isset($map['concepto'])) {
            $map['concepto'] = 9;
        }
        if (! isset($map['observaciones'])) {
            $map['observaciones'] = 10;
        }
        if (! isset($map['fecha_captura'])) {
            $map['fecha_captura'] = 11;
        }
        if (! isset($map['total_final'])) {
            $map['total_final'] = 25;
        } // Column Z (0-indexed)

        return $map;
    }

    /**
     * Resuelve la sucursal del gasto: CORPORATIVO/CORP se busca o crea como sucursal
     * real; luego busca por nombre o nombre normalizado; si no existe, intenta
     * convertir una ruta a su sucursal oficial y la busca o crea.
     *
     * @param  string|null  $name  Texto de la columna Sucursal.
     * @return Branch|null Sucursal encontrada/creada o null.
     */
    /**
     * Reparte una requisición de envíos/guías entre las sucursales destino que nombran sus
     * artículos. Sin artículos o sin destino reconocible, todo queda en la sucursal original.
     *
     * @return list<array{branch: ?Branch, amount: float, items: list<string>}>
     */
    private function splitShipmentByDestination(array $req, float $total, ?Branch $origin): array
    {
        $whole = [['branch' => $origin, 'amount' => $total, 'items' => []]];
        $concept = $this->normalize((string) ($req['concepto'] ?? ''));
        if ($req['items'] === [] || ! preg_match('/envio|paquet|dhl|guia|mensajer/', $concept)) {
            return $whole;
        }

        $names = $this->officialBranchNames();
        $byBranch = [];
        foreach ($req['items'] as $item) {
            $desc = ' '.preg_replace('/[^a-z0-9]+/', ' ', $this->normalize((string) ($item['descripcion'] ?? ''))).' ';
            $amount = (float) ($item['importe'] ?? 0);
            foreach ($names as $id => $norm) {
                if (str_contains($desc, ' '.$norm.' ')) {
                    $byBranch[$id]['amount'] = ($byBranch[$id]['amount'] ?? 0.0) + $amount;
                    $byBranch[$id]['items'][] = (string) $item['descripcion'];

                    continue 2;
                }
            }
        }
        $resolved = array_sum(array_column($byBranch, 'amount'));
        if ($byBranch === [] || $resolved <= 0) {
            return $whole;
        }

        // Si los artículos reconocidos pasan del total (ajustes/descuentos), se escalan.
        $factor = $resolved > $total ? $total / $resolved : 1.0;
        $parts = [];
        $assigned = 0.0;
        foreach ($byBranch as $id => $b) {
            $amt = round($b['amount'] * $factor, 2);
            $assigned += $amt;
            $parts[] = ['branch' => Branch::query()->find($id), 'amount' => $amt, 'items' => $b['items']];
        }
        $rest = round($total - $assigned, 2);
        if (abs($rest) >= 0.01) {
            $parts[] = ['branch' => $origin, 'amount' => $rest, 'items' => []];
        }

        return $parts;
    }

    /** @var array<int, string>|null id → nombre normalizado de las sucursales oficiales */
    private ?array $officialNames = null;

    /** @return array<int, string> */
    private function officialBranchNames(): array
    {
        if ($this->officialNames === null) {
            $this->officialNames = [];
            foreach (app(BranchRadiographyCalculator::class)->buildBranchMap()['operative'] as $id => $name) {
                $this->officialNames[(int) $id] = trim(preg_replace('/[^a-z0-9]+/', ' ', $this->normalize((string) $name)));
            }
            // Nombres largos primero («SAN LUIS POTOSI» antes que «SAN LUIS»).
            uasort($this->officialNames, fn ($a, $b) => strlen($b) <=> strlen($a));
        }

        return $this->officialNames;
    }

    private function resolveBranch(?string $name): ?Branch
    {
        if (! $name) {
            return null;
        }

        $norm = mb_strtolower(trim($name));

        // CORPORATIVO: se busca/crea como sucursal real (no null)
        if (in_array($norm, ['corporativo', 'corp', 'corporate'], true)) {
            return $this->branchResolver->findOrCreateBranchByName('CORPORATIVO');
        }

        $branch = Branch::query()
            ->whereRaw('LOWER(name) = ?', [$norm])
            ->orWhereRaw('LOWER(normalized_name) = ?', [$this->normalize($name)])
            ->first();

        // Convierte ruta → sucursal oficial antes de crear un registro nuevo.
        $officialName = $this->branchResolver->resolveRealBranchFromRoute($name);

        return $branch ?? ($officialName ? $this->branchResolver->findOrCreateBranchByName($officialName) : null);
    }

    /**
     * Busca el empleado solicitante por nombre normalizado (coincidencia exacta).
     *
     * @param  string|null  $name  Nombre del solicitante.
     * @return Employee|null Empleado o null si no se encontró.
     */
    private function resolveEmployee(?string $name): ?Employee
    {
        if (! $name) {
            return null;
        }

        return Employee::query()
            ->where('normalized_name', $this->normalize($name))
            ->first();
    }

    /**
     * Minúsculas, sin acentos/ñ y espacios simples (para comparar nombres).
     *
     * @param  string  $value  Texto original.
     * @return string Texto normalizado.
     */
    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }

    /**
     * Convierte un monto (número o texto con $, comas o espacios) a float con 2 decimales.
     *
     * @param  mixed  $value  Valor de celda.
     * @return float|null Monto o null si no es numérico.
     */
    private function toDecimal(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        $clean = str_replace(['$', ',', ' '], '', (string) $value);

        return is_numeric($clean) ? round((float) $clean, 2) : null;
    }

    /**
     * Convierte una fecha de Excel (número de serie) o texto a 'Y-m-d'.
     *
     * @param  mixed  $value  Valor de celda.
     * @return string|null Fecha ISO o null si no se puede interpretar.
     */
    private function toDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            try {
                return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        try {
            return Carbon::parse((string) $value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  mixed  $value  Valor de celda.
     * @return string|null Texto recortado o null si queda vacío.
     */
    private function str(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim((string) $value);

        return $v === '' ? null : $v;
    }

    /**
     * @param  array  $row  Fila leída.
     * @return bool true si todas las celdas están vacías.
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
