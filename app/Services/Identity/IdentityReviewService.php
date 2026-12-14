<?php

namespace App\Services\Identity;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeMatchRejection;
use App\Models\Period;
use App\Services\Api\EmployeePeriodKpiService;
use App\Services\Catalog\BranchLifecycleService;
use App\Services\Catalog\BranchRouteCatalog;
use App\Services\EmployeeNameCanonicalizer;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de identidades de un periodo para Colaboradores (14-dic-2026).
 *
 * Usa las MISMAS filas por colaborador que Rentabilidad individual y el Excel
 * de colaboradores (EmployeePeriodKpiService) y muestra lo que el sistema no
 * pudo juntar:
 *  - «Ingresos sin nómina»: colocación, recuperación o cartera a nombre de
 *    alguien sin nómina en el periodo (típico: el gestor está escrito distinto
 *    en Lendus que en NOI). Incluye gestores de Lendus sin registro de
 *    colaborador.
 *  - «Nómina sin ingresos»: cobra nómina pero no tiene ingresos propios. En
 *    gerentes y coordinación es normal; en gestores casi siempre es lo mismo
 *    de arriba visto del otro lado.
 * Para cada registro con ingresos sugiere con quién de nómina se parece y por
 * qué. Nunca junta nada solo: el usuario decide (IdentityMergeService).
 */
class IdentityReviewService
{
    public function __construct(
        private readonly EmployeePeriodKpiService $kpis,
        private readonly EmployeeNameCanonicalizer $names,
        private readonly IdentityMergeService $merges,
    ) {}

    /**
     * @param  list<int>|null  $allowedBranchIds  null = todas las sucursales.
     * @return array<string,mixed>
     */
    public function forPeriod(Period $period, ?array $allowedBranchIds): array
    {
        $result = $this->kpis->forPeriod($period);
        $base = [
            'period' => ['id' => $period->id, 'label' => $period->label],
            'merges' => $this->merges->merges(),
            'vacancies' => $this->merges->vacancies(),
            'staff' => $this->staff(),
        ];

        if (($result['status'] ?? null) !== EmployeePeriodKpiService::STATUS_OK) {
            return $base + [
                'available' => false,
                'message' => $result['message'] ?? 'El periodo aún no tiene reporte calculado.',
                'income_without_payroll' => [],
                'payroll_without_income' => [],
                'payroll_people' => [],
            ];
        }

        $canSee = $this->visibility($allowedBranchIds);
        // Sucursal cerrada en el periodo (módulo Sucursales): su cartera residual no
        // es de nadie que haya que conciliar.
        $closed = function (?string $branch) use ($period): bool {
            $official = BranchRouteCatalog::officialBranchFor($branch) ?? $branch;

            return BranchLifecycleService::isOfficial($official) && ! BranchLifecycleService::isActiveInPeriod($official, $period);
        };
        $rows = collect($result['rows'])->filter($canSee)
            ->reject(fn ($r) => (bool) ($r['employee']['is_vacancy'] ?? false))
            ->reject(fn ($r) => $closed($r['branch']['name'] ?? $r['report_branch_name'] ?? null))
            ->values();

        $income = fn (array $r) => (float) ($r['kpis']['placement']['amount'] ?? 0)
            + (float) ($r['kpis']['recovery']['total'] ?? 0)
            + (float) ($r['kpis']['portfolio']['total'] ?? 0);
        $payroll = fn (array $r) => (float) ($r['kpis']['payroll']['human_capital_total'] ?? 0);

        $payrollPeople = $rows->filter(fn ($r) => $payroll($r) > 0)
            ->map(fn ($r) => $this->person($r))
            ->sortBy('name')->values();

        $withoutIncome = $rows->filter(fn ($r) => $payroll($r) > 0 && $income($r) <= 0)
            ->map(fn ($r) => $this->person($r))
            ->sortBy('name')->values();

        $left = $rows->filter(fn ($r) => $income($r) > 0 && $payroll($r) <= 0)
            ->map(fn ($r) => $this->person($r));

        // Gestores de Lendus sin registro de colaborador (solo alcance general:
        // sin registro no hay sucursal autorizada que filtrar).
        if ($allowedBranchIds === null) {
            foreach ($result['unidentified'] ?? [] as $u) {
                $amount = (float) $u['placement'] + (float) $u['recovery'] + (float) $u['portfolio_total'];
                if ($amount <= 0 || trim((string) $u['report_name']) === '' || IdentityMergeService::isVacancy([$u['report_name']]) || $closed($u['report_branch_name'] ?? null)) {
                    continue;
                }
                $left->push([
                    'employee_id' => null,
                    'employee_ids' => [],
                    'name' => mb_strtoupper(trim((string) $u['report_name']), 'UTF-8'),
                    'branch' => $u['report_branch_name'] ?? null,
                    'position' => null,
                    'placement' => (float) $u['placement'],
                    'recovery' => (float) $u['recovery'],
                    'portfolio' => (float) $u['portfolio_total'],
                    'payroll' => 0.0,
                    'opex' => 0.0,
                    'without_record' => true,
                    'looks_vacancy' => self::looksVacancy((string) $u['report_name']),
                ]);
            }
        }

        $rejected = $this->merges->rejectedIdPairs();
        $left = $left->map(function (array $item) use ($payrollPeople, $rejected) {
            $item['suggestions'] = $this->suggest($item, $payrollPeople->all(), $rejected);

            return $item;
        })->sortByDesc(fn ($i) => [($i['suggestions'][0]['score'] ?? 0) > 0 ? 1 : 0, $i['recovery'] + $i['placement']])
            ->values();

        return $base + [
            'available' => true,
            'message' => null,
            'income_without_payroll' => $left->all(),
            'payroll_without_income' => $withoutIncome->all(),
            'payroll_people' => $payrollPeople->map(fn ($p) => [
                'employee_id' => $p['employee_id'],
                'name' => $p['name'],
                'branch' => $p['branch'],
                'position' => $p['position'],
            ])->all(),
        ];
    }

