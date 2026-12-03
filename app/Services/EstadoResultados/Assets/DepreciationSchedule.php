<?php

namespace App\Services\EstadoResultados\Assets;

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\Period;
use App\Services\EstadoResultados\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Calendario de depreciación / amortización en LÍNEA RECTA, por mes calendario.
 *
 *  - Base = costo − valor residual; cuota mensual = base ÷ vida útil (meses), truncada a centavos.
 *  - El ÚLTIMO mes ajusta los centavos para que Σ cuotas = base exacta (10,000 ÷ 3 ⇒
 *    3,333.33 + 3,333.33 + 3,333.34).
 *  - Con baja (`disposed_at`) se reconoce hasta el mes de la baja inclusive; lo no reconocido
 *    queda como valor en libros al dar de baja (informativo, no entra a D&A).
 *  - Lo que cae en un periodo del ER = Σ cuotas de los meses del periodo (periodMonths()).
 *
 * Clase pura (sin BD): la usan AssetService (overlay, panel) y las pruebas.
 */
final class DepreciationSchedule
{
    /** Abreviaturas de mes en español. */
    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    /**
     * Calendario completo de un activo.
     *
     * @param  mixed  $cost  costo
     * @param  mixed  $residual  valor residual (≥ 0, menor que el costo)
     * @param  string  $startMonth  primer mes que se reconoce (Y-m)
     * @param  int  $months  vida útil en meses (≥ 1)
     * @param  string|null  $disposedMonth  mes de la baja (Y-m) o null
     * @return array{base:string, quota:string, start_month:string, end_month:string, last_month:string, rows: list<array{month:string, label:string, amount:string, accumulated:string, book_value:string, last:bool, disposed:bool}>, pending_at_disposal:?string}
     */
    public static function build(mixed $cost, mixed $residual, string $startMonth, int $months, ?string $disposedMonth = null): array
    {
        $months = max(1, $months);
        $costD = Money::of($cost);
        $base = $costD->minus(Money::of($residual));
        if ($base->isNegative()) {
            $base = BigDecimal::zero();
        }
        $quota = $base->dividedBy($months, 2, RoundingMode::DOWN);
        $start = CarbonImmutable::createFromFormat('!Y-m', $startMonth);
        $end = $start->addMonthsNoOverflow($months - 1)->format('Y-m');

        $rows = [];
        $acc = BigDecimal::zero();
        for ($i = 0; $i < $months; $i++) {
            $m = $start->addMonthsNoOverflow($i);
            $key = $m->format('Y-m');
            if ($disposedMonth !== null && $key > $disposedMonth) {
                break;
            }
            $last = $i === $months - 1;
            $amount = $last ? $base->minus($acc) : $quota;
            $acc = $acc->plus($amount);
            $rows[] = [
                'month' => $key,
                'label' => self::label($key),
                'amount' => Money::str2($amount),
                'accumulated' => Money::str2($acc),
                'book_value' => Money::str2($costD->minus($acc)),
                'last' => $last,
                'disposed' => $disposedMonth !== null && $key === $disposedMonth,
            ];
        }
        $lastRow = $rows === [] ? null : $rows[array_key_last($rows)];

        return [
            'base' => Money::str2($base),
            'quota' => Money::str2($quota),
            'start_month' => $startMonth,
            'end_month' => $end,
            'last_month' => $lastRow['month'] ?? $startMonth,
            'rows' => $rows,
            // Con baja antes del fin: lo que ya no se reconocerá (valor en libros menos residual).
            'pending_at_disposal' => $disposedMonth !== null && $disposedMonth < $end ? Money::str2($base->minus($acc)) : null,
        ];
    }

    /**
     * Calendario de un activo guardado.
     *
     * @return array<string,mixed> ver build()
     */
    public static function forAsset(EstadoResultadosAsset $asset): array
    {
        return self::build(
            $asset->cost,
            $asset->residual_value,
            $asset->start_date->format('Y-m'),
            (int) $asset->useful_life_months,
            $asset->status === EstadoResultadosAsset::BAJA && $asset->disposed_at ? $asset->disposed_at->format('Y-m') : null,
        );
    }

    /**
     * Meses calendario (Y-m) que reconoce un periodo del ER.
     *
     * Un periodo mensual con año/mes (p. ej. «Abril 2026», aunque sus fechas sean de 4 semanas:
     * 30-mar → 26-abr) reconoce SU mes de reporte: así cada mes cae en un solo periodo y nada
     * se duplica ni se pierde. Otros periodos: los meses cuyo día 1 cae dentro de sus fechas
     * (si ninguno, el mes de la fecha de inicio).
     *
     * @return list<string>
     */
    public static function periodMonths(Period $period): array
    {
        if ($period->type === 'monthly' && $period->year && $period->month) {
            return [sprintf('%04d-%02d', (int) $period->year, (int) $period->month)];
        }
        if (! $period->start_date || ! $period->end_date) {
            return [];
        }
        $out = [];
        $m = CarbonImmutable::parse($period->start_date)->startOfMonth();
        if ($m->lt(CarbonImmutable::parse($period->start_date)->startOfDay())) {
            $m = $m->addMonthNoOverflow();
        }
        $end = CarbonImmutable::parse($period->end_date)->endOfDay();
        while ($m->lte($end)) {
            $out[] = $m->format('Y-m');
            $m = $m->addMonthNoOverflow();
        }

        return $out !== [] ? $out : [CarbonImmutable::parse($period->start_date)->format('Y-m')];
    }

    /**
     * Σ de las cuotas del calendario en los meses indicados.
     *
     * @param  array<string,mixed>  $schedule  resultado de build()
     * @param  list<string>  $months  meses Y-m
     */
    public static function amountIn(array $schedule, array $months): BigDecimal
    {
        $set = array_flip($months);

        return Money::sum(array_map(fn ($r) => $r['amount'], array_filter($schedule['rows'], fn ($r) => isset($set[$r['month']]))));
    }

    /**
     * Fila del calendario al cierre del último mes indicado (acumulado y valor en libros a esa fecha).
     *
     * @param  array<string,mixed>  $schedule  resultado de build()
     * @param  string  $month  mes de corte Y-m
     * @return array{accumulated:string, book_value:string, months_elapsed:int}
     */
    public static function asOf(array $schedule, string $month, mixed $cost): array
    {
        $acc = '0.00';
        $n = 0;
        foreach ($schedule['rows'] as $r) {
            if ($r['month'] > $month) {
                break;
            }
            $acc = $r['accumulated'];
            $n++;
        }

        return ['accumulated' => $acc, 'book_value' => Money::str2(Money::of($cost)->minus(Money::of($acc))), 'months_elapsed' => $n];
    }

    /** «abr 2026» a partir de «2026-04». */
    public static function label(string $month): string
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return (self::MONTHS[$m - 1] ?? $month).' '.$y;
    }
}
