<?php

namespace App\Models\EstadoResultados;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora append-only de un activo (tabla `estado_resultados_asset_logs`).
 *
 * `action`: alta | edicion | baja | reactivacion | eliminacion | ligar. `before`/`after` guardan
 * los datos relevantes del activo antes y después del cambio. Sólo tiene `created_at`.
 */
class EstadoResultadosAssetLog extends Model
{
    /** Sin columna updated_at: la bitácora sólo se inserta, nunca se actualiza. */
    public const UPDATED_AT = null;

    protected $table = 'estado_resultados_asset_logs';

    protected $guarded = ['id'];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'created_at' => 'datetime',
    ];

    /** Usuario que hizo el cambio. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
