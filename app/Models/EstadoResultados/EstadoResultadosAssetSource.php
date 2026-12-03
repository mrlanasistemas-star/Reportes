<?php

namespace App\Models\EstadoResultados;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Movimiento bancario CAPEX ligado a un activo (tabla `estado_resultados_asset_sources`).
 *
 * Clave ÚNICA `movement_fingerprint`: un movimiento sólo puede pagar un activo. Guarda el
 * periodo, el importe y una descripción del movimiento al momento de ligarlo (evidencia).
 */
class EstadoResultadosAssetSource extends Model
{
    protected $table = 'estado_resultados_asset_sources';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'movement_date' => 'date',
    ];

    /** Activo al que pertenece. */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(EstadoResultadosAsset::class, 'asset_id')->withTrashed();
    }
}
