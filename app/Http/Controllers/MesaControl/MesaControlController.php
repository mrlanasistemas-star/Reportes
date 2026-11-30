<?php

namespace App\Http\Controllers\MesaControl;

use App\Http\Controllers\Controller;
use App\Services\Access\ActionPermissionService;
use App\Services\ChatManager\ChatManagerClient;
use App\Services\ChatManager\ChatManagerException;
use App\Services\ChatManager\ControlDeskQuery;
use App\Services\MesaControl\MesaControlExcelExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Mesa de Control (/mesa-de-control): panel de Gerencia y tablero individual de
 * cada analista, LEÍDOS de la API v1 de Chat Manager (solo lectura; los
 * hallazgos y la configuración se editan en Chat Manager).
 *
 * Las páginas Inertia solo llevan el estado de conexión, los filtros de la URL
 * (lista blanca, ControlDeskQuery) y el permiso de exportar; los datos los pide
 * la pantalla a los endpoints JSON de este controlador, que hacen de proxy
 * servidor a servidor (el token nunca sale del servidor). Un error de Chat
 * Manager se responde como JSON con mensaje en español, nunca como página 500.
 */
class MesaControlController extends Controller
{
    /** Máximo de solicitudes que se bajan para el Excel (páginas de 100). */
    private const EXPORT_MAX_REQUESTS = 3000;

    public function __construct(
        private readonly ChatManagerClient $client,
        private readonly ActionPermissionService $permissions,
    ) {}

    /** Panel de Gerencia. */
    public function index(Request $request): Response
    {
        return Inertia::render('MesaControl/Equipo', $this->pageProps($request));
    }

    /** Tablero individual de una analista (mismo periodo y filtros que el panel). */
    public function analyst(Request $request, int $analyst): Response
    {
        return Inertia::render('MesaControl/Analista', $this->pageProps($request) + ['analystId' => $analyst]);
    }

    public function teamData(Request $request): JsonResponse
    {
        return $this->proxy(fn () => ['data' => $this->client->team(ControlDeskQuery::validated($request))]);
    }

    public function analystData(Request $request, int $analyst): JsonResponse
    {
        return $this->proxy(fn () => ['data' => $this->client->analyst($analyst, ControlDeskQuery::validated($request))]);
    }

    public function paretoData(Request $request): JsonResponse
    {
        return $this->proxy(fn () => ['data' => $this->client->pareto(ControlDeskQuery::validated($request))]);
    }

    public function requestsData(Request $request): JsonResponse
    {
        return $this->proxy(fn () => $this->client->requests(ControlDeskQuery::validated($request, detail: true)));
    }

    public function filtersData(): JsonResponse
    {
        return $this->proxy(fn () => ['data' => $this->client->filters()]);
    }

    /**
     * Excel del panel de Gerencia (o del tablero de una analista con
     * ?board_analyst=ID): resumen, comparativo, días, Pareto, solicitudes
     * procesadas y hallazgos, con los mismos filtros de la pantalla.
     */
    public function export(Request $request, MesaControlExcelExporter $excel): HttpResponse
    {
        @set_time_limit(180);

        try {
            $params = ControlDeskQuery::validated($request);
            $boardAnalyst = $request->integer('board_analyst') ?: null;
            $board = $boardAnalyst ? $this->client->analyst($boardAnalyst, $params) : $this->client->team($params);

            $detailParams = $params + ['metric' => 'processed', 'limit' => 100];
            if ($boardAnalyst) {
                $detailParams['analyst'] = $boardAnalyst;
            }
            [$requests, $truncated] = $this->allRequests($detailParams);
            $filters = $this->filterLabels($params);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'Revisa el periodo y los filtros.', 'code' => 'validation_failed'], 422);
        } catch (ChatManagerException $e) {
            return response()->json($e->toArray(), $e->status());
        }

        $directory = storage_path('app/private/mesa-de-control');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/'.Str::uuid().'.xlsx';

        try {
            $book = $excel->build($board, $requests, $filters, $truncated);
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            $book->disconnectWorksheets();
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudo generar el Excel. Intenta de nuevo.', 'code' => 'export_failed'], 500);
        }

        $who = $boardAnalyst ? Str::slug($board['analyst']['name'] ?? 'analista') : 'gerencia';
        $when = Str::slug(($board['period']['from'] ?? '').'_'.($board['period']['to'] ?? ''));

        return response()->download($path, "mesa-de-control_{$who}_{$when}.xlsx", [
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }

    /**
     * Props comunes de las páginas. NUNCA incluye URL ni token de Chat Manager.
     *
     * @return array<string, mixed>
     */
    private function pageProps(Request $request): array
    {
        return [
            'connection' => [
                'configured' => $this->client->configured(),
                'sample' => $this->client->fakeEnabled(),
            ],
            'query' => ControlDeskQuery::lenient($request),
            'can' => [
                'export' => $this->permissions->canAction($request->user(), 'mesa_control', 'exportar'),
            ],
        ];
    }

    /**
     * Ejecuta la consulta y traduce los errores a JSON en español.
     *
     * @param  callable(): array<string, mixed>  $call
     */
    private function proxy(callable $call): JsonResponse
    {
        try {
            return response()->json($call(), 200, ['Cache-Control' => 'private, no-store']);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Revisa el periodo y los filtros.',
                'code' => 'validation_failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (ChatManagerException $e) {
            $headers = $e->retryAfter ? ['Retry-After' => (string) $e->retryAfter] : [];

            return response()->json($e->toArray(), $e->status(), $headers);
        }
    }

    /**
     * Todas las solicitudes procesadas del periodo (hasta EXPORT_MAX_REQUESTS).
     *
     * @param  array<string, string|int>  $params
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function allRequests(array $params): array
    {
        $rows = [];
        $cursor = null;
        do {
            $page = $this->client->requests($params + ($cursor ? ['cursor' => $cursor] : []));
            array_push($rows, ...$page['data']);
            $cursor = $page['meta']['next_cursor'];
        } while ($cursor && count($rows) < self::EXPORT_MAX_REQUESTS);

        return [array_slice($rows, 0, self::EXPORT_MAX_REQUESTS), $cursor !== null];
    }

    /**
     * Filtros aplicados en texto para el encabezado del Excel.
     *
     * @param  array<string, string|int>  $params
     * @return array<string, string>
     */
    private function filterLabels(array $params): array
    {
        $options = [];
        try {
            $options = $this->client->filters();
        } catch (ChatManagerException) {
            // Sin catálogo se escriben los valores tal cual.
        }
        $name = fn (string $list, int|string $id) => collect($options[$list] ?? [])->firstWhere('id', (int) $id)['name'] ?? (string) $id;
        $outcome = collect($options['outcomes'] ?? [])->firstWhere('value', $params['outcome'] ?? null)['label'] ?? ($params['outcome'] ?? null);

        return array_filter([
            'Analista' => isset($params['analyst']) ? $name('analysts', $params['analyst']) : null,
            'Departamento' => isset($params['department']) ? $name('departments', $params['department']) : null,
            'Sucursal' => $params['branch'] ?? null,
            'Producto' => $params['product'] ?? null,
            'Tipo' => $params['type'] ?? null,
            'Resultado' => $outcome,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
