<?php

namespace App\Models\EstadoResultados;

use Illuminate\Database\Eloquent\Model;

/**
 * Regla AGREGADA por el usuario al catálogo de clasificación de impuestos
 * (tabla `estado_resultados_tax_rules`). Las reglas base viven en código
 * (TaxRuleCatalog::DEFAULTS); las de esta tabla se evalúan primero.
 */
class EstadoResultadosTaxRule extends Model
{
    protected $table = 'estado_resultados_tax_rules';

    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];
}
