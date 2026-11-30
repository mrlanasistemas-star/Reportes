<?php

namespace App\Services\ChatManager;

use Illuminate\Support\Facades\File;

/**
 * Datos de ejemplo de Mesa de Control para revisar la pantalla antes de que la
 * API real de Chat Manager esté publicada (CHATMANAGER_FAKE=true, nunca en
 * producción: lo decide ChatManagerClient::fakeEnabled()).
 *
 * Lee tests/Fixtures/chatmanager/control-desk.json, que reproduce las cifras de
 * aceptación del requerimiento (equipo 666 procesadas, 272 h, meta 673;
 * analista 98, 40 h, meta 99). Las analistas sin tablero propio en el archivo
 * se derivan del tablero de ejemplo escalado a su fila del comparativo, y el
 * detalle de solicitudes se genera de forma determinista con cursor.
 */
class ChatManagerFakeData
{
    public const FIXTURE = 'tests/Fixtures/chatmanager/control-desk.json';

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /** @return array<string, mixed> */
    public function team(array $params): array
    {
        return $this->stamp($this->load()['team']);
    }

    /** @return array<string, mixed> */
    public function analyst(int $id, array $params): array
    {
        $boards = $this->load()['analysts'];
        if (isset($boards[(string) $id])) {
            return $this->stamp($boards[(string) $id]);
        }

        $row = collect($this->load()['team']['analysts'])->firstWhere('id', $id);
        if ($row === null) {
            throw new ChatManagerException('Esa analista no existe en Chat Manager o no forma parte de Mesa de Control.', ChatManagerException::NOT_FOUND);
        }

        return $this->stamp($this->scaled(reset($boards), $row));
    }

