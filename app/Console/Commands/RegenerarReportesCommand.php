<?php

namespace App\Console\Commands;

use App\Jobs\GenerateRadiographyJob;
use App\Models\Period;
use App\Models\PeriodRadiographyRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Mete a la cola la regeneración de los reportes generales de todos los periodos (o de
 * uno), con la MISMA configuración con que se generó cada uno la última vez. Es lo mismo
 * que pulsar «Generar reporte» en cada periodo: se recalculan uniones PDF↔Excel de caja,
 * prorrateo del OPEX, Excel y PDF, y Rentabilidad individual toma los datos nuevos.
 *
 *   php artisan reportes:regenerar-reportes
 *   php artisan reportes:regenerar-reportes --period=58
 *   php artisan reportes:regenerar-reportes --dry-run
 */
class RegenerarReportesCommand extends Command
{
    protected $signature = 'reportes:regenerar-reportes
        {--period= : Solo este periodo (ID)}
        {--dry-run : Solo lista qué periodos se meterían a la cola}';

    protected $description = 'Mete a la cola la regeneración del reporte general de todos los periodos ya generados (misma configuración).';

    public function handle(): int
    {
        $runs = PeriodRadiographyRun::query()
            ->where('status', 'success')
            ->where('scope', 'general')
            ->where(fn ($q) => $q->where('report_type', 'simple')->orWhereNull('report_type'))
            ->whereNull('comparison_period_id')
            ->when($this->option('period'), fn ($q, $p) => $q->where('period_id', (int) $p))
            ->orderByDesc('id')
            ->get()
            ->unique('period_id')
            ->sortBy('period_id');

        if ($runs->isEmpty()) {
            $this->warn('No hay periodos con reporte general generado.');

            return self::SUCCESS;
        }

        $encolados = 0;
        foreach ($runs as $last) {
            $period = Period::query()->find($last->period_id);
            if (! $period) {
                continue;
            }

            $config = (array) (($last->metadata ?? [])['config'] ?? []);
            $config['scope'] = 'general';
            $config['report_type'] = 'simple';
            $config['regeneracion_rapida'] = false;
            unset($config['manual_adjustment'], $config['compare_period_id']);

            if ($this->option('dry-run')) {
                $this->line("  · {$period->label} (ID {$period->id})");

                continue;
            }

            $run = DB::transaction(function () use ($period, $config) {
                DB::table('periods')->where('id', $period->id)->lockForUpdate()->first();
                $active = PeriodRadiographyRun::query()->where('period_id', $period->id)
                    ->whereIn('status', ['queued', 'running'])->lockForUpdate()->exists();
                if ($active) {
                    return null;
                }

                return PeriodRadiographyRun::query()->create([
                    'period_id' => $period->id,
                    'report_type' => 'simple',
                    'scope' => 'general',
                    'status' => 'queued',
                    'queued_at' => now(),
                    'log' => 'Radiografía en cola (regeneración masiva desde consola).',
                    'metadata' => ['config' => $config, 'progress_percent' => 0, 'current_step' => 'En cola'],
                ]);
            });

            if (! $run) {
                $this->warn("  ↷ {$period->label}: ya tiene una generación en curso, se omite.");

                continue;
            }

            GenerateRadiographyJob::dispatch($period->id, null, $run->id, $config);
            $encolados++;
            $this->info("  ✓ {$period->label} (ID {$period->id}) en cola");
        }

        if (! $this->option('dry-run')) {
            $this->newLine();
            $this->info("{$encolados} periodo(s) en cola. El worker los genera uno por uno; cada uno tarda unos minutos.");
        }

        return self::SUCCESS;
    }
}
