<?php

namespace App\Services\EstadoResultados\Taxes;

use App\Models\EstadoResultados\EstadoResultadosTaxRow;
use App\Services\EstadoResultados\FinancialExpenses\AmortizationScheduleParser;
use App\Services\EstadoResultados\Import\EstadoResultadosImportException;
use App\Services\EstadoResultados\Import\SpreadsheetSafetyInspector;
use App\Services\EstadoResultados\Support\Money;
use Brick\Math\BigDecimal;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Lector del archivo de impuestos pagados (hoja RESUMEN o la primera con encabezados reconocibles).
 *
 * Encabezados (con sinónimos): MES · IMPUESTO · FECHA DE PAGO · IMPUESTO PAGADO · ACTUALIZACIÓN ·
 * RECARGOS · TOTAL PAGADO. MES es opcional (sin él el periodo fiscal queda «desconocido»).
 *
 * Reglas de validación (el archivo se acepta COMPLETO o no se acepta):
 *  - fecha de pago válida, concepto presente, importes numéricos y no negativos;
 *  - principal + actualización + recargos = total pagado con la tolerancia explícita
 *    `estado_resultados.impuestos.tolerancia_cuadre` (el SAT redondea cada concepto a pesos);
 *  - renglones de TOTAL y renglones vacíos se ignoran (aviso informativo).
 *
 * Periodo fiscal: MES NO identifica por sí solo el mes causado. Si MES es una fecha igual a la de
 * pago (caso real: repite la fecha) ⇒ «desconocido»; si es un mes/fecha anterior o igual al pago y
 * distinto de la fecha de pago ⇒ «sugerido» (YYYY-MM). Nunca se inventa.
 */
class TaxFileParser
{
    /** Filas donde se busca el encabezado. */
    private const HEADER_SCAN_ROWS = 25;

    /** campo => sinónimos normalizados (TaxRuleCatalog::normalize). */
    public const COLUMNS = [
        'mes' => ['MES', 'PERIODO', 'PERIODO FISCAL', 'MES FISCAL'],
        'concepto' => ['IMPUESTO', 'CONCEPTO', 'TIPO DE IMPUESTO', 'CONTRIBUCION'],
        'fecha' => ['FECHA DE PAGO', 'FECHA PAGO', 'FECHA'],
        'principal' => ['IMPUESTO PAGADO', 'IMPORTE', 'PRINCIPAL', 'IMPUESTO A CARGO', 'CANTIDAD A CARGO'],
        'actualizacion' => ['ACTUALIZACION', 'ACTUALIZACIONES'],
        'recargos' => ['RECARGOS', 'RECARGO'],
        'total' => ['TOTAL PAGADO', 'TOTAL', 'IMPORTE PAGADO', 'TOTAL A PAGAR'],
    ];

    /** Encabezado que se muestra por campo. */
    public const HEADER_LABELS = [
        'mes' => 'MES', 'concepto' => 'IMPUESTO', 'fecha' => 'FECHA DE PAGO', 'principal' => 'IMPUESTO PAGADO',
        'actualizacion' => 'ACTUALIZACIÓN', 'recargos' => 'RECARGOS', 'total' => 'TOTAL PAGADO',
    ];

    /** Campos obligatorios (MES es opcional). */
    public const REQUIRED = ['concepto', 'fecha', 'principal', 'actualizacion', 'recargos', 'total'];

    private const MONTHS = [
        'ENERO' => 1, 'ENE' => 1, 'FEBRERO' => 2, 'FEB' => 2, 'MARZO' => 3, 'MAR' => 3, 'ABRIL' => 4, 'ABR' => 4,
        'MAYO' => 5, 'MAY' => 5, 'JUNIO' => 6, 'JUN' => 6, 'JULIO' => 7, 'JUL' => 7, 'AGOSTO' => 8, 'AGO' => 8,
        'SEPTIEMBRE' => 9, 'SETIEMBRE' => 9, 'SEP' => 9, 'SEPT' => 9, 'OCTUBRE' => 10, 'OCT' => 10,
        'NOVIEMBRE' => 11, 'NOV' => 11, 'DICIEMBRE' => 12, 'DIC' => 12,
    ];

    public function __construct(private readonly SpreadsheetSafetyInspector $inspector) {}

