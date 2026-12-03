<?php

namespace App\Console\Commands;

use App\Models\Period;
use App\Services\Pareto\ParetoService;
use Illuminate\Console\Command;

/**
 * Comando `pareto:warm` — precalienta el caché del Análisis de Pareto para que
 * abra al instante.
 *
 * El Pareto no guarda cifras propias: reconstruye la radiografía del periodo
 * (por sucursal y por colaborador) la primera vez que alguien lo abre tras
 * generar/regenerar la radiografía o tras expirar el caché (12 h). Ese primer
 * cálculo es el que se siente lento. Este comando lo hace por adelantado (a
 * mano o por cron) para que ningún usuario espere.
 *
 * Idempotente: si ya está en caché, no recalcula. Solo lectura de negocio
 * (escribe únicamente en el caché).
 *
 * Ejemplos:
 *   php artisan pareto:warm            → todos los periodos mensuales con radiografía
 *   php artisan pareto:warm 11         → solo el periodo 11
 */
class WarmParetoCommand extends Command
{
    protected $signature = 'pareto:warm
                                {period? : ID del periodo; vacío = todos los mensuales con radiografía vigente}';

    protected $description = 'Precalienta el caché del Análisis de Pareto (radiografía por sucursal y por colaborador) para que abra al instante.';

    public function handle(ParetoService $service): int
    {
        $ids = $this->argument('period') !== null
            ? [(int) $this->argument('period')]
            : array_map(static fn (array $p) => $p['id'], $service->periods());

        if ($ids === []) {
            $this->warn('No hay periodos mensuales con radiografía vigente para precalentar.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Precalentando el Análisis de Pareto (%d periodo%s)…', count($ids), count($ids) === 1 ? '' : 's'));
        $ok = 0;

        foreach ($ids as $id) {
            $period = Period::find($id);

            if ($period === null) {
                $this->error("• Periodo #{$id}: no existe.");

                continue;
            }

            $start = microtime(true);
            $result = $service->warm($period);
            $secs = round(microtime(true) - $start, 1);

            if ($result['status'] === 'ok') {
                $ok++;
                $this->line(sprintf(
                    '• %s (#%d): %d sucursales, %d colaboradores — %ss',
                    $period->label,
                    $id,
                    $result['branches'],
                    $result['employees'],
                    $secs,
                ));
            } else {
                $this->warn(sprintf('• %s (#%d): %s', $period->label, $id, $result['message'] ?? 'sin radiografía'));
            }
        }

        $this->newLine();
        $this->info(sprintf('Listo: %d de %d periodo%s en caché. El Pareto abrirá al instante.', $ok, count($ids), count($ids) === 1 ? '' : 's'));

        return self::SUCCESS;
    }
}
