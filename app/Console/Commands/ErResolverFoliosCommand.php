<?php

namespace App\Console\Commands;

use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Classification\ErpOutsideClassifier;
use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\PeriodDataIds;
use App\Services\EstadoResultados\Reconciliation\ErpExpenseRepository;
use App\Services\EstadoResultados\Support\OtherBrands;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Resuelve de un golpe los pendientes de banco que chocan con el ERP (22-dic-2026).
 *
 * El ERP ya cuenta la requisición COMPLETA, así que sus pagos en partes no se vuelven a sumar:
 *  - pagos del folio ≤ requisición ⇒ «Ya considerado»; un pago de más ⇒ gasto (si ese importe no está en otra requisición);
 *  - devolución de una requisición pagada completa ⇒ reduce ese gasto; sin requisición ni pago ⇒ recuperable;
 *  - sin folio pero igual a un registro del ERP: si es de la misma marca o de DG ⇒ «Ya considerado»;
 *    si el ERP habla de otra cosa ⇒ su clasificación propia (otra marca / Gastos DG).
 * Lo demás se queda pendiente y se explica.
 *
 *   php artisan er:resolver-folios
 *   php artisan er:resolver-folios --aplicar
 */
class ErResolverFoliosCommand extends Command
{
    protected $signature = 'er:resolver-folios
        {--period=* : ID(s) de periodo a resolver; sin esto, todos los no aprobados}
        {--aplicar : Guarda (sin esto sólo es vista previa)}
        {--usuario= : ID del usuario que queda en la bitácora}';

    protected $description = 'Resuelve pendientes con folio o posible duplicado del ERP sin contar dos veces.';

    public function handle(BulkClassificationService $bulk, ErpExpenseRepository $erp, PeriodDataIds $dataIds, ErpOutsideClassifier $erpClassifier, ClassificationService $classifications): int
    {
        $data = $bulk->load(); // todos los meses: un folio puede pagarse en varios
        $only = array_map('intval', (array) $this->option('period'));

        $erpByFp = [];
        foreach ($data['periods'] as $p) {
            foreach ($erp->forDataIds($dataIds->for($p)) as $e) {
                $erpByFp[$e['fingerprint']] = $e;
            }
        }
        $bank = [];
        foreach ($data['rows'] as $r) {
            if ($r['source'] === 'banco' && ($folio = BulkClassificationService::folioOf($r)) !== null) {
                $bank[$folio][] = $r;
            }
        }
        $pending = array_filter($data['rows'], fn ($r) => $r['source'] === 'banco' && $r['treatment'] === T::PENDIENTE && ! $r['manual']
            && ($only === [] || in_array((int) $r['period_id'], $only, true)));
        $folios = array_values(array_unique(array_filter(array_map(fn ($r) => BulkClassificationService::folioOf($r), $pending))));
        $byFolio = collect($erp->byFolios(array_map('strval', $folios)))->unique('fingerprint')->groupBy('folio_normalized');
        $treatmentOf = fn (array $e) => $e['universe'] === 'radiografia' ? T::OPEX_SUCURSAL : $erpClassifier->classify($e)['treatment'];

        $decided = [];
        $used = [];
        $table = [];
        foreach ($pending as $r) {
            $folio = BulkClassificationService::folioOf($r);
            $isRefund = $r['direction'] === 'abono';
            if ($folio !== null) {
                [$to, $why] = $this->byFolio($r, $isRefund, $bank[$folio] ?? [], $byFolio->get($folio, collect())->all(), $erpByFp, $treatmentOf);
            } elseif ($r['reconciliation_status'] === 'posible_duplicado_erp') {
                [$to, $why] = $this->byTwin($r, $erpByFp, $used, $treatmentOf);
            } else {
                continue; // sin relación con el ERP: se clasifica con er:clasificar-lote
            }
            if ($to !== null) {
                $decided[$r['period_id']][$to.'|'.$why][] = $r;
            }
            $table[] = [substr((string) $r['movement_date'], 0, 10), $folio ?? 'S/R', mb_strimwidth((string) $r['concept'], 0, 34, '…'),
                ($isRefund ? '-' : '').number_format($r['cents'] / 100, 2), $to === null ? 'SIGUE PENDIENTE' : T::label($to), $why];
        }
        $this->table(['Fecha', 'Folio', 'Concepto', 'Importe', 'Va a', 'Por qué'], $table);
        $count = array_sum(array_map(fn ($g) => array_sum(array_map('count', $g)), $decided));
        $this->info("Se resuelven {$count} de ".count($table).'.');
        if (! $this->option('aplicar')) {
            $this->warn('Vista previa: no se guardó nada. Agrega --aplicar para guardar.');

            return self::SUCCESS;
        }
        $user = $this->option('usuario') !== null ? (int) $this->option('usuario') : null;
        DB::transaction(function () use ($decided, $data, $classifications, $user) {
            foreach ($decided as $periodId => $groups) {
                foreach ($groups as $key => $rows) {
                    [$to, $why] = explode('|', $key, 2);
                    $classifications->classify($data['periods'][$periodId], array_map(fn ($r) => ['fingerprint' => $r['fingerprint'], 'source' => 'banco', 'current' => $r['treatment']], $rows), $to, 'er:resolver-folios: '.$why, $user);
                }
            }
        });
        $this->info('✓ Guardado. Falta: php artisan er:procesar');

        return self::SUCCESS;
    }

