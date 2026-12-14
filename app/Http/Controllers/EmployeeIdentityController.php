<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeAlias;
use App\Models\EmployeeBranchAssignment;
use App\Models\IdentityVacancy;
use App\Models\IdentityVacancyCoverage;
use App\Models\Period;
use App\Services\Access\ModuleBranchScope;
use App\Services\Identity\IdentityMergeService;
use App\Services\Identity\IdentityReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Colaboradores → «Identidades» (14-dic-2026): ver a quienes el sistema no pudo
 * juntar (ingresos sin nómina / nómina sin ingresos) y decidir si son la misma
 * persona o personas distintas. La decisión vale para todos los periodos.
 *
 * GET  review    — lectura (módulo colaboradores).
 * POST merge / separate, DELETE undo — permiso colaboradores,editar.
 */
class EmployeeIdentityController extends Controller
{
    public function __construct(
        private readonly IdentityReviewService $review,
        private readonly IdentityMergeService $merges,
    ) {}

    public function review(Request $request, Period $period): JsonResponse
    {
        $allowed = ModuleBranchScope::dataScope('colaboradores')->allowedBranchIds($request->user());

        return response()->json($this->review->forPeriod($period, $allowed));
    }

    public function merge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'other_employee_id' => ['nullable', 'integer', 'exists:employees,id', 'different:employee_id'],
            'alias_name' => ['nullable', 'string', 'max:255', 'required_without:other_employee_id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'correct_name' => ['nullable', 'string', 'max:255'],
        ], [
            'alias_name.required_without' => 'Indica el registro que es la misma persona.',
            'other_employee_id.different' => 'Elige dos registros distintos.',
        ]);

        $canonical = Employee::query()->findOrFail($data['employee_id']);
        $other = isset($data['other_employee_id']) ? Employee::query()->findOrFail($data['other_employee_id']) : null;
        $this->authorizeEmployees($request, array_filter([$canonical->id, $other?->id]), $data['branch_id'] ?? null);

        try {
            $result = $this->merges->merge($canonical, $other, $data['alias_name'] ?? null, $data['branch_id'] ?? null, $request->user(), $data['correct_name'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'message' => "Listo: ya es una sola persona, {$result['name']}, en todos los periodos. Las cifras se recalculan al abrir cada reporte.",
            'result' => $result,
        ]);
    }

    public function separate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'other_employee_id' => ['required', 'integer', 'exists:employees,id', 'different:employee_id'],
            'reason' => ['nullable', 'string', 'max:400'],
        ], ['other_employee_id.different' => 'Elige dos registros distintos.']);

        $a = Employee::query()->findOrFail($data['employee_id']);
        $b = Employee::query()->findOrFail($data['other_employee_id']);
        $this->authorizeEmployees($request, [$a->id, $b->id], null);

        $this->merges->separate($a, $b, (string) ($data['reason'] ?? ''), $request->user());

        return response()->json(['ok' => true, 'message' => "Registrado: {$a->full_name} y {$b->full_name} son personas distintas; ya no se sugerirá juntarlos."]);
    }

    public function undo(Request $request, EmployeeAlias $alias): JsonResponse
    {
        $this->authorizeEmployees($request, [(int) $alias->employee_id], null);

        try {
            $this->merges->undo($alias);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'message' => 'Se deshizo la unión y cada registro recuperó su nombre anterior. Las sucursales que se fijaron al unir no cambian.']);
    }

    /**
     * «Fue vacante»: el nombre es un usuario creado para cubrir una ruta, no una
     * persona. Opcional: quién la cubrió y de qué fecha a qué fecha.
     */
    public function markVacancy(Request $request): JsonResponse
    {
        $this->authorizeGeneral($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:400'],
            'coverages' => ['nullable', 'array', 'max:20'],
            'coverages.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'coverages.*.starts_on' => ['required', 'date'],
            'coverages.*.ends_on' => ['required', 'date', 'after_or_equal:coverages.*.starts_on'],
        ], [
            'coverages.*.ends_on.after_or_equal' => 'La fecha final no puede ser antes de la inicial.',
            'coverages.*.employee_id.required' => 'Elige quién cubrió la vacante.',
            'coverages.*.starts_on.required' => 'Elige desde qué fecha la cubrió.',
            'coverages.*.ends_on.required' => 'Elige hasta qué fecha la cubrió.',
        ]);

        $vacancy = DB::transaction(function () use ($data, $request) {
            $vacancy = $this->merges->markVacancy($data['name'], $data['branch'] ?? null, $data['note'] ?? null, $request->user());
            foreach ($data['coverages'] ?? [] as $c) {
                $this->merges->addCoverage($vacancy, Employee::query()->findOrFail($c['employee_id']), $c['starts_on'], $c['ends_on'], null, $request->user());
            }

            return $vacancy;
        });

        $covered = count($data['coverages'] ?? []);

        return response()->json(['ok' => true, 'message' => "{$vacancy->name} quedó como vacante".($covered ? " con {$covered} cobertura(s): en esas fechas sus datos cuentan para quien la cubrió." : ': en los reportes se muestra como «Vacante», no como una persona.')]);
    }

    /** Agrega quién cubrió una vacante ya registrada. */
    public function addCoverage(Request $request, IdentityVacancy $vacancy): JsonResponse
    {
        $this->authorizeGeneral($request);

        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'note' => ['nullable', 'string', 'max:400'],
        ], ['ends_on.after_or_equal' => 'La fecha final no puede ser antes de la inicial.']);

        $employee = Employee::query()->findOrFail($data['employee_id']);
        $this->merges->addCoverage($vacancy, $employee, $data['starts_on'], $data['ends_on'], $data['note'] ?? null, $request->user());

        return response()->json(['ok' => true, 'message' => "Listo: {$employee->full_name} cubrió {$vacancy->name} en esas fechas."]);
    }

    public function removeCoverage(Request $request, IdentityVacancyCoverage $coverage): JsonResponse
    {
        $this->authorizeGeneral($request);
        $this->merges->removeCoverage($coverage);

        return response()->json(['ok' => true, 'message' => 'Se quitó la cobertura.']);
    }

    private function authorizeGeneral(Request $request): void
    {
        abort_unless(ModuleBranchScope::dataScope('colaboradores')->allowedBranchIds($request->user()) === null, 403, 'Solo un usuario con alcance general puede registrar vacantes.');
    }

    public function unmarkVacancy(Request $request, IdentityVacancy $vacancy): JsonResponse
    {
        $this->authorizeGeneral($request);

        $this->merges->unmarkVacancy($vacancy);

        return response()->json(['ok' => true, 'message' => "{$vacancy->name} ya no está marcado como vacante."]);
    }

    /**
     * Un usuario con alcance restringido solo decide sobre personas con alguna
     * asignación en sus sucursales, y solo asigna a sus sucursales.
     *
     * @param  list<int>  $employeeIds
     */
    private function authorizeEmployees(Request $request, array $employeeIds, ?int $branchId): void
    {
        $allowed = ModuleBranchScope::dataScope('colaboradores')->allowedBranchIds($request->user());
        if ($allowed === null) {
            return;
        }

        abort_if($branchId !== null && ! in_array($branchId, $allowed, true), 403, 'Esa sucursal no está en tu alcance.');

        $inScope = EmployeeBranchAssignment::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('branch_id', $allowed)
            ->exists();
        abort_unless($inScope, 403, 'Esa persona no pertenece a tus sucursales.');
    }
}