    /**
     * Qué tan parecidos son dos nombres y por qué (null = no se sugiere).
     *
     * @return array{score:int, reason:string}|null
     */
    public function similarity(string $a, string $b): ?array
    {
        $na = $this->names->normalize($a);
        $nb = $this->names->normalize($b);
        if ($na === '' || $nb === '' || $na === $nb) {
            return null;
        }

        $ta = array_values(array_filter(explode(' ', $na), fn ($t) => strlen($t) >= 3));
        $tb = array_values(array_filter(explode(' ', $nb), fn ($t) => strlen($t) >= 3));
        if (count($ta) < 2 || count($tb) < 2) {
            return null;
        }

        $sa = $ta;
        $sb = $tb;
        sort($sa);
        sort($sb);
        if ($sa === $sb) {
            return ['score' => 95, 'reason' => 'Mismas palabras en otro orden'];
        }

        // Palabras iguales o con 1 letra distinta (2 en palabras largas).
        $near = 0;
        $typos = [];
        foreach ($ta as $w) {
            if (in_array($w, $tb, true)) {
                $near++;

                continue;
            }
            foreach ($tb as $v) {
                $max = min(strlen($w), strlen($v)) >= 7 ? 2 : 1;
                if (min(strlen($w), strlen($v)) >= 4 && levenshtein($w, $v) <= $max) {
                    $near++;
                    $typos[] = mb_strtoupper("{$w}/{$v}");
                    break;
                }
            }
        }

        $common = count(array_intersect($ta, $tb));
        $shorter = min(count($ta), count($tb));

        if ($near >= $shorter && $common >= 2 && count($ta) === count($tb)) {
            return ['score' => 90, 'reason' => 'Cambia una letra ('.implode(', ', $typos).')'];
        }
        if ($near >= $shorter && $common >= 2) {
            return ['score' => 75, 'reason' => $typos === [] ? 'Le falta o sobra un nombre' : 'Le falta un nombre y cambia una letra ('.implode(', ', $typos).')'];
        }
        if ($common >= 2 && levenshtein($na, $nb) <= 3) {
            return ['score' => 65, 'reason' => 'Nombre muy parecido'];
        }
        if ($near >= 2 && $near >= $shorter - 1 && $common >= 1) {
            return ['score' => 50, 'reason' => 'Comparten '.$near.' de '.$shorter.' palabras'];
        }

        return null;
    }

