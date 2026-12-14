<?php

namespace App\Console\Commands;

use App\Services\Catalog\ExcludedBranchDataService;
use Illuminate\Console\Command;

/**
 * Borra lo guardado de las sucursales marcadas como «No guardar datos» en el
 * módulo Sucursales (Aguascalientes). Sin --force solo muestra qué borraría.
 */
class PurgeExcludedBranchesCommand extends Command
{
    protected $signature = 'reportes:purge-excluded-branches {--force : Borrar de verdad (sin esto solo muestra los conteos)}';

    protected $description = 'Borra los datos guardados de las sucursales marcadas como «No guardar datos» (p. ej. Aguascalientes).';

    public function handle(ExcludedBranchDataService $service): int
    {
        $keys = $service->excludedKeys();
        if ($keys === []) {
            $this->info('No hay sucursales marcadas como «No guardar datos».');

            return self::SUCCESS;
        }

        $this->line('Sucursales excluidas: '.implode(', ', $keys));
        $result = $this->option('force') ? $service->purge() : $service->preview();
        $this->table(['Tipo', 'Registros'], array_map(fn ($i) => [$i['label'], number_format($i['count'])], $result['items']));
        $this->info(($this->option('force') ? 'Borrados: ' : 'Se borrarían: ').number_format($result['total']).' registros.');
        if (! $this->option('force') && $result['total'] > 0) {
            $this->comment('Vuelve a correrlo con --force para borrarlos.');
        }

        return self::SUCCESS;
    }
}
