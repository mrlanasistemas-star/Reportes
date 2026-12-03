<?php

namespace App\Services\EstadoResultados\Assets;

use Illuminate\Support\Str;

/**
 * Sugiere tipo, categoría y vida útil de un activo a partir del texto del movimiento bancario
 * (concepto, observaciones, beneficiario). Busca palabras completas, sin acentos ni mayúsculas.
 * Sin pista ⇒ null: el usuario decide. Las vidas útiles salen de AssetCatalog::CATEGORIES.
 */
final class AssetClassifier
{
    /** categoría ⇒ palabras clave (en orden de prioridad de categoría). */
    private const KEYWORDS = [
        'computo' => ['COMPUTADORA', 'COMPUTADORAS', 'COMPUTO', 'LAPTOP', 'LAPTOPS', 'LAP', 'PC', 'MACBOOK', 'IMPRESORA', 'IMPRESORAS', 'MULTIFUNCIONAL', 'MONITOR', 'CELULAR', 'CELULARES', 'IPHONE', 'SMARTPHONE', 'TABLET', 'TABLETA', 'IPAD', 'SERVIDOR'],
        'vehiculos' => ['AUTO', 'AUTOMOVIL', 'VEHICULO', 'VEHICULOS', 'MOTO', 'MOTOS', 'MOTOCICLETA', 'MOTOCICLETAS', 'CAMIONETA', 'CARRO', 'COCHE'],
        'mobiliario' => ['MUEBLE', 'MUEBLES', 'ESCRITORIO', 'ESCRITORIOS', 'SILLA', 'SILLAS', 'MOBILIARIO', 'ARCHIVERO', 'LIBRERO', 'ANAQUEL'],
        'equipo' => ['MINISPLIT', 'CLIMA', 'CLIMAS', 'CAMARA', 'CAMARAS', 'CCTV', 'CAJA FUERTE', 'AIRE ACONDICIONADO', 'CHECADOR'],
        'sistemas' => ['SISTEMA', 'SISTEMAS', 'SOFTWARE', 'LICENCIA', 'LICENCIAS', 'DESARROLLO', 'PLATAFORMA', 'APP', 'APLICACION'],
    ];

    /**
     * Sugerencia para los textos dados (el primero que coincide gana, por prioridad de categoría).
     *
     * @param  list<string|null>  $texts  concepto, observaciones, beneficiario…
     * @return array{kind:string, category:string, category_label:string, years:int, keyword:string}|null
     */
    public function suggest(array $texts): ?array
    {
        $hay = ' '.preg_replace('/[^A-Z0-9]+/', ' ', Str::upper(Str::ascii(implode(' ', array_filter($texts))))).' ';
        if (trim($hay) === '') {
            return null;
        }
        foreach (self::KEYWORDS as $category => $words) {
            foreach ($words as $w) {
                if (str_contains($hay, ' '.$w.' ')) {
                    $meta = AssetCatalog::CATEGORIES[$category];

                    return [
                        'kind' => $meta['kind'],
                        'category' => $category,
                        'category_label' => $meta['label'],
                        'years' => $meta['years'],
                        'keyword' => $w,
                    ];
                }
            }
        }

        return null;
    }
}
