<?php

namespace App\Console\Commands;

use App\Services\EstadoResultados\Classification\ConceptCatalogService;
use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\Control\PendingGroupService;
use App\Services\EstadoResultados\Support\Treatment;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * SÓLO LECTURA. Movimientos «Requiere revisión» de todos los meses juntos, agrupados por concepto,
 * en texto compacto para analizarlos y armar el lote de er:clasificar-lote.
 *
 *   php artisan er:pendientes
 *   php artisan er:pendientes --buscar=POLIZA --detalle
 */
class ErPendientesCommand extends Command
{
    protected $signature = 'er:pendientes
        {--period=* : ID(s) de periodo; sin esto, todos los no aprobados}
        {--concepto=* : Sólo ese concepto exacto, sin contar fechas ni folios (repetible), p. ej. --concepto=PAGO}
        {--todos : Incluye también lo ya clasificado, con su clasificación}
        {--buscar=* : (Repetible) Sólo los que contengan este texto en concepto, observaciones, beneficiario o categoría}
        {--detalle : Movimiento por movimiento en lugar de agrupado (incluye beneficiarios)}
        {--limite=120 : Máximo de renglones}';

    protected $description = 'Pendientes del Estado de Resultados de todos los meses, agrupados por concepto (sólo lectura).';

    public function handle(BulkClassificationService $bulk): int
    {
        $data = $bulk->load(array_map('intval', (array) $this->option('period')));
        $limit = max(1, (int) $this->option('limite'));
        $clean = fn (string $option) => array_values(array_filter(array_map(fn ($v) => ConceptCatalogService::normalize($v), (array) $this->option($option))));
        $search = $clean('buscar');
        $concepts = $clean('concepto');
        $all = (bool) $this->option('todos');
        $rows = array_values(array_filter($data['rows'], fn ($r) => ($all || $r['treatment'] === Treatment::PENDIENTE)
            && ($concepts === [] || in_array(PendingGroupService::normalizeConcept($r['concept']), $concepts, true))
            && ($search === [] || Str::contains(ConceptCatalogService::normalize(implode(' ', [$r['concept'], $r['observations'], $r['beneficiary'], $r['concept_gasto']])), $search))));
        $money = fn (int $cents) => number_format($cents / 100, 2);

        $this->line(($all ? 'MOVIMIENTOS: ' : 'PENDIENTES: ').count($rows).' de '.count($data['rows']).' movimientos · $'.$money(array_sum(array_column($rows, 'cents'))));
        if ($data['locked'] !== []) {
            $this->line('Aprobados (no se tocan): '.implode(', ', $data['locked']));
        }
        if ($rows === []) {
            return self::SUCCESS;
        }

        if ($this->option('detalle')) {
            $this->line('fecha | fuente | sentido | importe | sucursal | folio | concepto | observaciones | beneficiario | categoría | '.($all ? 'clasificación' : 'regla'));
            foreach (array_slice($rows, 0, $limit) as $r) {
                $this->plain(implode(' | ', array_map(fn ($v) => $this->short($v, 60), [
                    substr((string) $r['movement_date'], 0, 10), $r['source'], $r['direction'], $money($r['cents']), $r['branch_name'] ?: $r['sucursal_raw'],
                    $r['folio_raw'], $r['concept'], $r['observations'], $r['beneficiary'], $r['concept_gasto'], $all ? Treatment::label($r['treatment']) : $r['rule_code'],
                ])));
            }
            $this->rest(count($rows), $limit);

            return self::SUCCESS;
        }

        $perPeriod = array_count_values(array_column($rows, 'period_id'));
        $this->line('Por mes: '.implode(' · ', array_map(fn ($p) => $p->name.' '.($perPeriod[$p->id] ?? 0), $data['periods'])));
        $rules = array_count_values(array_map(fn ($r) => (string) $r['rule_code'], $rows));
        arsort($rules);
        $this->line('Por motivo: '.implode(' · ', array_map(fn ($k, $n) => "{$k} {$n}", array_keys($rules), $rules)));
        $words = [];
        foreach ($rows as $r) {
            foreach (array_unique(explode(' ', PendingGroupService::normalizeConcept($r['concept']))) as $w) {
                if (mb_strlen($w) > 3) {
                    $words[$w] = ($words[$w] ?? 0) + 1;
                }
            }
        }
        arsort($words);
        $this->line('Palabras más repetidas: '.implode(' · ', array_map(fn ($k, $n) => "{$k} {$n}", array_keys(array_slice($words, 0, 40)), array_slice($words, 0, 40))));

        $this->newLine();
        $this->line('n | total | fuente | sentido | ámbito (C=corporativo S=sucursal X=sin sucursal) | meses | concepto | sugerencia | observaciones | con folio por revisar');
        $groups = $bulk->groups($rows);
        $initial = ['corporativo' => 'C', 'sucursal' => 'S', 'sin_sucursal' => 'X'];
        foreach (array_slice($groups, 0, $limit) as $g) {
            $this->plain(implode(' | ', [
                $g['count'], $money($g['cents']), $g['source'], $g['direction'],
                implode(' ', array_map(fn ($k, $n) => $initial[$k].$n, array_keys($g['kinds']), $g['kinds'])),
                count($g['periods']), $this->short($g['label'], 70), array_key_first($g['suggested']) ?: '—',
                $this->short(implode(' / ', array_slice(array_keys($g['observations']), 0, 2)), 70), $g['blocked'] ?: '',
            ]));
        }
        $this->rest(count($groups), $limit);

        return self::SUCCESS;
    }

    /** Recorta y deja en una línea. */
    private function short(mixed $v, int $max): string
    {
        return mb_strimwidth(trim(preg_replace('/\s+/', ' ', (string) $v) ?? ''), 0, $max, '…');
    }

    /** Texto de datos sin interpretar etiquetas de consola. */
    private function plain(string $line): void
    {
        $this->output->writeln($line, OutputInterface::OUTPUT_RAW);
    }

    private function rest(int $total, int $limit): void
    {
        if ($total > $limit) {
            $this->warn('Faltan '.($total - $limit).' renglones: repite con --limite='.$total);
        }
    }
}