    /** @return array<string, mixed> */
    public function pareto(array $params): array
    {
        return $this->load()['team']['pareto'];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return $this->load()['filters'];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{next_cursor: ?string, prev_cursor: ?string, limit: int}}
     */
    public function requests(array $params): array
    {
        $metric = (string) ($params['metric'] ?? 'processed');
        $limit = (int) ($params['limit'] ?? 25);
        $total = $this->metricCount($metric, $params);
        $offset = max(0, (int) base64_decode((string) ($params['cursor'] ?? ''), true));

        $rows = [];
        for ($i = $offset; $i < min($total, $offset + $limit); $i++) {
            $rows[] = $this->detailRow($i, $metric, $params);
        }

        return [
            'data' => $rows,
            'meta' => [
                'next_cursor' => $offset + $limit < $total ? base64_encode((string) ($offset + $limit)) : null,
                'prev_cursor' => $offset > 0 ? base64_encode((string) max(0, $offset - $limit)) : null,
                'limit' => $limit,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        return $this->data ??= json_decode(File::get(base_path(self::FIXTURE)), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Marca de actualización = ahora (para que la pantalla se vea «recién consultada»). */
    private function stamp(array $board): array
    {
        $board['period']['generated_at'] = now()->toIso8601String();

        return $board;
    }

    /**
     * Tablero de una analista derivado del de ejemplo: mismas proporciones por
     * día y resultado, escaladas a su fila del comparativo.
     */
    private function scaled(array $base, array $row): array
    {
        $ratio = $base['results']['processed'] > 0 ? $row['processed'] / $base['results']['processed'] : 0;
        $board = $base;
        $board['analyst'] = ['id' => $row['id'], 'name' => $row['name']];

        $approved = (int) round($base['results']['approved'] * $ratio);
        $rejected = (int) round($base['results']['rejected'] * $ratio);
        $cancelled = max(0, $row['processed'] - $approved - $rejected);
        $amount = round($base['results']['authorized_amount'] * $ratio, 2);
        $hours = (float) ($row['net_hours']['value'] ?? 40);
        $processed = (int) $row['processed'];

        $board['results'] = array_merge($base['results'], [
            'processed' => $processed, 'approved' => $approved, 'rejected' => $rejected, 'cancelled' => $cancelled,
            'approved_pct' => $this->pct($approved, $processed), 'rejected_pct' => $this->pct($rejected, $processed), 'cancelled_pct' => $this->pct($cancelled, $processed),
            'authorized_amount' => $amount,
            'average_ticket' => $approved > 0 ? $this->metric($amount / $approved) : $this->metric(null, 'not_applicable'),
            'net_hours' => $this->metric($hours),
            'productivity' => $hours > 0 ? $this->metric($processed / $hours) : $this->metric(null, 'not_applicable'),
            'minutes_per_request' => $processed > 0 ? $this->metric($hours * 60 / $processed) : $this->metric(null, 'not_applicable'),
        ]);
        $board['goal'] = ['processed' => $processed, 'goal' => (int) $row['goal'], 'compliance' => $row['compliance'], 'gap' => $row['gap']];

        // Días: meta repartida en partes iguales; procesadas con el mismo perfil del ejemplo.
        $worked = array_values(array_filter(array_keys($base['days']), fn ($k) => $base['days'][$k]['worked']));
        $goalLeft = (int) $row['goal'];
        $doneLeft = $processed;
        foreach ($worked as $n => $k) {
            $isLast = $n === count($worked) - 1;
            $goal = $isLast ? $goalLeft : (int) round($row['goal'] / count($worked));
            $done = $isLast ? $doneLeft : (int) round($base['days'][$k]['processed'] * $ratio);
            $goalLeft -= $goal;
            $doneLeft -= $done;
            $ap = (int) round($done * ($approved / max(1, $processed)));
            $re = (int) round($done * ($rejected / max(1, $processed)));
            $board['days'][$k] = array_merge($base['days'][$k], [
                'processed' => $done, 'goal' => $goal, 'compliance' => $this->pct($done, $goal),
                'approved' => $ap, 'rejected' => $re, 'cancelled' => max(0, $done - $ap - $re),
            ]);
        }

        $board['times']['sla_closures'] = $row['sla_closures'];
        $board['times']['evaluable'] = $processed;
        $board['quality']['fpy'] = $row['fpy'];
        $board['flow'] = array_merge($base['flow'], [
            'processed' => $processed,
            'received' => $processed + $base['flow']['final_pending'] - $base['flow']['initial'],
        ]);
        $board['findings'] = [];

        return $board;
    }

    private function metricCount(string $metric, array $params): int
    {
        $board = isset($params['analyst']) ? $this->analyst((int) $params['analyst'], []) : $this->load()['team'];
        $flow = $board['flow'];
        if (str_starts_with($metric, 'day:')) {
            $day = collect($board['days'])->firstWhere('date', substr($metric, 4));

            return (int) ($day['processed'] ?? 0);
        }

        return (int) match ($metric) {
            'approved', 'rejected', 'cancelled', 'without_outcome', 'administrative' => $board['results'][$metric],
            'received' => $flow['received'],
            'final_pending' => $flow['final_pending'],
            default => $board['results']['processed'],
        };
    }

    /** Fila determinista del detalle (folio, sucursal, tiempos, resultado). */
    private function detailRow(int $i, string $metric, array $params): array
    {
        $filters = $this->load()['filters'];
        $analysts = $filters['analysts'];
        $branches = $filters['branches'];
        $products = $filters['products'];
        $types = $filters['types'];
        $id = 48_000 + $i * 7 + strlen($metric);

        $outcome = match (true) {
            in_array($metric, ['approved', 'rejected', 'cancelled'], true) => $metric,
            in_array($metric, ['without_outcome', 'administrative', 'received', 'final_pending'], true) => null,
            default => ['approved', 'approved', 'rejected', 'approved', 'cancelled', 'rejected', 'approved'][$i % 7],
        };
        $labels = ['approved' => 'Crédito aprobado', 'rejected' => 'Rechazada', 'cancelled' => 'Cancelada'];
        $pending = $metric === 'final_pending' || ($metric === 'received' && $i % 9 === 0);
        $analyst = isset($params['analyst'])
            ? (collect($analysts)->firstWhere('id', (int) $params['analyst'])['name'] ?? null)
            : $analysts[$i % count($analysts)]['name'];
        $day = substr($metric, 0, 4) === 'day:' ? substr($metric, 4) : sprintf('2026-11-%02d', 23 + ($i % 5));
        $received = sprintf('%sT%02d:%02d:00-06:00', $day, 9 + ($i % 8), ($i * 13) % 60);
        $queue = 3 + ($i * 5) % 14;
        $active = 9 + ($i * 7) % 21;
        $lead = $queue + $active + ($i % 4) * 3;

        return [
            'id' => $id,
            'folio' => (string) $id,
            'client' => ['MARÍA HERNÁNDEZ', 'JOSÉ GARCÍA', 'LUISA PÉREZ', 'ROBERTO SÁNCHEZ', 'CARMEN FLORES', 'MIGUEL REYES'][$i % 6],
            'branch' => $branches[$i % count($branches)],
            'product' => $products[$i % count($products)],
            'type' => $types[$i % count($types)],
            'analyst' => $pending && $i % 2 === 0 ? null : $analyst,
            'status' => $pending ? 'Pendiente' : ($metric === 'administrative' ? 'Cerrada sin completar' : 'Completada'),
            'outcome' => $outcome,
            'outcome_label' => $outcome ? $labels[$outcome] : null,
            'amount' => $outcome === 'approved' ? (float) (6000 + ($i * 1700) % 18000) : null,
            'received_at' => $received,
            'taken_at' => $pending && $i % 2 === 0 ? null : date('c', strtotime($received) + $queue * 60),
            'resolved_at' => $pending ? null : date('c', strtotime($received) + $lead * 60),
            'lead_minutes' => $pending ? null : (float) $lead,
            'queue_minutes' => $pending && $i % 2 === 0 ? null : (float) $queue,
            'active_minutes' => $pending ? null : (float) $active,
            'reprocesses' => $i % 19 === 0 ? 1 : 0,
            'url' => $this->webBase().'/conversations/'.$id,
        ];
    }

    /** Origen web de Chat Manager (esquema + host + puerto de la URL de la API). */
    private function webBase(): string
    {
        $parts = parse_url((string) (config('services.chatmanager.url') ?: 'http://127.0.0.1:8000/api/v1'));

        return ($parts['scheme'] ?? 'http').'://'.($parts['host'] ?? '127.0.0.1').(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** @return array{value: ?float, reason: ?string} */
    private function metric(?float $value, ?string $reason = 'not_available'): array
    {
        return ['value' => $value, 'reason' => $value === null ? $reason : null];
    }

    /** @return array{value: ?float, reason: ?string} */
    private function pct(int $part, int $total): array
    {
        return $total > 0 ? $this->metric($part / $total * 100) : $this->metric(null, 'not_applicable');
    }
}
