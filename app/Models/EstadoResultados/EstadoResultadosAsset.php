<?php

namespace App\Models\EstadoResultados;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Activo del Estado de Resultados (tabla `estado_resultados_assets`, 02-dic-2026).
 *
 * Su costo (menos el valor residual) se reconoce en línea recta durante `useful_life_months`
 * meses a partir de `start_date` (día 1 del primer mes): depreciación si es tangible
 * (`kind` = depreciacion) o amortización si es intangible (`kind` = amortizacion).
 *  - `status`: activo | baja (con `disposed_at`: se reconoce hasta el mes de la baja).
 *  - `sources`: movimientos bancarios CAPEX que lo pagaron (pueden ser varios o ninguno).
 *
 * Lo administra App\Services\EstadoResultados\Assets\AssetService; el calendario mes a mes lo
 * calcula DepreciationSchedule.
 */
class EstadoResultadosAsset extends Model
{
    use SoftDeletes;

    public const DEPRECIACION = 'depreciacion';

    public const AMORTIZACION = 'amortizacion';

    public const ACTIVO = 'activo';

    public const BAJA = 'baja';

    protected $table = 'estado_resultados_assets';

    protected $guarded = ['id'];

    protected $casts = [
        'cost' => 'decimal:2',
        'residual_value' => 'decimal:2',
        'start_date' => 'date',
        'disposed_at' => 'date',
        'useful_life_months' => 'integer',
    ];

    /** Movimientos bancarios ligados al activo. */
    public function sources(): HasMany
    {
        return $this->hasMany(EstadoResultadosAssetSource::class, 'asset_id');
    }

    /** Bitácora del activo (más reciente primero). */
    public function logs(): HasMany
    {
        return $this->hasMany(EstadoResultadosAssetLog::class, 'asset_id')->orderByDesc('id');
    }

    /** Usuario que lo registró. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Usuario del último cambio. */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
