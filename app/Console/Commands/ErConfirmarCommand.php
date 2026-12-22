<?php

namespace App\Console\Commands;

use App\Models\Period;
use App\Services\EstadoResultados\Calculation\EstadoResultadosDatasetBuilder;
use App\Services\EstadoResultados\Classification\ClassificationService;
use App\Services\EstadoResultados\Control\PayrollPaymentMatcher;
use App\Services\EstadoResultados\Reconciliation\CorporatePayrollRepository;
use App\Services\EstadoResultados\Reporting\PeriodLockGuard;
use App\Services\EstadoResultados\Support\Treatment as T;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Confirma de un golpe las partidas que el ER deja abiertas (22-dic-2026):
 *  - nómina pagada por banco que YA está en el NOI de corporativo ⇒ deja de restarse dos veces;
 *  - nómina que no está en el NOI ⇒ se confirma como gasto;
 *  - traspasos sin contraparte ⇒ se confirman, salvo los que no dicen «cuentas propias» y parecen un pago, o los que
 *    se emparejan solos al subir el estado de cuenta que falta.
 * Lo que no se puede comprobar se queda abierto y se lista.
 *
 *   php artisan er:confirmar
 *   php artisan er:confirmar --aplicar
 */
class ErConfirmarCommand extends Command
{
    protected $signature = 'er:confirmar
        {--period=* : ID(s) de periodo; sin esto, todos los no aprobados}
        {--aplicar : Guarda (sin esto sólo es vista previa)}
        {--usuario= : ID del usuario que queda en la bitácora}';

    protected $description = 'Confirma nómina ya incluida en el NOI y traspasos entre cuentas, sin contar dos veces.';

    public function handle(EstadoResultadosDatasetBuilder $builder, PayrollPaymentMatcher $payroll, CorporatePayrollRepository $corp, ClassificationService $classifications, PeriodLockGuard $lock): int
    {
        $all = Period::query()->whereIn('id', DB::table('estado_resultados_movements')->distinct()->pluck('period_id'))->orderBy('start_date')->get();
        $payroll->load($corp, $all);
        $only = array_map('intval', (array) $this->option('period'));
        // Meses calendario con estado de cuenta de la administrativa: sin él, el traspaso no tiene con qué emparejarse.
        $adminMonths = DB::table('estado_resultados_movements')->where('account_slot', 'administrativa')->distinct()->pluck('movement_date')
            ->mapWithKeys(fn ($d) => [substr((string) $d, 0, 7) => true])->all();

        $adminAccounts = DB::table('estado_resultados_uploads')->where('account_slot', 'administrativa')->distinct()->pluck('account_label')
            ->mapWithKeys(fn ($l) => [substr((string) preg_replace('/\D/', '', (string) $l), -4) => true])->all();

        $summary = [];
        $open = [];
        foreach ($all as $period) {
            if (($only !== [] && ! in_array((int) $period->id, $only, true)) || $lock->isLocked($period)) {
                continue;
            }
            $d = $builder->build($period);
            [$decided, $left] = $this->decide($d, $payroll, $adminMonths, $adminAccounts);
            $double = 0;
            $count = ['noi' => 0, 'nomina' => 0, 'traspaso' => 0];
            foreach ($decided as $x) {
                $count[$x['kind']]++;
                $double += $x['double'];
            }
            foreach ($left as [$m, $why]) {
                $open[] = [$period->name, $m, $why];
            }
            $summary[] = [$period->name, $count['noi'], number_format($double / 100, 2), $count['nomina'], $count['traspaso'], count($left)];
            if ($this->option('aplicar')) {
                $this->save($classifications, $period, $decided);
            }
        }

        $this->table(['Mes', 'Ya en el NOI', 'Se restaba doble', 'Nómina confirmada', 'Traspasos confirmados', 'Quedan abiertos'], $summary);
        $this->line('Quedan abiertos (tú decides):');
        foreach ($open as [$name, $m, $why]) {
            $this->output->writeln('  '.implode(' | ', array_map(fn ($v) => trim((string) preg_replace('/\s+/', ' ', (string) $v)),
                [$name, $m['date'], $m['account_label'], number_format((float) $m['cargo'] ?: -(float) $m['abono'], 2), $m['concept'], $m['beneficiary'], $m['reference'], $why])), OutputInterface::OUTPUT_RAW);
        }
        $this->option('aplicar') ? $this->info('✓ Guardado.') : $this->warn('Vista previa: no se guardó nada. Agrega --aplicar para guardar.');

        return self::SUCCESS;
    }

