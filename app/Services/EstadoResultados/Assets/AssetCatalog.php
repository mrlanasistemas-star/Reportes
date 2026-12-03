<?php

namespace App\Services\EstadoResultados\Assets;

use App\Models\EstadoResultados\EstadoResultadosAsset;

/**
 * Catálogo ÚNICO de tipos y categorías de activos con su vida útil por defecto (02-dic-2026).
 *
 * Lo usan AssetClassifier (sugerencias), AssetService (validación) y la UI (el backend manda
 * este catálogo en el panel de «Activos (D&A)»; la UI no repite las vidas útiles).
 *  - depreciación: bienes TANGIBLES (se desgastan con el uso o el tiempo).
 *  - amortización: bienes INTANGIBLES (sistemas, software, licencias, desarrollos).
 */
final class AssetCatalog
{
    /** tipo ⇒ etiqueta y explicación de una línea. */
    public const KINDS = [
        EstadoResultadosAsset::DEPRECIACION => [
            'label' => 'Depreciación',
            'hint' => 'Bienes físicos que se desgastan: computadoras, celulares, vehículos, mobiliario, equipo.',
        ],
        EstadoResultadosAsset::AMORTIZACION => [
            'label' => 'Amortización',
            'hint' => 'Bienes intangibles: sistemas, software, licencias, desarrollos y plataformas.',
        ],
    ];

    /** categoría ⇒ etiqueta, tipo, vida útil por defecto (años) y ejemplos. */
    public const CATEGORIES = [
        'computo' => ['label' => 'Cómputo y celulares', 'kind' => EstadoResultadosAsset::DEPRECIACION, 'years' => 3, 'examples' => 'Computadoras, laptops, impresoras, celulares, tabletas'],
        'vehiculos' => ['label' => 'Vehículos y motos', 'kind' => EstadoResultadosAsset::DEPRECIACION, 'years' => 4, 'examples' => 'Autos, camionetas, motocicletas'],
        'mobiliario' => ['label' => 'Mobiliario de oficina', 'kind' => EstadoResultadosAsset::DEPRECIACION, 'years' => 10, 'examples' => 'Escritorios, sillas, archiveros, muebles'],
        'equipo' => ['label' => 'Otro equipo', 'kind' => EstadoResultadosAsset::DEPRECIACION, 'years' => 5, 'examples' => 'Aires acondicionados, cámaras, cajas fuertes, herramientas'],
        'sistemas' => ['label' => 'Sistemas y software', 'kind' => EstadoResultadosAsset::AMORTIZACION, 'years' => 3, 'examples' => 'Sistemas, software, licencias, desarrollos, plataformas, apps'],
        'otros_intangibles' => ['label' => 'Otros intangibles', 'kind' => EstadoResultadosAsset::AMORTIZACION, 'years' => 5, 'examples' => 'Marcas, derechos, gastos de instalación'],
    ];

    /** Vida útil máxima admitida (meses): 50 años. */
    public const MAX_LIFE_MONTHS = 600;

    /** ¿Existe la categoría y corresponde al tipo indicado? */
    public static function fits(string $category, string $kind): bool
    {
        return (self::CATEGORIES[$category]['kind'] ?? null) === $kind;
    }

    /** Etiqueta de la categoría (o la clave si no existe). */
    public static function categoryLabel(string $category): string
    {
        return self::CATEGORIES[$category]['label'] ?? $category;
    }

    /** Etiqueta del tipo (o la clave si no existe). */
    public static function kindLabel(string $kind): string
    {
        return self::KINDS[$kind]['label'] ?? $kind;
    }

    /**
     * Catálogo para la UI: listas ordenadas de tipos y categorías.
     *
     * @return array{kinds: list<array<string,string>>, categories: list<array<string,mixed>>, max_life_months:int}
     */
    public static function forUi(): array
    {
        return [
            'kinds' => array_map(fn ($k, $v) => ['key' => $k] + $v, array_keys(self::KINDS), self::KINDS),
            'categories' => array_map(fn ($k, $v) => ['key' => $k] + $v, array_keys(self::CATEGORIES), self::CATEGORIES),
            'max_life_months' => self::MAX_LIFE_MONTHS,
        ];
    }
}
