<?php

namespace App\Services\People;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Plantilla de personal de MR LANA PEOPLE (fuente de verdad de puesto, sucursal
 * y bajas) por su API de integración servidor a servidor, contrato
 * `people-integracion/1` (People: docs/API_INTEGRACION_SISTEMAS.md):
 *
 *   GET {PEOPLE_API_URL}/colaboradores?estatus=todos&por_pagina=1000[&cursor=]
 *   Authorization: Bearer ppl_int_…   (cliente «reportes», perfil «reportes»)
 *
 * Se siguen `meta.siguiente_cursor` mientras `meta.hay_mas`. Solo lectura.
 *
 * 09-dic-2026 — además de puesto, sucursal y bajas se lee la fecha de ingreso
 * (antigüedad) y, SOLO si People concedió la habilidad al token de Reportes,
 * `incluir=contacto` (teléfonos y correo corporativo) e `incluir=foto`
 * (`GET /colaboradores/{id}/foto`). Cada una se prueba por separado: si People
 * la niega (403) o aún no la conoce, simplemente no se pide y la pantalla
 * sigue sin ese dato (`extras` dice cuáles llegaron). Nunca se pide
 * identificación oficial ni salario.
 *
 * - Caché `services.people.cache_minutes` (30 min por defecto).
 * - Si People no responde se usa la ÚLTIMA copia buena (`stale: true`); si
 *   nunca hubo una, `connected: false` y la pantalla sigue con Reportería.
 */
class PeopleRosterClient
{
    private const CACHE_KEY = 'people:roster:v3';

    private const LAST_GOOD_KEY = 'people:roster:last-good:v3';

    /** Datos opcionales: cada uno exige su habilidad en People. */
    private const EXTRAS = ['contacto', 'foto'];

    private const NO_EXTRAS = ['contacto' => false, 'foto' => false];

    private const PER_PAGE = 1000;

    private const MAX_PAGES = 50;

    public function configured(): bool
    {
        return filled(config('services.people.token')) && filled(config('services.people.url'));
    }

