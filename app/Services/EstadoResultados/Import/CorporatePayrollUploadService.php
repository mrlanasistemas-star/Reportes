<?php

namespace App\Services\EstadoResultados\Import;

use App\Models\EstadoResultados\EstadoResultadosImportAttempt;
use App\Models\EstadoResultados\EstadoResultadosImportError;
use App\Models\EstadoResultados\EstadoResultadosPayrollLine;
use App\Models\EstadoResultados\EstadoResultadosPayrollUpload;
use App\Models\Period;
use App\Services\EstadoResultados\Reporting\EstadoResultadosLockedException;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Carga del NOI de CORPORATIVO (fuente propia del Estado de Resultados).
 *
 * Incremental: sólo inserta los renglones de ESTE archivo en estado_resultados_payroll_lines.
 * No toca estados de cuenta, ERP, NOI de sucursales ni Radiografía, y no recalcula nada más:
 * el Estado de Resultados lo incorpora la próxima vez que se arma el dataset.
 *
 * Dos ranuras por periodo (02-dic-2026): «NOI fiscal» (variant = fiscal) y «NOI» (variant = noi).
 * El costo de nómina corporativa por colaborador es la SUMA de ambas. Cada ranura es independiente:
 *  - Idempotencia: el mismo archivo (sha256) ya vigente en la MISMA ranura no se vuelve a cargar.
 *  - Un archivo distinto sustituye SÓLO al anterior de su ranura (queda en el historial como
 *    «reemplazado»); la otra ranura no se toca. Quitar una ranura tampoco toca la otra.
 *  - El mismo archivo en las dos ranuras se rechaza: sería contar la misma nómina dos veces.
 * Se valida TODO el archivo antes de escribir, en una sola transacción.
 */
class CorporatePayrollUploadService
{
    /** Tipo/slot de la carga (también se usa en los intentos de carga). */
    public const SLOT = EstadoResultadosPayrollUpload::KIND_NOI_CORPORATIVO;

    /** Nombre de la fuente para la UI. */
    public const LABEL = 'NOI de corporativo';

    /**
     * @param  NoiPayrollParser  $parser  lector del Excel de NOI
     * @param  EstadoResultadosUploadService  $files  validaciones de archivo compartidas
     */
    public function __construct(
        private readonly NoiPayrollParser $parser,
        private readonly EstadoResultadosUploadService $files,
    ) {}

    /**
     * Carga un NOI de corporativo subido desde la web.
     *
     * @param  Period  $period  periodo mensual
     * @param  UploadedFile  $file  archivo subido
     * @param  int|null  $userId  usuario
     * @param  string  $variant  ranura: fiscal | noi
     * @return array{upload:EstadoResultadosPayrollUpload, idempotent:bool}
     */
    public function upload(Period $period, UploadedFile $file, ?int $userId, string $variant = EstadoResultadosPayrollUpload::VARIANT_NOI): array
    {
        return $this->importPath($period, (string) $file->getRealPath(), $file->getClientOriginalName(), $userId, $file, $variant);
    }

    /** Nombre visible de la ranura («NOI fiscal» / «NOI»). */
    public static function variantLabel(string $variant): string
    {
        return EstadoResultadosPayrollUpload::VARIANTS[$variant] ?? $variant;
    }

