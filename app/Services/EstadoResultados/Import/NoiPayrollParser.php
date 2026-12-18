<?php

namespace App\Services\EstadoResultados\Import;

use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\PersonName;
use App\Support\MoneyText;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Lector PURO (sin escribir en la BD) de un archivo NOI para el Estado de Resultados.
 *
 * Supuesto de formato: el NOI de corporativo usa el MISMO layout que el NOI de sucursales que
 * ya importa Carga de archivos (App\Services\Imports\NoiNominaImportService). Este lector
 * REPLICA sus reglas de lectura —no las modifica ni las llama— para que el importador de
 * Radiografía conserve exactamente su comportamiento:
 *   - fila de encabezados = la de mayor puntaje entre las primeras 20 (nombre_del_trabajador,
 *     concepto, acumulado, importe, monto, total);
 *   - alias de columnas: nombre (NOMBRE_TRAB…), concepto (CONCEPTO, DESCRIP_CPTO…), importe
 *     (IMPORTE, MONTO, "Monto del periodo", NETO, TOTAL, ACUMULADO…), tipo (TIPO_CONCEPTO…);
 *   - nombre por encabezado o, si no hay, por posición (columnas B y A); "Clave del trabajador : N"
 *     abre el bloque del colaborador y su nombre/clave se arrastran a los renglones siguientes;
 *   - se ignoran renglones sin nombre, sin concepto, sin importe o en $0, y los conceptos
 *     acumulado/total/subtotal;
 *   - tipo de concepto: columna explícita o inferido (P### percepción, D### deducción, palabras clave);
 *     deducciones D### negativas se guardan en positivo.
 *
 * Diferencia deliberada (para no contar dos veces): además se ignoran los renglones de
 * TOTALES del colaborador ("Total percepciones", "Total deducciones", "Neto a pagar"…), que
 * repetirían importes ya leídos concepto por concepto.
 *
 * Costo de nómina reconocido = Σ PERCEPCIONES (mismo criterio que Radiografía con el NOI de
 * sucursales: concept_type = percepcion). Deducciones y renglones sin tipo se conservan para
 * auditoría pero no se suman.
 */
class NoiPayrollParser
{
    /** Límite defensivo de filas leídas. */
    private const MAX_ROWS = 50000;

    /** Límite defensivo de columnas leídas. */
    private const MAX_COLS = 80;

    /** @param  SpreadsheetSafetyInspector  $inspector  revisión del contenedor antes de abrirlo */
    public function __construct(private readonly SpreadsheetSafetyInspector $inspector = new SpreadsheetSafetyInspector) {}

    /**
     * Lee la primera hoja del NOI y devuelve los renglones válidos por colaborador con sus
     * totales de percepciones y deducciones. Sólo lectura (no toca BD). Lo usa
     * CorporatePayrollUploadService.
     *
     * @param  string  $absolutePath  ruta del archivo
     * @param  string|null  $extension  extensión original
     * @return array{rows_read:int, lines:list<array{source_row:int, employee_code:?string, employee_name:string, name_key:?string, concept:string, concept_type:?string, amount:string}>,
     *               employees:int, total_percepciones:string, total_deducciones:string, warnings:list<array{code:string,severity:string,message:string}>}
     *
     * @throws EstadoResultadosImportException
     */
    public function parse(string $absolutePath, ?string $extension = null, ?int $month = null): array
    {
        $safety = $this->inspector->inspect($absolutePath, $extension ?: (pathinfo($absolutePath, PATHINFO_EXTENSION) ?: 'xlsx'));

        try {
            $reader = IOFactory::createReaderForFile($absolutePath);
            $reader->setReadDataOnly(true);
            $reader->setReadFilter(new class(self::MAX_ROWS + 1, self::MAX_COLS) implements IReadFilter
            {
                /**
                 * @param  int  $rows  filas máximas a cargar
                 * @param  int  $cols  columnas máximas a cargar
                 */
                public function __construct(private int $rows, private int $cols) {}

                /** Sólo carga celdas dentro de los límites de filas/columnas. */
                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return (int) $row <= $this->rows && Coordinate::columnIndexFromString((string) $columnAddress) <= $this->cols;
                }
            });
            // Concentrado anual (18-dic-2026): una pestaña por quincena («1 abril 2026», «Mayo 2»…).
            // Con $month se leen SÓLO las pestañas de ese mes y se suman sus renglones; si el
            // libro no trae pestañas con nombre de mes, se lee la primera (NOI de un periodo).
            $sheetNames = $month !== null && method_exists($reader, 'listWorksheetNames') ? $reader->listWorksheetNames($absolutePath) : [];
            $monthSheets = $month !== null ? self::sheetsForMonth($sheetNames, $month) : [];
            if ($monthSheets !== [] && method_exists($reader, 'setLoadSheetsOnly')) {
                $reader->setLoadSheetsOnly($monthSheets);
            }
            $book = $reader->load($absolutePath);
            $rows = [];
            foreach ($monthSheets !== [] ? $book->getAllSheets() : [$book->getSheet(0)] as $sheet) {
                array_push($rows, ...$sheet->toArray(null, true, false, false));
            }
            if ($month !== null && $monthSheets === [] && self::sheetsHaveMonths($sheetNames)) {
                $book->disconnectWorksheets();
                throw new EstadoResultadosImportException('El concentrado no trae pestañas del mes de este periodo.', ['Pestañas del archivo: '.implode(', ', $sheetNames)]);
            }
            $book->disconnectWorksheets();
            unset($book);
        } catch (\Throwable $e) {
            throw new EstadoResultadosImportException('No se pudo leer el archivo como Excel válido (.xlsx/.xls/.xlsm).', [$e->getMessage()]);
        }

        if ($rows === [] || count($rows) > self::MAX_ROWS) {
            throw new EstadoResultadosImportException($rows === [] ? 'El archivo NOI está vacío.' : 'El archivo tiene demasiadas filas para ser un NOI mensual.');
        }

        $headerIndex = $this->detectHeaderRowIndex($rows);
        $map = $this->buildHeaderMap((array) ($rows[$headerIndex] ?? []));
        $missing = array_values(array_diff(['concept', 'amount'], array_keys($map)));
        if ($missing !== []) {
            throw new EstadoResultadosImportException(
                'El archivo no tiene la estructura del NOI: faltan las columnas de '.implode(' e ', array_map(fn ($m) => $m === 'concept' ? 'CONCEPTO' : 'IMPORTE', $missing)).'.',
                ['Sube el reporte de nómina del NOI de corporativo con el mismo formato que el NOI de sucursales (columnas de colaborador, CONCEPTO e IMPORTE/MONTO).'],
            );
        }

        $lines = [];
        $rowsRead = 0;
        $currentName = null;
        $currentCode = null;
        $totalsSkipped = 0;
        $untyped = 0;
        $untypedAmount = Money::zero();
        $perc = Money::zero();
        $ded = Money::zero();
        $employees = [];

        foreach (array_slice($rows, $headerIndex + 1, null, true) as $idx => $row) {
            if (! is_array($row) || $this->isEmptyRow($row)) {
                continue;
            }
            $rowsRead++;
            $m = $this->mapRow($row, $map);
            if ($m['employee_code']) {
                $currentCode = $m['employee_code'];
            }
            if ($this->isValidEmployeeName($m['employee_name'])) {
                $currentName = $m['employee_name'];
            } elseif ($currentName && ($m['concept'] || $m['amount'] !== null)) {
                $m['employee_name'] = $currentName;
            }
            if (! $m['employee_code'] && $currentCode && ($m['concept'] || $m['amount'] !== null)) {
                $m['employee_code'] = $currentCode;
            }
            if (! $this->shouldInsertRow($m)) {
                continue;
            }
            if ($this->isTotalsRow((string) $m['concept'])) {
                $totalsSkipped++;

                continue;
            }

            $type = $m['concept_type'] ? $this->normalizeType($m['concept_type']) : $this->inferConceptType($m['concept']);
            $amount = Money::of($m['amount']);
            if ($type === 'percepcion') {
                $perc = $perc->plus($amount);
            } elseif ($type === 'deduccion') {
                $ded = $ded->plus($amount);
            } else {
                $untyped++;
                $untypedAmount = $untypedAmount->plus($amount);
            }
            $key = PersonName::key($m['employee_name']);
            $employees[$key ?? mb_strtoupper((string) $m['employee_name'])] = true;
            $lines[] = [
                'source_row' => (int) $idx + 1,
                'employee_code' => $m['employee_code'] ? mb_substr($m['employee_code'], 0, 30) : null,
                'employee_name' => mb_substr((string) $m['employee_name'], 0, 255),
                'name_key' => $key !== null ? mb_substr($key, 0, 191) : null,
                'concept' => mb_substr((string) $m['concept'], 0, 255),
                'concept_type' => $type,
                'amount' => Money::str2($amount),
            ];
        }

        if ($lines === []) {
            throw new EstadoResultadosImportException(
                'El archivo no trae renglones de nómina con importe (colaborador, concepto e importe).',
                ['Verifica que sea el reporte de nómina del NOI de corporativo del periodo, no un resumen vacío.'],
            );
        }
        if ($perc->isZero()) {
            throw new EstadoResultadosImportException(
                'El archivo no trae percepciones (conceptos P###, sueldo, bonos…): no hay costo de nómina que reconocer.',
                ['El Estado de Resultados reconoce la suma de percepciones. Verifica que el reporte incluya las percepciones del periodo.'],
            );
        }

        $warnings = $safety['warnings'];
        if ($totalsSkipped > 0) {
            $warnings[] = ['code' => 'totales_ignorados', 'severity' => SpreadsheetSafetyInspector::SEVERITY_INFO,
                'message' => "Se ignoraron {$totalsSkipped} renglón(es) de totales por colaborador (Total percepciones, Neto…) para no contar dos veces."];
        }
        if ($untyped > 0) {
            $warnings[] = ['code' => 'conceptos_sin_tipo', 'severity' => SpreadsheetSafetyInspector::SEVERITY_INFO,
                'message' => "{$untyped} renglón(es) por $".number_format((float) Money::str2($untypedAmount), 2).' no son percepción ni deducción (por ejemplo obligaciones patronales): se conservan pero no se suman.'];
        }

        return [
            'rows_read' => $rowsRead,
            'lines' => $lines,
            'employees' => count($employees),
            'total_percepciones' => Money::str2($perc),
            'total_deducciones' => Money::str2($ded),
            'warnings' => $warnings,
        ];
    }

    /** Meses en español (y variantes con errores de dedo que trae el concentrado). */
    private const MONTHS = [
        1 => ['enero'], 2 => ['febrero'], 3 => ['marzo'], 4 => ['abril'], 5 => ['mayo'], 6 => ['junio'],
        7 => ['julio'], 8 => ['agosto'], 9 => ['septiembre', 'setiembre', 'sept'], 10 => ['octubre'],
        11 => ['noviembre'], 12 => ['diciembre', 'dicembre'],
    ];

    /** Mes (1-12) que nombra una pestaña, o null. */
    public static function monthOfSheet(string $name): ?int
    {
        $n = mb_strtolower(trim($name));
        foreach (self::MONTHS as $m => $words) {
            foreach ($words as $w) {
                if (preg_match('/\b'.$w.'\b/u', $n)) {
                    return $m;
                }
            }
        }

        return null;
    }

    /** @return list<string> pestañas del mes */
    public static function sheetsForMonth(array $sheetNames, int $month): array
    {
        return array_values(array_filter($sheetNames, fn ($n) => self::monthOfSheet((string) $n) === $month));
    }

    /** ¿El libro es un concentrado (pestañas con nombre de mes)? */
    public static function sheetsHaveMonths(array $sheetNames): bool
    {
        return count(array_filter($sheetNames, fn ($n) => self::monthOfSheet((string) $n) !== null)) >= 2;
    }

    // ── Reglas replicadas de NoiNominaImportService (sin modificar el original) ──

    /**
     * Índice de la fila de encabezados: la de mayor puntaje (encabezados conocidos) entre las
     * primeras 20.
     *
     * @param  array  $rows  filas de la hoja
     */
    private function detectHeaderRowIndex(array $rows): int
    {
        $bestIndex = 0;
        $bestScore = -1;
        foreach (array_slice($rows, 0, 20, true) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $score = 0;
            foreach ($row as $value) {
                if (in_array($this->normalizeHeader((string) $value), ['nombre_del_trabajador', 'concepto', 'acumulado', 'importe', 'monto', 'total'], true)) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestIndex = (int) $index;
            }
        }

        return $bestIndex;
    }

    /**
     * Mapa campo ⇒ índice de columna según los alias del NOI (primera coincidencia).
     *
     * @param  array  $headerRow  fila de encabezados
     * @return array<string,int>
     */
    private function buildHeaderMap(array $headerRow): array
    {
        $aliases = [
            'employee_name' => ['nombre_trab', 'nombre_trabajador', 'nombre_del_trabajador'],
            'concept' => ['concept', 'concepto', 'descripcion_concepto', 'descrip_cpto', 'descripcion_cpto', 'movimiento', 'descripcion'],
            'concept_type' => ['concept_type', 'tipo_concepto', 'tipo', 'naturaleza', 'tipo_movimiento'],
            'amount' => ['amount', 'importe', 'monto', 'monto_del_periodo', 'neto', 'total', 'importe_neto', 'pago_neto', 'valor', 'acumulado'],
        ];
        $normalized = [];
        foreach ($headerRow as $index => $header) {
            $normalized[(int) $index] = $this->normalizeHeader((string) $header);
        }
        $map = [];
        foreach ($aliases as $field => $options) {
            foreach ($normalized as $index => $h) {
                if (in_array($h, $options, true)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * Extrae de una fila: clave del trabajador, nombre (por encabezado o columnas B/A), concepto,
     * tipo e importe (deducciones D### negativas se pasan a positivo).
     *
     * @param  array  $row  fila
     * @param  array<string,int>  $map  mapa de encabezados
     * @return array{employee_code:?string, employee_name:?string, concept:?string, concept_type:?string, amount:?float}
     */
    private function mapRow(array $row, array $map): array
    {
        $col0 = $this->clean($row[0] ?? null);
        $col1 = $this->clean($row[1] ?? null);
        $byHeader = isset($map['employee_name']) ? $this->clean($row[$map['employee_name']] ?? null) : null;
        $name = match (true) {
            $this->isValidEmployeeName($byHeader) => $byHeader,
            $this->isValidEmployeeName($col1) => $col1,
            $this->isValidEmployeeName($col0) => $col0,
            default => null,
        };
        $concept = isset($map['concept']) ? $this->clean($row[$map['concept']] ?? null) : null;
        $amount = isset($map['amount']) ? $this->toDecimal($row[$map['amount']] ?? null) : null;
        if ($amount !== null && $concept && preg_match('/^D\d{3}\b/i', trim($concept)) && $amount < 0) {
            $amount = abs($amount);
        }

        return [
            'employee_code' => $this->extractEmployeeCode($col1) ?? $this->extractEmployeeCode($col0),
            'employee_name' => $name,
            'concept' => $concept,
            'concept_type' => isset($map['concept_type']) ? $this->clean($row[$map['concept_type']] ?? null) : null,
            'amount' => $amount,
        ];
    }

    /**
     * ¿El renglón cuenta? Requiere nombre válido, concepto e importe distinto de 0, y que el
     * concepto no sea acumulado/total/subtotal.
     *
     * @param  array  $m  resultado de mapRow()
     */
    private function shouldInsertRow(array $m): bool
    {
        if (! $this->isValidEmployeeName($m['employee_name']) || ! $m['concept'] || $m['amount'] === null || (float) $m['amount'] == 0.0) {
            return false;
        }

        return ! in_array($this->normalizeText((string) $m['concept']), ['acumulado', 'total', 'totales', 'subtotal', 'sub total'], true);
    }

    /**
     * ¿Es un renglón de totales del colaborador («Total …», «Subtotal», «Neto a pagar»…)? Se
     * ignora para no contar dos veces lo ya leído por concepto.
     *
     * @param  string  $concept  concepto
     */
    private function isTotalsRow(string $concept): bool
    {
        $c = $this->normalizeText($concept);

        return (bool) preg_match('/^(total|totales|sub ?total)\b/', $c) || in_array($c, ['neto', 'neto a pagar', 'neto pagado', 'neto del periodo'], true);
    }

    /**
     * Tipo explícito de la columna TIPO (percepción/deducción, P/D) o inferido del texto.
     *
     * @param  string  $type  valor de la columna tipo
     * @return string|null 'percepcion' | 'deduccion' | null
     */
    private function normalizeType(string $type): ?string
    {
        $t = $this->normalizeText($type);

        return match (true) {
            str_starts_with($t, 'percep'), $t === 'p' => 'percepcion',
            str_starts_with($t, 'deduc'), $t === 'd' => 'deduccion',
            default => $this->inferConceptType($type),
        };
    }

    /**
     * Infiere el tipo por el código (P### / D###) o por palabras clave (sueldo, bono, prima… ⇒
     * percepción; descuento, préstamo, IMSS, ISR… ⇒ deducción).
     *
     * @param  string|null  $concept  concepto
     * @return string|null 'percepcion' | 'deduccion' | null
     */
    private function inferConceptType(?string $concept): ?string
    {
        if (! $concept) {
            return null;
        }
        $n = strtoupper(trim($concept));
        if (preg_match('/^P\d{3}\b/', $n)) {
            return 'percepcion';
        }
        if (preg_match('/^D\d{3}\b/', $n)) {
            return 'deduccion';
        }
        $l = strtolower($n);
        foreach (['sueldo', 'salario', 'vacacion', 'bono', 'prima', 'compensacion', 'percepcion'] as $w) {
            if (str_contains($l, $w)) {
                return 'percepcion';
            }
        }
        foreach (['descuento', 'prestamo', 'deduccion', 'imss', 'isr', 'impuesto'] as $w) {
            if (str_contains($l, $w)) {
                return 'deduccion';
            }
        }

        return null;
    }

    /**
     * Clave numérica de «Clave del trabajador : N».
     *
     * @param  string|null  $value  celda
     */
    private function extractEmployeeCode(?string $value): ?string
    {
        return $value && preg_match('/clave\s+del\s+trabajador\s*:\s*(\d+)/i', $value, $mm) ? $mm[1] : null;
    }

    /**
     * ¿El texto parece un nombre de colaborador? (no vacío, no guion, no «Clave del trabajador»
     * ni títulos de columna como «Nombre del trabajador»).
     *
     * @param  string|null  $value  texto
     */
    private function isValidEmployeeName(?string $value): bool
    {
        if (! $value) {
            return false;
        }
        $value = trim($value);
        if ($value === '' || $value === '-' || $value === '--' || stripos($value, 'clave del trabajador') !== false) {
            return false;
        }
        $n = $this->normalizeText($value);

        return $n !== '' && ! in_array($n, ['nombre', 'trabajador', 'empleado', 'nombre del trabajador', 'nombre trabajador', 'nombre empleado'], true);
    }

    /**
     * Encabezado a snake_case ASCII en minúsculas.
     *
     * @param  string  $value  encabezado
     */
    private function normalizeHeader(string $value): string
    {
        return Str::of($value)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->value();
    }

    /**
     * Texto ASCII en minúsculas, sin signos y con espacios simples.
     *
     * @param  string  $value  texto
     */
    private function normalizeText(string $value): string
    {
        return Str::of($value)->ascii()->lower()->replaceMatches('/[^a-z0-9\s]+/', ' ')->replaceMatches('/\s+/', ' ')->trim()->value();
    }

    /**
     * Celda a texto recortado; null si vacía.
     *
     * @param  mixed  $value  celda
     */
    private function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim((string) $value);

        return $v !== '' ? $v : null;
    }

    /**
     * Importe de una celda como float (regla replicada del importador NOI): quita «$» y
     * espacios; con coma y punto la coma es separador de miles; sólo coma ⇒ coma decimal.
     *
     * @param  mixed  $value  celda
     * @return float|null null si no es numérico
     */
    private function toDecimal(mixed $value): ?float
    {
        // Regla única de montos en texto (incluye «12,500» = 12500): ver App\Support\MoneyText.
        return MoneyText::toDecimal($value);
    }

    /**
     * ¿Todas las celdas de la fila están vacías?
     *
     * @param  array  $row  fila
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $v) {
            if ($v !== null && trim((string) $v) !== '') {
                return false;
            }
        }

        return true;
    }
}
