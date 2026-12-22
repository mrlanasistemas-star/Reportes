<?php

namespace App\Console\Commands;

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\Period;
use App\Services\EstadoResultados\Assets\AssetService;
use App\Services\EstadoResultados\Assets\DepreciationSchedule;
use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Registra como activos las compras de equipo de cómputo que siguen «por registrar», una por
 * compra, desde el mes de su periodo. La vida útil se puede cambiar después en «Activos (D&A)».
 *
 *   php artisan er:registrar-activos --meses=24
 *   php artisan er:registrar-activos --meses=24 --aplicar
 *
 * Un solo bien pagado en varias mensualidades (vehículo a crédito): un activo por su precio total,
 * con todos sus pagos CAPEX ligados. Repetirlo sólo liga los pagos nuevos; el costo no cambia.
 *   php artisan er:registrar-activos --nombre="Camioneta X" --buscar=TEXTO --costo=500000 --inicio=2026-05 --meses=48
 */
class ErRegistrarActivosCommand extends Command
{
    protected $signature = 'er:registrar-activos
        {--meses=24 : Vida útil en meses}
        {--period=* : ID(s) de periodo; sin esto, todos los no aprobados}
        {--nombre= : Registra UN solo activo con este nombre y le liga todos los pagos que contengan --buscar}
        {--buscar= : Texto que traen los pagos de ese activo (concepto, observaciones o beneficiario)}
        {--costo= : Precio total del bien (no la suma de mensualidades)}
        {--inicio= : Mes en que se empezó a usar (AAAA-MM); sin esto, el del primer pago}
        {--categoria=vehiculos : Categoría de ese activo}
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
        if ($this->option('nombre') !== null) {
            return $this->single($assets, $lock, $ids, $life, $user);
        }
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

    /**
     * Un solo activo con todos sus pagos.
     *
     * @param  list<int>  $ids  periodos
     */
    private function single(AssetService $assets, PeriodLockGuard $lock, array $ids, int $life, ?int $user): int
    {
        $name = trim((string) $this->option('nombre'));
        $search = ConceptCatalogService::normalize($this->option('buscar'));
        if ($name === '' || mb_strlen($search) < ConceptCatalogService::MIN_TEXT) {
            $this->error('Indica --nombre y --buscar (al menos 3 letras).');

            return self::FAILURE;
        }
        $found = [];
        foreach (Period::query()->whereIn('id', $ids ?: [0])->orderBy('start_date')->get() as $period) {
            if ($lock->isLocked($period)) {
                $this->warn($period->name.': aprobado, no se toca.');

                continue;
            }
            $hits = $assets->capexMovements($period)->filter(fn ($m) => $m['asset_id'] === null
                && str_contains(ConceptCatalogService::normalize(implode(' ', [$m['concept'], $m['observations'], $m['beneficiary']])), $search));
            if ($hits->isNotEmpty()) {
                $found[] = [$period, $hits];
            }
        }
        $this->table(['Mes', 'Fecha', 'Pago', 'Importe'], collect($found)->flatMap(fn ($f) => $f[1]->map(fn ($m) => [$f[0]->name, $m['date'], $m['concept'], number_format((float) $m['amount'], 2)]))->all());
        if ($found === []) {
            $this->warn('No hay pagos nuevos por ligar con ese texto (deben estar como CAPEX y ya procesados con er:procesar).');

            return self::SUCCESS;
        }
        $asset = EstadoResultadosAsset::query()->where('name', $name)->first();
        $cost = (float) $this->option('costo');
        if ($asset === null && $cost <= 0) {
            $this->error('Falta --costo: el precio total del bien (el de la factura), no la suma de mensualidades.');

            return self::FAILURE;
        }
        $start = (string) ($this->option('inicio') ?: (DepreciationSchedule::periodMonths($found[0][0])[0] ?? $found[0][0]->start_date->format('Y-m')));
        $this->info($asset !== null
            ? "Se ligan al activo «{$name}» ya registrado; su costo y vida útil no cambian."
            : "Activo «{$name}» · costo $".number_format($cost, 2)." · desde {$start} · {$life} meses · $".number_format($cost / $life, 2).' por mes.');
        if (! $this->option('aplicar')) {
            $this->warn('Vista previa: no se guardó nada. Agrega --aplicar para guardar.');

            return self::SUCCESS;
        }
        try {
            DB::transaction(function () use ($found, $assets, $asset, $name, $cost, $start, $life, $user) {
                foreach ($found as [$period, $hits]) {
                    $fps = $hits->pluck('fingerprint')->all();
                    if ($asset !== null) {
                        $assets->link($period, $asset, $fps, false, $user);

                        continue;
                    }
                    $asset = $assets->create($period, ['name' => $name, 'kind' => EstadoResultadosAsset::DEPRECIACION, 'category' => (string) $this->option('categoria'),
                        'cost' => $cost, 'residual_value' => 0, 'start_month' => $start, 'useful_life_months' => $life, 'notes' => 'Registrado con er:registrar-activos.'], $fps, $user);
                }
            });
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('✓ Guardado.');

        return self::SUCCESS;
    }
}