    /**
     * @return array{0:list<array{m:array, to:string, why:string, kind:string, double:int, considered:?int}>, 1:list<array{0:array, 1:string}>}
     */
    private function decide(array $d, PayrollPaymentMatcher $payroll, array $adminMonths, array $adminAccounts): array
    {
        $byFp = array_column($d['movements'], null, 'fingerprint');
        $openOf = function (string $key) use ($d, $byFp): array {
            foreach ($d['validation']['unresolved'] as $u) {
                if ($u['key'] === $key) {
                    return array_values(array_filter(array_map(fn ($r) => $byFp[$r['fingerprint']] ?? null, $u['open_items'] ?? [])));
                }
            }

            return [];
        };
        $cents = fn (array $m, string $side) => (int) round((float) $m[$side] * 100);
        $decided = [];
        $left = [];
        $add = function (array $m, string $to, string $why, string $kind, int $double = 0, ?int $considered = null) use (&$decided) {
            $decided[] = compact('m', 'to', 'why', 'kind', 'double', 'considered');
        };

        // Pagos que nombran a alguien del NOI: hoy están pendientes (no restan), así que no hay doble resta.
        foreach ($d['movements'] as $m) {
            if ($m['treatment'] !== T::PENDIENTE || $m['override'] !== null || $m['source'] !== 'banco' || $m['rule_code'] !== 'nomina_corporativa_en_noi_corporativo') {
                continue;
            }
            $payroll->employeeFor($m['date'], $cents($m, 'cargo'), $m['beneficiary']); // aparta su nómina
            $add($m, T::CUBIERTO_NOI_CORPORATIVO, 'su nómina ya está en el NOI de corporativo', 'noi');
        }

        foreach ($openOf('noi_corporativo_doble_conteo') as $m) {
            $text = mb_strtoupper($m['concept'].' '.$m['beneficiary']);
            $amount = $cents($m, 'cargo');
            if ($m['source'] !== 'banco') {
                $left[] = [$m, 'requisición del ERP en nómina: confirma qué es'];
            } elseif (str_contains($text, 'PROYECTO 7')) {
                $x = str_contains($text, 'ATLIXCO') ? null : $payroll->dispersion($m['date'], $amount);
                if ($x === null) {
                    $left[] = [$m, 'nómina por Proyecto 7 que no está en el NOI de corporativo: pregunta a contabilidad'];

                    continue;
                }
                $why = 'el neto de la quincena ya está en el NOI de corporativo; el resto es la comisión de 1 % del despacho'
                    .($x['missing'] > 0 ? ' y $'.number_format($x['missing'] / 100, 2).' de nómina que el NOI no trae' : '');
                $add($m, T::PENDIENTE, $why, 'noi', $amount, $x['covered']);
            } elseif ($payroll->employeeFor($m['date'], $amount, $m['beneficiary']) !== null) {
                $add($m, T::CUBIERTO_NOI_CORPORATIVO, 'el importe es exactamente una nómina de la quincena que ya está en el NOI de corporativo', 'noi', $amount);
            } elseif ($payroll->names($m['beneficiary']) && ! str_contains($text, 'FINIQUITO')) {
                $left[] = [$m, 'la persona está en el NOI pero el importe no coincide'];
            } else {
                $add($m, T::NOMINA_CORPORATIVA, 'este pago no está en el NOI de corporativo: es gasto adicional', 'nomina');
            }
        }

        $transfers = $openOf('traspasos_sin_contraparte');
        foreach ($transfers as $m) {
            $out = $cents($m, 'cargo');
            // La referencia del banco dice la otra cuenta («TRASPASO CUENTAS PROPIAS/ … CUENTA: 0123456789»).
            $isOwn = (bool) preg_match('/CUENTAS PROPIAS.*CUENTA:\s*\d*(\d{4})\b/i', (string) $m['reference'], $ref);
            $toAdmin = ! $isOwn || isset($adminAccounts[$ref[1]]);
            if ($m['account_slot'] !== 'administrativa' && $toAdmin && ! isset($adminMonths[substr($m['date'], 0, 7)])) {
                $left[] = [$m, 'falta el estado de cuenta de la administrativa de ese mes: al subirlo se empareja solo'];
            } elseif (! $isOwn && $out >= 5000000 && ! $this->isRound($out) && ! $this->comesBack($m, $out, $transfers, $cents)) {
                $left[] = [$m, 'importe no cerrado que no regresa: ¿es pago a alguien y no un traspaso?'];
            } else {
                $add($m, T::TRANSFERENCIA_INTERNA, 'traspaso entre cuentas propias', 'traspaso');
            }
        }

        return [$decided, $left];
    }

    /** Múltiplo de $500 (±1 centavo, como las pruebas SPEI de $0.01). */
    private function isRound(int $cents): bool
    {
        $r = $cents % 50000;

        return min($r, 50000 - $r) <= 1;
    }

    /** ¿El mismo importe vuelve a entrar en los 5 días siguientes? */
    private function comesBack(array $m, int $out, array $transfers, callable $cents): bool
    {
        $limit = date('Y-m-d', strtotime($m['date'].' +5 days'));
        foreach ($transfers as $t) {
            if ($cents($t, 'abono') === $out && $t['date'] >= $m['date'] && $t['date'] <= $limit) {
                return true;
            }
        }

        return false;
    }

    private function save(ClassificationService $classifications, Period $period, array $decided): void
    {
        $user = $this->option('usuario') !== null ? (int) $this->option('usuario') : null;
        DB::transaction(function () use ($classifications, $period, $decided, $user) {
            foreach ($decided as $x) {
                $classifications->classify($period, [['fingerprint' => $x['m']['fingerprint'], 'source' => $x['m']['source'], 'current' => $x['m']['treatment'], 'confirm' => true]],
                    $x['to'], 'er:confirmar: '.$x['why'], $user,
                    $x['considered'] !== null ? ['reason' => 'otra_fuente', 'amount' => number_format($x['considered'] / 100, 2, '.', '')] : null);
            }
        });
    }
}
