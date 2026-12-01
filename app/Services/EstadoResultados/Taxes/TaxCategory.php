<?php

namespace App\Services\EstadoResultados\Taxes;

/**
 * Categorías fiscales de un renglón del archivo de impuestos (fuente ÚNICA de etiquetas para
 * web, PDF y Excel).
 *
 * Naturaleza (qué hace cada categoría en el ER):
 *  - resultado  → ISR propio: el ÚNICO que puede alimentar la línea ISR (según el criterio aprobado).
 *  - retencion  → ISR / IVA retenido a terceros: obligación fiscal enterada; NO es gasto ni ISR propio
 *                 (el gasto ya está, bruto, en nómina / honorarios / renta).
 *  - iva        → IVA propio por enterar: flujo de IVA, no gasto del ER.
 *  - accesorio  → actualizaciones y recargos (renglón propio): aparte, nunca se suman al ISR.
 *  - otro       → otros impuestos: informativo.
 *  - pendiente  → sin regla: requiere clasificarse.
 */
final class TaxCategory
{
    public const ISR_PROPIO = 'isr_propio';

    public const ISR_RETENIDO = 'isr_retenido';

    public const IVA_RETENIDO = 'iva_retenido';

    public const IVA_PROPIO = 'iva_propio';

    public const ACTUALIZACIONES = 'actualizaciones';

    public const RECARGOS = 'recargos';

    public const OTROS = 'otros_impuestos';

    public const PENDIENTE = 'pendiente';

    /** key => [label, naturaleza, explicación corta] */
    public const META = [
        self::ISR_PROPIO => ['label' => 'ISR propio', 'nature' => 'resultado', 'explain' => 'ISR de la empresa: alimenta la línea ISR según el criterio aprobado.'],
        self::ISR_RETENIDO => ['label' => 'ISR retenido a terceros', 'nature' => 'retencion', 'explain' => 'Entero de ISR retenido (sueldos, honorarios/RESICO, arrendamiento): no es ISR propio ni gasto.'],
        self::IVA_RETENIDO => ['label' => 'IVA retenido', 'nature' => 'retencion', 'explain' => 'Entero de IVA retenido a terceros: obligación fiscal, no gasto.'],
        self::IVA_PROPIO => ['label' => 'IVA propio por enterar', 'nature' => 'iva', 'explain' => 'IVA a cargo de la empresa: flujo de IVA, no gasto del ER.'],
        self::ACTUALIZACIONES => ['label' => 'Actualizaciones', 'nature' => 'accesorio', 'explain' => 'Actualización fiscal: se muestra aparte, nunca se suma al ISR.'],
        self::RECARGOS => ['label' => 'Recargos', 'nature' => 'accesorio', 'explain' => 'Recargos fiscales: se muestran aparte, nunca se suman al ISR.'],
        self::OTROS => ['label' => 'Otros impuestos', 'nature' => 'otro', 'explain' => 'Otros impuestos (p. ej. sobre nómina): informativo.'],
        self::PENDIENTE => ['label' => 'Pendiente de clasificar', 'nature' => 'pendiente', 'explain' => 'Ninguna regla reconoce el concepto: clasifícalo una vez y se recordará.'],
    ];

    /** Orden de presentación. */
    public const ORDER = [self::ISR_PROPIO, self::ISR_RETENIDO, self::IVA_RETENIDO, self::IVA_PROPIO, self::ACTUALIZACIONES, self::RECARGOS, self::OTROS, self::PENDIENTE];

    /** ¿Existe la categoría? */
    public static function exists(string $key): bool
    {
        return isset(self::META[$key]);
    }

    /** Etiqueta de la categoría (la clave si no existe). */
    public static function label(string $key): string
    {
        return self::META[$key]['label'] ?? $key;
    }

    /** Naturaleza de la categoría (resultado | retencion | iva | accesorio | otro | pendiente). */
    public static function nature(string $key): string
    {
        return self::META[$key]['nature'] ?? 'pendiente';
    }

    /** Catálogo para la UI: [{key,label,nature,explain}]. */
    public static function catalog(): array
    {
        return array_map(fn ($k) => ['key' => $k] + self::META[$k], self::ORDER);
    }

    /** Categorías que se pueden elegir al clasificar (todas menos «pendiente»). */
    public static function assignable(): array
    {
        return array_values(array_filter(self::ORDER, fn ($k) => $k !== self::PENDIENTE));
    }
}
