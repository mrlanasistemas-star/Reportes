<?php

namespace App\Console\Commands;

use App\Models\EstadoResultados\EstadoResultadosPayrollUpload;
use App\Models\Period;
use App\Services\EstadoResultados\Import\CorporatePayrollUploadService;
use App\Services\EstadoResultados\Import\NoiPayrollParser;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Carga al Estado de Resultados los concentrados anuales de nómina de corporativo (una pestaña
 * por quincena: «1 abril 2026», «Mayo 2»…). Cada mes se carga en su periodo mensual, sumando
 * sus dos quincenas. El archivo FISCAL va a la ranura «NOI fiscal» y el otro (B) a «NOI»; el ER
 * suma ambas por colaborador (quien sale en las dos listas se suma).
 *
 *   php artisan er:cargar-nomina-concentrado "/ruta/CONCENTRADO QUINCENAS FISCAL 2026.xlsx" "/ruta/CONCENTRADO QUINCENAS B 2026.xlsx"
 *   php artisan er:cargar-nomina-concentrado /ruta/archivo.xlsx --variante=fiscal --dry-run
 */
class ErCargarNominaConcentradoCommand extends Command
{
    protected $signature = 'er:cargar-nomina-concentrado
        {archivos* : Ruta(s) de los concentrados (.xlsx)}
        {--variante= : fiscal | noi (si no se da: FISCAL en el nombre = fiscal, si no = noi)}
        {--anio= : Año de los periodos (si no se da, el que trae el nombre del archivo o el actual)}
        {--dry-run : Sólo muestra qué pestañas irían a qué periodo}';

    protected $description = 'Carga los concentrados anuales de nómina de corporativo (NOI fiscal y NOI) al Estado de Resultados, un periodo por mes.';

    public function handle(CorporatePayrollUploadService $service): int
    {
        $fail = false;
        foreach ((array) $this->argument('archivos') as $path) {
            if (! is_file($path)) {
                $this->error("No existe el archivo: {$path}");
                $fail = true;

                continue;
            }
            $name = basename($path);
            $variant = $this->option('variante') ?: (str_contains(mb_strtoupper($name), 'FISCAL') ? EstadoResultadosPayrollUpload::VARIANT_FISCAL : EstadoResultadosPayrollUpload::VARIANT_NOI);
            $year = (int) ($this->option('anio') ?: (preg_match('/\b(20\d{2})\b/', $name, $m) ? $m[1] : now()->year));
            $sheets = IOFactory::createReaderForFile($path)->listWorksheetNames($path);

            $byMonth = [];
            foreach ($sheets as $s) {
                if (($month = NoiPayrollParser::monthOfSheet($s)) !== null) {
                    $byMonth[$month][] = $s;
                }
            }
            ksort($byMonth);

            $this->info("▶ {$name} → ranura «".CorporatePayrollUploadService::variantLabel($variant)."», año {$year}");
            foreach ($byMonth as $month => $monthSheets) {
                $period = Period::query()->where('type', 'monthly')->where('year', $year)->where('month', $month)->orderBy('id')->first();
                $tabs = implode(' + ', $monthSheets);
                if (! $period) {
                    $this->warn("  ↷ mes {$month} ({$tabs}): no hay periodo mensual {$month}/{$year}, se omite.");

                    continue;
                }
                if ($this->option('dry-run')) {
                    $this->line("  · {$period->name} (ID {$period->id}) ← {$tabs}");

                    continue;
                }
                try {
                    $r = $service->importPath($period, $path, $name, null, null, $variant);
                    $u = $r['upload'];
                    $this->line(sprintf('  %s %s (ID %d) ← %s: %d colaborador(es), percepciones $%s%s',
                        $r['idempotent'] ? '=' : '✓', $period->name, $period->id, $tabs, $u->employees_count,
                        number_format((float) $u->total_percepciones, 2), $r['idempotent'] ? ' (ya estaba cargado)' : ''));
                } catch (\Throwable $e) {
                    $fail = true;
                    $this->error("  ✗ {$period->name} (ID {$period->id}) ← {$tabs}: ".$e->getMessage());
                }
            }
        }

        return $fail ? self::FAILURE : self::SUCCESS;
    }
}
