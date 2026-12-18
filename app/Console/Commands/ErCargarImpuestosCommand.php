<?php

namespace App\Console\Commands;

use App\Models\Period;
use App\Services\EstadoResultados\Taxes\TaxImportService;
use Illuminate\Console\Command;

/**
 * Carga el archivo anual de impuestos pagados al Estado de Resultados desde consola: mismo
 * proceso que la pantalla (vista previa → confirmar). Cada renglón cae en el periodo de su fecha
 * de pago; el archivo completo sustituye al vigente.
 *
 *   php artisan er:cargar-impuestos "/ruta/IMPUESTOS PAGADOS 2026.xlsx" --dry-run
 *   php artisan er:cargar-impuestos "/ruta/IMPUESTOS PAGADOS 2026.xlsx"
 */
class ErCargarImpuestosCommand extends Command
{
    protected $signature = 'er:cargar-impuestos
        {archivo : Ruta del archivo de impuestos pagados (.xlsx)}
        {--modo= : sustituir | agregar (por omisión, el que sugiere la vista previa)}
        {--dry-run : Sólo muestra la vista previa}';

    protected $description = 'Carga el archivo de impuestos pagados al Estado de Resultados (vista previa y confirmación).';

    public function handle(TaxImportService $service): int
    {
        $path = (string) $this->argument('archivo');
        if (! is_file($path)) {
            $this->error("No existe el archivo: {$path}");

            return self::FAILURE;
        }
        $period = Period::query()->where('type', 'monthly')->orderByDesc('start_date')->first();
        if (! $period) {
            $this->error('No hay periodos mensuales.');

            return self::FAILURE;
        }

        $p = $service->preview($period, $path, basename($path), (int) filesize($path));
        if (! $p['valid']) {
            $this->error('El archivo tiene errores; no se importa nada:');
            foreach (array_slice($p['errors'], 0, 20) as $e) {
                $this->line('  · '.(is_array($e) ? ($e['message'] ?? json_encode($e)) : $e));
            }

            return self::FAILURE;
        }

        $this->info('Renglones: '.json_encode($p['counts']));
        $this->info('Totales: impuesto $'.$p['totals']['principal'].' · actualización $'.$p['totals']['update'].' · recargos $'.$p['totals']['surcharge'].' · total $'.$p['totals']['total']);
        foreach ($p['by_category'] as $c) {
            $this->line(sprintf('  %-34s %3d renglón(es)  $%s', $c['label'] ?? $c['key'], $c['count'] ?? 0, $c['total'] ?? ($c['amount'] ?? '')));
        }
        foreach ($p['warnings'] as $w) {
            $this->warn('  ! '.$w);
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $mode = $this->option('modo') ?: $p['suggested_mode'];
        $r = $service->confirm($period, $p['token'], $mode, basename($path), 'Carga desde consola', null);
        $this->info(sprintf('✓ %s: %d insertado(s), %d sustituido(s), %d duplicado(s)%s.',
            $r['idempotent'] ? 'Ya estaba cargado' : 'Cargado ('.$mode.')', $r['inserted'], $r['replaced'], $r['duplicates'], $r['idempotent'] ? ' (sin cambios)' : ''));

        return self::SUCCESS;
    }
}
