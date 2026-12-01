<?php

namespace App\Http\Controllers\MesaControl;

use App\Http\Controllers\Controller;
use App\Services\Access\ActionPermissionService;
use App\Services\ChatManager\ChatManagerClient;
use App\Services\ChatManager\ChatManagerException;
use App\Services\ChatManager\ControlDeskQuery;
use App\Services\MesaControl\MesaControlExcelExporter;
use App\Services\MesaControl\Sheet\BoardSheet;
use App\Services\Pdf\BrowsershotPdfRenderer;
use App\Services\Pdf\PdfRenderException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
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

    /** Tablero gerencial de una página (PDF carta horizontal, PNG o vista previa HTML). */
    public function teamSheet(Request $request, string $format, BoardSheet $sheet, BrowsershotPdfRenderer $renderer): HttpResponse
    {
        return $this->sheet($request, 'team', $format, null, $sheet, $renderer);
    }

    /** Diagrama de Pareto del equipo en una página. */
    public function paretoSheet(Request $request, string $format, BoardSheet $sheet, BrowsershotPdfRenderer $renderer): HttpResponse
    {
        return $this->sheet($request, 'pareto', $format, null, $sheet, $renderer);
    }

    /** Tablero individual de una analista en una página. */
    public function analystSheet(Request $request, int $analyst, string $format, BoardSheet $sheet, BrowsershotPdfRenderer $renderer): HttpResponse
    {
        return $this->sheet($request, 'analyst', $format, $analyst, $sheet, $renderer);
    }

    /**
     * «Descarga para seguimiento» del requerimiento: el tablero con el mismo
     * periodo y filtros de la pantalla, en una hoja carta horizontal con logo,
     * periodo, folio determinista (BoardSheet::folio), fecha de emisión,
     * hallazgos, plan de acción y espacios de firma. PDF y PNG salen del MISMO
     * HTML (Browsershot); `html` es la vista previa, sin folio. Un fallo de
     * Chat Manager o de Chrome se responde como JSON con mensaje en español.
     *
     * @param  'team'|'analyst'|'pareto'  $kind
     */
    private function sheet(Request $request, string $kind, string $format, ?int $analystId, BoardSheet $sheet, BrowsershotPdfRenderer $renderer): HttpResponse
    {
        @set_time_limit(180);

        try {
            $params = ControlDeskQuery::validated($request);
            $board = $kind === 'analyst' ? $this->client->analyst((int) $analystId, $params) : $this->client->team($params);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'Revisa el periodo y los filtros.', 'code' => 'validation_failed'], 422);
        } catch (ChatManagerException $e) {
            return response()->json($e->toArray(), $e->status());
        }

        $period = (array) $board['period'];
        $meta = $format === 'html' ? [] : [
            'folio' => BoardSheet::folio($kind, $period, $analystId),
            'issued_at' => CarbonImmutable::now((string) ($period['timezone'] ?? config('app.timezone'))),
        ];
        $html = $sheet->{$kind}($board, $meta);

        if ($format === 'html') {
            return response($html, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
                'Content-Security-Policy' => "default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'self'",
            ]);
        }

        $path = storage_path('app/tmp/mesa-de-control/'.Str::uuid().'.'.$format);

        try {
            if ($format === 'pdf') {
                $renderer->renderHtmlToFile($html, $path, [
                    'format' => 'Letter',
                    'landscape' => true,
                    'full_bleed' => true,
                    'scale' => BoardSheet::PDF_SCALE,
                    'pages' => '1',
                    'window' => [BoardSheet::WIDTH, BoardSheet::HEIGHT],
                ]);
            } else {
                $renderer->renderHtmlToImage($html, $path, ['width' => BoardSheet::WIDTH, 'height' => BoardSheet::HEIGHT, 'scale' => 2]);
            }
        } catch (PdfRenderException $e) {
            $ref = 'MC-'.strtoupper($format).'-'.now()->format('ymdHis').'-'.strtoupper(Str::random(4));
            Log::error('Mesa de Control: fallo generando el tablero', ['ref' => $ref, 'kind' => $kind, 'format' => $format, 'code' => $e->code(), 'error' => $e->getMessage()]);

            return response()->json([
                'message' => 'No se pudo generar el '.strtoupper($format).' del tablero. Intenta de nuevo; si continúa, da a Sistemas la referencia '.$ref.'.',
                'code' => 'sheet_render_failed',
            ], 503);
        }

        return response()->download($path, BoardSheet::filename($kind, $period, $board['analyst']['name'] ?? null, $format), [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'image/png',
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