    /** Tolerancia (pesos) de principal + actualización + recargos contra el total. */
    public static function tolerance(): string
    {
        $t = Money::tryOf(config('estado_resultados.impuestos.tolerancia_cuadre', '1.00'));

        return Money::str2($t !== null && ! $t->isNegative() ? $t : '1.00');
    }

    /**
     * Lee y valida el archivo. No escribe nada.
     *
     * @return array{sheet:string, header_row:int, columns:array<string,string>, rows:list<array<string,mixed>>,
     *               errors:list<array{row:?int,column:?string,message:string,difference?:string}>, warnings:list<array{code:string,severity:string,message:string}>}
     *
     * @throws EstadoResultadosImportException archivo ilegible o sin encabezados reconocibles
     */
    public function parse(string $absolutePath, string $extension): array
    {
        $ext = mb_strtolower($extension);
        $maxRows = max(1, (int) config('estado_resultados.import.max_rows', 50000));
        $maxCols = max(1, (int) config('estado_resultados.import.max_columns', 100));
        $warnings = [];
        try {
            $safety = $this->inspector->inspect($absolutePath, $ext);
            $warnings = $safety['warnings'];
            $reader = IOFactory::createReaderForFile($absolutePath);
            $reader->setReadDataOnly(true);
            $reader->setReadFilter(new class($maxRows + 1, $maxCols) implements IReadFilter
            {
                public function __construct(private int $rows, private int $cols) {}

                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return (int) $row <= $this->rows && Coordinate::columnIndexFromString((string) $columnAddress) <= $this->cols;
                }
            });
            $book = $reader->load($absolutePath);
        } catch (EstadoResultadosImportException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new EstadoResultadosImportException('No se pudo leer el archivo como Excel válido.', [$e->getMessage()]);
        }

        $names = $book->getSheetNames();
        // La hoja RESUMEN primero; después las demás en su orden.
        usort($names, fn ($a, $b) => (TaxRuleCatalog::normalize($b) === 'RESUMEN') <=> (TaxRuleCatalog::normalize($a) === 'RESUMEN'));
        $best = null;
        $partial = null;
        foreach ($names as $name) {
            $sheet = $book->getSheetByName($name);
            if ($sheet === null) {
                continue;
            }
            if ($sheet->getHighestDataRow() > $maxRows) {
                throw new EstadoResultadosImportException('La hoja "'.$name.'" tiene más de '.number_format($maxRows).' filas: no parece un resumen de impuestos.');
            }
            $values = $sheet->toArray(null, true, false, false);
            foreach (array_slice($values, 0, self::HEADER_SCAN_ROWS, true) as $rowIdx => $row) {
                $map = self::mapHeader((array) $row);
                if (count($map) < 2) {
                    continue;
                }
                $missing = array_values(array_diff(self::REQUIRED, array_keys($map)));
                if ($missing === []) {
                    $best = ['sheet' => $name, 'header_row' => (int) $rowIdx + 1, 'header_idx' => (int) $rowIdx, 'map' => $map, 'values' => $values, 'header' => (array) $row];
                    break 2;
                }
                if ($partial === null || count($missing) < count($partial['missing'])) {
                    $partial = ['sheet' => $name, 'row' => (int) $rowIdx + 1, 'missing' => $missing];
                }
            }
        }
        $book->disconnectWorksheets();
        unset($book);

        if ($best === null) {
            $details = ['Encabezados esperados: '.implode(' · ', self::HEADER_LABELS).' (MES es opcional).'];
            if ($partial) {
                $details[] = 'En la hoja "'.$partial['sheet'].'", fila '.$partial['row'].', faltan: '.implode(', ', array_map(fn ($f) => self::HEADER_LABELS[$f], $partial['missing'])).'.';
            }

            throw new EstadoResultadosImportException('No se encontraron los encabezados del resumen de impuestos.', $details);
        }
        if (! isset($best['map']['mes'])) {
            $warnings[] = ['code' => 'sin_mes', 'severity' => SpreadsheetSafetyInspector::SEVERITY_INFO, 'message' => 'El archivo no trae la columna MES: el periodo fiscal de cada renglón queda «desconocido» hasta que lo fijes.'];
        }

        [$rows, $errors, $skipped] = $this->readRows($best['values'], $best['header_idx'], $best['map']);
        if ($skipped > 0) {
            $warnings[] = ['code' => 'renglones_ignorados', 'severity' => SpreadsheetSafetyInspector::SEVERITY_INFO, 'message' => $skipped.' renglón(es) de totales o sin concepto se ignoraron.'];
        }
        if ($rows === [] && $errors === []) {
            throw new EstadoResultadosImportException('El archivo no trae renglones de impuestos debajo de los encabezados.');
        }

