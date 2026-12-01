<?php

namespace App\Models\EstadoResultados;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Carga del archivo de impuestos pagados (tabla `estado_resultados_tax_uploads`).
 *
 * Bitácora: archivo original (`stored_path`, `file_hash`), quién y cuándo, totales leídos y modo
 * (`sustituir` = reemplaza a las cargas vigentes; `agregar` = suma renglones nuevos sin repetir
 * los que ya cuentan). Las cargas `sustituida` se conservan como historial.
 */
class EstadoResultadosTaxUpload extends Model
{
    protected $table = 'estado_resultados_tax_uploads';

    protected $guarded = ['id'];

    /** Carga cuyos renglones cuentan. */
    public const VIGENTE = 'vigente';

    /** Carga reemplazada (sólo historial). */
    public const SUSTITUIDA = 'sustituida';

    /** Modo de carga: el archivo reemplaza a lo vigente. */
    public const MODO_SUSTITUIR = 'sustituir';

    /** Modo de carga: sólo se agregan renglones que no estaban. */
    public const MODO_AGREGAR = 'agregar';

    protected $casts = [
        'first_payment_date' => 'date',
        'last_payment_date' => 'date',
        'column_map' => 'array',
        'warnings' => 'array',
        'total_principal' => 'decimal:2',
        'total_update' => 'decimal:2',
        'total_surcharge' => 'decimal:2',
        'total_paid' => 'decimal:2',
        'superseded_at' => 'datetime',
    ];

    /** Renglones leídos de esta carga. */
    public function rows(): HasMany
    {
        return $this->hasMany(EstadoResultadosTaxRow::class, 'upload_id');
    }

    /** Usuario que subió el archivo. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
