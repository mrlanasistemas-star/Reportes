<?php

namespace App\Console\Commands;

use App\Services\EstadoResultados\Control\BulkClassificationService;
use App\Services\EstadoResultados\PeriodDataIds;
use App\Services\EstadoResultados\Reconciliation\ErpExpenseRepository;
use App\Services\EstadoResultados\Support\OtherBrands;
use App\Services\EstadoResultados\Support\PersonName;
use App\Services\EstadoResultados\Support\Treatment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SÓLO LECTURA. Evidencia para decidir si algo ya está contado en otra fuente.
 *
 *   php artisan er:revisar finiquitos   ¿el finiquito pagado por banco ya está en el NOI o en gastos?
 *   php artisan er:revisar marcas       por mes y marca: requisiciones del ERP vs. pagos del banco
 *   php artisan er:revisar folios       pendientes con folio: todos sus pagos vs. su requisición del ERP, de cualquier mes
 */
class ErRevisarCommand extends Command
{
    protected $signature = 'er:revisar {caso : finiquitos | marcas | folios | traspasos}';

    protected $description = 'Busca posibles duplicados entre banco, NOI y gastos (sólo lectura).';

    public function handle(BulkClassificationService $bulk, ErpExpenseRepository $erp, PeriodDataIds $dataIds): int
    {
        $case = (string) $this->argument('caso');
        if (! in_array($case, ['finiquitos', 'marcas', 'folios', 'traspasos'], true)) {
            $this->error('Caso no válido: usa finiquitos, marcas, folios o traspasos.');

            return self::FAILURE;
        }
        $data = $bulk->load();
        match ($case) {
            'finiquitos' => $this->severances($data),
            'marcas' => $this->brands($data, $erp, $dataIds),
            'folios' => $this->folios($data, $erp),
            'traspasos' => $this->transfers($data),
        };

        return self::SUCCESS;
    }

    /** Quién le manda a quién: el banco escribe la otra cuenta propia en la referencia («CUENTA: 0123456789»). */
    private function transfers(array $data): void
    {
        $labels = DB::table('estado_resultados_uploads')->where('status', '!=', 'reemplazado')->get(['period_id', 'account_slot', 'account_label']);
        $last4 = fn (?string $v) => preg_match('/(\d{4})\D*$/', (string) $v, $m) ? $m[1] : null;
        $own = [];
        foreach ($labels as $l) {
            $own[$l->period_id.'|'.$l->account_slot] ??= $last4($l->account_label);
        }
        $loaded = array_flip(array_filter(array_map(fn ($l) => $last4($l->account_label), $labels->all())));
        $pairs = [];
        foreach ($data['rows'] as $r) {
            if ($r['source'] !== 'banco' || $r['treatment'] !== Treatment::TRANSFERENCIA_INTERNA || ! preg_match('/CUENTA:\s*\d*(\d{4})\b/i', (string) $r['bank_reference'], $m)) {
                continue;
            }
            $key = ($own[$r['period_id'].'|'.$r['account_slot']] ?? $r['account_slot']).'|'.$m[1];
            $pairs[$key] ??= ['cargo' => [], 'abono' => []];
            $pairs[$key][$r['direction']][] = $r;
        }
        $sum = fn (array $l) => array_sum(array_column($l, 'cents')) / 100;
        uasort($pairs, fn ($a, $b) => $sum($b['cargo']) <=> $sum($a['cargo']));
        $table = [];
        foreach ($pairs as $key => $p) {
            [$from, $to] = explode('|', (string) $key);
            $table[] = ['••'.$from, '••'.$to.(isset($loaded[$to]) ? '' : ' (SIN estado de cuenta)'), count($p['cargo']), number_format($sum($p['cargo']), 2),
                count($p['abono']), number_format($sum($p['abono']), 2), number_format($sum($p['cargo']) - $sum($p['abono']), 2)];
        }
        $this->table(['Cuenta', 'Otra cuenta', 'Envíos', 'Le mandó', 'Regresos', 'Recibió de ella', 'Neto que se fue'], $table);
        foreach ($pairs as $key => $p) {
            [$from, $to] = explode('|', (string) $key);
            if (isset($loaded[$to])) {
                continue;
            }
            $this->newLine();
            $this->line("••{$from} ↔ ••{$to} (esta cuenta no está cargada en el sistema):");
            $all = [...$p['cargo'], ...$p['abono']];
            usort($all, fn ($a, $b) => $a['movement_date'] <=> $b['movement_date']);
            foreach ($all as $r) {
                $this->line('   '.substr((string) $r['movement_date'], 0, 10).' · '.($r['direction'] === 'cargo' ? "envió a ••{$to}   " : "recibió de ••{$to}").' · $'.number_format($r['cents'] / 100, 2)
                    .' · '.trim($r['concept'].' '.$r['beneficiary'].' '.$r['observations']));
            }
        }
    }

