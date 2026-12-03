<?php

namespace App\Models\EstadoResultados;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora append-only de cambios a los tipos de gasto e ingreso
 * (tabla `estado_resultados_concept_type_logs`).
 *
 * Cada fila registra una acción sobre un tipo (`type_id`): creado | editado | activado |
 * desactivado | borrado, con la foto antes (`before`) y después (`after`) y el usuario.
 * `type_id` no tiene llave foránea para conservar el historial aun si el tipo se borra.
 */
class EstadoResultadosConceptTypeLog extends Model
{
    /** Sin columna updated_at: la bitácora sólo se inserta. */
    public const UPDATED_AT = null;

    protected $table = 'estado_resultados_concept_type_logs';

    protected $guarded = ['id'];

    protected $casts = ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];

    /**
     * Usuario que realizó el cambio.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