    /**
     * @param  list<array>  $bank  todos los movimientos de banco con el folio
     * @param  list<array>  $erp  requisiciones con el folio
     * @param  array<string,array>  $erpByFp  todo el ERP de los meses abiertos
     * @return array{0:?string, 1:string}
     */
    private function byFolio(array $r, bool $isRefund, array $bank, array $erp, array $erpByFp, callable $treatmentOf): array
    {
        $cents = fn (array $e) => (int) round((float) $e['amount'] * 100);
        $paid = array_sum(array_map(fn ($b) => $b['direction'] === 'cargo' ? $b['cents'] : 0, $bank));
        $total = array_sum(array_map($cents, $erp));
        if ($isRefund) {
            if ($erp === []) {
                return $paid === 0
                    ? [T::RECUPERABLE, 'Devolución de una compra que no está en estos meses']
                    : [null, 'Hay un pago con el folio, pero no su requisición'];
            }

            return count($erp) === 1 && $paid >= $total && $r['cents'] <= $total && $treatmentOf($erp[0]) !== T::PENDIENTE
                ? [$treatmentOf($erp[0]), 'Sobró dinero: baja el gasto de la requisición']
                : [null, 'No se sabe si el ERP ya descontó la devolución'];
        }
        if ($erp === []) {
            return [null, 'El folio no está en el ERP'];
        }
        if ($paid <= $total + 100) { // tolerancia de $1 por redondeos
            return [T::YA_CONSIDERADO, 'Pago de una requisición que el ERP ya cuenta completa'];
        }
        if ($paid - $r['cents'] < $total - 100) {
            return [null, 'Los pagos superan la requisición: revisar cuál sobra'];
        }
        foreach ($erpByFp as $e) {
            if ($e['folio_normalized'] !== $erp[0]['folio_normalized'] && $cents($e) === $r['cents']) {
                return [null, 'Pago de más, pero hay otra requisición por el mismo importe: '.$e['folio']];
            }
        }

        return [$r['kind'] === 'corporativo' ? T::OPEX_CORPORATIVO : T::OPEX_SUCURSAL, 'La requisición sólo trae el otro pago: éste falta contarlo'];
    }

    /**
     * Pago sin folio con importe, fecha y sucursal iguales a un registro del ERP.
     *
     * @param  array<string,true>  $used  registros del ERP ya emparejados en esta corrida
     * @return array{0:?string, 1:string}
     */
    private function byTwin(array $r, array $erpByFp, array &$used, callable $treatmentOf): array
    {
        $brand = OtherBrands::of($r['beneficiary'], $r['concept'], $r['observations']);
        $isDg = preg_match('/\bDG\b|DIRECCION GENERAL/i', (string) $r['concept']) === 1;
        if ($brand === null && ! $isDg) {
            return [null, 'Igual a un registro del ERP: revisar en pantalla'];
        }
        $detail = json_decode((string) DB::table('estado_resultados_movements')->where('period_id', $r['period_id'])->where('fingerprint', $r['fingerprint'])
            ->whereNotNull('processed_at')->orderByDesc('id')->value('reconciliation_detail'), true) ?: [];
        foreach ($detail['erp'] ?? [] as $candidate) {
            $e = $erpByFp[$candidate['fingerprint'] ?? ''] ?? null;
            if ($e === null || isset($used[$e['fingerprint']])) {
                continue;
            }
            if ($brand !== null ? $e['marca'] === $brand : $treatmentOf($e) === T::PERSONAL_SOCIOS) {
                $used[$e['fingerprint']] = true;

                return [T::YA_CONSIDERADO, 'Repetido: el ERP ya lo resta como '.($brand ?? 'Gastos DG').' ('.$e['folio'].')'];
            }
        }

        return $brand !== null
            ? [T::PRESTAMO_MARCAS, "Préstamo a {$brand}: el registro parecido del ERP es de otra cosa"]
            : [T::PERSONAL_SOCIOS, 'Gasto DG: el registro parecido del ERP es de otra cosa'];
    }
}