    private function severances(array $data): void
    {
        // Un finiquito sólo puede descartarse si el NOI de su fecha ya está cargado.
        $this->line('NOI cargado:');
        foreach (DB::table('fact_noi_movements as n')->join('periods as p', 'p.id', '=', 'n.period_id')->groupBy('p.id', 'p.name', 'p.start_date', 'p.end_date')
            ->orderBy('p.start_date')->selectRaw('p.name, p.start_date, p.end_date, COUNT(DISTINCT n.employee_id) as people')->get() as $n) {
            $this->line("   {$n->name} ({$n->start_date} a {$n->end_date}) · {$n->people} personas");
        }
        $employees = DB::table('employees')->whereIn('id', DB::table('fact_noi_movements')->select('employee_id'))->pluck('full_name', 'id')
            ->map(fn ($name) => PersonName::tokens($name));
        foreach ($data['rows'] as $r) {
            if ($r['source'] !== 'banco' || $r['treatment'] !== Treatment::PENDIENTE || ! str_contains(mb_strtoupper((string) $r['concept']), 'FINIQUITO')) {
                continue;
            }
            $amount = $r['cents'] / 100;
            $this->newLine();
            $this->line(substr((string) $r['movement_date'], 0, 10).' · '.$r['branch_name'].' · '.$r['beneficiary'].' · $'.number_format($amount, 2));
            $tokens = PersonName::tokens($r['beneficiary']);
            // Nombre completo contenido en el otro: tolera segundos nombres faltantes, no parecidos.
            $ids = $employees->filter(fn ($t) => min(count($t), count($tokens)) >= 2 && count(array_intersect($t, $tokens)) >= min(3, count($t), count($tokens)))->keys()->all();
            $noi = DB::table('fact_noi_movements as n')->join('periods as p', 'p.id', '=', 'n.period_id')->join('employees as e', 'e.id', '=', 'n.employee_id')
                ->whereIn('n.employee_id', $ids ?: [0])->groupBy('p.id', 'p.name', 'p.start_date', 'p.end_date', 'e.full_name')->orderByDesc('p.start_date')->limit(6)
                ->selectRaw("p.name, p.start_date, p.end_date, e.full_name, SUM(CASE WHEN n.concept_type = 'percepcion' THEN n.amount ELSE 0 END) as per, SUM(CASE WHEN n.concept_type = 'deduccion' THEN n.amount ELSE 0 END) as ded, SUM(CASE WHEN n.concept_type = 'percepcion' AND (UPPER(n.concept) LIKE '%FINIQ%' OR UPPER(n.concept) LIKE '%INDEMN%' OR UPPER(n.concept) LIKE '%PRIMA DE ANT%') THEN n.amount ELSE 0 END) as fin")
                ->get();
            foreach ($noi as $n) {
                $this->line("   NOI {$n->name} ({$n->start_date} a {$n->end_date}) · {$n->full_name} · percepciones ".number_format((float) $n->per, 2)
                    .' · neto '.number_format((float) $n->per - abs((float) $n->ded), 2).' · finiquito/indemnización '.number_format((float) $n->fin, 2));
            }
            $expenses = DB::table('fact_expenses as e')->join('periods as p', 'p.id', '=', 'e.period_id')->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
                ->where(fn ($q) => $q->whereBetween('e.amount', [$amount - 1, $amount + 1])->orWhereBetween('e.paid_amount', [$amount - 1, $amount + 1]))
                ->limit(6)->get(['p.name', 'b.name as branch', 'e.concept', 'e.observations', 'e.amount', 'e.expense_date']);
            foreach ($expenses as $e) {
                $this->line("   GASTO {$e->name} · {$e->branch} · {$e->concept} · ".mb_strimwidth((string) $e->observations, 0, 60, '…').' · $'.number_format((float) $e->amount, 2).' · '.$e->expense_date);
            }
            if ($noi->isEmpty() && $expenses->isEmpty()) {
                $this->line('   No aparece ni en el NOI ni en gastos con ese importe.');
            }
        }
    }

