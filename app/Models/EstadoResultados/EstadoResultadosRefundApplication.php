<?php

namespace App\Models\EstadoResultados;

use Illuminate\Database\Eloquent\Model;

/**
 * Aplicación de una devolución de requisición (tabla `estado_resultados_refund_applications`).
 *
 * Una fila por movimiento bancario (clave única `movement_fingerprint`): impide aplicar dos veces
 * la misma devolución y guarda la evidencia de la decisión.
 *  - `status`: aplicada (reduce el gasto una vez) | informativa (el ERP ya la descontó) |
 *    revision (falta un dato; ver `missing`) | anulada (el movimiento ya no existe).
 *  - `scenario`: erp_neteado | erp_bruto | devolucion_total | varias_devoluciones | banco |
 *    sin_folio | sin_gasto | varios_candidatos | sin_desglose | ajuste_erp_distinto |
 *    acumulado_excede | periodo_aprobado | gasto_no_reconocido | gasto_otro_periodo | manual.
 *  - `origin`: auto (regla segura al procesar) | manual (clasificación de una persona).
 */
class EstadoResultadosRefundApplication extends Model
{
    public const APLICADA = 'aplicada';

    public const INFORMATIVA = 'informativa';

    public const REVISION = 'revision';

    public const ANULADA = 'anulada';

    protected $table = 'estado_resultados_refund_applications';

    protected $guarded = ['id'];

    protected $casts = [
        'evidence' => 'array',
        'movement_date' => 'date',
        'applied_at' => 'datetime',
        'refund_amount' => 'decimal:2',
        'applied_amount' => 'decimal:2',
        'target_amount' => 'decimal:2',
    ];
}
