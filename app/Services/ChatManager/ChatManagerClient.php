<?php

namespace App\Services\ChatManager;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente de solo lectura de la API v1 de Chat Manager para Mesa de Control
 * (contrato: chatManager/docs/mesa-de-control.md §7–§8). Servidor a servidor:
 * Chat Manager no tiene CORS y el token jamás llega al navegador.
 *
 *   GET {CHATMANAGER_API_URL}/control-desk/team          → TeamBoard
 *   GET {CHATMANAGER_API_URL}/control-desk/analysts/{id} → AnalystBoard
 *   GET {CHATMANAGER_API_URL}/control-desk/pareto        → Pareto
 *   GET {CHATMANAGER_API_URL}/control-desk/requests      → {data: DetailRow[], meta}
 *   GET {CHATMANAGER_API_URL}/control-desk/filters       → opciones de filtros
 *   Authorization: Bearer cm_live_…   (habilidad control-desk:read)
 *
 * - Reintenta solo errores de conexión (2 veces); un 429 no se reintenta: se
 *   avisa con el tiempo de espera de Retry-After.
 * - Caché corta (services.chatmanager.cache_seconds, 60 s) por endpoint +
 *   parámetros para team/analyst/pareto/filters. Los errores nunca se guardan.
 * - Cada error se registra con su X-Request-Id (nunca el token).
 * - CHATMANAGER_FAKE=true (solo fuera de producción) responde con datos de
 *   ejemplo (ChatManagerFakeData) sin salir a la red.
 */
class ChatManagerClient
{
    private const CACHE_PREFIX = 'chatmanager:v1:';

    public function __construct(private readonly ChatManagerFakeData $fake) {}

    /** ¿Hay URL y token (o modo de ejemplo local)? */
    public function configured(): bool
    {
        return $this->fakeEnabled()
            || (filled(config('services.chatmanager.url')) && filled(config('services.chatmanager.token')));
    }

    /** Datos de ejemplo: solo con CHATMANAGER_FAKE=true y nunca en producción. */
    public function fakeEnabled(): bool
    {
        return (bool) config('services.chatmanager.fake') && ! app()->isProduction();
    }

    /**
     * @param  array<string, string|int>  $params  Filtros ya validados (ControlDeskQuery).
     * @return array<string, mixed> TeamBoard
     */
    public function team(array $params): array
    {
        return $this->fakeEnabled() ? $this->fake->team($params) : $this->fetch('/control-desk/team', $params, 'team');
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array<string, mixed> AnalystBoard
     */
    public function analyst(int $id, array $params): array
    {
        unset($params['analyst']);

        return $this->fakeEnabled() ? $this->fake->analyst($id, $params) : $this->fetch("/control-desk/analysts/{$id}", $params, 'analyst');
    }

    /**
     * @param  array<string, string|int>  $params
     * @return array<string, mixed> Pareto
     */
    public function pareto(array $params): array
    {
        return $this->fakeEnabled() ? $this->fake->pareto($params) : $this->fetch('/control-desk/pareto', $params, 'pareto');
    }

    /**
     * Solicitudes detrás de una cifra, paginadas por cursor (sin caché).
     *
     * @param  array<string, string|int>  $params  Filtros + metric, cursor, limit.
     * @return array{data: list<array<string, mixed>>, meta: array{next_cursor: ?string, prev_cursor: ?string, limit: int}}
     */
    public function requests(array $params): array
    {
        if ($this->fakeEnabled()) {
            return $this->fake->requests($params);
        }

        $response = $this->send('/control-desk/requests', $params, 'requests');
        $data = $response->json('data');
        if (! is_array($data)) {
            throw $this->invalid($response, 'requests');
        }
        $meta = (array) $response->json('meta', []);

        return [
            'data' => array_values($data),
            'meta' => [
                'next_cursor' => isset($meta['next_cursor']) ? (string) $meta['next_cursor'] : null,
                'prev_cursor' => isset($meta['prev_cursor']) ? (string) $meta['prev_cursor'] : null,
                'limit' => (int) ($meta['limit'] ?? ($params['limit'] ?? 25)),
            ],
        ];
    }

    /**
     * Opciones de los filtros (analistas, departamentos, sucursales, productos, tipos, resultados).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return $this->fakeEnabled() ? $this->fake->filters() : $this->fetch('/control-desk/filters', [], 'filters');
    }

    /**
     * GET con caché corta; devuelve el contenido de `data`.
     *
     * @param  array<string, string|int>  $params
     * @return array<string, mixed>
     */
    private function fetch(string $path, array $params, string $context): array
    {
        $key = $this->cacheKey($path, $params);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->send($path, $params, $context);
        $data = $response->json('data');
        if (! is_array($data)) {
            throw $this->invalid($response, $context);
        }

        Cache::put($key, $data, now()->addSeconds(max(1, (int) config('services.chatmanager.cache_seconds', 60))));

        return $data;
    }

    /**
     * @param  array<string, string|int>  $params
     */
    private function send(string $path, array $params, string $context): Response
    {
        if (! $this->configured()) {
            throw ChatManagerException::notConfigured();
        }

        try {
            $response = $this->http()->get($path, $params);
        } catch (ConnectionException $e) {
            Log::warning('chatmanager.unreachable', ['endpoint' => $context, 'error' => $this->scrub($e->getMessage())]);

            throw ChatManagerException::unreachable();
        }

        if ($response->failed()) {
            $error = ChatManagerException::fromResponse($response, $context);
            Log::warning('chatmanager.error', [
                'endpoint' => $context,
                'status' => $response->status(),
                'code' => $response->json('code'),
                'request_id' => $error->requestId,
            ]);

            throw $error;
        }

        return $response;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.chatmanager.url'), '/'))
            ->withToken((string) config('services.chatmanager.token'))
            ->acceptJson()
            ->withUserAgent('MR-LANA-Reportes/1.0 (mesa-de-control)')
            ->connectTimeout(5)
            ->timeout(max(3, (int) config('services.chatmanager.timeout', 15)))
            ->retry(2, 300, fn (\Throwable $e) => $e instanceof ConnectionException, throw: false);
    }

    private function invalid(Response $response, string $context): ChatManagerException
    {
        $error = ChatManagerException::invalidResponse($response->header('X-Request-Id') ?: null);
        Log::warning('chatmanager.invalid_response', ['endpoint' => $context, 'status' => $response->status(), 'request_id' => $error->requestId]);

        return $error;
    }

    /** @param  array<string, string|int>  $params */
    private function cacheKey(string $path, array $params): string
    {
        ksort($params);

        return self::CACHE_PREFIX.md5((string) config('services.chatmanager.url').'|'.$path.'?'.http_build_query($params));
    }

    /** Quita cualquier rastro del token de un mensaje antes de registrarlo. */
    private function scrub(string $message): string
    {
        $token = (string) config('services.chatmanager.token');

        return $token !== '' ? str_replace($token, '[token]', $message) : $message;
    }
}