    /**
     * Carga un NOI de corporativo desde una ruta: registra un intento de carga, valida periodo
     * (abierto y mensual) y archivo, detecta el mismo archivo ya vigente (idempotente), toma un
     * candado por periodo (300 s), lee y guarda. Cada desenlace queda en el intento (completado,
     * duplicado o rechazado con sus errores).
     *
     * @param  Period  $period  periodo mensual
     * @param  string  $absolutePath  ruta del archivo
     * @param  string  $originalName  nombre original
     * @param  int|null  $userId  usuario
     * @param  UploadedFile|null  $file  archivo subido (para guardarlo en el disco)
     * @param  string  $variant  ranura: fiscal | noi (por omisión «noi», como las cargas anteriores)
     * @return array{upload:EstadoResultadosPayrollUpload, idempotent:bool}
     *
     * @throws EstadoResultadosImportException|EstadoResultadosLockedException
     */
    public function importPath(Period $period, string $absolutePath, string $originalName, ?int $userId, ?UploadedFile $file = null, string $variant = EstadoResultadosPayrollUpload::VARIANT_NOI): array
    {
        $label = self::variantLabel($variant);
        $attempt = EstadoResultadosImportAttempt::query()->create([
            'period_id' => $period->id,
            'account_slot' => self::SLOT,
            'original_name' => mb_substr($originalName, 0, 255),
            'extension' => mb_substr(mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION)), 0, 10) ?: null,
            'file_size' => $file?->getSize() ?: (is_file($absolutePath) ? (int) @filesize($absolutePath) : 0),
            'status' => EstadoResultadosImportAttempt::EN_PROCESO,
            'user_id' => $userId,
            'started_at' => now(),
        ]);

        try {
            app(PeriodLockGuard::class)->assertUnlocked($period);
            if (! isset(EstadoResultadosPayrollUpload::VARIANTS[$variant])) {
                throw new EstadoResultadosImportException('Elige si el archivo es el «NOI fiscal» o el «NOI» de corporativo.');
            }
            if ($period->type !== 'monthly') {
                throw new EstadoResultadosImportException('El Estado de Resultados se carga sobre periodos mensuales. Selecciona un periodo mensual.');
            }
            $this->files->validateFile($absolutePath, $originalName, $file?->getSize() ?: null);
            $hash = hash_file('sha256', $absolutePath) ?: '';
            $attempt->update(['file_hash' => $hash ?: null]);

            $existing = EstadoResultadosPayrollUpload::query()->active()
                ->where('period_id', $period->id)->where('kind', self::SLOT)->where('file_hash', $hash)->first();
            if ($existing && (string) $existing->variant !== $variant) {
                // El mismo archivo en las dos ranuras se sumaría dos veces: se rechaza.
                throw new EstadoResultadosImportException('Ese archivo ya está cargado como «'.self::variantLabel((string) $existing->variant).'» de corporativo. «NOI fiscal» y «NOI» se SUMAN, así que deben ser archivos distintos: subir el mismo en las dos contaría la nómina dos veces.', [], [], 422);
            }
            if ($existing) {
                $this->finish($attempt, EstadoResultadosImportAttempt::DUPLICADO, 'Este mismo archivo ya está cargado como «'.$label.'» de corporativo (cargado el '
                    .$existing->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i').'). No se duplicó ningún renglón.');

                return ['upload' => $existing, 'idempotent' => true];
            }

            $lock = Cache::lock('estado_resultados:carga:'.$period->id.':'.self::SLOT.':'.$variant, 300);
            if (! $lock->get()) {
                throw new EstadoResultadosImportException('Ya hay una carga en curso del «'.$label.'» de corporativo de este periodo. Espera a que termine y vuelve a intentarlo.', [], [], 409);
            }
            try {
                // Concentrado anual por quincenas: sólo las pestañas del mes del periodo.
                $parsed = $this->parser->parse($absolutePath, mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) ?: null, $period->month ? (int) $period->month : null);
                $upload = $this->store($period, $parsed, $hash, $absolutePath, $originalName, $userId, $file, $variant);
            } finally {
                $lock->release();
            }
        } catch (EstadoResultadosImportException $e) {
            $this->finish($attempt, EstadoResultadosImportAttempt::RECHAZADO, $e->getMessage(), $e->errors());

            throw $e->withAttempt($attempt->id);
        } catch (EstadoResultadosLockedException $e) {
            $this->finish($attempt, EstadoResultadosImportAttempt::RECHAZADO, $e->getMessage());

            throw $e;
        } catch (\Throwable $e) {
            $this->finish($attempt, EstadoResultadosImportAttempt::RECHAZADO, 'Error inesperado al cargar: no se guardó ningún renglón.',
                [['row' => null, 'column' => null, 'message' => mb_substr($e->getMessage(), 0, 1000)]]);

            throw $e;
        }

        $this->finish($attempt, EstadoResultadosImportAttempt::COMPLETADO, $label.' de corporativo cargado: '.$upload->employees_count.' colaborador(es), percepciones $'
            .number_format((float) $upload->total_percepciones, 2).'.', [], $upload->stored_path);

        return ['upload' => $upload, 'idempotent' => false];
    }

    /**
     * Guarda el archivo en el disco del ER (antes de la transacción) y, dentro de una
     * transacción con la fila del periodo bloqueada, crea la carga nueva, borra SÓLO los
     * renglones de la carga anterior, la marca «reemplazada» e inserta los renglones nuevos.
     *
     * @param  Period  $period  periodo
     * @param  array  $parsed  resultado de NoiPayrollParser::parse
     * @param  string  $hash  sha256 del archivo
     * @param  string  $absolutePath  ruta del archivo
     * @param  string  $originalName  nombre original
     * @param  int|null  $userId  usuario
     * @param  UploadedFile|null  $file  archivo subido
     * @param  string  $variant  ranura (sólo se sustituye la carga anterior de ESTA ranura)
     * @return EstadoResultadosPayrollUpload carga creada
     *
     * @throws EstadoResultadosLockedException si el periodo se aprobó mientras tanto
     */
    private function store(Period $period, array $parsed, string $hash, string $absolutePath, string $originalName, ?int $userId, ?UploadedFile $file, string $variant): EstadoResultadosPayrollUpload
    {
        $ext = pathinfo($originalName, PATHINFO_EXTENSION) ?: 'xlsx';
        $storedPath = 'estado-resultados/'.$period->id.'/noi-corporativo/'.$hash.'.'.$ext;
        if ($file) {
            $storedPath = $file->storeAs('estado-resultados/'.$period->id.'/noi-corporativo', $hash.'.'.($file->getClientOriginalExtension() ?: 'xlsx'), EstadoResultadosUploadService::DISK) ?: null;
        } elseif (is_file($absolutePath)) {
            Storage::disk(EstadoResultadosUploadService::DISK)->put($storedPath, (string) file_get_contents($absolutePath));
        }

        return DB::transaction(function () use ($period, $parsed, $hash, $absolutePath, $originalName, $userId, $storedPath, $variant) {
            DB::table('periods')->where('id', $period->id)->lockForUpdate()->first();
            app(PeriodLockGuard::class)->assertUnlocked($period);

            // Carrera: el mismo archivo pudo entrar a la otra ranura mientras se leía éste.
            if (EstadoResultadosPayrollUpload::query()->active()->where('period_id', $period->id)->where('kind', self::SLOT)
                ->where('variant', '!=', $variant)->where('file_hash', $hash)->exists()) {
                throw new EstadoResultadosImportException('Ese archivo ya está cargado en la otra ranura del NOI de corporativo. «NOI fiscal» y «NOI» deben ser archivos distintos.', [], [], 422);
            }

            $previous = EstadoResultadosPayrollUpload::query()->active()
                ->where('period_id', $period->id)->where('kind', self::SLOT)->where('variant', $variant)->lockForUpdate()->get();

            $upload = EstadoResultadosPayrollUpload::query()->create([
                'period_id' => $period->id,
                'kind' => self::SLOT,
                'variant' => $variant,
                'original_name' => mb_substr($originalName, 0, 255),
                'file_hash' => $hash,
                'file_size' => (int) @filesize($absolutePath),
                'stored_path' => $storedPath,
                'status' => EstadoResultadosPayrollUpload::STATUS_LOADED,
                'rows_read' => $parsed['rows_read'],
                'lines_count' => count($parsed['lines']),
                'employees_count' => $parsed['employees'],
                'total_percepciones' => $parsed['total_percepciones'],
                'total_deducciones' => $parsed['total_deducciones'],
                'warnings' => $parsed['warnings'],
                'uploaded_by' => $userId,
            ]);

            foreach ($previous as $old) {
                // Sólo los renglones de la carga sustituida: nada más del periodo se borra ni recalcula.
                EstadoResultadosPayrollLine::query()->where('upload_id', $old->id)->delete();
                $old->update(['status' => EstadoResultadosPayrollUpload::STATUS_REPLACED, 'superseded_at' => now(), 'superseded_by_upload_id' => $upload->id]);
            }

            $now = now();
            $rows = array_map(fn ($l) => $l + ['upload_id' => $upload->id, 'period_id' => $period->id, 'created_at' => $now, 'updated_at' => $now], $parsed['lines']);
            foreach (array_chunk($rows, 200) as $chunk) {
                EstadoResultadosPayrollLine::query()->insert($chunk);
            }

            return $upload->fresh();
        });
    }

    /**
     * Quita el archivo vigente de UNA ranura (fiscal | noi) del periodo. La otra ranura no se toca.
     * La carga queda en el historial como «reemplazada» y sus renglones se borran (dejan de contar).
     * Periodo abierto; candado de la ranura y transacción con la fila del periodo bloqueada.
     *
     * @param  Period  $period  periodo
     * @param  string  $variant  ranura: fiscal | noi
     * @param  int|null  $userId  usuario (sólo para la bitácora del intento)
     * @return EstadoResultadosPayrollUpload carga quitada
     *
     * @throws EstadoResultadosImportException|EstadoResultadosLockedException
     */
    public function remove(Period $period, string $variant, ?int $userId): EstadoResultadosPayrollUpload
    {
        app(PeriodLockGuard::class)->assertUnlocked($period);
        if (! isset(EstadoResultadosPayrollUpload::VARIANTS[$variant])) {
            throw new EstadoResultadosImportException('Ranura no válida: elige «NOI fiscal» o «NOI».');
        }
        $label = self::variantLabel($variant);
        $lock = Cache::lock('estado_resultados:carga:'.$period->id.':'.self::SLOT.':'.$variant, 300);
        if (! $lock->get()) {
            throw new EstadoResultadosImportException('Ya hay una carga en curso del «'.$label.'» de corporativo de este periodo. Espera a que termine y vuelve a intentarlo.', [], [], 409);
        }
        try {
            return DB::transaction(function () use ($period, $variant, $label) {
                DB::table('periods')->where('id', $period->id)->lockForUpdate()->first();
                app(PeriodLockGuard::class)->assertUnlocked($period);
                $active = EstadoResultadosPayrollUpload::query()->active()
                    ->where('period_id', $period->id)->where('kind', self::SLOT)->where('variant', $variant)->lockForUpdate()->get();
                if ($active->isEmpty()) {
                    throw new EstadoResultadosImportException('El «'.$label.'» de corporativo no tiene archivo cargado en este periodo: no hay nada que quitar.', [], [], 404);
                }
                foreach ($active as $old) {
                    EstadoResultadosPayrollLine::query()->where('upload_id', $old->id)->delete();
                    $old->update(['status' => EstadoResultadosPayrollUpload::STATUS_REPLACED, 'superseded_at' => now(), 'superseded_by_upload_id' => null]);
                }

                return $active->first()->fresh();
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Cierra el intento de carga: guarda hasta 1000 errores (en bloques de 200) y actualiza
     * estado, ciclo de vida, mensaje y fechas (los valores null no se sobrescriben).
     *
     * @param  EstadoResultadosImportAttempt  $attempt  intento
     * @param  string  $status  completado | duplicado | rechazado
     * @param  string  $message  mensaje en español
     * @param  array  $errors  errores [{row, column, message}]
     * @param  string|null  $storedPath  ruta guardada del archivo (si se completó)
     */
    private function finish(EstadoResultadosImportAttempt $attempt, string $status, string $message, array $errors = [], ?string $storedPath = null): void
    {
        $now = now();
        foreach (array_chunk(array_slice($errors, 0, 1000), 200) as $chunk) {
            EstadoResultadosImportError::query()->insert(array_map(fn ($e) => [
                'attempt_id' => $attempt->id,
                'row_number' => $e['row'] ?? null,
                'column_name' => isset($e['column']) ? mb_substr((string) $e['column'], 0, 60) : null,
                'message' => mb_substr((string) $e['message'], 0, 2000),
                'created_at' => $now,
            ], $chunk));
        }
        $attempt->update(array_filter([
            'status' => $status,
            'lifecycle' => match ($status) {
                EstadoResultadosImportAttempt::COMPLETADO => 'validado',
                EstadoResultadosImportAttempt::DUPLICADO => 'duplicado',
                default => 'rechazado',
            },
            'validated_at' => $status === EstadoResultadosImportAttempt::COMPLETADO ? $now : null,
            'message' => mb_substr($message, 0, 2000),
            'errors_count' => count($errors),
            'stored_path' => $storedPath,
            'finished_at' => $now,
        ], fn ($v) => $v !== null));
    }

    /** Resumen público de una carga (para la tarjeta de Fuentes). */
    public static function payload(?EstadoResultadosPayrollUpload $u): ?array
    {
        if (! $u) {
            return null;
        }

        return [
            'id' => $u->id, 'name' => $u->original_name, 'hash' => $u->file_hash,
            'variant' => (string) ($u->variant ?? EstadoResultadosPayrollUpload::VARIANT_NOI),
            'variant_label' => self::variantLabel((string) ($u->variant ?? EstadoResultadosPayrollUpload::VARIANT_NOI)),
            'employees' => (int) $u->employees_count, 'lines' => (int) $u->lines_count,
            'total_percepciones' => number_format((float) $u->total_percepciones, 2, '.', ''),
            'total_deducciones' => number_format((float) $u->total_deducciones, 2, '.', ''),
            'warnings' => array_values(array_map(fn ($w) => is_array($w) ? (string) ($w['message'] ?? '') : (string) $w, (array) ($u->warnings ?? []))),
            'uploaded_by' => $u->uploader?->name,
            'uploaded_at' => $u->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
        ];
    }
}
