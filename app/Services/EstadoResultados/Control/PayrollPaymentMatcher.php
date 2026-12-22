<?php

namespace App\Services\EstadoResultados\Control;

use App\Models\EstadoResultados\EstadoResultadosPayrollUpload;
use App\Services\EstadoResultados\Reconciliation\CorporatePayrollRepository;
use App\Services\EstadoResultados\Support\PersonName;
use Illuminate\Support\Facades\DB;

/**
 * Compara pagos de nómina del banco contra las quincenas del NOI de corporativo (22-dic-2026).
 *
 *  - Pago a una persona: su neto de la quincena (con o sin el subsidio al empleo aplicado).
 *  - Dispersión del despacho («NOM CORPORATIVO + COMISION»): el neto de TODA la quincena más su
 *    comisión de 1 %. La nómina ya está en el NOI; sólo la comisión es un gasto nuevo.
 *
 * Los importes se manejan en centavos.
 */
class PayrollPaymentMatcher
{
    /** Comisión del despacho que dispersa la nómina. */
    private const DISPERSION_FEE = 1.01;

    /** Renglones del NOI que informan pero no se pagan (P107 = tope diario, P105 = ISR ajustado). */
    private const INFORMATIVE = '/^P10[57]\b/i';

    /** @var array<string, list<array<string, array{perc:int, ded:int, subsidy:int}>>> «mes|ranura» ⇒ quincenas ⇒ colaborador */
    private array $halves = [];

    /** @var array<string, true> nóminas ya usadas por otro pago */
    private array $used = [];

    /** @param  iterable<object>  $periods  periodos con NOI (un NOI por mes calendario) */
    public function load(CorporatePayrollRepository $corp, iterable $periods): void
    {
        $this->halves = $this->used = [];
        foreach ($periods as $p) {
            foreach (array_filter($corp->forPeriod((int) $p->id)['uploads']) as $variant => $upload) {
                $rows = DB::table('estado_resultados_payroll_lines')->where('upload_id', $upload->id)->orderBy('source_row')->orderBy('id')
                    ->get(['employee_name', 'name_key', 'concept', 'concept_type', 'amount']);
                $this->halves[sprintf('%04d-%02d', $p->year, $p->month).'|'.$variant] = self::split($rows);
            }
        }
    }

    /**
     * Separa las quincenas de un mes: empieza otra cuando un colaborador vuelve a aparecer.
     *
     * @return list<array<string, array{perc:int, ded:int, subsidy:int}>>
     */
    private static function split(iterable $rows): array
    {
        $halves = [[]];
        $last = null;
        foreach ($rows as $r) {
            $key = (string) ($r->name_key ?: mb_strtoupper(trim((string) $r->employee_name)));
            if ($key !== $last && isset($halves[array_key_last($halves)][$key])) {
                $halves[] = [];
            }
            $last = $key;
            $h = array_key_last($halves);
            $halves[$h][$key] ??= ['perc' => 0, 'ded' => 0, 'subsidy' => 0];
            $cents = (int) round((float) $r->amount * 100);
            if (preg_match(self::INFORMATIVE, trim((string) $r->concept))) {
                continue;
            }
            if ($r->concept_type === 'percepcion') {
                $halves[$h][$key]['perc'] += $cents;
            } elseif ($r->concept_type === 'deduccion') {
                $halves[$h][$key]['ded'] += $cents;
                $halves[$h][$key]['subsidy'] += str_starts_with(strtoupper(trim((string) $r->concept)), 'D111') ? $cents : 0;
            }
        }

        return $halves;
    }

    /** ¿El texto nombra (completo o en corto) a alguien de cualquier NOI de corporativo cargado? */
    public function names(?string $person): bool
    {
        foreach ($this->halves as $halves) {
            foreach ($halves as $employees) {
                foreach (array_keys($employees) as $key) {
                    if (self::samePerson($person, $key)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Colaborador del NOI cuyo neto es EXACTAMENTE el pago; cada nómina se usa una vez. Busca en el mes
     * calendario del pago y, si no está, en los contiguos (una quincena puede pagarse al mes siguiente).
     */
    public function employeeFor(string $date, int $cents, ?string $person): ?string
    {
        $first = substr($date, 0, 7).'-01';
        foreach (['+0 month', '-1 month', '+1 month'] as $shift) {
            $month = date('Y-m', strtotime($first.' '.$shift));
            foreach ([EstadoResultadosPayrollUpload::VARIANT_FISCAL, EstadoResultadosPayrollUpload::VARIANT_NOI] as $variant) {
                foreach ($this->halves[$month.'|'.$variant] ?? [] as $h => $employees) {
                    foreach ($employees as $key => $e) {
                        $id = "{$month}|{$variant}|{$h}|{$key}";
                        if (isset($this->used[$id]) || $cents <= 0 || ! in_array($cents, [$e['perc'], $e['perc'] - $e['ded'], $e['perc'] - $e['ded'] + $e['subsidy']], true)
                            || (trim((string) $person) !== '' && ! self::samePerson($person, $key))) {
                            continue;
                        }
                        $this->used[$id] = true;

                        return $key;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Parte de una dispersión que ya está en el NOI. null = no hay NOI de esa quincena o no cuadra (±5 %).
     *
     * @return array{covered:int, rest:int, missing:int}|null missing = nómina pagada que el NOI no trae
     */
    public function dispersion(string $date, int $cents): ?array
    {
        $half = $this->halves[substr($date, 0, 7).'|'.EstadoResultadosPayrollUpload::VARIANT_NOI][(int) substr($date, 8, 2) <= 20 ? 0 : 1] ?? null;
        $net = $half === null ? 0 : array_sum(array_map(fn ($e) => $e['perc'] - $e['ded'], $half));
        $paid = (int) round($cents / self::DISPERSION_FEE);
        if ($net <= 0 || abs($paid - $net) > $net * 0.05) {
            return null;
        }
        $missing = abs($paid - $net) <= 1 ? 0 : max(0, $paid - $net);
        $covered = min($net, $cents);

        return ['covered' => $covered, 'rest' => $cents - $covered, 'missing' => $missing];
    }

    /** El nombre del banco (≥ 3 palabras) está contenido en el del NOI. */
    private static function samePerson(?string $person, string $key): bool
    {
        $tokens = PersonName::tokens($person);

        return count($tokens) >= 3 && array_diff($tokens, explode(' ', $key)) === [];
    }
}