        $columns = [];
        foreach ($best['map'] as $field => $idx) {
            $columns[$field] = trim((string) ($best['header'][$idx] ?? ''));
        }

        return ['sheet' => $best['sheet'], 'header_row' => $best['header_row'], 'columns' => $columns, 'rows' => $rows, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Columna (índice 0) de cada campo reconocido en una fila.
     *
     * @param  array  $row  valores de la fila
     * @return array<string,int>
     */
    public static function mapHeader(array $row): array
    {
        $map = [];
        foreach ($row as $idx => $cell) {
            $norm = TaxRuleCatalog::normalize(is_scalar($cell) ? (string) $cell : '');
            if ($norm === '') {
                continue;
            }
            foreach (self::COLUMNS as $field => $synonyms) {
                if (! isset($map[$field]) && in_array($norm, $synonyms, true)) {
                    $map[$field] = (int) $idx;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * @return array{0: list<array<string,mixed>>, 1: list<array<string,mixed>>, 2: int}
     */
    private function readRows(array $values, int $headerIdx, array $map): array
    {
        $tol = Money::of(self::tolerance());
        $rows = [];
        $errors = [];
        $skipped = 0;
        $letter = fn (string $f) => Coordinate::stringFromColumnIndex($map[$f] + 1);
        foreach (array_slice($values, $headerIdx + 1, null, true) as $idx => $row) {
            $excelRow = (int) $idx + 1;
            $cell = fn (string $f) => isset($map[$f]) ? ($row[$map[$f]] ?? null) : null;
            $blank = fn ($v) => $v === null || (is_string($v) && trim($v) === '');
            $concept = trim(preg_replace('/\s+/', ' ', (string) ($cell('concepto') ?? '')) ?? '');
            $allBlank = true;
            foreach ($map as $f => $_) {
                if (! $blank($cell($f))) {
                    $allBlank = false;
                    break;
                }
            }
            if ($allBlank) {
                continue;
            }
            $norm = TaxRuleCatalog::normalize($concept);
            if ($norm === '' || str_starts_with($norm, 'TOTAL')) {
                $skipped++;

                continue;
            }

            $rowErrors = [];
            $date = AmortizationScheduleParser::date($cell('fecha'));
            if ($date === null) {
                $rowErrors[] = ['row' => $excelRow, 'column' => $letter('fecha').' · FECHA DE PAGO', 'message' => 'Fecha de pago vacía o no válida ('.$this->show($cell('fecha')).').'];
            }
            $amount = function (string $f, bool $required) use ($cell, $blank, $excelRow, $letter, &$rowErrors): ?BigDecimal {
                $raw = $cell($f);
                if ($blank($raw)) {
                    if ($required) {
                        $rowErrors[] = ['row' => $excelRow, 'column' => $letter($f).' · '.self::HEADER_LABELS[$f], 'message' => 'Importe vacío.'];

                        return null;
                    }

                    return BigDecimal::zero();
                }
                $v = Money::tryOf($raw);
                if ($v === null || (is_string($raw) && ! preg_match('/\d/', $raw))) {
                    $rowErrors[] = ['row' => $excelRow, 'column' => $letter($f).' · '.self::HEADER_LABELS[$f], 'message' => 'No es un importe ('.$this->show($raw).').'];

                    return null;
                }
                if ($v->isNegative()) {
                    $rowErrors[] = ['row' => $excelRow, 'column' => $letter($f).' · '.self::HEADER_LABELS[$f], 'message' => 'Importe negativo: los pagos se capturan en positivo.'];

                    return null;
                }

                return $v;
            };
            $principal = $amount('principal', true);
            $update = $amount('actualizacion', false);
            $surcharge = $amount('recargos', false);
            $total = $amount('total', true);
            $difference = null;
            if ($principal && $update && $surcharge && $total) {
                $diff = $principal->plus($update)->plus($surcharge)->minus($total);
                $difference = Money::str2($diff);
                if ($diff->abs()->isGreaterThan($tol)) {
                    $rowErrors[] = ['row' => $excelRow, 'column' => $letter('total').' · TOTAL PAGADO',
                        'message' => 'No cuadra: impuesto + actualización + recargos = $'.number_format(Money::float2($principal->plus($update)->plus($surcharge)), 2)
                            .' y el total dice $'.number_format(Money::float2($total), 2).' (diferencia $'.number_format(Money::float2($diff), 2).'; tolerancia $'.self::tolerance().').',
                        'difference' => $difference];
                }
            }

            [$monthRaw, $fiscal, $fiscalStatus] = $this->fiscal($cell('mes'), $date);
            $item = [
                'source_row' => $excelRow,
                'concept_raw' => mb_substr($concept, 0, 250),
                'concept_normalized' => mb_substr($norm, 0, 250),
                'month_raw' => $monthRaw,
                'payment_date' => $date,
                'fiscal_period' => $fiscal,
                'fiscal_period_status' => $fiscalStatus,
                'principal' => $principal ? Money::str2($principal) : null,
                'update_amount' => $update ? Money::str2($update) : null,
                'surcharge' => $surcharge ? Money::str2($surcharge) : null,
                'total_paid' => $total ? Money::str2($total) : null,
                'difference' => $difference,
                'valid' => $rowErrors === [],
            ];
            $item['row_key'] = $item['valid'] ? self::rowKey($item) : null;
            $rows[] = $item;
            array_push($errors, ...$rowErrors);
        }

        return [$rows, $errors, $skipped];
    }

    /**
     * Huella del renglón (dedupe entre archivos): concepto normalizado + fecha de pago + importes.
     *
     * @param  array  $r  renglón leído
     */
    public static function rowKey(array $r): string
    {
        return hash('sha256', implode('|', [$r['concept_normalized'], $r['payment_date'], Money::str2($r['principal']), Money::str2($r['update_amount']), Money::str2($r['surcharge']), Money::str2($r['total_paid'])]));
    }

    /**
     * MES ⇒ [texto tal cual, periodo fiscal sugerido (YYYY-MM) o null, estado].
     *
     * @param  mixed  $raw  celda MES
     * @param  string|null  $paymentDate  fecha de pago (Y-m-d)
     * @return array{0:?string, 1:?string, 2:string}
     */
    private function fiscal(mixed $raw, ?string $paymentDate): array
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return [null, null, EstadoResultadosTaxRow::FISCAL_DESCONOCIDO];
        }
        $text = is_string($raw) ? trim($raw) : null;
        $date = is_numeric($raw) || $raw instanceof \DateTimeInterface ? AmortizationScheduleParser::date($raw) : null;
        $month = null;
        if ($date !== null) {
            $text = $date;
            // MES repite la fecha de pago: no dice qué mes se causó.
            if ($date === $paymentDate || ($paymentDate !== null && $date > $paymentDate)) {
                return [$text, null, EstadoResultadosTaxRow::FISCAL_DESCONOCIDO];
            }
            $month = substr($date, 0, 7);
        } elseif ($text !== null) {
            $norm = TaxRuleCatalog::normalize($text);
            if (preg_match('/^([A-Z]+) (?:DE )?(\d{4})$/', $norm, $m) && isset(self::MONTHS[$m[1]])) {
                $month = sprintf('%04d-%02d', (int) $m[2], self::MONTHS[$m[1]]);
            } elseif (preg_match('/^(\d{4}) (\d{1,2})$/', $norm, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
                $month = sprintf('%04d-%02d', (int) $m[1], (int) $m[2]);
            } elseif (preg_match('/^(\d{1,2}) (\d{4})$/', $norm, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
                $month = sprintf('%04d-%02d', (int) $m[2], (int) $m[1]);
            } elseif (($d = AmortizationScheduleParser::date($text)) !== null && $d !== $paymentDate && ($paymentDate === null || $d <= $paymentDate)) {
                $month = substr($d, 0, 7);
            }
            if ($month !== null && $paymentDate !== null && $month > substr($paymentDate, 0, 7)) {
                $month = null; // un mes causado posterior al pago no tiene sentido
            }
        }

        return [$text !== null ? mb_substr($text, 0, 60) : null, $month, $month !== null ? EstadoResultadosTaxRow::FISCAL_SUGERIDO : EstadoResultadosTaxRow::FISCAL_DESCONOCIDO];
    }

    private function show(mixed $v): string
    {
        return $v === null || $v === '' ? 'vacío' : mb_substr(is_scalar($v) ? (string) $v : gettype($v), 0, 40);
    }
}
