<?php

namespace App\Services\EstadoResultados\Taxes;

use App\Models\EstadoResultados\EstadoResultadosTaxRule;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de clasificación de impuestos por TEXTO del concepto (columna IMPUESTO).
 *
 * Dos capas, en este orden:
 *  1. Reglas agregadas por el usuario (tabla estado_resultados_tax_rules): ampliable sin
 *     reprogramar; se evalúan primero.
 *  2. Reglas base (DEFAULTS, en código): retenciones de IVA/ISR, ISR propio explícito, IVA propio,
 *     actualizaciones, recargos y otros impuestos.
 * Sin coincidencia ⇒ «pendiente». Un «ISR» a secas queda PENDIENTE a propósito: podría ser propio
 * o retenido y no se adivina.
 *
 * El texto se compara normalizado (mayúsculas, sin acentos, sólo letras/números y un espacio).
 */
final class TaxRuleCatalog
{
    /** Reglas base: [pattern (regex sobre el texto normalizado), category, label]. Orden = prioridad. */
    public const DEFAULTS = [
        ['code' => 'iva_retenido', 'pattern' => '\bRETENCION(ES)?\b.*\bIVA\b|\bIVA\b.*\bRETENID', 'category' => TaxCategory::IVA_RETENIDO, 'label' => 'Retención de IVA'],
        ['code' => 'isr_retenido', 'pattern' => '\bRETENCION(ES)?\b.*\bISR\b|\bISR\b.*\bRETENID|\bISR\b.*\b(SUELDOS|SALARIOS|ASIMILADOS|ARRENDAMIENTO|HONORARIOS|SERVICIOS? PROFESIONAL(ES)?|RESICO|DIVIDENDOS)\b', 'category' => TaxCategory::ISR_RETENIDO, 'label' => 'Retención de ISR a terceros'],
        ['code' => 'isr_propio', 'pattern' => '\bISR\b.*\b(PROPIO|PERSONAS? MORAL(ES)?|PROVISIONAL|ANUAL|DEL EJERCICIO)\b|\bPAGO PROVISIONAL\b.*\bISR\b', 'category' => TaxCategory::ISR_PROPIO, 'label' => 'ISR propio (provisional / anual)'],
        ['code' => 'iva_propio', 'pattern' => '\bIVA\b.*\b(PROPIO|A CARGO|POR PAGAR|POR ENTERAR|MENSUAL|DEFINITIVO)\b|\bPAGO DEFINITIVO\b.*\bIVA\b', 'category' => TaxCategory::IVA_PROPIO, 'label' => 'IVA propio por enterar'],
        ['code' => 'actualizaciones', 'pattern' => '^ACTUALIZACION(ES)?$', 'category' => TaxCategory::ACTUALIZACIONES, 'label' => 'Actualizaciones'],
        ['code' => 'recargos', 'pattern' => '^RECARGOS?$', 'category' => TaxCategory::RECARGOS, 'label' => 'Recargos'],
        ['code' => 'otros', 'pattern' => '\b(ISN|IMPUESTO SOBRE NOMINAS?|IMPUESTO ESTATAL|PREDIAL|TENENCIA|REFRENDO|IEPS)\b', 'category' => TaxCategory::OTROS, 'label' => 'Otros impuestos'],
    ];

    /** Tipos de coincidencia de una regla del usuario. */
    public const MATCH_TYPES = ['contiene', 'exacto', 'regex'];

    /** Reglas del usuario memorizadas (por instancia). */
    private ?array $userRules = null;

    /** Texto normalizado: mayúsculas, sin acentos, sólo letras/números separados por un espacio. */
    public static function normalize(?string $text): string
    {
        $t = mb_strtoupper(trim((string) $text));
        $t = strtr($t, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $t = preg_replace('/[^A-Z0-9]+/u', ' ', $t) ?? $t;

        return trim(preg_replace('/\s+/', ' ', $t) ?? $t);
    }

    /** ¿Existe la tabla de reglas del usuario? */
    public static function available(): bool
    {
        return Schema::hasTable('estado_resultados_tax_rules');
    }

    /** Olvida las reglas memorizadas (tras agregar una). */
    public function refresh(): void
    {
        $this->userRules = null;
    }

    /**
     * Clasifica un concepto.
     *
     * @param  string  $concept  texto del concepto (crudo o normalizado)
     * @return array{category:string, source:string, rule_id:?int, rule_code:?string, label:?string}
     *                                                                                               source = usuario | base | ninguna
     */
    public function classify(string $concept): array
    {
        $norm = self::normalize($concept);
        foreach ($this->userRules() as $r) {
            if (self::matches($r['match_type'], $r['pattern'], $norm)) {
                return ['category' => $r['category'], 'source' => 'usuario', 'rule_id' => $r['id'], 'rule_code' => null, 'label' => $r['label']];
            }
        }
        foreach (self::DEFAULTS as $d) {
            if (preg_match('/'.$d['pattern'].'/u', $norm) === 1) {
                return ['category' => $d['category'], 'source' => 'base', 'rule_id' => null, 'rule_code' => $d['code'], 'label' => $d['label']];
            }
        }

        return ['category' => TaxCategory::PENDIENTE, 'source' => 'ninguna', 'rule_id' => null, 'rule_code' => null, 'label' => null];
    }

    /**
     * ¿El texto normalizado cumple la regla?
     *
     * @param  string  $type  contiene | exacto | regex
     * @param  string  $pattern  patrón (para contiene/exacto se normaliza)
     * @param  string  $norm  texto ya normalizado
     */
    public static function matches(string $type, string $pattern, string $norm): bool
    {
        return match ($type) {
            'exacto' => $norm === self::normalize($pattern),
            'regex' => @preg_match('/'.str_replace('/', '\/', $pattern).'/u', $norm) === 1,
            default => ($p = self::normalize($pattern)) !== '' && str_contains(' '.$norm.' ', ' '.$p.' '),
        };
    }

    /**
     * Reglas activas del usuario, por prioridad.
     *
     * @return list<array{id:int, pattern:string, match_type:string, category:string, label:?string}>
     */
    public function userRules(): array
    {
        if ($this->userRules !== null) {
            return $this->userRules;
        }
        if (! self::available()) {
            return $this->userRules = [];
        }

        return $this->userRules = EstadoResultadosTaxRule::query()->where('active', true)
            ->orderBy('priority')->orderBy('id')->get()
            ->filter(fn ($r) => TaxCategory::exists($r->category))
            ->map(fn ($r) => ['id' => (int) $r->id, 'pattern' => (string) $r->pattern, 'match_type' => (string) $r->match_type, 'category' => (string) $r->category, 'label' => $r->label])
            ->values()->all();
    }

    /**
     * Catálogo completo para la UI: reglas del usuario + reglas base.
     *
     * @return list<array<string,mixed>>
     */
    public function catalog(): array
    {
        $user = array_map(fn ($r) => $r + ['source' => 'usuario', 'category_label' => TaxCategory::label($r['category'])], $this->userRules());
        $base = array_map(fn ($d) => ['id' => null, 'pattern' => $d['pattern'], 'match_type' => 'regex', 'category' => $d['category'], 'label' => $d['label'], 'source' => 'base', 'category_label' => TaxCategory::label($d['category'])], self::DEFAULTS);

        return array_merge($user, $base);
    }

    /** Firma del catálogo del usuario (para la firma de insumos). */
    public function signature(): array
    {
        return array_map(fn ($r) => [$r['id'], $r['match_type'], $r['pattern'], $r['category']], $this->userRules());
    }
}
