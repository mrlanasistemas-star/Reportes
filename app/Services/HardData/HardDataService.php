<?php

namespace App\Services\HardData;

use App\Models\Branch;
use App\Models\Period;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\Api\EmployeePeriodKpiService;
use App\Services\Catalog\BranchRouteCatalog;
use App\Services\Categories\EmployeeCategoryService;
use App\Services\People\PeopleMatcher;
use App\Services\People\PeopleRosterClient;
use Carbon\CarbonImmutable;

/**
 * Módulo «Rentabilidad individual» — resumen de las cifras finales por colaborador y periodo
 * SIN abrir la radiografía completa.
 *
 * NO calcula nada nuevo: proyecta las filas de EmployeePeriodKpiService (las
 * MISMAS fuentes que el Excel de colaboradores, la vista Web de un colaborador y
 * la API v1 — colocación, recuperación, cartera, mora, nómina, OPEX y EBITDA)
 * a una forma ligera para la pantalla, y aplica el alcance del módulo
 * (ProfitabilityScope) contra la sucursal HISTÓRICA del periodo.
 *
 * Esa fuente ya cachea 12 h por periodo + versión de radiografía, así que abrir
 * un periodo ya consultado es instantáneo y se invalida solo al regenerar.
 *
 * Puesto, sucursal y bajas vienen de MR LANA PEOPLE (fuente de verdad del
 * personal) cuando hay conexión; si no, de Reportería. El ALCANCE (qué filas ve
 * cada usuario) siempre se decide con la sucursal de Reportería.
 */
class HardDataService
{
    public function __construct(
        private readonly EmployeePeriodKpiService $kpis,
        private readonly ProfitabilityScope $scope,
        private readonly PeopleRosterClient $people,
        private readonly PeopleMatcher $matcher,
        private readonly EmployeeCategoryService $categories,
    ) {}

    /**
     * Periodos con radiografía vigente (más reciente primero). Excluye periodos
     * de prueba con año futuro (mismo criterio que el Dashboard).
     *
     * @return list<array{id:int, name:string, range:?string, type:string, year:?int, month:?int}>
     */
    public function periods(): array
    {
        $ids = PeriodSummary::query()
            ->where('status', 'generated')
            ->whereNull('invalidated_at')
            ->pluck('period_id')
            ->unique();

        return Period::query()
            ->whereIn('id', $ids)
            ->where('year', '<=', now()->year)
            ->orderByDesc('start_date')
            ->get()
            ->map(fn (Period $p) => $this->describePeriod($p))
            ->values()
            ->all();
    }

    /**
     * Rentabilidad individual de un periodo para el usuario: filas ligeras + metadatos.
     *
     * @return array{period:array, status:string, message:?string, calculated_at:?string, rows:list<array>, scope:array}
     */
    public function dataset(Period $period, User $user): array
    {
        ['result' => $result, 'rows' => $rows, 'in_scope' => $inScopeCount, 'roster' => $roster]
            = $this->rowsFor($period, $this->scope->allowedBranchIds($user));
        $matched = collect($rows)->whereNotNull('people')->count();

        return [
            'period' => $this->describePeriod($period),
            'status' => $result['status'],
            'message' => $result['message'],
            'calculated_at' => $result['calculated_at'],
            'rows' => $rows,
            // Categorías que pueden aparecer (módulo «Categorías»): filtros y leyenda de la pantalla.
            'categories' => $this->categories->legend(),
            'hidden' => $inScopeCount - count($rows),
            'people' => [
                'configured' => $this->people->configured(),
                'connected' => $roster['connected'],
                'stale' => $roster['stale'],
                'synced_at' => $roster['synced_at'],
                'matched' => $matched,
                'unmatched' => count($rows) - $matched,
                'extras' => $roster['extras'] ?? ['contacto' => false, 'foto' => false],
                'error' => $roster['error'] === null || $roster['error'] === 'not_configured' ? $roster['error'] : 'unreachable',
            ],
            'scope' => $this->scopeSummary($user),
        ];
    }

