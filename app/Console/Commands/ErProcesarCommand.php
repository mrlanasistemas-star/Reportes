<?php

namespace App\Console\Commands;

use App\Models\Period;
use App\Services\EstadoResultados\EstadoResultadosProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Vuelve a procesar (conciliar y clasificar) el Estado de Resultados de los periodos mensuales
 * que tienen movimientos de banco. Las clasificaciones manuales se conservan (van por huella).
 * Los periodos aprobados se saltan.
 *
 *   php artisan er:procesar            (todos)
 *   php artisan er:procesar --period=53
 */
class ErProcesarCommand extends Command
{
    protected $signature = 'er:procesar {--period=* : ID(s) de periodo; sin esto, todos los que tienen movimientos}';

    protected $description = 'Reprocesa el Estado de Resultados (conciliación + clasificación) de uno o todos los periodos.';

    public function handle(EstadoResultadosProcessor $processor): int
    {
        $ids = array_map('intval', (array) $this->option('period'));
        if ($ids === []) {
            $ids = DB::table('estado_resultados_movements')->distinct()->pluck('period_id')->map(fn ($v) => (int) $v)->all();
        }
        $periods = Period::query()->whereIn('id', $ids)->orderBy('start_date')->get();
        foreach ($periods as $p) {
            try {
                $processor->process($p);
                $pend = DB::table('estado_resultados_movements')->where('period_id', $p->id)->where('needs_review', true)->count();
                $this->info("✓ {$p->name} (ID {$p->id}) procesado · {$pend} por revisar");
            } catch (\Throwable $e) {
                $this->warn("· {$p->name} (ID {$p->id}): {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