    /** Por folio pendiente: pagos − devoluciones del banco contra el total de la requisición. */
    private function folios(array $data, ErpExpenseRepository $erp): void
    {
        $bank = [];
        $pending = [];
        foreach ($data['rows'] as $r) {
            if ($r['source'] !== 'banco' || ($folio = BulkClassificationService::folioOf($r)) === null) {
                continue;
            }
            $bank[$folio][] = $r;
            if ($r['treatment'] === Treatment::PENDIENTE) {
                $pending[$folio] = true;
            }
        }
        $byFolio = collect($erp->byFolios(array_map('strval', array_keys($pending))))->groupBy('folio_normalized');
        $names = DB::table('periods')->pluck('name', 'id');
        foreach (array_keys($pending) as $folio) {
            $paid = array_sum(array_map(fn ($r) => $r['direction'] === 'abono' ? -$r['cents'] : $r['cents'], $bank[$folio])) / 100;
            $rows = $byFolio->get($folio, collect());
            $total = (float) $rows->sum(fn ($e) => (float) $e['amount']);
            $diff = round($paid - $total, 2);
            $this->newLine();
            $this->line("{$folio} · banco $".number_format($paid, 2).' · ERP $'.number_format($total, 2).' · '
                .($rows->isEmpty() ? 'NO ESTÁ EN EL ERP' : ($diff == 0.0 ? 'CUADRA' : 'diferencia $'.number_format($diff, 2))));
            foreach ($bank[$folio] as $r) {
                $this->line('   BANCO '.substr((string) $r['movement_date'], 0, 10).' · '.$r['direction'].' $'.number_format($r['cents'] / 100, 2)
                    ." · {$r['branch_name']} · {$r['concept']} · ".Treatment::label($r['treatment']));
            }
            foreach ($rows as $e) {
                $this->line('   ERP   '.($names[$e['period_id']] ?? '?')." · {$e['date']} · $".number_format((float) $e['amount'], 2)
                    ." · {$e['branch_name']} · {$e['concept']} · ".mb_strimwidth((string) $e['observations'], 0, 60, '…'));
            }
        }
    }

    private function brands(array $data, ErpExpenseRepository $erp, PeriodDataIds $dataIds): void
    {
        $sum = [];
        $add = function (int $period, string $brand, string $column, float $amount) use (&$sum) {
            $sum[$period][$brand][$column] = ($sum[$period][$brand][$column] ?? 0) + $amount;
        };
        foreach ($data['periods'] as $id => $p) {
            foreach ($erp->forDataIds($dataIds->for($p)) as $e) {
                if ($e['marca'] !== null) {
                    $add($id, $e['marca'], $e['universe'] === 'radiografia' ? 'erp_suc' : 'erp_corp', (float) $e['amount']);
                }
            }
        }
        foreach ($data['rows'] as $r) {
            if ($r['source'] === 'banco' && ($brand = OtherBrands::of($r['beneficiary'], $r['concept'], $r['observations'])) !== null) {
                $column = $r['direction'] === 'abono' ? 'abono' : match ($r['treatment']) {
                    Treatment::PENDIENTE => 'pendiente',
                    Treatment::CONCILIADO_ERP => 'conciliado',
                    default => 'otro',
                };
                $add($r['period_id'], $brand, $column, $r['cents'] / 100);
            }
        }
        $rows = [];
        foreach ($data['periods'] as $id => $p) {
            foreach ($sum[$id] ?? [] as $brand => $s) {
                $rows[] = [$p->name, $brand, ...array_map(fn ($c) => number_format($s[$c] ?? 0, 2), ['erp_suc', 'erp_corp', 'conciliado', 'pendiente', 'otro', 'abono'])];
            }
        }
        $this->table(['Mes', 'Marca', 'ERP con sucursal', 'ERP Corporativo', 'Banco conciliado con ERP', 'Banco pendiente', 'Banco ya clasificado', 'Banco regresó'], $rows);
    }
}