    /**
     * Hasta 3 personas con nómina que se parecen a la del registro con ingresos.
     *
     * @param  list<array>  $candidates
     * @param  array<string,true>  $rejected
     * @return list<array>
     */
    private function suggest(array $item, array $candidates, array $rejected): array
    {
        $out = [];
        foreach ($candidates as $c) {
            if ($item['employee_id'] !== null) {
                foreach ($item['employee_ids'] as $id) {
                    if (isset($rejected[EmployeeMatchRejection::pairKey((int) $id, (int) $c['employee_id'])])) {
                        continue 2;
                    }
                }
            }
            $sim = $this->similarity($item['name'], $c['name']);
            if ($sim === null) {
                continue;
            }
            $sameBranch = $this->sameBranch($item['branch'], $c['branch']);
            $out[] = [
                'employee_id' => $c['employee_id'],
                'name' => $c['name'],
                'branch' => $c['branch'],
                'position' => $c['position'],
                'score' => $sim['score'] + ($sameBranch ? 5 : 0),
                'reason' => $sim['reason'].($sameBranch ? ' · misma sucursal' : ''),
            ];
        }

        usort($out, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($out, 0, 3);
    }

    private function sameBranch(?string $a, ?string $b): bool
    {
        $oa = BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($a) ?? $a);
        $ob = BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($b) ?? $b);

        return $oa !== '' && $oa === $ob;
    }

    /** Proyección ligera de una fila de EmployeePeriodKpiService. */
    private function person(array $r): array
    {
        $k = $r['kpis'];
        $raw = $r['branch']['name'] ?? $r['report_branch_name'] ?? null;

        return [
            'employee_id' => (int) $r['employee']['id'],
            'employee_ids' => array_map('intval', $r['employee']['employee_ids'] ?? [$r['employee']['id']]),
            'name' => mb_strtoupper(trim((string) ($r['employee']['full_name'] ?? $r['employee']['report_name'] ?? '')), 'UTF-8'),
            'branch' => BranchRouteCatalog::officialBranchFor($raw) ?? $raw,
            'position' => $r['employee']['position'] ?? null,
            'placement' => (float) ($k['placement']['amount'] ?? 0),
            'recovery' => (float) ($k['recovery']['total'] ?? 0),
            'portfolio' => (float) ($k['portfolio']['total'] ?? 0),
            'payroll' => (float) ($k['payroll']['human_capital_total'] ?? 0),
            'opex' => (float) ($k['opex']['total'] ?? 0),
            'without_record' => false,
            'looks_vacancy' => self::looksVacancy((string) ($r['employee']['full_name'] ?? $r['employee']['report_name'] ?? '')),
        ];
    }

    /**
     * Personal con nómina NOI (cualquier periodo), una fila por persona, con su
     * puesto y última sucursal: para elegir quién cubrió una vacante.
     *
     * @return list<array{employee_id:int, name:string, position:?string, branch:?string}>
     */
    private function staff(): array
    {
        $ids = DB::table('fact_noi_movements')->whereNotNull('employee_id')->distinct()->pluck('employee_id');
        $branches = DB::table('employee_branch_assignments as a')
            ->join('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereIn('a.employee_id', $ids)
            ->orderBy('a.period_id')
            ->get(['a.employee_id', 'b.name'])
            ->mapWithKeys(fn ($r) => [(int) $r->employee_id => $r->name])->all();

        return Employee::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'full_name', 'position'])
            ->unique(fn ($e) => $this->names->normalize((string) $e->full_name))
            ->map(fn ($e) => [
                'employee_id' => (int) $e->id,
                'name' => mb_strtoupper(trim((string) $e->full_name), 'UTF-8'),
                'position' => $e->position,
                'branch' => isset($branches[$e->id]) ? (BranchRouteCatalog::officialBranchFor($branches[$e->id]) ?? $branches[$e->id]) : null,
            ])
            ->sortBy('name')->values()->all();
    }

    /** El nombre parece un usuario genérico (VACANTE, VENCIDOS…), no una persona. */
    public static function looksVacancy(string $name): bool
    {
        return (bool) preg_match('/\b(VACANTE|VACANTES|VENCIDOS?|CARTERA|RUTA|SIN GESTOR)\b/iu', $name);
    }

    /**
     * Mismo criterio de alcance que Rentabilidad individual: branch asignado
     * permitido o su sucursal oficial permitida.
     *
     * @param  list<int>|null  $allowed
     */
    private function visibility(?array $allowed): \Closure
    {
        if ($allowed === null) {
            return fn (array $r) => true;
        }

        $official = Branch::query()->whereIn('id', $allowed)->pluck('name')
            ->map(fn ($n) => BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($n) ?? $n))
            ->filter()->unique()->all();

        return function (array $r) use ($allowed, $official) {
            $raw = $r['branch']['name'] ?? $r['report_branch_name'] ?? null;

            return in_array((int) ($r['branch_id'] ?? 0), $allowed, true)
                || in_array(BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($raw) ?? $raw), $official, true);
        };
    }
}
