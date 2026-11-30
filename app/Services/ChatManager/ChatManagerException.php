<?php

namespace App\Services\ChatManager;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Error al consultar Chat Manager, ya traducido a un mensaje en español para el
 * usuario. `kind` clasifica la causa (sin configurar, token, permiso, no
 * encontrado, filtros, límite, error interno, sin respuesta) y `status()` es el
 * código HTTP que Reportes devuelve a su propia pantalla (nunca una página 500).
 *
 * Nunca incluye el token ni la URL completa: solo el folio X-Request-Id de
 * Chat Manager para rastrear el caso con su equipo.
 */
class ChatManagerException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const UNAUTHENTICATED = 'unauthenticated';

    public const FORBIDDEN = 'forbidden';

    public const NOT_FOUND = 'not_found';

    public const VALIDATION = 'validation_failed';

    public const RATE_LIMITED = 'rate_limited';

    public const SERVER_ERROR = 'server_error';

    public const UNREACHABLE = 'unreachable';

    public const INVALID_RESPONSE = 'invalid_response';

    /** Código HTTP que Reportes responde a su pantalla según la causa. */
    private const STATUS = [
        self::NOT_CONFIGURED => 503,
        self::UNAUTHENTICATED => 502,
        self::FORBIDDEN => 502,
        self::NOT_FOUND => 404,
        self::VALIDATION => 422,
        self::RATE_LIMITED => 429,
        self::SERVER_ERROR => 502,
        self::UNREACHABLE => 504,
        self::INVALID_RESPONSE => 502,
    ];

    /**
     * @param  array<string, list<string>>  $errors  Errores de validación de Chat Manager (solo 422).
     */
    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self('Chat Manager no está conectado. Un administrador debe definir CHATMANAGER_API_URL y CHATMANAGER_API_TOKEN en el servidor.', self::NOT_CONFIGURED);
    }

    public static function unreachable(): self
    {
        return new self('Chat Manager no responde. Intenta de nuevo en unos minutos.', self::UNREACHABLE);
    }

    public static function invalidResponse(?string $requestId): self
    {
        return new self('Chat Manager respondió en un formato inesperado. Intenta de nuevo en unos minutos.', self::INVALID_RESPONSE, $requestId);
    }

    /**
     * Traduce una respuesta de error de Chat Manager ({message, code} + errors en 422).
     */
    public static function fromResponse(Response $response, string $context = 'request'): self
    {
        $requestId = $response->header('X-Request-Id') ?: null;
        $errors = is_array($response->json('errors')) ? $response->json('errors') : [];

        return match (true) {
            $response->status() === 401 => new self('El token de Chat Manager es inválido o ya venció. Pide a un administrador que emita uno nuevo en Chat Manager › Administración › Integraciones.', self::UNAUTHENTICATED, $requestId),
            $response->status() === 403 => new self('El token de Chat Manager no tiene el permiso «control-desk:read» o la IP de este servidor no está autorizada.', self::FORBIDDEN, $requestId),
            $response->status() === 404 => new self($context === 'analyst'
                ? 'Esa analista no existe en Chat Manager o no forma parte de Mesa de Control.'
                : 'Chat Manager no encontró la información solicitada.', self::NOT_FOUND, $requestId),
            $response->status() === 422 => new self(self::validationMessage($errors, $response->json('message')), self::VALIDATION, $requestId, null, $errors),
            $response->status() === 429 => self::rateLimited($response, $requestId),
            default => new self('Chat Manager tuvo un error interno'.($requestId ? " (folio {$requestId})" : '').'. Intenta de nuevo en unos minutos.', self::SERVER_ERROR, $requestId),
        };
    }

    /** Código HTTP con el que Reportes responde a su pantalla. */
    public function status(): int
    {
        return self::STATUS[$this->kind] ?? 502;
    }

    /**
     * Cuerpo JSON seguro para la pantalla (sin token ni URL).
     *
     * @return array{message: string, code: string, request_id: ?string, retry_after: ?int, errors: array<string, list<string>>}
     */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->kind,
            'request_id' => $this->requestId,
            'retry_after' => $this->retryAfter,
            'errors' => $this->errors,
        ];
    }

    private static function rateLimited(Response $response, ?string $requestId): self
    {
        $retry = max(1, (int) ($response->header('Retry-After') ?: 60));

        return new self("Se alcanzó el límite de consultas a Chat Manager. Intenta de nuevo en {$retry} s.", self::RATE_LIMITED, $requestId, $retry);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    private static function validationMessage(array $errors, mixed $message): string
    {
        $first = collect($errors)->flatten()->first();

        return 'Chat Manager no aceptó los filtros: '.rtrim((string) ($first ?: $message ?: 'revisa el periodo y los filtros'), '.').'.';
    }
}
