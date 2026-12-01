<?php

namespace App\Services\EstadoResultados\Taxes;

use App\Models\EstadoResultados\EstadoResultadosTaxRow;
use App\Models\EstadoResultados\EstadoResultadosTaxRule;
use App\Models\EstadoResultados\EstadoResultadosTaxUpload;
use App\Models\Period;
use App\Services\EstadoResultados\Import\EstadoResultadosImportException;
use App\Services\EstadoResultados\Import\EstadoResultadosUploadService;
use App\Services\EstadoResultados\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Importador del archivo de impuestos pagados: subir → validar encabezados → vista previa →
 * confirmar. Más las dos acciones de mantenimiento: fijar el periodo fiscal y clasificar lo que
 * ninguna regla reconoce.
 *
 * Garantías:
 *  - El archivo se acepta COMPLETO o no se acepta (una fila que no cuadra ⇒ nada se importa).
 *  - Mismo archivo (hash) que una carga vigente ⇒ idempotente, no duplica.
 *  - Modo «sustituir»: las cargas vigentes pasan a «sustituida» (se conservan archivo y renglones);
 *    el periodo fiscal fijado y la clasificación manual se heredan por huella de renglón.
 *    Modo «agregar»: renglones cuya huella ya cuenta se guardan como copia (no suman).
 *  - Nunca toca la versión aprobada de un periodo: el archivo no escribe en periodos; la firma de
 *    insumos (ApprovalInputSignature) detecta el cambio y la pestaña muestra la diferencia.
 */
class TaxImportService
{
    /** Extensiones admitidas (Excel). */
    public const EXTENSIONS = ['xlsx', 'xlsm', 'xls'];

    /** Disco privado (storage/app/private). */
    public const DISK = 'local';

    /** Carpeta del archivo original (nombre = hash: el mismo archivo no se guarda dos veces). */
    public const DIR = 'estado-resultados/impuestos';

    public function __construct(
        private readonly TaxFileParser $parser,
        private readonly TaxRuleCatalog $catalog,
        private readonly TaxService $taxes,
    ) {}

    /**
     * Valida el archivo, lo guarda (por hash) y devuelve la vista previa SIN importar.
     *
     * @return array<string,mixed> token, resumen, renglones, errores, duplicados, modo sugerido
     *
     * @throws EstadoResultadosImportException archivo inválido o sin encabezados
     */
    public function preview(Period $period, string $absolutePath, string $originalName, ?int $reportedSize = null): array
    {
        $ext = $this->validateFile($absolutePath, $originalName, $reportedSize);
        $hash = hash_file('sha256', $absolutePath) ?: '';
        $stored = self::DIR.'/'.$hash.'.'.$ext;
        if (! Storage::disk(self::DISK)->exists($stored)) {
            Storage::disk(self::DISK)->put($stored, (string) file_get_contents($absolutePath));
        }
        $parsed = $this->parser->parse($absolutePath, $ext);

        return $this->buildPreview($period, $parsed, $hash, $ext, $originalName);
    }

