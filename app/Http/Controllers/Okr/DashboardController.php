<?php

namespace App\Http\Controllers\Okr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Okr\Concerns\ResolvesOperativeBranches;
use App\Models\OkrKpi;
use App\Models\OkrObjective;
use App\Models\Period;
use App\Models\User;
use App\Services\Access\ModuleBranchScope;
use App\Services\Okr\OkrEmployeeBranchResolver;
use App\Services\Okr\OkrObjectiveVisibilityService;
use App\Services\Okr\OkrProgressCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Módulo OKR — dashboard general. Reconstruido 10-sep-2026 para reproducir
 * 1:1 docs/imagenesOKR/1.png y 2.png (nunca una composición inventada — ver
 * la auditoría de esa fecha, punto 4/5). Cards ejecutivas + listado, con
 * filtros combinados — sin N+1 (eager load de relaciones).
 *
 * CORRECCIÓN 08-sep-2026 (bugs D/E): antes el backend solo soportaba
 * branch_id/employee_id/status/search, y algunas cards (no cumplidos,
 * colaboradores con OKR) salían de queries GLOBALES en vez del alcance
 * filtrado. Ahora TODOS los filtros reales se aplican en un único builder
 * (applyDashboardFilters()) reutilizado tanto por la tabla como por las
 * cards — nunca dos fuentes de verdad.
 */
class DashboardController extends Controller
{
    use AuthorizesRequests, ResolvesOperativeBranches;

