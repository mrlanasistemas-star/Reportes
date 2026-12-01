<?php

namespace App\Services\EstadoResultados\Control;

use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Support\Str;

/**
 * Indicadores de la pantalla «Conciliación de movimientos» (01-dic-2026). Funciones puras sobre
 * los items del dataset: cada item recibe etiquetas (`conciliation_tags`) y el resumen cuenta e
 * importa por etiqueta, con el MISMO criterio que el filtro de la tabla (la UI filtra por la
 * etiqueta: el número del indicador = filas que muestra).
 *
 * Devoluciones de requisiciones (estado efectivo, ya con clasificaciones manuales):
 *   dev_identificada — abono de devolución dentro del periodo;
 *   dev_aplicada     — reduce un gasto del ER (una sola vez);
 *   dev_erp          — el ERP ya la descontó: conciliada e informativa (ajuste $0);
 *   dev_ambigua      — en revisión (falta un dato);
 *   dev_fuera        — resuelta sin reducir gasto (p. ej. cuenta por cobrar).
 * Créditos: aport_lerom / aport_bbva (aportaciones de sucursales), pago_acreedor (pago al
 * acreedor), pago_sin_conciliar (pago a acreedor sin clasificar). Impuestos: impuesto_pendiente
 * (punto de extensión: hoy por regla o texto fiscal en pendientes; el importador de impuestos
 * puede marcar sus reglas con prefijo «impuesto»).
 */
final class ConciliationIndicators
{
    /** Orden y etiquetas de los indicadores (la UI usa la misma clave como filtro `ind:<clave>`). */
    public const LABELS = [
        'dev_identificada' => 'Devoluciones identificadas',
        'dev_aplicada' => 'Devoluciones aplicadas',
        'dev_erp' => 'Ya consideradas en ERP',
        'dev_ambigua' => 'Devoluciones en revisión',
        'aport_lerom' => 'Aportaciones LEROM',
        'aport_bbva' => 'Aportaciones BBVA',
        'pago_acreedor' => 'Pagos a acreedores',
        'pago_sin_conciliar' => 'Pagos sin conciliar',
        'impuesto_pendiente' => 'Impuestos por clasificar',
    ];

    /** Reglas del clasificador que marcan devoluciones/reembolsos de gasto. */
    public const REFUND_RULES = [
        'devolucion_req_aplicada', 'devolucion_req_erp_neteada', 'devolucion_req_revision',
        'reembolso_vinculado', 'reembolso_sin_vinculo', 'reembolso_ambiguo', 'reembolso_gasto_radiografia',
    ];

    /** Patrón fiscal para pendientes (extensión mientras el importador de impuestos no marque reglas). */
    private const TAX_PATTERN = '/\b(SAT|ISR|IVA|IMPUESTOS?|TESOFE|DECLARACION|ENTERO)\b/';

    /**
     * ¿El item es una devolución/reembolso de gasto del periodo?
     *
     * @param  array  $i  item interno (con impact)
     */
    public static function isRefund(array $i): bool
    {
        return ($i['source'] ?? null) === 'banco' && ($i['in_period'] ?? false) && Money::of($i['abono'] ?? 0)->isPositive()
            && (($i['refund'] ?? null) !== null || in_array($i['rule_code'] ?? null, self::REFUND_RULES, true));
    }

    /**
     * Estado efectivo de una devolución: aplicada | erp | ambigua | fuera (null si no es devolución).
     *
     * @param  array  $i  item interno (con impact)
     */
    public static function refundState(array $i): ?string
    {
        if (! self::isRefund($i)) {
            return null;
        }

        return match (true) {
            $i['treatment'] === T::PENDIENTE => 'ambigua',
            (bool) ($i['impact']['included'] ?? false) => 'aplicada',
            in_array($i['treatment'], [T::CONCILIADO_ERP, T::YA_CONSIDERADO], true) => 'erp',
            default => 'fuera',
        };
    }

    /**
     * Etiquetas de indicador del item (puede tener varias, p. ej. identificada + aplicada).
     *
     * @param  array  $i  item interno (con impact)
     * @return list<string>
     */
    public static function tags(array $i): array
    {
        $tags = [];
        if ($state = self::refundState($i)) {
            $tags[] = 'dev_identificada';
            $tags[] = 'dev_'.$state;
        }
        if (($i['source'] ?? null) !== 'banco' || ! ($i['in_period'] ?? false)) {
            return $tags;
        }
        $rule = (string) ($i['rule_code'] ?? '');
        $text = mb_strtoupper(Str::ascii(($i['concept'] ?? '').' '.($i['rule_reason'] ?? '').' '.($i['observations'] ?? '')));
        if (in_array($rule, MovementControlService::CREDIT_CONTRIBUTION_RULES, true)) {
            if (str_contains($text, 'LEROM')) {
                $tags[] = 'aport_lerom';
            }
            if (str_contains($text, 'BBVA')) {
                $tags[] = 'aport_bbva';
            }
        }
        $creditor = $rule === 'servicio_deuda' || ($i['override']['treatment'] ?? null) === T::CAPITAL_DEUDA;
        if ($creditor) {
            $tags[] = 'pago_acreedor';
        }
        if ($i['treatment'] === T::PENDIENTE && Money::of($i['cargo'] ?? 0)->isPositive()
            && (($i['suggested_treatment'] ?? null) === T::CAPITAL_DEUDA || $rule === 'servicio_deuda')) {
            $tags[] = 'pago_sin_conciliar';
        }
        if ($i['treatment'] === T::PENDIENTE && (str_starts_with($rule, 'impuesto') || preg_match(self::TAX_PATTERN, mb_strtoupper(Str::ascii((string) ($i['concept'] ?? '')))) === 1)) {
            $tags[] = 'impuesto_pendiente';
        }

        return $tags;
    }

    /**
     * Agrega al indicador «impuestos por clasificar» los renglones del archivo de impuestos del
     * periodo que siguen sin categoría (`taxes.pending_classification`; null en vista de sucursal
     * o sin importador ⇒ sin cambio). `tax_rows` = cuántos vienen del archivo (no filtran la tabla).
     *
     * @param  list<array>  $indicators  salida de build()
     * @param  array|null  $taxes  bloque `taxes` del dataset
     * @return list<array>
     */
    public static function withTaxes(array $indicators, ?array $taxes): array
    {
        $rows = (int) ($taxes['pending_classification'] ?? 0);

        return array_map(fn ($i) => $i['key'] === 'impuesto_pendiente'
            ? ['count' => $i['count'] + $rows, 'tax_rows' => $rows] + $i
            : $i, $indicators);
    }

    /**
     * Conteo e importe bruto por indicador (mismo criterio que las etiquetas).
     *
     * @param  list<array>  $items  items internos con conciliation_tags (o se calculan)
     * @return list<array{key:string, label:string, count:int, amount:string}>
     */
    public static function build(array $items): array
    {
        $acc = array_fill_keys(array_keys(self::LABELS), ['count' => 0, 'amount' => Money::zero()]);
        foreach ($items as $i) {
            foreach ($i['conciliation_tags'] ?? self::tags($i) as $tag) {
                if (isset($acc[$tag])) {
                    $acc[$tag]['count']++;
                    $acc[$tag]['amount'] = $acc[$tag]['amount']->plus(Money::of($i['cargo'] ?? 0)->plus(Money::of($i['abono'] ?? 0)));
                }
            }
        }

        return array_map(fn ($k) => ['key' => $k, 'label' => self::LABELS[$k], 'count' => $acc[$k]['count'], 'amount' => Money::str2($acc[$k]['amount'])], array_keys(self::LABELS));
    }
}