    /**
     * @return array{connected:bool, stale:bool, synced_at:?string, error:?string, people:list<array>, extras:array{contacto:bool, foto:bool}}
     */
    public function roster(bool $fresh = false): array
    {
        if (! $this->configured()) {
            return ['connected' => false, 'stale' => false, 'synced_at' => null, 'error' => 'not_configured', 'people' => [], 'extras' => self::NO_EXTRAS];
        }

        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $extras = $this->grantedExtras();
            $people = $this->fetchAll(array_keys(array_filter($extras)));
            $result = ['connected' => true, 'stale' => false, 'synced_at' => now()->toIso8601String(), 'error' => null, 'people' => $people, 'extras' => $extras];
            Cache::put(self::CACHE_KEY, $result, now()->addMinutes(max(1, (int) config('services.people.cache_minutes', 30))));
            Cache::forever(self::LAST_GOOD_KEY, $result);

            return $result;
        } catch (\Throwable $e) {
            Log::warning('People: no se pudo leer la plantilla', ['error' => $e->getMessage()]);
            $last = Cache::get(self::LAST_GOOD_KEY);
            $result = is_array($last)
                ? ['stale' => true, 'error' => $e->getMessage()] + $last
                : ['connected' => false, 'stale' => false, 'synced_at' => null, 'error' => $e->getMessage(), 'people' => [], 'extras' => self::NO_EXTRAS];
            // Reintento en 5 min, no en cada petición.
            Cache::put(self::CACHE_KEY, $result, now()->addMinutes(5));

            return $result;
        }
    }

    /**
     * Foto de una persona guardada en disco (privado) por id + versión: People
     * solo se consulta la primera vez que se ve esa versión de la foto.
     *
     * @return array{path:string, mime:string}|null Null si no hay foto o People no la entregó.
     */
    public function photo(string $personId, string $version): ?array
    {
        if (! $this->configured() || preg_match('/^\d+$/', $personId) !== 1 || preg_match('/^[A-Za-z0-9]+$/', $version) !== 1) {
            return null;
        }

        $directory = storage_path('app/private/people-fotos');
        $path = "{$directory}/{$personId}-{$version}";
        $missKey = "people:photo:miss:{$personId}:{$version}";

        if (is_file($path) && is_file($path.'.mime')) {
            return ['path' => $path, 'mime' => trim((string) file_get_contents($path.'.mime')) ?: 'image/jpeg'];
        }

        if (Cache::has($missKey)) {
            return null;
        }

        try {
            $resp = $this->http()->accept('image/*')->get("/colaboradores/{$personId}/foto");
            $mime = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));

            if ($resp->successful() && str_starts_with($mime, 'image/') && $resp->body() !== '') {
                File::ensureDirectoryExists($directory);
                // Una sola foto vigente por persona: las versiones anteriores se borran.
                foreach (File::glob("{$directory}/{$personId}-*") as $old) {
                    @unlink($old);
                }
                file_put_contents($path, $resp->body());
                file_put_contents($path.'.mime', $mime);

                return ['path' => $path, 'mime' => $mime];
            }
        } catch (\Throwable $e) {
            Log::warning('People: no se pudo leer la foto', ['person' => $personId, 'error' => $e->getMessage()]);
        }

        Cache::put($missKey, true, now()->addMinutes(15));

        return null;
    }

    /**
     * Qué datos opcionales concede People a este token (una consulta mínima por
     * cada uno). Cualquier respuesta que no sea 200 = no concedido.
     *
     * @return array{contacto:bool, foto:bool}
     */
    private function grantedExtras(): array
    {
        $granted = self::NO_EXTRAS;

        foreach (self::EXTRAS as $extra) {
            try {
                $granted[$extra] = $this->http()->retry(1, 0, throw: false)->get('/colaboradores', ['estatus' => 'activos', 'por_pagina' => 1, 'incluir' => $extra])->successful();
            } catch (\Throwable) {
                $granted[$extra] = false;
            }
        }

        return $granted;
    }

    /**
     * @param  list<string>  $extras  Datos opcionales concedidos (contacto, foto).
     * @return list<array>
     */
    private function fetchAll(array $extras = []): array
    {
        $people = [];
        $cursor = null;
        $page = 0;

        do {
            $query = ['estatus' => 'todos', 'por_pagina' => self::PER_PAGE]
                + ($extras !== [] ? ['incluir' => implode(',', $extras)] : [])
                + ($cursor ? ['cursor' => $cursor] : []);
            $resp = $this->http()->get('/colaboradores', $query);

            if ($resp->failed()) {
                $msg = $resp->json('message') ?? $resp->json('codigo') ?? 'HTTP '.$resp->status();
                throw new \RuntimeException("People respondió {$resp->status()}: {$msg}");
            }

            foreach ((array) $resp->json('data', []) as $raw) {
                if (is_array($raw) && ($person = $this->normalize($raw)) !== null) {
                    $people[] = $person;
                }
            }

            $cursor = $resp->json('meta.hay_mas') ? $resp->json('meta.siguiente_cursor') : null;
            $page++;
        } while ($cursor && $page < self::MAX_PAGES);

        return $people;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.people.url'), '/'))
            ->withToken((string) config('services.people.token'))
            ->acceptJson()
            ->timeout(max(5, (int) config('services.people.timeout', 20)))
            ->retry(2, 500, throw: false);
    }

    private function normalize(array $r): ?array
    {
        $name = $this->str($r['nombre_completo'] ?? trim(($r['nombres'] ?? '').' '.($r['apellidos'] ?? '')));

        if ($name === null) {
            return null;
        }

        $status = is_array($r['estatus'] ?? null) ? ($r['estatus']['valor'] ?? null) : ($r['estatus'] ?? null);
        $statusLabel = is_array($r['estatus'] ?? null) ? ($r['estatus']['etiqueta'] ?? null) : null;
        $active = array_key_exists('activo', $r) ? (bool) $r['activo'] : ! in_array(mb_strtolower((string) $status), ['inactivo', 'baja'], true);

        return [
            'id' => $this->str($r['id'] ?? null),
            'name' => $name,
            'number' => $this->str($r['numero_empleado'] ?? null),
            'noi' => $this->str($r['clave_noi'] ?? null),
            'position' => $this->str(is_array($r['puesto'] ?? null) ? ($r['puesto']['nombre'] ?? null) : ($r['puesto'] ?? null)),
            'branch' => $this->str(is_array($r['sucursal'] ?? null) ? ($r['sucursal']['nombre'] ?? null) : ($r['sucursal'] ?? null)),
            'branch_key' => is_array($r['sucursal'] ?? null) ? $this->str($r['sucursal']['clave'] ?? null) : null,
            'status' => $this->str($statusLabel ?? $status),
            'is_baja' => ! $active,
            'baja_date' => $this->str($r['fecha_baja'] ?? null),
            'hire_date' => $this->str($r['fecha_ingreso'] ?? null),
            'phone' => $this->str($r['contacto']['telefono'] ?? null),
            'phone_corporate' => $this->str($r['contacto']['telefono_corporativo'] ?? null),
            'email_corporate' => $this->str($r['contacto']['correo_corporativo'] ?? null),
            'photo_version' => ! empty($r['foto']['disponible']) ? $this->str($r['foto']['version'] ?? null) : null,
        ];
    }

    private function str(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }

        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }
}
