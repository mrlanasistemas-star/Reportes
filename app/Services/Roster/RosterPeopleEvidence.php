<?php

namespace App\Services\Roster;

use App\Services\People\PeopleMatcher;
use App\Services\People\PeopleRosterClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Evidencia de MR LANA PEOPLE para la pantalla "Colaboradores" (dic-2026):
 * a cada persona de pendientes/altas/reingresos/bajas le agrega lo que People
 * dice de ella (estatus, fecha de baja, sucursal, puesto).
 *
 * SOLO INFORMATIVO: no cambia la clasificación del roster ni la rotación. Una
 * baja solo cuenta cuando se concilia (RosterMovementReviewService); People
 * sirve para que quien concilia vea la evidencia sin salir de la pantalla.
 *
 * Si People no está configurado o no responde, cada persona queda con
 * `people: null` y el estado lo indica (`connected: false`).
 */
class RosterPeopleEvidence
{
    public function __construct(
        private readonly PeopleRosterClient $client,
        private readonly PeopleMatcher $matcher,
    ) {}

    /**
     * Agrega `people` a cada persona de las listas de movimientos y pendientes.
     *
     * @param  array<string, mixed>|null  $labor  Resultado de RosterMovementsPresenter::forPeriod().
     * @return array{labor: array<string, mixed>|null, status: array{configured:bool, connected:bool, stale:bool, synced_at:?string}}
     */
    public function attach(?array $labor): array
    {
        $status = ['configured' => $this->client->configured(), 'connected' => false, 'stale' => false, 'synced_at' => null];

        if ($labor === null || ! $status['configured']) {
            return ['labor' => $labor, 'status' => $status];
        }

        $roster = $this->client->roster();
        $status['connected'] = (bool) ($roster['connected'] ?? false);
        $status['stale'] = (bool) ($roster['stale'] ?? false);
        $status['synced_at'] = $roster['synced_at'] ?? null;

        if (($roster['people'] ?? []) === []) {
            return ['labor' => $labor, 'status' => $status];
        }

        $this->matcher->load($roster['people']);

        $lists = [
            collect($labor['pending'] ?? []),
            ...array_map(fn ($c) => collect($c), array_values($labor['movements'] ?? [])),
        ];
        $ids = collect($lists)->flatten(1)->pluck('employee_id')->filter()->unique()->values()->all();
        $codes = $ids === [] ? [] : DB::table('employees')->whereIn('id', $ids)->pluck('employee_code', 'id')->all();

        $enrich = fn (Collection|array $items) => collect($items)
            ->map(fn (array $item) => $item + ['people' => $this->evidenceFor($item, $codes)])
            ->values();

        $labor['pending'] = $enrich($labor['pending'] ?? []);
        foreach (['altas', 'reingresos', 'bajas'] as $key) {
            if (isset($labor['movements'][$key])) {
                $labor['movements'][$key] = $enrich($labor['movements'][$key]);
            }
        }

        return ['labor' => $labor, 'status' => $status];
    }

    /**
     * Lo que People dice de una persona del roster, o null si no se empata.
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, string|null>  $codes  employee_id → employee_code
     * @return array{via:string, number:?string, status:?string, is_baja:bool, baja_date:?string, branch:?string, position:?string}|null
     */
    private function evidenceFor(array $item, array $codes): ?array
    {
        $code = $codes[(int) ($item['employee_id'] ?? 0)] ?? null;
        $hit = $this->matcher->match($code, (string) ($item['employee_name'] ?? ''));

        if ($hit === null) {
            return null;
        }

        $p = $hit['person'];

        return [
            'via' => $hit['via'],
            'number' => $p['number'] ?? null,
            'status' => $p['status'] ?? null,
            'is_baja' => (bool) ($p['is_baja'] ?? false),
            'baja_date' => $p['baja_date'] ?? null,
            'branch' => PeopleMatcher::officialBranch($p['branch'] ?? null),
            'position' => PeopleMatcher::position($p['position'] ?? null),
        ];
    }
}