    /**
     * Arma la vista previa: clasificación sugerida, periodo del ER de cada renglón, duplicados
     * dentro del archivo y contra lo vigente, conflictos (mismo impuesto y fecha con otro importe).
     */
    private function buildPreview(Period $period, array $parsed, string $hash, string $ext, string $name): array
    {
        $active = $this->taxes->activeRows();
        $activeKeys = $active->keyBy('row_key');
        $activeSoft = $active->groupBy(fn ($r) => $r->concept_normalized.'|'.$r->payment_date->format('Y-m-d'));
        $seen = [];
        $rows = [];
        $byCat = [];
        $counts = ['total' => 0, 'validos' => 0, 'con_error' => 0, 'repetidos_en_archivo' => 0, 'ya_cargados' => 0, 'nuevos' => 0, 'conflictos' => 0, 'sin_periodo' => 0, 'pendientes' => 0, 'fiscal_desconocido' => 0];
        $periodLabels = [];
        foreach ($parsed['rows'] as $r) {
            $counts['total']++;
            $cls = $this->catalog->classify($r['concept_normalized']);
            $erPeriod = $r['payment_date'] ? $this->taxes->erPeriodFor($r['payment_date']) : null;
            $status = 'nuevo';
            if (! $r['valid']) {
                $status = 'error';
                $counts['con_error']++;
            } elseif (isset($seen[$r['row_key']])) {
                $status = 'repetido_en_archivo';
                $counts['repetidos_en_archivo']++;
            } elseif ($activeKeys->has($r['row_key'])) {
                $status = 'ya_cargado';
                $counts['ya_cargados']++;
            } else {
                $counts['nuevos']++;
                if ($activeSoft->has($r['concept_normalized'].'|'.$r['payment_date'])) {
                    $status = 'conflicto';
                    $counts['conflictos']++;
                }
            }
            if ($r['valid']) {
                $counts['validos']++;
                $seen[$r['row_key']] = true;
                $counts['sin_periodo'] += $erPeriod ? 0 : 1;
                $counts['pendientes'] += $cls['category'] === TaxCategory::PENDIENTE ? 1 : 0;
                $counts['fiscal_desconocido'] += $r['fiscal_period_status'] === EstadoResultadosTaxRow::FISCAL_DESCONOCIDO ? 1 : 0;
                if ($status !== 'repetido_en_archivo') {
                    $k = $cls['category'];
                    $byCat[$k] ??= ['key' => $k, 'label' => TaxCategory::label($k), 'nature' => TaxCategory::nature($k), 'count' => 0, 'principal' => '0.00', 'update' => '0.00', 'surcharge' => '0.00', 'total' => '0.00'];
                    $byCat[$k]['count']++;
                    foreach (['principal' => 'principal', 'update' => 'update_amount', 'surcharge' => 'surcharge', 'total' => 'total_paid'] as $f => $col) {
                        $byCat[$k][$f] = Money::str2(Money::of($byCat[$k][$f])->plus(Money::of($r[$col])));
                    }
                }
            }
            if ($erPeriod) {
                $periodLabels[$erPeriod->id] ??= ['id' => (int) $erPeriod->id, 'label' => (string) $erPeriod->label, 'count' => 0, 'total' => '0.00'];
                if ($r['valid'] && $status !== 'repetido_en_archivo') {
                    $periodLabels[$erPeriod->id]['count']++;
                    $periodLabels[$erPeriod->id]['total'] = Money::str2(Money::of($periodLabels[$erPeriod->id]['total'])->plus(Money::of($r['total_paid'])));
                }
            }
            $rows[] = [
                'source_row' => $r['source_row'], 'concept' => $r['concept_raw'], 'payment_date' => $r['payment_date'],
                'month_raw' => $r['month_raw'], 'fiscal_period' => $r['fiscal_period'], 'fiscal_status' => $r['fiscal_period_status'],
                'principal' => $r['principal'], 'update' => $r['update_amount'], 'surcharge' => $r['surcharge'], 'total' => $r['total_paid'],
                'difference' => $r['difference'], 'valid' => $r['valid'],
                'category' => $cls['category'], 'category_label' => TaxCategory::label($cls['category']), 'rule' => $cls['label'],
                'er_period' => $erPeriod ? ['id' => (int) $erPeriod->id, 'label' => (string) $erPeriod->label] : null,
                'in_this_period' => $erPeriod?->id === $period->id,
                'status' => $status,
            ];
        }
        $validRows = array_filter($parsed['rows'], fn ($r) => $r['valid']);
        $fileKeys = array_flip(array_column($validRows, 'row_key'));
        $missing = $active->reject(fn ($r) => isset($fileKeys[$r->row_key]));
        $current = EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->get(['id', 'file_hash']);
        $idempotent = $current->contains('file_hash', $hash);
        $previous = $idempotent ? null : EstadoResultadosTaxUpload::query()->where('file_hash', $hash)->orderByDesc('id')->first();
        // Archivo completo (trae todo lo vigente) ⇒ sustituir; parcial ⇒ agregar sin repetir.
        $suggested = $active->isEmpty() || $missing->isEmpty() || $counts['conflictos'] > 0 ? EstadoResultadosTaxUpload::MODO_SUSTITUIR : EstadoResultadosTaxUpload::MODO_AGREGAR;
        $sum = fn (string $col) => Money::str2(Money::sum(array_column($validRows, $col)));

        return [
            'token' => $hash.'.'.$ext,
            'file' => ['name' => $name, 'hash' => substr($hash, 0, 12), 'sheet' => $parsed['sheet'], 'header_row' => $parsed['header_row'], 'columns' => $parsed['columns']],
            'valid' => $parsed['errors'] === [],
            'errors' => $parsed['errors'],
            'warnings' => array_values(array_map(fn ($w) => $w['message'], $parsed['warnings'])),
            'counts' => $counts,
            'totals' => ['principal' => $sum('principal'), 'update' => $sum('update_amount'), 'surcharge' => $sum('surcharge'), 'total' => $sum('total_paid')],
            'by_category' => array_values(array_map(fn ($k) => $byCat[$k], array_values(array_filter(TaxCategory::ORDER, fn ($k) => isset($byCat[$k]))))),
            'periods' => array_values($periodLabels),
            'rows' => $rows,
            'current' => ['rows' => $active->count(), 'missing_in_file' => $missing->count(), 'uploads' => $current->count()],
            'idempotent' => $idempotent,
            'previously_uploaded' => $previous ? ['id' => (int) $previous->id, 'status' => $previous->status, 'at' => $previous->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i')] : null,
            'suggested_mode' => $suggested,
            'tolerance' => TaxFileParser::tolerance(),
            'criterion' => TaxService::criterion(),
        ];
    }

    /**
     * Confirma la importación de un archivo ya previsualizado (token = hash.ext). Vuelve a leer y
     * validar el archivo guardado: si algo no cuadra, NO se importa nada.
     *
     * @param  string  $mode  sustituir | agregar
     * @return array{upload: EstadoResultadosTaxUpload, idempotent: bool, replaced: int, inserted: int, duplicates: int, inherited: int}
     *
     * @throws EstadoResultadosImportException token inválido, archivo no encontrado o con errores
     */
    public function confirm(Period $period, string $token, string $mode, ?string $originalName, ?string $notes, ?int $userId): array
    {
        if (! preg_match('/^([a-f0-9]{64})\.(xlsx|xlsm|xls)$/', $token, $m)) {
            throw new EstadoResultadosImportException('La vista previa no es válida. Vuelve a subir el archivo.');
        }
        [$hash, $ext] = [$m[1], $m[2]];
        $mode = in_array($mode, [EstadoResultadosTaxUpload::MODO_SUSTITUIR, EstadoResultadosTaxUpload::MODO_AGREGAR], true) ? $mode : EstadoResultadosTaxUpload::MODO_SUSTITUIR;
        $stored = self::DIR.'/'.$hash.'.'.$ext;
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($stored)) {
            throw new EstadoResultadosImportException('El archivo de la vista previa ya no está disponible. Vuelve a subirlo.');
        }
        $path = $disk->path($stored);
        if ((hash_file('sha256', $path) ?: '') !== $hash) {
            throw new EstadoResultadosImportException('El archivo guardado no coincide con la vista previa. Vuelve a subirlo.');
        }
        $current = EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->where('file_hash', $hash)->first();
        if ($current) {
            return ['upload' => $current, 'idempotent' => true, 'replaced' => 0, 'inserted' => 0, 'duplicates' => 0, 'inherited' => 0];
        }
        $parsed = $this->parser->parse($path, $ext);
        if ($parsed['errors'] !== []) {
            throw new EstadoResultadosImportException(
                'El archivo tiene '.count($parsed['errors']).' renglón(es) con errores: no se importó nada.',
                ['Corrige los renglones marcados y vuelve a subir el archivo completo.'],
                $parsed['errors'],
            );
        }
        $rows = $parsed['rows'];
        $dates = array_column($rows, 'payment_date');
        sort($dates);
        $sum = fn (string $col) => Money::str2(Money::sum(array_column($rows, $col)));

        $result = DB::transaction(function () use ($period, $hash, $ext, $stored, $rows, $dates, $sum, $parsed, $mode, $originalName, $notes, $userId, $path) {
            $previous = EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->lockForUpdate()->get();
            $again = $previous->firstWhere('file_hash', $hash);
            if ($again) {
                return ['upload' => $again, 'idempotent' => true, 'replaced' => 0, 'inserted' => 0, 'duplicates' => 0, 'inherited' => 0];
            }
            $activeRows = EstadoResultadosTaxRow::query()->whereIn('upload_id', $previous->pluck('id')->all() ?: [0])->whereNull('duplicate_of_row_id')->get()->keyBy('row_key');

            $upload = EstadoResultadosTaxUpload::query()->create([
                'original_name' => mb_substr((string) ($originalName ?: 'impuestos.'.$ext), 0, 250),
                'file_hash' => $hash,
                'file_size' => (int) @filesize($path),
                'stored_path' => $stored,
                'status' => EstadoResultadosTaxUpload::VIGENTE,
                'mode' => $mode,
                'rows_count' => count($rows),
                'first_payment_date' => $dates[0] ?? null,
                'last_payment_date' => $dates[count($dates) - 1] ?? null,
                'total_principal' => $sum('principal'),
                'total_update' => $sum('update_amount'),
                'total_surcharge' => $sum('surcharge'),
                'total_paid' => $sum('total_paid'),
                'column_map' => ['sheet' => $parsed['sheet'], 'header_row' => $parsed['header_row'], 'columns' => $parsed['columns']],
                'warnings' => array_values(array_map(fn ($w) => $w['message'], $parsed['warnings'])),
                'notes' => $notes,
                'uploaded_from_period_id' => $period->id,
                'uploaded_by' => $userId,
            ]);

            $now = now();
            $firstInFile = [];
            $duplicates = 0;
            $inherited = 0;
            foreach ($rows as $r) {
                $dupOf = null;
                $prev = $activeRows->get($r['row_key']);
                if (isset($firstInFile[$r['row_key']])) {
                    $dupOf = $firstInFile[$r['row_key']];
                } elseif ($mode === EstadoResultadosTaxUpload::MODO_AGREGAR && $prev) {
                    $dupOf = (int) $prev->id;
                }
                $fiscal = [$r['fiscal_period'], $r['fiscal_period_status'], null, null];
                $manual = [null, null, null];
                if ($mode === EstadoResultadosTaxUpload::MODO_SUSTITUIR && $prev) {
                    // Hereda lo que el usuario ya decidió sobre el mismo renglón.
                    if ($prev->fiscal_period_status === EstadoResultadosTaxRow::FISCAL_FIJADO) {
                        $fiscal = [$prev->fiscal_period, EstadoResultadosTaxRow::FISCAL_FIJADO, $prev->fiscal_set_by, $prev->fiscal_set_at];
                        $inherited++;
                    }
                    if ($prev->category_manual) {
                        $manual = [$prev->category_manual, $prev->category_set_by, $prev->category_set_at];
                        $inherited++;
                    }
                }
                $row = EstadoResultadosTaxRow::query()->create([
                    'upload_id' => $upload->id,
                    'source_row' => $r['source_row'],
                    'row_key' => $r['row_key'],
                    'concept_raw' => $r['concept_raw'],
                    'concept_normalized' => $r['concept_normalized'],
                    'month_raw' => $r['month_raw'],
                    'payment_date' => $r['payment_date'],
                    'fiscal_period' => $fiscal[0],
                    'fiscal_period_status' => $fiscal[1],
                    'fiscal_set_by' => $fiscal[2],
                    'fiscal_set_at' => $fiscal[3],
                    'principal' => $r['principal'],
                    'update_amount' => $r['update_amount'],
                    'surcharge' => $r['surcharge'],
                    'total_paid' => $r['total_paid'],
                    'category_at_import' => $this->catalog->classify($r['concept_normalized'])['category'],
                    'category_manual' => $manual[0],
                    'category_set_by' => $manual[1],
                    'category_set_at' => $manual[2],
                    'duplicate_of_row_id' => $dupOf,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($dupOf !== null) {
                    $duplicates++;
                } else {
                    $firstInFile[$r['row_key']] = (int) $row->id;
                }
            }
            $upload->update(['duplicate_rows' => $duplicates]);

            $replaced = 0;
            if ($mode === EstadoResultadosTaxUpload::MODO_SUSTITUIR) {
                foreach ($previous as $p) {
                    $p->update(['status' => EstadoResultadosTaxUpload::SUSTITUIDA, 'superseded_at' => $now, 'superseded_by_upload_id' => $upload->id]);
                    $replaced++;
                }
            }

            return ['upload' => $upload, 'idempotent' => false, 'replaced' => $replaced, 'inserted' => count($rows) - $duplicates, 'duplicates' => $duplicates, 'inherited' => $inherited];
        });
        $this->taxes->flush();

        return $result;
    }

    /**
     * Fija (o borra) el periodo fiscal de renglones vigentes.
     *
     * @param  list<int>  $rowIds  renglones
     * @param  string|null  $fiscalPeriod  YYYY-MM o null (= desconocido)
     * @return int renglones actualizados
     */
    public function setFiscalPeriod(array $rowIds, ?string $fiscalPeriod, ?int $userId): int
    {
        if ($fiscalPeriod !== null && ! preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $fiscalPeriod)) {
            throw new \InvalidArgumentException('El periodo fiscal debe tener la forma AAAA-MM (p. ej. 2026-03).');
        }
        $rows = $this->activeQuery($rowIds)->get();
        foreach ($rows as $r) {
            if ($fiscalPeriod !== null && $fiscalPeriod > $r->payment_date->format('Y-m')) {
                throw new \InvalidArgumentException('El periodo fiscal '.$fiscalPeriod.' es posterior al pago del '.$r->payment_date->format('d/m/Y').' (renglón '.$r->source_row.').');
            }
        }
        $n = 0;
        DB::transaction(function () use ($rows, $fiscalPeriod, $userId, &$n) {
            foreach ($rows as $r) {
                $r->update([
                    'fiscal_period' => $fiscalPeriod,
                    'fiscal_period_status' => $fiscalPeriod === null ? EstadoResultadosTaxRow::FISCAL_DESCONOCIDO : EstadoResultadosTaxRow::FISCAL_FIJADO,
                    'fiscal_set_by' => $userId,
                    'fiscal_set_at' => now(),
                ]);
                $n++;
            }
        });
        $this->taxes->flush();

        return $n;
    }

    /**
     * Clasifica renglones que NINGUNA regla reconoce. Con $remember crea una regla (texto exacto)
     * en el catálogo para que los siguientes archivos se clasifiquen solos.
     *
     * @return array{classified:int, skipped_with_rule:int, rule_id:?int}
     */
    public function classify(array $rowIds, string $category, bool $remember, ?int $userId): array
    {
        if (! in_array($category, TaxCategory::assignable(), true)) {
            throw new \InvalidArgumentException('Categoría fiscal no válida.');
        }
        $rows = $this->activeQuery($rowIds)->get();
        $classified = 0;
        $skipped = 0;
        $ruleId = null;
        DB::transaction(function () use ($rows, $category, $remember, $userId, &$classified, &$skipped, &$ruleId) {
            $patterns = [];
            foreach ($rows as $r) {
                if ($this->taxes->categoryOf($r)['source'] === 'regla') {
                    $skipped++; // lo que ya tiene regla no se clasifica a mano

                    continue;
                }
                $r->update(['category_manual' => $category, 'category_set_by' => $userId, 'category_set_at' => now()]);
                $classified++;
                $patterns[$r->concept_normalized] = true;
            }
            if ($remember) {
                foreach (array_keys($patterns) as $p) {
                    $rule = EstadoResultadosTaxRule::query()->firstOrCreate(
                        ['pattern' => $p, 'match_type' => 'exacto', 'active' => true],
                        ['category' => $category, 'label' => 'Agregada desde Impuestos', 'priority' => 100, 'created_by' => $userId],
                    );
                    $ruleId ??= (int) $rule->id;
                }
            }
        });
        $this->taxes->flush();

        return ['classified' => $classified, 'skipped_with_rule' => $skipped, 'rule_id' => $ruleId];
    }

    /** Renglones vigentes (de cargas vigentes y no copias) entre los ids dados. */
    private function activeQuery(array $ids)
    {
        return EstadoResultadosTaxRow::query()
            ->whereIn('id', array_map('intval', $ids) ?: [0])
            ->whereIn('upload_id', EstadoResultadosTaxUpload::query()->where('status', EstadoResultadosTaxUpload::VIGENTE)->select('id'))
            ->whereNull('duplicate_of_row_id');
    }

    /**
     * Mismo patrón que EstadoResultadosUploadService::validateFile (extensión, tamaño, firma binaria).
     *
     * @return string extensión en minúsculas
     *
     * @throws EstadoResultadosImportException
     */
    public function validateFile(string $absolutePath, string $originalName, ?int $reportedSize = null): string
    {
        $ext = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($ext, self::EXTENSIONS, true)) {
            throw new EstadoResultadosImportException('Formato no permitido'.($ext !== '' ? ' (.'.$ext.')' : '').'. Sube el resumen de impuestos en Excel (.xlsx).');
        }
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw new EstadoResultadosImportException('No se recibió el archivo completo. Vuelve a intentarlo.');
        }
        $size = max((int) $reportedSize, (int) filesize($absolutePath));
        if ($size === 0) {
            throw new EstadoResultadosImportException('El archivo está vacío.');
        }
        if ($size > EstadoResultadosUploadService::maxBytes()) {
            throw new EstadoResultadosImportException('El archivo pesa '.number_format($size / 1048576, 1).' MB y excede el máximo permitido.');
        }
        $head = (string) file_get_contents($absolutePath, false, null, 0, 8);
        $isZip = str_starts_with($head, "PK\x03\x04");
        $isOle = $head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
        if (($ext === 'xls' && ! $isOle && ! $isZip) || ($ext !== 'xls' && ! $isZip)) {
            throw new EstadoResultadosImportException('El contenido no corresponde a un Excel .'.$ext.' (archivo renombrado o dañado).', ['Ábrelo en Excel y guárdalo de nuevo como "Libro de Excel (.xlsx)".']);
        }

        return $ext;
    }
}
