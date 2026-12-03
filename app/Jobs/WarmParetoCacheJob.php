<?php

namespace App\Jobs;

use App\Models\Period;
use App\Services\Pareto\ParetoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Recalienta la caché del Análisis de Pareto en segundo plano justo después de
 * que una radiografía termina de generarse — para que el primer usuario que
 * abra el Pareto nunca sea quien paga, en su propia request HTTP, el costo de
 * reconstruir la radiografía por sucursal y por colaborador (ver ParetoService).
 *
 * Si el job no llega a correr a tiempo (worker caído, etc.) no pasa nada grave:
 * la request normal sigue pudiendo calcularlo ella misma, solo más lenta. Lo
 * despacha GenerateRadiographyJob al terminar la generación.
 */
class WarmParetoCacheJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 300;

    public int $tries = 1;

    /**
     * @param  int  $periodId  Periodo recién generado cuyo Pareto se precalienta.
     */
    public function __construct(public int $periodId) {}

    public function handle(ParetoService $pareto): void
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(240);

        try {
            $period = Period::query()->find($this->periodId);

            if ($period === null) {
                return;
            }

            $pareto->warm($period);
        } catch (\Throwable $exception) {
            // No crítico: el Pareto sigue funcionando, solo pierde el
            // precalentamiento — nunca debe reintentar ni fallar el job padre.
            Log::warning('WarmParetoCacheJob: no se pudo precalentar la caché del Pareto.', [
                'period_id' => $this->periodId,
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
