<?php

namespace App\Models\EstadoResultados;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tipo de gasto o ingreso del Estado de Resultados (global, administrado por el usuario):
 * «Software y suscripciones», «Publicidad», «Intereses bancarios cobrados»…
 * La lógica (validación, bitácora, propagación del tratamiento) vive en ConceptTypeService.
 *
 * Tabla `estado_resultados_concept_types` (con borrado lógico). Columnas clave:
 *  - `name`: nombre del tipo (es el nombre de la línea del ER cuando un movimiento lo usa).
 *  - `kind`: gasto | ingreso | otro (sólo para agrupar en pantalla).
 *  - `treatment`: tratamiento/sección del ER al que va (Treatment::ASSIGNABLE).
 *  - `description`, `color`, `icon`, `sort`: presentación; `active`: si se ofrece al clasificar.
 */
class EstadoResultadosConceptType extends Model
{
    use SoftDeletes;

    protected $table = 'estado_resultados_concept_types';

    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'sort' => 'integer',
    ];

    /**
     * Usuario que creó el tipo (columna `created_by`).
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Usuario que editó por última vez el tipo (columna `updated_by`).
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
