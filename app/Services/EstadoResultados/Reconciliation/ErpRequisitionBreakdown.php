<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Services\EstadoResultados\Support\FolioNormalizer;
use App\Services\EstadoResultados\Support\Money;
use App\Support\ReportUploadStorage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Desglose de una requisición del ERP: «Total items req.» + «Ajuste neto» = «Total final req.».
 *
 * El importador de Radiografía (GastosErpExcelImportService) guarda como gasto el TOTAL FINAL.
 * Con el formato real del ERP (encabezados Folio … Total items req. | Ajuste neto | Total final
 * req.) una devolución ya descontada por el ERP aparece como AJUSTE NETO negativo; si el ajuste
 * es 0, el total final es el bruto y la devolución bancaria NO está descontada.
 *
 * Fuente del dato, en orden:
 *  1. raw_payload (total_items / ajuste_neto) — cargas hechas desde el 01-dic-2026;
 *  2. el archivo original de la carga ERP (sólo lectura, caché por ruta + tamaño + fecha) —
 *     cargas anteriores, para no obligar a re-importar;
 *  3. sin dato ⇒ null (la devolución queda en revisión: «falta el desglose del ERP»).
 */
class ErpRequisitionBreakdown
{
    /** Encabezados aceptados por campo (minúsculas, sin espacios extremos). */
    private const HEADERS = [
        'folio' => ['folio'],
        'total_items' => ['total items req.', 'total items req', 'total items requisición', 'total items requisicion'],
        'ajuste_neto' => ['ajuste neto'],
        'total_final' => ['total final req.', 'total final requisición', 'total final requisicion', 'total final'],
    ];

    /** @var array<int, array<string, list<array{total_items:string, ajuste_neto:string, total_final:?string}>>|null> */
    private array $files = [];

    /**
     * Completa `total_items` y `ajuste_neto` de las filas ERP que no los traen, leyendo el archivo
     * de su carga. Devuelve las filas con `breakdown_source` = payload | archivo | null.
     *
     * @param  list<array<string,mixed>>  $rows  filas de ErpExpenseRepository
     * @return list<array<string,mixed>>
     */
    public function complete(array $rows): array
    {
        foreach ($rows as &$r) {
            if ($r['total_items'] !== null && $r['ajuste_neto'] !== null) {
                $r['breakdown_source'] = 'payload';

                continue;
            }
            $r['breakdown_source'] = null;
            $uploadId = $r['report_upload_id'] ?? null;
            if (! $uploadId || ! $r['folio_normalized']) {
                continue;
            }
            $candidates = $this->fromFile((int) $uploadId)[$r['folio_normalized']] ?? [];
            // Sólo si el archivo trae UNA fila con ese folio cuyo total final es el del gasto.
            $same = array_values(array_filter($candidates, fn ($c) => $c['total_final'] === null || Money::cents($c['total_final']) === Money::cents($r['amount'])));
            if (count($same) === 1) {
                $r['total_items'] = $same[0]['total_items'];
                $r['ajuste_neto'] = $same[0]['ajuste_neto'];
                $r['breakdown_source'] = 'archivo';
            }
        }
        unset($r);

        return $rows;
    }

    /**
     * Folio normalizado ⇒ desgloses leídos del archivo de una carga ERP ([] si no se puede leer
     * o no trae las columnas). Caché por archivo (ruta + tamaño + fecha de modificación).
     *
     * @param  int  $uploadId  report_uploads.id
     * @return array<string, list<array{total_items:string, ajuste_neto:string, total_final:?string}>>
     */
    private function fromFile(int $uploadId): array
    {
        if (array_key_exists($uploadId, $this->files)) {
            return $this->files[$uploadId] ?? [];
        }
        $this->files[$uploadId] = null;
        $stored = DB::table('report_uploads')->where('id', $uploadId)->value('stored_path');
        if (! $stored) {
            return [];
        }
        try {
            $path = ReportUploadStorage::path((string) $stored);
        } catch (\Throwable) {
            return [];
        }
        if (! is_file($path)) {
            return [];
        }
        $key = 'er:erp-desglose:'.sha1($path.'|'.filesize($path).'|'.filemtime($path));
        try {
            $map = Cache::remember($key, now()->addDays(30), fn () => $this->parse($path));
        } catch (\Throwable) {
            $map = [];
        }

        return $this->files[$uploadId] = $map;
    }

    /**
     * Lee la hoja activa: busca el renglón de encabezados (celda «Folio» en las primeras 20 filas)
     * y toma por folio el desglose de la fila principal (las de continuación no traen folio).
     *
     * @param  string  $path  ruta absoluta del archivo
     * @return array<string, list<array{total_items:string, ajuste_neto:string, total_final:?string}>>
     */
    private function parse(string $path): array
    {
        @ini_set('memory_limit', '512M');
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $rows = $reader->load($path)->getActiveSheet()->toArray(null, true, true, false);

        $header = null;
        $cols = [];
        foreach (array_slice($rows, 0, 20, true) as $i => $row) {
            $norm = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $row);
            if (in_array('folio', $norm, true)) {
                $header = $i;
                foreach (self::HEADERS as $field => $names) {
                    foreach ($norm as $idx => $cell) {
                        if (in_array($cell, $names, true)) {
                            $cols[$field] = $idx;
                            break;
                        }
                    }
                }
                break;
            }
        }
        if ($header === null || ! isset($cols['folio'], $cols['total_items'], $cols['ajuste_neto'])) {
            return [];
        }

        $num = function (mixed $v): ?string {
            if ($v === null || $v === '') {
                return null;
            }
            $clean = is_numeric($v) ? $v : str_replace(['$', ',', ' '], '', (string) $v);

            return is_numeric($clean) ? Money::str2((float) $clean) : null;
        };
        $out = [];
        foreach (array_slice($rows, $header + 1) as $row) {
            $folio = FolioNormalizer::normalize($row[$cols['folio']] ?? null);
            $items = $num($row[$cols['total_items']] ?? null);
            if ($folio === null || $items === null) {
                continue;
            }
            $out[$folio][] = [
                'total_items' => $items,
                'ajuste_neto' => $num($row[$cols['ajuste_neto']] ?? null) ?? '0.00',
                'total_final' => isset($cols['total_final']) ? $num($row[$cols['total_final']] ?? null) : null,
            ];
        }

        return $out;
    }
}