    /**
     * Filas de Rentabilidad individual de un periodo para un conjunto de
     * sucursales permitidas (null = todas): MISMO filtro de alcance, mismas
     * personas (trabajaron el periodo o son personal de apoyo activo) y mismo
     * enriquecimiento con People que la pantalla del módulo. Lo reutiliza el
     * Análisis de Pareto (nivel sucursal → gestores) con el alcance de SU módulo,
     * para que las cifras por colaborador sean exactamente las de este módulo.
     *
     * @param  list<int>|null  $allowedBranchIds
     * @return array{result:array, rows:list<array>, in_scope:int, roster:array}
     */
    public function rowsFor(Period $period, ?array $allowedBranchIds): array
    {
        $result = $this->kpis->forPeriod($period);
        $canSee = $this->visibilityFilter($allowedBranchIds);

        $inScope = collect($result['rows'])->filter($canSee);
        $roster = $this->people->roster();
        $this->matcher->load($roster['people']);
        $rows = $inScope
            ->map(fn (array $r) => $this->withPeople($this->slim($r)) + ['_worked' => $this->workedInPeriod($r)])
            ->filter(fn (array $r) => $r['_worked'] || $this->isSupportStaff($r) || $this->isVacancyWithData($r))
            ->map(function (array $r) use ($period) {
                $worked = $r['_worked'];
                unset($r['_worked']);

                // Usuario VACANTE: se muestra como «Vacante», nunca como persona
                // ni en alertas (EBITDA negativo / sin colocación).
                if ($r['vacancy']) {
                    $r['support'] = true;
                    $r['status'] = 'VACANTE';

                    return array_merge($r, self::vacancyCategory());
                }

                $r['support'] = ! $worked;

                // Categoría según el esquema de su puesto (o el General); sin
                // cartera y sin esquema propio → «Sin cartera».
                return array_merge($r, $this->categories->classify($r, $period, $worked, (string) $r['category']));
            })
            ->values()
            ->all();

        return ['result' => $result, 'rows' => $rows, 'in_scope' => $inScope->count(), 'roster' => $roster];
    }

    /**
     * Alcance para la pantalla: modo, sucursales oficiales y si puede exportar.
     *
     * @return array{general:bool, mode:string, label:string, branches:list<string>, can_export:bool, message:?string}
     */
    public function scopeSummary(User $user): array
    {
        $d = $this->scope->describe($user);

        return [
            'general' => $d['general'],
            'mode' => $d['mode'],
            'label' => $d['label'],
            'branches' => $d['branches'],
            'can_export' => $this->scope->canExport($user),
            'message' => ! $d['general'] && $d['branches'] === []
                ? 'Tu usuario no tiene una sucursal asignada. Pide a un administrador que la asigne en Usuarios.'
                : null,
        ];
    }

    /**
     * Un colaborador a lo largo de los periodos con radiografía (más antiguo
     * primero, máximo $limit). Solo periodos del mismo tipo que $type para que
     * la tendencia compare cosas comparables (mensual con mensual).
     *
     * @return list<array>
     */
    public function history(int $employeeId, User $user, string $type = 'monthly', int $limit = 12): array
    {
        $canSee = $this->visibilityFilter($this->scope->allowedBranchIds($user));
        $this->matcher->load($this->people->roster()['people']);

        $periods = Period::query()
            ->whereIn('id', collect($this->periods())->pluck('id'))
            ->where('type', $type)
            ->orderByDesc('start_date')
            ->limit($limit)
            ->get()
            ->reverse();

        return $periods->map(function (Period $period) use ($employeeId, $canSee) {
            $row = collect($this->kpis->forPeriod($period)['rows'])
                ->first(fn (array $r) => in_array($employeeId, $r['employee']['employee_ids'] ?? [$r['employee']['id'] ?? null], true));

            $vacancy = (bool) ($row['employee']['is_vacancy'] ?? false);
            if ($row === null || ! $canSee($row) || ! ($vacancy || $this->workedInPeriod($row) || (float) ($row['kpis']['payroll']['human_capital_total'] ?? 0) > 0)) {
                return ['period' => $this->describePeriod($period), 'present' => false];
            }

            $k = $row['kpis'];
            // Misma categoría que la pantalla del periodo (esquema de su puesto o el General).
            $category = $vacancy
                ? self::vacancyCategory()
                : $this->categories->classify($this->withPeople($this->slim($row)), $period, $this->workedInPeriod($row), (string) $k['ebitda']['category']);

            return [
                'period' => $this->describePeriod($period),
                'present' => true,
                'branch' => $this->officialBranch($row)['branch'],
                'placement' => $k['placement']['amount'],
                'recovery' => $k['recovery']['total'],
                'portfolio' => $k['portfolio']['total'],
                'overdue' => $k['portfolio']['overdue'],
                'mora_pct' => $k['portfolio']['mora_pct'],
                'payroll' => $k['payroll']['human_capital_total'],
                'opex' => $k['opex']['total'],
                'ebitda' => $k['ebitda']['ebitda'],
                'category' => $category['category'],
                'category_label' => $category['category_label'],
                'category_color' => $category['category_color'],
            ];
        })->values()->all();
    }

