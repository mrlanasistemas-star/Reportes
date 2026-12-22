<?php

namespace App\Console\Commands;

use App\Models\Period;
use App\Services\EstadoResultados\Assets\AssetService;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Import\MovementPeriodAllocator;
use App\Services\EstadoResultados\Reporting\ReportStatusEvaluator;
use App\Services\EstadoResultados\Support\Treatment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Todo lo que falta para cerrar cada mes del Estado de Resultados (sólo lectura). Lee el MISMO
 * dataset y el mismo evaluador que la pantalla, así que no puede omitir algo que ella cuente.
 *
 *   php artisan er:faltantes
 *   php artisan er:faltantes --period=36
 */
class ErFaltantesCommand extends Command
{
    protected $signature = 'er:faltantes
        {--period=* : ID(s) de periodo; sin esto, todos los que tienen movimientos}
        {--limite=40 : Máximo de movimientos por apartado}';

    protected $description = 'Lista por mes todo lo que falta clasificar, confirmar o capturar en el Estado de Resultados.';

    public function handle(EstadoResultadosDatasetBuilder $builder, ReportStatusEvaluator $evaluator, AssetService $assets): int
    {
        $ids = array_map('intval', (array) $this->option('period')) ?: DB::table('estado_resultados_movements')->distinct()->pluck('period_id')->all();
        $summary = [];
        foreach (Period::query()->whereIn('id', $ids ?: [0])->orderBy('start_date')->get() as $period) {
            $this->newLine();
            $this->info('══ '.$period->name.' (ID '.$period->id.') ══');
            try {
                $d = $builder->build($period);
            } catch (\Throwable $e) {
                $this->error('No se pudo calcular: '.$e->getMessage());
                $summary[] = [$period->name, 'ERROR', '', '', '', ''];

                continue;
            }
            $status = $evaluator->evaluate($d);

            $pending = array_values(array_filter($d['movements'], fn ($m) => abs((float) ($m['amounts']['pending'] ?? 0)) >= 0.005));
            $this->section('Sin clasificar', $pending, fn ($m) => [$m['date'], $this->sourceOf($m), $this->money($m['amounts']['pending']), $m['branch_name'] ?? '', $m['folio'] ?? '',
                $m['concept'], $m['beneficiary'] ?? '', 'motivo: '.($m['treatment_reason'] ?? $m['rule_reason'] ?? $m['reconciliation_message'] ?? $m['rule_code'] ?? '')]);

            $byFp = array_column($d['movements'], null, 'fingerprint');
            $open = 0;
            foreach ($d['validation']['unresolved'] as $u) {
                if (! $u['blocking'] || $u['key'] === 'pendientes') {
                    continue;
                }
                $open += $u['open_count'];
                $refs = $u['open_items'] ?? $u['items'];
                $rows = array_map(fn ($r) => $byFp[$r['fingerprint'] ?? ''] ?? $r, $refs);
                $this->section('Por confirmar a mano · '.$u['label'], $rows, fn ($m) => [$m['date'] ?? '', $this->sourceOf($m), $this->money((float) ($m['cargo'] ?? 0) ?: -(float) ($m['abono'] ?? 0)),
                    $m['branch_name'] ?? '', $m['folio'] ?? '', $m['concept'] ?? '', $m['beneficiary'] ?? '', 'hoy está en: '.Treatment::label((string) ($m['treatment'] ?? ''))], (int) $u['open_count']);
            }

            $capex = $assets->capexMovements($period)->whereNull('asset_id')->values()->all();
            $this->section('Inversiones sin registrar en Activos (hoy no restan nada)', $capex, fn ($m) => [$m['date'], $m['account_label'], $this->money($m['amount']), $m['branch_name'], $m['reference'], $m['concept'], $m['beneficiary'] ?? '', $m['observations'] ?? '']);

            $missing = array_values(array_filter($d['adjustments'], fn ($a) => ($a['state'] ?? null) === 'sin_informacion'));
            if ($missing !== []) {
                $this->line('▸ Ajustes sin información ('.count($missing).'): '.implode(' · ', array_column($missing, 'label')));
            }
            // Los demás motivos por los que el mes sigue «Preliminar» (fuentes, validaciones, procesamiento).
            $others = array_filter($status['blockers'], fn ($b) => ! in_array($b['code'], ['pendientes', 'diferencias'], true) && ! str_starts_with($b['message'], 'Ajustes sin información'));
            foreach (array_unique(array_column($others, 'message')) as $message) {
                $this->line('▸ '.$message);
            }
            if ($pending === [] && $open === 0 && $capex === [] && $missing === [] && $others === []) {
                $this->line('✓ Nada pendiente.');
            }
            $summary[] = [$period->name, count($pending), $open, count($capex), count($missing), count($others)];
        }

        $this->newLine();
        $this->table(['Mes', 'Sin clasificar', 'Por confirmar', 'Inversión sin activo', 'Ajustes vacíos', 'Otros motivos'], $summary);
        if (MovementPeriodAllocator::available()) {
            $loose = DB::table('estado_resultados_movements as m')->join('estado_resultados_uploads as u', 'u.id', '=', 'm.upload_id')->where('u.status', '!=', 'reemplazado')
                ->where('m.placement', MovementPeriodAllocator::SIN_PERIODO)->orderBy('m.movement_date')->get(['m.movement_date as date', 'm.account_slot', 'm.cargo', 'm.abono', 'm.branch_name', 'm.folio_raw as folio', 'm.concept', 'm.beneficiary']);
            $this->section('Movimientos cuya fecha no cae en ningún mes creado', $loose->map(fn ($m) => (array) $m)->all(), fn ($m) => [substr((string) $m['date'], 0, 10), 'banco',
                $this->money((float) $m['cargo'] ?: -(float) $m['abono']), $m['branch_name'], $m['folio'], $m['concept'], $m['beneficiary'], '']);
        }

        return self::SUCCESS;
    }

    /** Apartado con sus movimientos, uno por renglón. */
    private function section(string $title, array $rows, callable $columns, ?int $count = null): void
    {
        $count ??= count($rows);
        if ($count === 0) {
            return;
        }
        $this->line("▸ {$title} ({$count})");
        $limit = max(1, (int) $this->option('limite'));
        foreach (array_slice($rows, 0, $limit) as $r) {
            // Datos sin interpretar etiquetas de consola.
            $this->output->writeln('     '.implode(' | ', array_map(fn ($v) => mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', (string) $v)), 0, 170, '…'), $columns($r))), OutputInterface::OUTPUT_RAW);
        }
        if (count($rows) > $limit) {
            $this->line('     … y '.(count($rows) - $limit).' más (--limite='.count($rows).')');
        }
    }

    private function money(mixed $v): string
    {
        return number_format((float) $v, 2);
    }

    private function sourceOf(array $m): string
    {
        return (string) ($m['account_label'] ?? $m['source'] ?? $m['account_slot'] ?? '');
    }
}
