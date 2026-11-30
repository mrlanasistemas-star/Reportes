<?php

namespace App\Http\Controllers;

use App\Models\Period;
use App\Services\Pareto\ParetoExcelExporter;
use App\Services\Pareto\ParetoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Módulo «Análisis de Pareto» (/analisis-pareto): concentración de EBITDA,
 * recuperación, colocación, clientes y OPEX por sucursal (nivel empresa) y por
 * gestor dentro de una sucursal (nivel sucursal).
 *
 * - GET /analisis-pareto            página (periodos, indicadores y alcance; abre al instante)
 * - GET /analisis-pareto/datos      Pareto en JSON (?periodo=&indicador=&sucursal=)
 * - GET /analisis-pareto/exportar   Excel de la tabla con filtros, periodo y universo
 *
 * Módulo propio en Roles y permisos (module:pareto). Alcance: ModuleBranchScope
 * («Ver su sucursal» / «Ver todas las sucursales»); exportar exige además
 * `permission:pareto,exportar` en la ruta. Todo el cálculo vive en ParetoService.
 */
class ParetoController extends Controller
{
    public function __construct(private readonly ParetoService $service) {}

    /** Página del módulo: periodos mensuales con radiografía, indicadores y alcance. */
    public function index(Request $request): Response
    {
        $this->authorizeView($request);
        $periods = $this->service->periods();
        $requested = $request->integer('periodo') ?: null;
        $initial = collect($periods)->firstWhere('id', $requested) ?? ($periods[0] ?? null);

        return Inertia::render('Pareto/Index', [
            'periods' => $periods,
            'indicators' => $this->service->indicators(),
            'initialPeriodId' => $initial['id'] ?? null,
            'scope' => $this->service->scopeSummary($request->user()),
        ]);
    }

    /** Pareto del periodo/indicador; con `sucursal`, el desglose por gestor. */
    public function data(Request $request): JsonResponse
    {
        $this->authorizeView($request);
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        return response()->json($this->build($request), 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Excel con la MISMA tabla de la pantalla (filtros, periodo, universo y conciliación). */
    public function export(Request $request, ParetoExcelExporter $excel)
    {
        $this->authorizeView($request);
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $payload = $this->build($request);
        abort_unless($payload['available'] ?? false, 422, $payload['message'] ?? 'No hay datos para exportar.');

        $directory = storage_path('app/private/analisis-pareto');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/'.Str::uuid().'.xlsx';

        try {
            $book = $excel->build($payload, $request->user()?->name);
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            $book->disconnectWorksheets();
        } catch (\Throwable $e) {
            report($e);

            return response('No se pudo generar el archivo: '.$e->getMessage(), 500);
        }

        $slug = Str::slug(implode(' ', array_filter([
            'pareto',
            $payload['indicator']['key'],
            $payload['branch']['label'] ?? 'sucursales',
            $payload['period']['name'],
        ])));

        return response()->download($path, "{$slug}.xlsx", ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }

    /** Valida filtros y arma el Pareto con el alcance del usuario. */
    private function build(Request $request): array
    {
        $validated = $request->validate([
            'periodo' => ['required', 'integer'],
            'indicador' => ['required', 'string', 'in:'.implode(',', array_keys(ParetoService::INDICATORS))],
            'sucursal' => ['nullable', 'string', 'max:120'],
        ]);

        abort_unless(collect($this->service->periods())->contains('id', (int) $validated['periodo']), 404, 'Este periodo no tiene una radiografía vigente.');
        $period = Period::query()->findOrFail((int) $validated['periodo']);
        $branch = trim((string) ($validated['sucursal'] ?? ''));

        return $branch === ''
            ? $this->service->company($period, $validated['indicador'], $request->user())
            : $this->service->branch($period, $validated['indicador'], $branch, $request->user());
    }

    private function authorizeView(Request $request): void
    {
        abort_unless($this->service->canView($request->user()), 403, 'Tu rol no tiene permiso para consultar el Análisis de Pareto.');
    }
}
