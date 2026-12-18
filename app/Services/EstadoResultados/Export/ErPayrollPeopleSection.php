<?php

namespace App\Services\EstadoResultados\Export;

use App\Models\Period;
use App\Models\User;
use App\Services\EstadoResultados\Reconciliation\CorporatePayrollRepository;
use App\Services\EstadoResultados\Support\Money;
use App\Services\HardData\HardDataService;
use App\Services\People\PeopleMatcher;
use App\Services\People\PeopleRosterClient;

/**
 * 18-dic-2026 — «Nómina por colaborador» de las exportaciones del ER (Excel «Anexo Nómina» y
 * sección del PDF). Una sola fuente para ambos:
 *  - Sucursales: colaboradores de la radiografía del periodo (HardDataService, el mismo cálculo
 *    de Rentabilidad individual) con su nómina / capital humano.
 *  - Corporativo: NOI de corporativo (NOI fiscal + NOI) por colaborador.
 * Foto, puesto, sucursal, alta y estado vienen de People cuando el colaborador se encuentra ahí.
 * Informativo: el total del ER sigue saliendo de sus líneas (incluye IMSS, gasto de empleados…).
 * Respeta la redacción de nómina (permiso «Consultar detalle de nómina») y el alcance.
 */
class ErPayrollPeopleSection
{
    public const TITLE = 'Nómina por colaborador';

    /**
     * @param  array  $dataset  dataset del ER (EstadoResultadosDatasetBuilder::build)
     * @return array{restricted:bool, groups:list<array>, count:int, total:string, people:bool, photos:int}|null
     */
    public static function build(array $dataset): ?array
    {
        $periodId = (int) ($dataset['meta']['period']['id'] ?? 0);
        $scope = (array) ($dataset['meta']['scope'] ?? []);
        $consolidated = (bool) ($scope['consolidated'] ?? true);
        if ($periodId === 0 || ! ($period = Period::query()->find($periodId))) {
            return null;
        }
        if (! empty($dataset['meta']['redactions']['nomina'])) {
            return ['restricted' => true, 'groups' => [], 'count' => 0, 'total' => '0.00', 'people' => false, 'photos' => 0];
        }

        $hard = app(HardDataService::class);
        $rows = [];

        // ── Sucursales (radiografía del periodo) ──
        try {
            $user = auth()->user() ?? User::query()->orderBy('id')->first();
            $hd = $user ? $hard->dataset($period, $user) : ['rows' => []];
            $branchFilter = $consolidated ? null : mb_strtoupper(trim((string) ($scope['key'] ?? '')));
            foreach ((array) ($hd['rows'] ?? []) as $r) {
                $amount = (float) ($r['payroll'] ?? 0);
                $branch = (string) ($r['branch'] ?? 'Sin sucursal');
                if ($amount == 0.0 || ($branchFilter !== null && mb_strtoupper($branch) !== $branchFilter)) {
                    continue;
                }
                $rows[] = [
                    'group' => $branch, 'kind' => 'sucursal', 'name' => (string) $r['name'],
                    'position' => $r['position'] ?? null, 'status' => mb_strtoupper((string) ($r['status'] ?? 'ACTIVO')) === 'BAJA' ? 'BAJA' : 'ACTIVO',
                    'hire_date' => $r['hire_date'] ?? null, 'seniority' => $r['seniority']['label'] ?? null,
                    'fiscal' => null, 'noi' => null, 'amount' => Money::str2(Money::of($amount)),
                    'photo' => self::safePhoto(fn () => $hard->photoFile($r)),
                    'people' => ! empty($r['people']),
                ];
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // ── Corporativo (NOI de corporativo; sólo consolidado) ──
        if ($consolidated) {
            try {
                $employees = app(CorporatePayrollRepository::class)->forPeriod($periodId)['employees'] ?? [];
                $matcher = app(PeopleMatcher::class);
                try {
                    $matcher->load(app(PeopleRosterClient::class)->roster()['people'] ?? []);
                } catch (\Throwable) {
                    // sin People
                }
                foreach ($employees as $e) {
                    if ((float) $e['percepciones'] == 0.0) {
                        continue;
                    }
                    $p = $matcher->isEmpty() ? null : ($matcher->match($e['code'] ?? null, $e['name'])['person'] ?? null);
                    $rows[] = [
                        'group' => 'CORPORATIVO', 'kind' => 'corporativo', 'name' => $e['name'],
                        'position' => $p ? PeopleMatcher::position($p['position'] ?? null) : null,
                        'status' => ($p['is_baja'] ?? false) ? 'BAJA' : 'ACTIVO',
                        'hire_date' => $p['hire_date'] ?? null, 'seniority' => null,
                        'fiscal' => $e['percepciones_fiscal'], 'noi' => $e['percepciones_noi'], 'amount' => $e['percepciones'],
                        'photo' => $p ? self::safePhoto(fn () => $hard->photoFile(['photo_url' => HardDataService::photoUrl($p['id'] ?? null, $p['photo_version'] ?? null)])) : null,
                        'people' => $p !== null,
                    ];
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($rows === []) {
            return null;
        }

        // Agrupado por sucursal (alfabético) y Corporativo al final; dentro, de mayor a menor.
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['group']][] = $r;
        }
        uksort($groups, fn ($a, $b) => ($a === 'CORPORATIVO') <=> ($b === 'CORPORATIVO') ?: strcmp($a, $b));
        $out = [];
        foreach ($groups as $name => $g) {
            usort($g, fn ($a, $b) => (float) $b['amount'] <=> (float) $a['amount']);
            $out[] = ['name' => $name, 'kind' => $g[0]['kind'], 'rows' => $g, 'count' => count($g), 'total' => Money::str2(Money::sum(array_column($g, 'amount')))];
        }

        return [
            'restricted' => false,
            'groups' => $out,
            'count' => count($rows),
            'total' => Money::str2(Money::sum(array_column($rows, 'amount'))),
            'people' => count(array_filter($rows, fn ($r) => $r['people'])) > 0,
            'photos' => count(array_filter($rows, fn ($r) => $r['photo'] !== null)),
        ];
    }

    /** Data URI de la foto (para el PDF). */
    public static function dataUri(?array $photo): ?string
    {
        if ($photo === null || ! is_file($photo['path'])) {
            return null;
        }

        return 'data:'.$photo['mime'].';base64,'.base64_encode((string) file_get_contents($photo['path']));
    }

    /** @return array{path:string, mime:string}|null */
    private static function safePhoto(callable $fn): ?array
    {
        try {
            $f = $fn();

            return $f !== null && @getimagesize($f['path']) !== false ? $f : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
