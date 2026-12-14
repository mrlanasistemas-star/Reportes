<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Period;
use App\Services\Access\ActionPermissionService;
use App\Services\BranchResolverService;
use App\Services\Catalog\BranchLifecycleService;
use App\Services\Catalog\BranchRouteCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Módulo Sucursales (14-dic-2026): cuáles son OFICIALES (hoja propia en el
 * reporte financiero: cartera, colocación, recuperación, mora) y desde / hasta
 * qué periodo operan. Una sucursal cerrada deja de sumar su cartera residual
 * en los periodos posteriores. Ver BranchLifecycleService.
 */
class BranchSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $resolver = app(BranchResolverService::class);
        $candidates = collect($resolver->realAssignableBranches())
            ->merge(BranchLifecycleService::officialNames())
            ->map(fn ($n) => BranchLifecycleService::key($n))
            ->unique()->all();

        $activity = $this->lastActivity();

        $branches = Branch::query()->orderBy('name')->get(['id', 'name', 'is_official', 'operates_from', 'operates_until'])
            ->filter(fn ($b) => in_array(BranchLifecycleService::key($b->name), $candidates, true) || $b->is_official)
            ->unique(fn ($b) => BranchLifecycleService::key($b->name))
            ->map(function ($b) use ($activity) {
                $key = BranchLifecycleService::key($b->name);

                return [
                    'id' => $b->id,
                    'name' => $b->name,
                    'is_official' => (bool) $b->is_official,
                    'operates_from' => $b->operates_from ? substr((string) $b->operates_from, 0, 10) : null,
                    'operates_until' => $b->operates_until ? substr((string) $b->operates_until, 0, 10) : null,
                    'last_payment' => $activity['payment'][$key] ?? null,
                    'last_placement' => $activity['placement'][$key] ?? null,
                ];
            })
            ->sortBy([fn ($a, $b) => $b['is_official'] <=> $a['is_official'], fn ($a, $b) => strcmp($a['name'], $b['name'])])
            ->values();

        $periods = Period::query()->where('type', 'monthly')->where('year', '<=', now()->year)
            ->orderByDesc('start_date')
            ->get(['id', 'name', 'custom_name', 'code', 'type', 'year', 'month', 'sequence', 'start_date', 'end_date'])
            ->map(fn (Period $p) => [
                'id' => $p->id,
                'label' => $p->label,
                'start_date' => $p->start_date?->toDateString(),
                'end_date' => $p->end_date?->toDateString(),
            ])->values();

        return Inertia::render('Sucursales/Index', [
            'branches' => $branches,
            'periods' => $periods,
            'can_edit' => app(ActionPermissionService::class)->canAction($request->user(), 'sucursales', 'editar'),
        ]);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $data = $request->validate([
            'is_official' => ['required', 'boolean'],
            'operates_from' => ['nullable', 'date'],
            'operates_until' => ['nullable', 'date', 'after_or_equal:operates_from'],
        ], ['operates_until.after_or_equal' => 'El cierre no puede ser antes de la apertura.']);

        // Misma sucursal escrita de varias formas (con y sin acento): se actualizan todas.
        $key = BranchLifecycleService::key($branch->name);
        $ids = Branch::query()->get(['id', 'name'])->filter(fn ($b) => BranchLifecycleService::key($b->name) === $key)->pluck('id');

        Branch::query()->whereIn('id', $ids)->update([
            'is_official' => $data['is_official'],
            'operates_from' => $data['operates_from'] ?? null,
            'operates_until' => $data['operates_until'] ?? null,
            'updated_at' => now(),
        ]);
        BranchLifecycleService::changed();

        $msg = ! $data['is_official']
            ? "{$branch->name} ya no es oficial: no tendrá hoja ni sumará en el reporte financiero."
            : ($data['operates_until']
                ? "{$branch->name} deja de contar después del ".date('d/m/Y', strtotime($data['operates_until'])).'. Los reportes se recalculan al abrirlos.'
                : "{$branch->name} queda como oficial y activa. Los reportes se recalculan al abrirlos.");

        return response()->json(['ok' => true, 'message' => $msg]);
    }

    /**
     * Última fecha de cobro y de colocación por sucursal oficial (las rutas se
     * suman a su sucursal).
     *
     * @return array{payment: array<string,string>, placement: array<string,string>}
     */
    private function lastActivity(): array
    {
        $names = Branch::query()->pluck('name', 'id');
        $out = ['payment' => [], 'placement' => []];

        foreach ([
            'payment' => DB::table('fact_recoveries')->whereNotNull('payment_date')->groupBy('branch_id')->selectRaw('branch_id, MAX(payment_date) as d')->get(),
            'placement' => DB::table('fact_placements')->whereNotNull('operation_date')->groupBy('branch_id')->selectRaw('branch_id, MAX(operation_date) as d')->get(),
        ] as $kind => $rows) {
            foreach ($rows as $r) {
                $raw = $names[$r->branch_id] ?? null;
                if ($raw === null) {
                    continue;
                }
                $key = BranchLifecycleService::key(BranchRouteCatalog::officialBranchFor($raw) ?? $raw);
                $d = substr((string) $r->d, 0, 10);
                if (! isset($out[$kind][$key]) || $d > $out[$kind][$key]) {
                    $out[$kind][$key] = $d;
                }
            }
        }

        return $out;
    }
}
