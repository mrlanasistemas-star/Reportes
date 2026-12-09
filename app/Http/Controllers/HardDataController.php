<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Period;
use App\Services\HardData\HardDataExcelExporter;
use App\Services\HardData\HardDataPdfExporter;
use App\Services\HardData\HardDataService;
use App\Services\HardData\ProfitabilityScope;
use App\Services\People\PeopleRosterClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Módulo «Rentabilidad individual» (/rentabilidad-individual): cifras finales
 * por colaborador y periodo con búsqueda y filtros instantáneos, sin abrir la
 * radiografía completa. Antes se llamaba «Datos duros» (/datos-duros redirige).
 *
 * - GET /rentabilidad-individual                         página (solo lista de periodos; abre al instante)
 * - GET /rentabilidad-individual/periodos/{period}       filas del periodo (JSON, alcance del usuario)
 * - GET /rentabilidad-individual/colaboradores/{employee}/historial   tendencia del colaborador
 * - GET /rentabilidad-individual/periodos/{period}/exportar/{excel|pdf}  descarga (todos, lo filtrado o uno)
 *
 * Módulo propio en Roles y permisos (module:rentabilidad). El alcance lo decide
 * ProfitabilityScope: «Ver su sucursal» o «Ver todas las sucursales»; exportar
 * exige además `permission:rentabilidad,exportar` en la ruta.
 */
class HardDataController extends Controller
{
    public function __construct(
        private readonly HardDataService $service,
        private readonly ProfitabilityScope $scope,
    ) {}

    /** Página del módulo: periodos disponibles y periodo inicial (el más reciente). */
    public function index(Request $request): Response
    {
        $this->authorizeView($request);
        $periods = $this->service->periods();
        $requested = $request->integer('periodo') ?: null;
        $initial = collect($periods)->firstWhere('id', $requested) ?? collect($periods)->firstWhere('type', 'monthly') ?? ($periods[0] ?? null);

        return Inertia::render('DatosDuros/Index', [
            'periods' => $periods,
            'initialPeriodId' => $initial['id'] ?? null,
        ]);
    }

    /** Filas de rentabilidad individual de un periodo (JSON). */
    public function data(Request $request, Period $period): JsonResponse
    {
        $this->authorizeView($request);
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        abort_unless(collect($this->service->periods())->contains('id', $period->id), 404, 'Este periodo no tiene una radiografía vigente.');

        return response()->json($this->service->dataset($period, $request->user()), 200, ['Cache-Control' => 'private, no-store']);
    }

    /** Tendencia de un colaborador por periodos del mismo tipo. */
    public function history(Request $request, Employee $employee): JsonResponse
    {
        $this->authorizeView($request);
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $type = in_array($request->query('tipo'), ['monthly', 'weekly', 'bimonthly', 'quarterly'], true) ? $request->query('tipo') : 'monthly';

        return response()->json([
            'employee_id' => $employee->id,
            'history' => $this->service->history($employee->id, $request->user(), $type),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Descarga Excel o PDF del periodo con las MISMAS filas de la pantalla.
     *
     * Query: `colaborador` = id (ficha de una persona) o `ids` = lista separada
     * por comas en el orden de la pantalla (lo filtrado). Sin ninguno = todos.
     * Los ids fuera del alcance del usuario simplemente no aparecen (el dataset
     * ya viene filtrado por ProfitabilityScope).
     */
    public function export(Request $request, Period $period, string $format, HardDataExcelExporter $excel, HardDataPdfExporter $pdf)
    {
        $this->authorizeView($request);
        @ini_set('memory_limit', '768M');
        @set_time_limit(240);
        abort_unless(collect($this->service->periods())->contains('id', $period->id), 404, 'Este periodo no tiene una radiografía vigente.');

        $clock = microtime(true);
        $dataset = $this->service->dataset($period, $request->user());
        $timing = ['cifras_s' => round(microtime(true) - $clock, 1)];
        $byId = collect($dataset['rows'])->keyBy('id');
        $single = null;

        if ($request->filled('colaborador')) {
            $single = $byId->get($request->integer('colaborador'));
            abort_if($single === null, 404, 'El colaborador no está disponible en este periodo.');
            $dataset['rows'] = [$single];
        } elseif ($request->filled('ids')) {
            $dataset['rows'] = collect(explode(',', (string) $request->query('ids')))
                ->map(fn ($id) => $byId->get((int) $id))->filter()->unique('id')->values()->all();
        } else {
            $dataset['rows'] = collect($dataset['rows'])->sortByDesc('ebitda')->values()->all();
        }

        $slug = Str::slug($dataset['period']['name']).'_'.($single ? Str::slug($single['name']) : (count($dataset['rows']) === $byId->count() ? 'todos' : count($dataset['rows']).'-colaboradores'));
        $directory = storage_path('app/private/rentabilidad-individual');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/'.Str::uuid().'.'.($format === 'pdf' ? 'pdf' : 'xlsx');

        try {
            if ($format === 'pdf') {
                $clock = microtime(true);
                $history = $single ? $this->service->history((int) $single['id'], $request->user(), $dataset['period']['type'] ?: 'monthly', 8) : [];
                $timing['historial_s'] = round(microtime(true) - $clock, 1);
                $clock = microtime(true);
                $pdf->export($dataset, $path, $single, $history);
                $timing['pdf_s'] = round(microtime(true) - $clock, 1);
            } else {
                $book = $excel->build($dataset);
                IOFactory::createWriter($book, 'Xlsx')->save($path);
                $book->disconnectWorksheets();
            }
        } catch (\Throwable $e) {
            report($e);

            return response('No se pudo generar el archivo: '.$e->getMessage(), 500);
        }

        // Cuánto tardó cada etapa (para saber qué acelerar si una descarga se siente lenta).
        Log::info('Rentabilidad individual: exportación', ['formato' => $format, 'periodo' => $period->id, 'filas' => count($dataset['rows'])] + $timing);

        return response()->download($path, "rentabilidad-individual_{$slug}.".($format === 'pdf' ? 'pdf' : 'xlsx'), [
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }

    /**
     * Foto del colaborador (People), servida desde la copia privada del servidor.
     * El enlace lleva una firma que solo se emite para las filas que el usuario
     * puede ver; con firma inválida o sin foto responde 404.
     */
    public function photo(Request $request, string $person, string $version, string $signature, PeopleRosterClient $people)
    {
        $this->authorizeView($request);
        abort_unless(hash_equals(HardDataService::photoSignature($person, $version), $signature), 404);

        $photo = $people->photo($person, $version);
        abort_if($photo === null, 404);

        // La versión va en la URL: si cambia la foto cambia el enlace, así que el navegador puede guardarla.
        return response()->file($photo['path'], ['Content-Type' => $photo['mime'], 'Cache-Control' => 'private, max-age=604800, immutable']);
    }

    private function authorizeView(Request $request): void
    {
        abort_unless($this->scope->canView($request->user()), 403, 'Tu rol no tiene permiso para consultar Rentabilidad individual.');
    }
}