    /**
     * Página Inertia `Okr/Dashboard`: tabla de OKR abiertos (o del estado
     * filtrado), cards ejecutivas (activos, en riesgo, no cumplidos,
     * cumplimiento promedio, sucursales/colaboradores con OKR y sus totales),
     * donut de cumplimiento, riesgo y proyección, catálogos de filtros y los
     * datos del asistente "Asignar OKR".
     *
     * Todo sale del mismo conjunto ya limitado por el scope de visibilidad y
     * por los filtros de applyDashboardFilters(). Solo lectura.
     *
     * @param  Request  $request  Filtros (`branch_id`, `employee_id`, `status`, `search`, `period_id`, `start_date`, `end_date`, `kpi_id`, `responsible_user_id`).
     * @param  OkrObjectiveVisibilityService  $visibility  Scope central de visibilidad OKR.
     * @return Response Página del dashboard OKR.
     *
     * @throws AuthorizationException Si no tiene `okr.view`.
     */
    public function index(Request $request, OkrObjectiveVisibilityService $visibility): Response
    {
        $this->authorize('okr.view');

        // 4 del cierre (05-oct-2026) — BUG CRÍTICO: autorizaba `okr.view`
        // (gate global, true para cualquier autenticado) pero baseQuery()
        // traía TODOS los Objectives del sistema — un colaborador veía
        // cards/tabla con OKR ajenos. El scope de visibilidad central
        // (MISMO que la Policy) se aplica AQUÍ, antes de cualquier filtro de
        // usuario — todo lo demás (cards, breakdown, proyección, has_any_objectives)
        // sale de este mismo conjunto YA autorizado.
        $scoped = $visibility->applyScope($this->baseQuery(), $request->user());

        // Un único conjunto filtrado (mismos filtros para tabla Y cards).
        // Incluye cerrados: el card "no cumplidos" (final_status) SOLO existe
        // en Objectives cerrados, y debe respetar los mismos filtros.
        $filtered = $this->applyDashboardFilters($scoped, $request)->orderByDesc('id')->get();

        // D8 del cierre (17-sep-2026) — bug real: SIN filtro de status, la tabla
        // operativa excluía SOLO 'closed', dejando 'cancelled' mezclado con
        // draft/active. Y CON un filtro de status explícito (ej. status=closed o
        // status=cancelled), esta misma exclusión volvía a filtrar esos
        // resultados FUERA — la tabla salía vacía aunque el usuario pidió
        // exactamente ese status. Ahora: sin filtro → draft+active únicamente
        // (nunca closed/cancelled); con filtro → exactamente lo solicitado
        // (ya viene aplicado en $filtered, sin exclusión adicional).
        $statusFilter = $request->string('status')->toString();
        $openObjectives = $statusFilter !== ''
            ? $filtered
            : $filtered->whereNotIn('lifecycle_status', [OkrObjective::STATUS_CLOSED, OkrObjective::STATUS_CANCELLED]);

        $activeOnly = $openObjectives->where('lifecycle_status', OkrObjective::STATUS_ACTIVE)->values();

        $activeCount = $activeOnly->count();
        // Riesgo/cumplimiento promedio: SOLO activos — un draft (sin tracking
        // todavía) o un cancelled (con un health_status potencialmente
        // congelado de cuando SÍ estaba activo) nunca deben inflar estas cifras.
        $riskCount = $activeOnly->whereIn('health_status', [OkrObjective::HEALTH_RISK, OkrObjective::HEALTH_OFF_TRACK])->count();
        $notMetCount = $filtered->where('final_status', OkrObjective::FINAL_NOT_COMPLETED)->count();
        $avgCompliance = $activeOnly->isNotEmpty()
            ? round($activeOnly->avg(fn ($o) => $this->objectiveCompliance($o)), 2)
            : 0.0;
        // C5 del cierre (17-sep-2026, ronda 2) — igual que riesgo/cumplimiento: SOLO
        // activos. Un draft recién creado NO debe hacer creer que ya existe un OKR
        // operativo en esa sucursal/colaborador (recomendación explícita del
        // usuario). Antes usaban $openObjectives (draft+active), inflando estas
        // cards con OKR que ni siquiera empezaron a trackearse.
        $branchesWithOkr = $activeOnly->pluck('branch_id')->filter()->unique()->count();
        $employeesWithOkr = $activeOnly->where('scope_type', OkrObjective::SCOPE_EMPLOYEE)->pluck('employee_id')->filter()->unique()->count();

        // Punto 14 de la auditoría 09-sep-2026 — distingue "sistema vacío" de
        // "filtros sin resultados": ignora los filtros de usuario, pero SÍ
        // respeta el scope de visibilidad (4 del cierre 05-oct-2026) — para
        // un colaborador, "hay Objectives" significa "hay Objectives
        // VISIBLES para él", nunca "existe cualquier Objective en la BD".
        $hasAnyObjectives = $visibility->applyScope(OkrObjective::query(), $request->user())->exists();

        return Inertia::render('Okr/Dashboard', [
            'objectives' => $openObjectives->map(fn ($o) => $this->toCard($o))->values(),
            'has_any_objectives' => $hasAnyObjectives,
            'cards' => [
                'active' => $activeCount,
                'risk' => $riskCount,
                'not_met' => $notMetCount,
                'avg_compliance' => $avgCompliance,
                'branches_with_okr' => $branchesWithOkr,
                'employees_with_okr' => $employeesWithOkr,
                // Fase 6.4 — alcance restringido: denominadores de SUS sucursales, nunca de toda la empresa.
                'total_branches' => ModuleBranchScope::dataScope('okr')->isGeneral($request->user()) ? count($this->operativeBranchNames()) : $this->assignableBranches()->count(),
                // D12 del cierre (17-sep-2026): con sucursal filtrada, el
                // denominador debe ser el total de ESA sucursal, nunca el global
                // (bug real: mostraba "X / 78" para Córdoba en vez de "X / TOTAL
                // canónico de Córdoba"). Ambos casos usan la MISMA identidad
                // canónica que employeesForBranch() (D1/D2) — nunca
                // Employee::count() a secas, que cuenta IDs históricos duplicados
                // como personas distintas.
                'total_employees' => $this->totalEmployeesInScope($request),
            ],
            // "Cumplimiento general" (docs/imagenesOKR/1.png y 2.png) — donut
            // por semáforo de los OKR activos del alcance filtrado.
            'compliance_breakdown' => $this->complianceBreakdown($activeOnly),
            // "Riesgo y proyección" — mismos OKR activos, ordenados por
            // severidad de semáforo, con proyección de cierre ponderada.
            'risk_projection' => $this->riskProjection($activeOnly),
            'filters' => [
                'branches' => $this->filterBranches(),
                'statuses' => [OkrObjective::STATUS_DRAFT, OkrObjective::STATUS_ACTIVE, OkrObjective::STATUS_CLOSED, OkrObjective::STATUS_CANCELLED],
                'kpis' => OkrKpi::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'responsibles' => User::query()->orderBy('name')->get(['id', 'name']),
                'periods' => Period::query()->where('type', 'monthly')->orderByDesc('id')->limit(24)->get()->map(fn ($p) => ['id' => $p->id, 'label' => $p->label]),
                // Colaborador ya NO se precarga completo — se busca bajo
                // demanda vía GET /okr/employees-lookup.
            ],
            'query' => $request->only(['branch_id', 'employee_id', 'status', 'search', 'period_id', 'start_date', 'end_date', 'kpi_id', 'responsible_user_id']),
            // "Asignar OKR" (docs/imagenesOKR/3-8.png) — Dialog embebido aquí,
            // ya NO una página aparte (ver auditoría 10-sep-2026, sección 6).
            'wizardBranches' => $this->assignableBranches(),
            'wizardKpis' => OkrKpi::query()->where('is_active', true)->orderBy('name')->get(),
            'wizardCurrentUser' => ['id' => auth()->id(), 'full_name' => auth()->user()->name],
            // Normalizado a {id, full_name} — bug corregido punto 12 de la
            // auditoría (antes viajaba {id, name} y colisionaba con
            // label-key="full_name" del selector de responsables).
            //
            // D6 del cierre (17-sep-2026): un responsable "pendiente" (no-admin sin
            // access_enabled_at) no puede elegirse como NUEVO responsable — ni
            // siquiera puede entrar al módulo OKR (ver EnsureOkrAccessEnabled). El
            // backend (StoreObjectiveRequest::validateResponsibleIsEnabled()) ya lo
            // rechaza con 422; esto evita además que aparezca como opción elegible.
            'wizardUsers' => User::query()
                ->where(fn ($q) => $q->where('role', 'admin')->orWhereNotNull('access_enabled_at'))
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn ($u) => ['id' => $u->id, 'full_name' => $u->name])->values(),
        ]);
    }

    /**
     * Consulta base de Objectives no eliminados con sucursal, colaborador,
     * responsable y KR+KPI precargados (evita N+1). Incluye cerrados.
     */
    private function baseQuery(): Builder
    {
        // NO excluye 'closed' aquí — eso se resuelve después (ver $openObjectives
        // en index()), porque el card "no cumplidos" SÍ necesita ver cerrados
        // dentro del mismo conjunto filtrado.
        return OkrObjective::query()
            ->with(['branch:id,name', 'employee:id,full_name', 'responsibleUser:id,name', 'keyResults.kpi:id,name,code,unit'])
            ->whereNull('okr_objectives.deleted_at');
    }

    /**
     * Único punto que traduce filtros de request → condiciones de query.
     * Reutilizado por index() para tabla Y cards — nunca dos builders
     * distintos que puedan divergir.
     *
     * El filtro de sucursal también incluye OKR individuales cuyo padre es de
     * esa sucursal; el de periodo exige traslape de fechas con el periodo.
     *
     * @param  Builder  $query  Consulta ya limitada por visibilidad.
     * @param  Request  $request  Filtros de la petición.
     * @return Builder La misma consulta con las condiciones aplicadas.
     */
    private function applyDashboardFilters(Builder $query, Request $request): Builder
    {
        if ($branchId = $request->integer('branch_id')) {
            $query->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereHas('parent', fn ($p) => $p->where('branch_id', $branchId)));
        }
        if ($employeeId = $request->integer('employee_id')) {
            $query->where('employee_id', $employeeId);
        }
        if ($status = $request->string('status')->toString()) {
            $query->where('lifecycle_status', $status);
        }
        if ($search = $request->string('search')->toString()) {
            // D9 del cierre (17-sep-2026) — bug real: el placeholder dice "Objetivo,
            // colaborador o KPI" pero solo buscaba en `title`. Ahora busca también en
            // colaborador/sucursal/responsable/KR/KPI — las mismas relaciones que ya
            // vienen eager-loaded en baseQuery(), sin queries extra.
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhereHas('employee', fn ($e) => $e->where('full_name', 'like', "%{$search}%"))
                    ->orWhereHas('branch', fn ($b) => $b->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('responsibleUser', fn ($u) => $u->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('keyResults', fn ($k) => $k->where('description', 'like', "%{$search}%"))
                    ->orWhereHas('keyResults.kpi', fn ($k) => $k->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"));
            });
        }
        if ($responsibleId = $request->integer('responsible_user_id')) {
            $query->where('responsible_user_id', $responsibleId);
        }
        if ($kpiId = $request->integer('kpi_id')) {
            $query->whereHas('keyResults', fn ($k) => $k->where('kpi_id', $kpiId));
        }
        if ($request->filled('start_date')) {
            $start = $this->parseDate($request->string('start_date')->toString());
            if ($start) {
                $query->whereDate('start_date', '>=', $start->toDateString());
            }
        }
        if ($request->filled('end_date')) {
            $end = $this->parseDate($request->string('end_date')->toString());
            if ($end) {
                $query->whereDate('end_date', '<=', $end->toDateString());
            }
        }
        if ($periodId = $request->integer('period_id')) {
            $period = Period::find($periodId);
            if ($period && $period->start_date && $period->end_date) {
                // El Objective "aplica" a ese periodo si su rango de fechas se
                // superpone con el rango del periodo financiero.
                $query->where('start_date', '<=', $period->end_date)->where('end_date', '>=', $period->start_date);
            }
        }

        return $query;
    }

    /**
     * Interpreta una fecha del filtro; devuelve null si no es válida (el
     * filtro se ignora en vez de fallar).
     *
     * @param  string  $value  Fecha en texto.
     */
    private function parseDate(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Cumplimiento actual del Objective: Σ avance real × peso de sus KR,
     * con la fórmula canónica de OkrProgressCalculator.
     *
     * @param  OkrObjective  $objective  Objective con `keyResults` cargados.
     * @return float Porcentaje de cumplimiento.
     */
    private function objectiveCompliance(OkrObjective $objective): float
    {
        $calc = app(OkrProgressCalculator::class);
        $krs = $objective->keyResults->map(fn ($kr) => ['raw_progress' => $kr->actual_progress_percentage, 'weight' => (float) $kr->weight])->all();

        return $calc->objectiveCompliance($krs);
    }

    /**
     * Reutiliza la MISMA fórmula canónica (Σ cumplimiento×peso) pero con el
     * valor PROYECTADO de cada KR.
     *
     * @param  OkrObjective  $objective  Objective con `keyResults` cargados.
     * @return float|null null si ningún KR tiene proyección.
     */
    private function objectiveProjectedCompliance(OkrObjective $objective): ?float
    {
        $krs = $objective->keyResults->map(fn ($kr) => ['raw_progress' => $kr->projected_compliance_percentage, 'weight' => (float) $kr->weight])->all();
        if (empty(array_filter($krs, fn ($kr) => $kr['raw_progress'] !== null))) {
            return null;
        }

        return app(OkrProgressCalculator::class)->objectiveCompliance($krs);
    }

    /**
     * "Cumplimiento general" (docs/imagenesOKR/1.png y 2.png) — 4 buckets que
     * corresponden 1:1 al semáforo YA existente (OkrHealthService), nunca una
     * clasificación nueva: ahead→Cumplidos, on_track→En trayectoria,
     * risk→En riesgo, off_track→No cumplidos.
     *
     * @param  Collection<int, OkrObjective>  $activeObjectives  OKR activos del alcance filtrado.
     * @return array<string, int|float> Totales y porcentajes (redondeados a entero) por bucket.
     */
    private function complianceBreakdown($activeObjectives): array
    {
        $total = $activeObjectives->count();
        $counts = [
            'completed' => $activeObjectives->where('health_status', OkrObjective::HEALTH_AHEAD)->count(),
            'on_track' => $activeObjectives->where('health_status', OkrObjective::HEALTH_ON_TRACK)->count(),
            'at_risk' => $activeObjectives->where('health_status', OkrObjective::HEALTH_RISK)->count(),
            'off_track' => $activeObjectives->where('health_status', OkrObjective::HEALTH_OFF_TRACK)->count(),
        ];

        $pct = fn (int $n) => $total > 0 ? round(($n / $total) * 100, 0) : 0;

        return [
            'total' => $total,
            'completed_pct' => $pct($counts['completed']),
            'on_track_pct' => $pct($counts['on_track']),
            'at_risk_pct' => $pct($counts['at_risk']),
            'off_track_pct' => $pct($counts['off_track']),
            'completed' => $counts['completed'],
            'on_track' => $counts['on_track'],
            'at_risk' => $counts['at_risk'],
            'off_track' => $counts['off_track'],
        ];
    }

    /**
     * "Riesgo y proyección" (docs/imagenesOKR/1.png y 2.png) — severidad primero
     * (fuera de trayectoria, riesgo, en trayectoria, adelantado); máximo 8.
     *
     * @param  Collection<int, OkrObjective>  $activeObjectives  OKR activos del alcance filtrado.
     * @return array<int, array{id:int, label:string, health_status:?string, projected_compliance:?float}>
     */
    private function riskProjection($activeObjectives): array
    {
        $healthOrder = [OkrObjective::HEALTH_OFF_TRACK => 0, OkrObjective::HEALTH_RISK => 1, OkrObjective::HEALTH_ON_TRACK => 2, OkrObjective::HEALTH_AHEAD => 3];

        return $activeObjectives
            ->sortBy(fn ($o) => $healthOrder[$o->health_status] ?? 4)
            ->values()
            ->map(fn ($o) => [
                'id' => $o->id,
                'label' => $o->branch?->name ?? $o->employee?->full_name ?? $o->title,
                'health_status' => $o->health_status,
                'projected_compliance' => $this->objectiveProjectedCompliance($o),
            ])
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * Fila de la tabla del dashboard para un Objective: datos generales, semana
     * actual, cumplimiento, descripciones de KR y KPI relacionados (únicos).
     *
     * @param  OkrObjective  $o  Objective con relaciones precargadas.
     * @return array<string, mixed>
     */
    private function toCard(OkrObjective $o): array
    {
        return [
            'id' => $o->id,
            'title' => $o->title,
            'scope_type' => $o->scope_type,
            'branch' => $o->branch?->name,
            'employee' => $o->employee?->full_name,
            'responsible' => $o->responsibleUser?->name,
            'lifecycle_status' => $o->lifecycle_status,
            'health_status' => $o->health_status,
            'start_date' => $o->start_date?->toDateString(),
            'end_date' => $o->end_date?->toDateString(),
            'duration_weeks' => $o->duration_weeks,
            'current_week' => $o->currentWeekNumber(),
            'compliance' => $this->objectiveCompliance($o),
            'key_results_count' => $o->keyResults->count(),
            // "Objetivos y Key Results" (docs/imagenesOKR/1.png y 2.png) —
            // columnas Key Results / KPIs relacionados, listadas explícitas.
            'key_results' => $o->keyResults->map(fn ($kr) => $kr->description)->all(),
            'kpis' => $o->keyResults->map(fn ($kr) => $kr->kpi->name)->unique()->values()->all(),
        ];
    }

    /**
     * Fase 6.4 — total de colaboradores del alcance: con sucursal elegida, el de
     * esa sucursal (EnsureBranchScope ya rechazó una ajena); sin sucursal, el de
     * toda la empresa SOLO para alcance general — un restringido recibe la suma
     * de sus sucursales.
     *
     * @param  Request  $request  Filtro `branch_id` y usuario autenticado.
     * @return int Número de colaboradores (identidad canónica, vía OkrEmployeeBranchResolver).
     */
    private function totalEmployeesInScope(Request $request): int
    {
        $resolver = app(OkrEmployeeBranchResolver::class);
        if ($branchId = $request->integer('branch_id')) {
            return $resolver->countForBranch($branchId);
        }

        $allowed = ModuleBranchScope::dataScope('okr')->allowedBranchIds($request->user());
        if ($allowed === null) {
            return $resolver->countAllActive();
        }

        return array_sum(array_map(fn (int $id) => $resolver->countForBranch($id), $allowed));
    }
}
