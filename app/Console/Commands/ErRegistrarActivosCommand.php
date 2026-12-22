<?php

namespace App\Console\Commands;

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\Period;
use App\Services\EstadoResultados\Assets\AssetService;
use App\Services\EstadoResultados\Assets\DepreciationSchedule;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Registra como activos las compras de equipo de cómputo que siguen «por registrar», una por
 * compra, desde el mes de su periodo. La vida útil se puede cambiar después en «Activos (D&A)».
 *
 *   php artisan er:registrar-activos --meses=24
 *   php artisan er:registrar-activos --meses=24 --aplicar
 */
class ErRegistrarActivosCommand extends Command
{
    protected $signature = 'er:registrar-activos
        {--meses=24 : Vida útil en meses}
        {--period=* : ID(s) de periodo; sin esto, todos los no aprobados}
        {--aplicar : Guarda los activos (sin esto sólo es vista previa)}
        {--usuario= : ID del usuario que queda en la bitácora}';

    protected $description = 'Registra como activos las compras de equipo de cómputo pendientes, con su vida útil.';

    public function handle(AssetService $assets, PeriodLockGuard $lock): int
    {
        $life = (int) $this->option('meses');
        if ($life < 1) {
            $this->error('La vida útil debe ser de al menos 1 mes.');

            return self::FAILURE;
        }
        $ids = array_map('intval', (array) $this->option('period')) ?: DB::table('estado_resultados_movements')->distinct()->pluck('period_id')->all();
        $user = $this->option('usuario') !== null ? (int) $this->option('usuario') : null;
        $rows = [];
        $total = 0.0;
        foreach (Period::query()->whereIn('id', $ids ?: [0])->orderBy('start_date')->get() as $period) {
            if ($lock->isLocked($period)) {
                $this->warn($period->name.': aprobado, no se toca.');

                continue;
            }
            $start = DepreciationSchedule::periodMonths($period)[0] ?? $period->start_date->format('Y-m');
            foreach ($assets->capexMovements($period) as $m) {
                if ($m['asset_id'] !== null || ($m['suggestion']['category'] ?? null) !== 'computo') {
                    continue;
                }
                $detail = trim((string) preg_replace('/\s*\|?\s*Folio\s*:.*$/iu', '', (string) $m['observations']));
                $data = ['name' => mb_substr($detail !== '' ? $detail : (string) $m['concept'], 0, 160), 'kind' => EstadoResultadosAsset::DEPRECIACION, 'category' => 'computo',
                    'cost' => $m['amount'], 'residual_value' => 0, 'start_month' => $start, 'useful_life_months' => $life, 'notes' => trim('Registrado con er:registrar-activos. '.$m['reference'])];
                if ($this->option('aplicar')) {
                    $assets->create($period, $data, [$m['fingerprint']], $user);
                }
                $total += (float) $m['amount'];
                $rows[] = [$period->name, $m['reference'], mb_strimwidth($data['name'], 0, 60, '…'), number_format((float) $m['amount'], 2), number_format((float) $m['amount'] / $life, 2)];
            }
        }
        $this->table(['Desde', 'Folio', 'Equipo', 'Costo', 'Baja por mes'], $rows);
        $this->info(count($rows).' equipo(s) · $'.number_format($total, 2)." · {$life} meses · con todos activos, $".number_format($total / $life, 2).' por mes.');
        $this->option('aplicar') ? $this->info('✓ Guardados.') : $this->warn('Vista previa: no se guardó nada. Agrega --aplicar para guardar.');

        return self::SUCCESS;
    }
}