    /**
     * Sucursal OFICIAL de la fila (BranchRouteCatalog): varias asignaciones
     * apuntan a un branch que en realidad es una RUTA (CRUZ AZUL y ATOTONILCO
     * → TULA, CORDOBA PADELMA → CORDOBA, MAT-CEN → ATLIXCO…). Una ruta nunca
     * es sucursal: se muestra la sucursal dueña y la ruta pasa a la lista de
     * rutas. Si el nombre no está en el catálogo se deja tal cual (nunca se
     * adivina por parecido).
     *
     * @return array{branch:?string, route:?string}
     */
    private function officialBranch(array $r): array
    {
        $raw = $r['branch']['name'] ?? $r['report_branch_name'] ?? null;
        $official = BranchRouteCatalog::officialBranchFor($raw);

        if ($official === null) {
            foreach (BranchRouteCatalog::HISTORICAL_FINANCIAL_BRANCHES as $historical) {
                if (BranchRouteCatalog::normalize($historical) === BranchRouteCatalog::normalize($raw)) {
                    return ['branch' => $historical, 'route' => null];
                }
            }

            return ['branch' => $raw, 'route' => null];
        }

        $isRoute = BranchRouteCatalog::normalize($official) !== BranchRouteCatalog::normalize($raw);

        return ['branch' => $official, 'route' => $isRoute ? BranchRouteCatalog::route($raw)['route'] ?? $raw : null];
    }

    /**
     * Filtro de alcance: el branch asignado está permitido, o su sucursal
     * oficial es una de las sucursales permitidas (un gerente de TULA ve a quien
     * quedó asignado a la ruta CRUZ AZUL).
     *
     * @param  list<int>|null  $allowed
     * @return \Closure(array): bool
     */
    private function visibilityFilter(?array $allowed): \Closure
    {
        if ($allowed === null) {
            return fn (array $r) => true;
        }

        $allowedOfficial = Branch::query()->whereIn('id', $allowed)->pluck('name')
            ->map(fn ($name) => BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($name) ?? $name))
            ->filter()->unique()->all();

