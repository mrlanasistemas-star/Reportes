<?php

namespace App\Services\EstadoResultados\FinancialExpenses;

use App\Models\EstadoResultados\EstadoResultadosCredit;
use Illuminate\Support\Facades\Schema;

/**
 * POLÍTICA DE RECONOCIMIENTO del costo financiero de cada crédito (01-dic-2026). Explícita,
 * por crédito y por componente (interés / comisión), y AUDITABLE (quién y cuándo la aprobó).
 *
 * Bases de reconocimiento de un componente en el resultado financiero (entre EBIT y EBT):
 *  - programado: devengo según la tabla: Σ del componente de las cuotas cuya FECHA PROGRAMADA cae
 *    dentro del rango exacto del periodo (start_date..end_date). Sin evidencia de pago al acreedor
 *    el importe es PRELIMINAR y se muestra la diferencia contra lo pagado.
 *  - pagado: sólo las cuotas del periodo con pago al acreedor CONCILIADO en banco (conciliado,
 *    atrasado o adelantado). Lo no pagado queda como «pendiente» (no se reconoce).
 *  - excluir: el componente se muestra INFORMATIVO y no toca el EBT.
 *
 * Origen de la política: columnas del crédito (migración 2026_12_01_000101). Si el crédito no la
 * tiene (BD sin migrar o valor nulo): interés ⇒ programado; comisión ⇒ programado sólo si el
 * global `gastos_financieros.comisiones_en_resultado_financiero` está activo, si no ⇒ excluir.
 * Así el global ya no decide «a ciegas» por todos los créditos: sólo es el respaldo.
 *
 * Estado: pendiente_aprobar (default, el importe del EBT se marca preliminar) | aprobada.
 * NUNCA se reconoce capital ni IVA (el IVA de comisiones/intereses va separado).
 */
final class CreditRecognitionPolicy
{
    public const PROGRAMADO = 'programado';

    public const PAGADO = 'pagado';

    public const EXCLUIR = 'excluir';

    public const BASES = [self::PROGRAMADO, self::PAGADO, self::EXCLUIR];

    public const PENDIENTE = 'pendiente_aprobar';

    public const APROBADA = 'aprobada';

    public const STATUSES = [self::PENDIENTE, self::APROBADA];

    /** Rótulos cortos (web, PDF, Excel). */
    public const LABELS = [
        self::PROGRAMADO => 'Devengo por calendario',
        self::PAGADO => 'Al pago conciliado',
        self::EXCLUIR => 'Informativa (no afecta EBT)',
    ];

    public const STATUS_LABELS = [
        self::PENDIENTE => 'Pendiente de aprobar',
        self::APROBADA => 'Aprobada',
    ];

    /**
     * ¿Ya corrió la migración de políticas (2026_12_01_000101)?
     */
    public static function migrated(): bool
    {
        static $ok = null;
        if (app()->runningUnitTests()) {
            return Schema::hasTable('estado_resultados_credits') && Schema::hasColumn('estado_resultados_credits', 'commission_policy');
        }

        return $ok ??= Schema::hasTable('estado_resultados_credits') && Schema::hasColumn('estado_resultados_credits', 'commission_policy');
    }

    /**
     * Política vigente del crédito.
     *
     * @return array{interest:string, commission:string, status:string, status_label:string, source:string,
     *   interest_label:string, commission_label:string, approved_by:?int, approved_at:?string, notes:?string}
     */
    public static function for(EstadoResultadosCredit $credit): array
    {
        $globalCommission = (bool) config('estado_resultados.gastos_financieros.comisiones_en_resultado_financiero', false);
        $fallbackCommission = $globalCommission ? self::PROGRAMADO : self::EXCLUIR;
        $migrated = self::migrated();
        $interest = $migrated ? self::normalize($credit->interest_policy ?? null) : null;
        $commission = $migrated ? self::normalize($credit->commission_policy ?? null) : null;
        $source = ($interest !== null || $commission !== null) ? 'credito' : 'configuracion';
        $interest ??= self::PROGRAMADO;
        $commission ??= $fallbackCommission;
        $status = $migrated && in_array($credit->policy_status ?? null, self::STATUSES, true) ? $credit->policy_status : self::PENDIENTE;

        return [
            'interest' => $interest,
            'commission' => $commission,
            'interest_label' => self::LABELS[$interest],
            'commission_label' => self::LABELS[$commission],
            'status' => $status,
            'status_label' => self::STATUS_LABELS[$status],
            'source' => $source,
            'approved_by' => $migrated ? ($credit->policy_approved_by ?? null) : null,
            'approved_at' => $migrated && ($credit->policy_approved_at ?? null) ? (string) $credit->policy_approved_at : null,
            'notes' => $migrated ? ($credit->policy_notes ?? null) : null,
        ];
    }

    /** Base del componente (interest | commission). */
    public static function basis(array $policy, string $field): string
    {
        return $field === 'commission' ? $policy['commission'] : $policy['interest'];
    }

    /** ¿El componente entra al resultado financiero (EBT)? */
    public static function inResult(array $policy, string $field): bool
    {
        return self::basis($policy, $field) !== self::EXCLUIR;
    }

    private static function normalize(mixed $v): ?string
    {
        $v = is_string($v) ? trim(mb_strtolower($v)) : null;

        return in_array($v, self::BASES, true) ? $v : null;
    }
}
