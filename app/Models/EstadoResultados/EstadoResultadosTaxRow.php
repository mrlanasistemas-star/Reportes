<?php

namespace App\Models\EstadoResultados;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Renglón del archivo de impuestos pagados (tabla `estado_resultados_tax_rows`).
 *
 * Datos del archivo: concepto (`concept_raw` / `concept_normalized`), MES tal cual (`month_raw`),
 * fecha real de pago, impuesto (principal), actualización, recargos y total pagado.
 * Periodo fiscal (`fiscal_period` YYYY-MM) con estado sugerido | fijado | desconocido: nunca se
 * inventa; el usuario puede fijarlo. La clasificación se calcula con el catálogo (TaxRuleCatalog);
 * `category_manual` sólo aplica a renglones que ninguna regla clasifica.
 * `duplicate_of_row_id` ≠ null ⇒ copia de un renglón que ya cuenta (no suma).
 */
class EstadoResultadosTaxRow extends Model
{
    protected $table = 'estado_resultados_tax_rows';

    protected $guarded = ['id'];

    public const FISCAL_SUGERIDO = 'sugerido';

    public const FISCAL_FIJADO = 'fijado';

    public const FISCAL_DESCONOCIDO = 'desconocido';

    protected $casts = [
        'payment_date' => 'date:Y-m-d',
        'principal' => 'decimal:2',
        'update_amount' => 'decimal:2',
        'surcharge' => 'decimal:2',
        'total_paid' => 'decimal:2',
        'category_set_at' => 'datetime',
        'fiscal_set_at' => 'datetime',
    ];

    /** Carga a la que pertenece. */
    public function upload(): BelongsTo
    {
        return $this->belongsTo(EstadoResultadosTaxUpload::class, 'upload_id');
    }
}