        return fn (array $r) => in_array((int) ($r['branch_id'] ?? 0), $allowed, true)
            || in_array(BranchRouteCatalog::normalize($this->officialBranch($r)['branch']), $allowedOfficial, true);
    }

    /**
     * Solo cuentan quienes trabajaron el periodo: con ingreso base y con nómina
     * pagada. Sin ingresos o sin pago = baja / vacante, no se muestra (y no suma
     * en los totales de la pantalla).
     */
    /** Categoría de quien cobra nómina sin ingresos propios (gerentes, coordinación, mesa de control…). */
    public const SUPPORT_CATEGORY = 'SIN CARTERA';

    /**
     * Personal de apoyo: cobró nómina en el periodo pero no genera ingresos
     * propios (no tiene cartera). Solo se muestra si People confirma que está
     * ACTIVO; sin People no se distingue de una baja con finiquito y se oculta.
     */
    private function isSupportStaff(array $row): bool
    {
        return (float) ($row['payroll'] ?? 0) > 0
            && (float) ($row['income_base'] ?? 0) <= 0
            && $row['people'] !== null
            && ! $row['people']['is_baja'];
    }

    /** Vacante con algún ingreso o gasto en el periodo. */
    private function isVacancyWithData(array $row): bool
    {
        return ($row['vacancy'] ?? false)
            && ((float) $row['income_base'] > 0 || (float) $row['placement'] > 0 || (float) $row['recovery'] > 0
                || (float) $row['portfolio'] > 0 || (float) $row['payroll'] > 0 || (float) $row['opex'] > 0);
    }

    /** Categoría fija de un usuario vacante. */
    public static function vacancyCategory(): array
    {
        return [
            'category' => 'VACANTE',
            'category_label' => 'Vacante',
            'category_color' => '#94a3b8',
            'category_scheme' => null,
            'category_detail' => 'Usuario vacante: ingresos y gastos de una ruta sin persona asignada (no es un colaborador).',
        ];
    }

    private function workedInPeriod(array $r): bool
    {
        $k = $r['kpis'] ?? [];

        return (float) ($k['ebitda']['income_base'] ?? 0) > 0
            && (float) ($k['payroll']['human_capital_total'] ?? 0) > 0;
    }

    /**
     * Puesto, sucursal y estatus de People sobre la fila (si se empata). Se
     * conserva la sucursal de Reportería en `reportes_branch` para comparar.
     */
    private function withPeople(array $row): array
    {
        $row['reportes_branch'] = $row['branch'];
        $row['position'] = PeopleMatcher::position($row['position']);
        $row['people'] = null;
        $row += ['hire_date' => null, 'seniority' => null, 'phone' => null, 'email' => null, 'photo_url' => null];
        $hit = $this->matcher->isEmpty() ? null : $this->matcher->match($row['code'], $row['name']);

        if ($hit === null) {
            return $row;
        }

        $p = $hit['person'];
        $row['position'] = PeopleMatcher::position($p['position']) ?? $row['position'];
        $row['branch'] = PeopleMatcher::officialBranch($p['branch']) ?? $row['branch'];

        if ($p['is_baja']) {
            $row['status'] = 'BAJA';
        }

        $row['people'] = [
            'via' => $hit['via'],
            'number' => $p['number'],
            'status' => $p['status'],
            'is_baja' => $p['is_baja'],
            'baja_date' => $p['baja_date'],
        ];
        $row['hire_date'] = $p['hire_date'] ?? null;
        $row['seniority'] = self::seniority($p['hire_date'] ?? null, $p['is_baja'] ? ($p['baja_date'] ?? null) : null);
        $row['phone'] = ($p['phone_corporate'] ?? null) ?? ($p['phone'] ?? null);
        $row['email'] = self::corporateEmail($p['email_corporate'] ?? null, $row['position']);
        $row['photo_url'] = self::photoUrl($p['id'] ?? null, $p['photo_version'] ?? null);

        return $row;
    }

    /**
     * Antigüedad desde la fecha de ingreso de People hasta hoy (o hasta su baja).
     *
     * @return array{months:int, label:string}|null
     */
    public static function seniority(?string $hireDate, ?string $until = null): ?array
    {
        try {
            if ($hireDate === null) {
                return null;
            }

            $from = CarbonImmutable::parse($hireDate)->startOfDay();
            $to = $until !== null ? CarbonImmutable::parse($until)->startOfDay() : CarbonImmutable::today();
        } catch (\Throwable) {
            return null;
        }

        if ($from->greaterThan($to)) {
            return null;
        }

        $months = (int) floor($from->diffInMonths($to));
        $years = intdiv($months, 12);
        $rest = $months % 12;
        $parts = array_filter([
            $years > 0 ? $years.($years === 1 ? ' año' : ' años') : null,
            $rest > 0 ? $rest.($rest === 1 ? ' mes' : ' meses') : null,
        ]);

        return ['months' => $months, 'label' => $parts === [] ? 'Menos de 1 mes' : implode(' ', $parts)];
    }

    /**
     * Correo de la empresa (@mr-lana.com): solo gerentes, subgerentes y
     * coordinación lo tienen. Un correo de otro dominio nunca se muestra.
     */
    public static function corporateEmail(?string $email, ?string $position): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        $domain = '@'.ltrim(mb_strtolower((string) config('services.people.corporate_domain', 'mr-lana.com')), '@');
        $role = EmployeeCategoryService::normalizePosition($position);

        if ($email === '' || ! str_ends_with($email, $domain) || preg_match('/GERENTE|GERENCIA|COORDINA/', $role) !== 1) {
            return null;
        }

        return $email;
    }

    /** Ruta firmada de la foto (relativa al sitio); solo el servidor puede emitirla. */
    public static function photoUrl(?string $personId, ?string $version): ?string
    {
        if ($personId === null || $version === null || preg_match('/^\d+$/', $personId) !== 1 || preg_match('/^[A-Za-z0-9]+$/', $version) !== 1) {
            return null;
        }

        return "/rentabilidad-individual/fotos/{$personId}/{$version}/".self::photoSignature($personId, $version);
    }

    /**
     * Archivo local de la foto de una fila (copia privada; la baja de People la
     * primera vez), para incrustarla en el PDF y el Excel.
     *
     * @return array{path:string, mime:string}|null
     */
    public function photoFile(array $row): ?array
    {
        if (preg_match('#/fotos/(\d+)/([A-Za-z0-9]+)/#', (string) ($row['photo_url'] ?? ''), $m) !== 1) {
            return null;
        }

        $photo = $this->people->photo($m[1], $m[2]);

        return $photo === null ? null : self::thumbnail($photo);
    }

    /**
     * Copia reducida (máx. 240 px, JPEG) junto a la original: las fotos de
     * celular pesan varios MB y harían lento el PDF y pesado el Excel. Si no se
     * puede reducir (sin GD o formato raro) se usa la original.
     *
     * @param  array{path:string, mime:string}  $photo
     * @return array{path:string, mime:string}
     */
    private static function thumbnail(array $photo): array
    {
        $thumb = $photo['path'].'.thumb.jpg';

        if (is_file($thumb)) {
            return ['path' => $thumb, 'mime' => 'image/jpeg'];
        }

        try {
            if (! function_exists('imagecreatefromstring') || ($source = @imagecreatefromstring((string) file_get_contents($photo['path']))) === false) {
                return $photo;
            }

            $w = imagesx($source);
            $h = imagesy($source);
            $side = min($w, $h);
            $size = min(240, $side);
            $target = imagecreatetruecolor($size, $size);
            imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
            // Recorte cuadrado centrado: la foto se muestra redonda.
            imagecopyresampled($target, $source, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $size, $size, $side, $side);
            $ok = imagejpeg($target, $thumb, 82);
            imagedestroy($source);
            imagedestroy($target);

            return $ok ? ['path' => $thumb, 'mime' => 'image/jpeg'] : $photo;
        } catch (\Throwable) {
            return $photo;
        }
    }

    public static function photoSignature(string $personId, string $version): string
    {
        return substr(hash_hmac('sha256', "people-foto|{$personId}|{$version}", (string) config('app.key')), 0, 32);
    }

    /** Forma compacta de una fila de EmployeePeriodKpiService para la pantalla. */
    private function slim(array $r): array
    {
        $k = $r['kpis'];
        $official = $this->officialBranch($r);
        $routes = collect($r['routes'] ?? [])->pluck('route')
            ->prepend($official['route'])
            ->filter()->unique()->values()->all();

        return [
            'id' => $r['employee']['id'],
            'name' => $r['employee']['full_name'] ?? $r['employee']['report_name'],
            'vacancy' => (bool) ($r['employee']['is_vacancy'] ?? false),
            'code' => $r['employee']['employee_code'] ?? null,
            'promoter_code' => $r['employee']['promoter_code'] ?? null,
            'position' => $r['employee']['position'] ?? null,
            'branch_id' => $r['branch_id'],
            'branch' => $official['branch'],
            'region' => $r['region'] ?? null,
            'routes' => $routes,
            'status' => $r['employment']['operational_status'] ?? null,
            'roster_label' => $r['employment']['roster_status_label'] ?? null,
            'placement' => $k['placement']['amount'],
            'operations' => $k['placement']['operations'],
            'placement_by_product' => $k['placement']['by_product'],
            'recovery' => $k['recovery']['total'],
            'recovery_components' => $k['recovery']['components'],
            'portfolio' => $k['portfolio']['total'],
            'overdue' => $k['portfolio']['overdue'],
            'current' => $k['portfolio']['current'],
            'mora_pct' => $k['portfolio']['mora_pct'],
            'buckets' => $k['portfolio']['buckets'],
            'payroll' => $k['payroll']['human_capital_total'],
            'perceptions' => $k['payroll']['noi_perceptions'],
            'deductions' => $k['payroll']['noi_deductions'],
            'payroll_concepts' => $k['payroll']['concepts'],
            'commissions' => $k['commissions'],
            'opex' => $k['opex']['total'],
            'opex_items' => $k['opex']['items'],
            'income_base' => $k['ebitda']['income_base'],
            'total_expenses' => $k['ebitda']['total_expenses'],
            'ebitda' => $k['ebitda']['ebitda'],
            'margin_pct' => $k['ebitda']['margin_pct'],
            'category' => $k['ebitda']['category'],
        ];
    }

    /** Nombre corto y rango por separado ("Junio 2026" / "25 may – 21 jun 2026"). */
    public function describePeriod(Period $p): array
    {
        $label = (string) $p->label;
        $name = $label;
        $range = null;

        if (preg_match('/^(.*?)\s*\((.+)\)\s*$/u', $label, $m)) {
            $name = trim($m[1]);
            $range = trim($m[2]);
        } elseif ($p->start_date && $p->end_date) {
            // Bimestres/trimestres: el nombre no trae fechas, se calculan.
            $range = Period::dateRangeLabel($p->start_date, $p->end_date);
        }

        return [
            'id' => $p->id,
            'name' => $name,
            'range' => $range,
            'type' => (string) $p->type,
            'year' => $p->year !== null ? (int) $p->year : null,
            'month' => $p->month !== null ? (int) $p->month : null,
        ];
    }
}
