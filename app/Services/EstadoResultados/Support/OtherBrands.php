<?php

namespace App\Services\EstadoResultados\Support;

use Illuminate\Support\Str;

/**
 * Otras marcas / razones sociales a las que Mr. Lana les presta dinero (22-dic-2026). Su gasto no
 * es de Mr. Lana: se muestra como «Préstamos a otras marcas · <marca>», después de la utilidad.
 */
final class OtherBrands
{
    /** patrón (texto en mayúsculas, sin acentos) ⇒ nombre que se muestra. */
    private const PATTERNS = [
        '/KINICH/' => 'Kinich',
        '/ITZAMARK/' => 'Itzamarketing',
        '/FINISH(ER)? LEGACY/' => 'Finish Legacy',
    ];

    /** Marca que menciona el texto; null si ninguna. */
    public static function of(?string ...$texts): ?string
    {
        $hay = mb_strtoupper(Str::ascii(implode(' ', array_filter($texts))));
        foreach (self::PATTERNS as $pattern => $name) {
            if (preg_match($pattern, $hay) === 1) {
                return $name;
            }
        }

        return null;
    }
}
