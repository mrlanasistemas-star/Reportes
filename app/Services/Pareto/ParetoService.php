<?php

namespace App\Services\Pareto;

use App\Models\Branch;
use App\Models\Period;
use App\Models\User;
use App\Services\Access\ActionPermissionService;
use App\Services\Access\ModuleBranchScope;
use App\Services\Api\EmployeePeriodKpiService;
use App\Services\Api\PeriodBranchKpiService;
use App\Services\Catalog\BranchRouteCatalog;
use App\Services\HardData\HardDataService;
use App\Support\Pareto\ParetoCalculator;
use Illuminate\Support\Facades\Cache;

/**
 * Módulo «Análisis de Pareto» (/analisis-pareto): qué sucursales (nivel 1,
 * empresa) y qué gestores de una sucursal (nivel 2) concentran el 80 % de un
 * indicador del periodo.
 *
 * NO calcula ninguna cifra nueva; reutiliza las fuentes oficiales:
 *
 * - Nivel empresa → PeriodBranchKpiService (filas de BranchRadiographyCalculator
 *   del snapshot de la radiografía, el MISMO que Reportes mensuales/Dashboard/API):
 *   EBITDA final por sucursal (ebitdaFinalFor), recuperación, colocación, OPEX y
 *   contratos de cartera al corte. Lo que no pertenece a ninguna sucursal
 *   operativa (nómina corporativa, rutas fuera de las 13 sucursales) se informa
 *   aparte como «sin sucursal», nunca como cero ni repartido.
 * - Nivel sucursal → HardDataService::rowsFor() (Rentabilidad individual: las
 *   MISMAS personas y cifras por colaborador que ese módulo, de
 *   EmployeePeriodKpiService). La diferencia contra la cifra oficial de la
 *   sucursal se muestra como «no imputado a gestores».
 * - Clientes: la cartera no trae ID de cliente (fact_portfolios solo tiene
 *   nombre y contrato), así que el indicador es «Créditos en cartera al corte»
 *   (contratos), y solo existe en el nivel empresa: por gestor no hay un conteo
 *   conciliado con la sucursal.
 *
 * El método de Pareto es uno solo: App\Support\Pareto\ParetoCalculator.
 *
 * Alcance: ModuleBranchScope con el módulo `pareto` («Ver su sucursal» /
 * «Ver todas las sucursales»).
 */
class ParetoService
{
    public const MODULE = 'pareto';

    private const CACHE_TTL = 43_200;

    private const CACHE_VERSION = 'v1';

    /**
     * Indicadores: etiqueta, unidad y frase de la lectura automática.
     * `levels` = niveles donde existe con una fuente defendible.
     */
    public const INDICATORS = [
        'ebitda' => [
            'label' => 'EBITDA',
            'unit' => 'money',
            'unit_label' => 'Pesos (MXN)',
            'measure' => 'del EBITDA positivo',
            'negative_label' => 'Pareto de pérdidas',
            'levels' => ['empresa', 'sucursal'],
        ],
        'recuperacion' => [
            'label' => 'Recuperación',
            'unit' => 'money',
            'unit_label' => 'Pesos (MXN)',
            'measure' => 'de la recuperación',
            'negative_label' => 'Valores negativos',
            'levels' => ['empresa', 'sucursal'],
        ],
        'colocacion' => [
            'label' => 'Colocación',
            'unit' => 'money',
            'unit_label' => 'Pesos (MXN)',
            'measure' => 'de la colocación',
            'negative_label' => 'Valores negativos',
            'levels' => ['empresa', 'sucursal'],
        ],
        'clientes' => [
            'label' => 'Clientes',
            'unit' => 'count',
            'unit_label' => 'Créditos activos (sin ID de cliente)',
            'measure' => 'de los créditos en cartera',
            'negative_label' => 'Valores negativos',
            'levels' => ['empresa'],
        ],
        'opex' => [
            'label' => 'Gastos operativos (OPEX)',
            'unit' => 'money',
            'unit_label' => 'Pesos (MXN)',
            'measure' => 'del OPEX',
            'negative_label' => 'Valores negativos (reversos)',
            'levels' => ['empresa', 'sucursal'],
        ],
    ];

    private readonly ModuleBranchScope $scope;

    public function __construct(
        private readonly PeriodBranchKpiService $branchKpis,
        private readonly EmployeePeriodKpiService $employeeKpis,
        private readonly HardDataService $hardData,
        private readonly ActionPermissionService $actions,
    ) {
        $this->scope = app(ModuleBranchScope::class);
    }

    // ── Catálogos y alcance ────────────────────────────────────────────────

    /**
     * Periodos operativos MENSUALES con radiografía vigente (más reciente primero).
     *
     * @return list<array{id:int, name:string, range:?string, type:string, year:?int, month:?int}>
     */
    public function periods(): array
    {
        return array_values(array_filter($this->hardData->periods(), fn (array $p) => $p['type'] === 'monthly'));
    }

    /**
     * Indicadores para el selector (sin la frase interna de la lectura).
     *
     * @return list<array{key:string, label:string, unit:string, unit_label:string, levels:list<string>}>
     */
    public function indicators(): array
    {
        return collect(self::INDICATORS)->map(fn (array $i, string $key) => [
            'key' => $key,
            'label' => $i['label'],
            'unit' => $i['unit'],
            'unit_label' => $i['unit_label'],
            'levels' => $i['levels'],
        ])->values()->all();
    }

    public function canView(User $user): bool
    {
        return $this->scope->canView($user, self::MODULE);
    }

    public function canExport(User $user): bool
    {
        return $this->actions->canAction($user, self::MODULE, 'exportar');
    }

    /**
     * @return array{mode:string, general:bool, label:string, branches:list<string>, can_export:bool, message:?string}
     */
    public function scopeSummary(User $user): array
    {
        $d = $this->scope->describe($user, self::MODULE);

        return [
            'mode' => $d['mode'],
            'general' => $d['general'],
            'label' => $d['label'],
            'branches' => $d['branches'],
            'can_export' => $this->canExport($user),
            'message' => ! $d['general'] && $d['branches'] === []
                ? 'Tu usuario no tiene una sucursal asignada. Pide a un administrador que la asigne en Usuarios.'
                : null,
        ];
    }

    /**
     * Nombres normalizados de las sucursales oficiales que puede consultar
     * (null = todas). Una ruta permitida (CRUZ AZUL) habilita a su sucursal dueña (TULA).
     *
     * @return list<string>|null
     */
    private function allowedNames(User $user): ?array
    {
        $allowed = $this->scope->allowedBranchIds($user, self::MODULE);
        if ($allowed === null) {
            return null;
        }

        return Branch::query()->whereIn('id', $allowed)->pluck('name')
            ->map(fn ($name) => BranchRouteCatalog::normalize(BranchRouteCatalog::officialBranchFor($name) ?? $name))
            ->filter()->unique()->values()->all();
    }

    // ── Nivel 1: empresa (sucursales) ──────────────────────────────────────

    /**
     * Pareto del indicador entre las sucursales del periodo (las del alcance del usuario).
     *
     * @return array<string, mixed>
     */
    public function company(Period $period, string $indicator, User $user): array
    {
        $meta = self::INDICATORS[$indicator];
        $base = $this->companyBase($period);
        $allowed = $this->allowedNames($user);
        $general = $allowed === null;

        $payload = array_replace($this->envelope($period, $indicator, 'empresa', $user), [
            'calculated_at' => $base['calculated_at'],
            'branches' => [],
        ]);

        if ($base['status'] !== PeriodBranchKpiService::STATUS_OK) {
            return array_replace($payload, ['available' => false, 'message' => $base['message'] ?? 'Este periodo no tiene una radiografía vigente.']);
        }

        $branches = array_values(array_filter(
            $base['branches'],
            fn (array $b) => $general || in_array(BranchRouteCatalog::normalize($b['name']), $allowed, true),
        ));

        $items = array_map(fn (array $b) => ['key' => $b['name'], 'label' => $b['name'], 'value' => $b['values'][$indicator]], $branches);
        $pareto = ParetoCalculator::calculate($items, 'sucursales', $meta['measure'], true);

        $payload['branches'] = array_map(fn (array $b) => ['key' => $b['name'], 'label' => $b['name']], $branches);

        return array_replace($payload, [
            'available' => true,
            'message' => null,
            'pareto' => $pareto,
            'universe' => [
                'count' => count($items),
                'label' => sprintf('%d %s%s', count($items), count($items) === 1 ? 'sucursal operativa' : 'sucursales operativas', $general ? '' : ' de tu alcance'),
            ],
            'unassigned' => $general ? $this->companyUnassigned($base, $indicator) : null,
            'official_total' => $general ? $base['consolidated'][$indicator] : null,
            'drillable' => true,
            'source' => 'Radiografía del periodo (Reportes mensuales): cifras oficiales por sucursal.',
        ]);
    }

    /**
     * Precalienta el caché del periodo para que el Pareto abra al instante: el
     * cálculo pesado (radiografía por sucursal y por colaborador) queda guardado
     * y los usuarios ya no esperan la reconstrucción. Idempotente: si ya está en
     * caché, no recalcula.
     *
     * @return array{status:string, branches:int, employees:int, message:?string}
     */
    public function warm(Period $period): array
    {
        $base = $this->companyBase($period); // nivel empresa (sucursales)

        if ($base['status'] !== PeriodBranchKpiService::STATUS_OK) {
            return [
                'status' => 'sin-radiografia',
                'branches' => 0,
                'employees' => 0,
                'message' => $base['message'] ?? 'Sin radiografía vigente.',
            ];
        }

        $employees = $this->employeeKpis->forPeriod($period); // nivel sucursal (gestores)

        return [
            'status' => 'ok',
            'branches' => count($base['branches']),
            'employees' => count($employees['rows'] ?? []),
            'message' => null,
        ];
    }

    /**
     * Valores por sucursal de los 5 indicadores + bloque corporativo y
     * consolidado, cacheados 12 h por periodo + versión de la radiografía
     * vigente (al regenerar cambia la llave).
     *
     * @return array{status:string, message:?string, calculated_at:?string, branches:list<array{name:string, branch_id:?int, values:array<string, float|int>}>, corporate:array, consolidated:array<string, float|int>}
     */
    private function companyBase(Period $period): array
    {
        $summary = $this->employeeKpis->currentSummary($period);
        $key = sprintf(
            'pareto:%s:company:%d:%d:%d',
            self::CACHE_VERSION,
            $period->id,
            $summary?->id ?? 0,
            $summary?->updated_at?->getTimestamp() ?? 0,
        );

        $build = function () use ($period) {
            $data = $this->branchKpis->forPeriod($period);
            if ($data['status'] !== PeriodBranchKpiService::STATUS_OK) {
                return ['status' => $data['status'], 'message' => $data['message'], 'calculated_at' => null, 'branches' => [], 'corporate' => [], 'consolidated' => []];
            }

            $values = fn (array $k) => [
                'ebitda' => (float) $k['ebitda']['ebitda'],
                'recuperacion' => (float) $k['recovery']['total'],
                'colocacion' => (float) $k['placement']['amount'],
                'clientes' => (int) ($k['portfolio']['contracts'] ?? 0),
                'opex' => (float) $k['expenses']['opex_total'],
            ];

            return [
                'status' => $data['status'],
                'message' => $data['message'],
                'calculated_at' => $data['calculated_at'],
                'branches' => array_map(fn (array $b) => [
                    'name' => (string) $b['name'],
                    'branch_id' => $b['branch_id'],
                    'values' => $values($b['kpis']),
                ], $data['branches']),
                'corporate' => [
                    'ebitda' => (float) ($data['corporate']['ebitda_contribution'] ?? 0),
                    'employees' => count($data['corporate']['payroll']['employees'] ?? []),
                ],
                'consolidated' => $values($data['consolidated']['kpis']),
            ];
        };

        // Sin radiografía vigente no se cachea (se generará en cualquier momento).
        return $summary === null ? $build() : Cache::remember($key, self::CACHE_TTL, $build);
    }

    /**
     * Lo que el total oficial tiene fuera de las sucursales operativas, por
     * separado (nunca como cero ni repartido). null si no hay diferencia.
     *
     * @return array{label:string, value:float|int, count:?int, note:string}|null
     */
    private function companyUnassigned(array $base, string $indicator): ?array
    {
        if ($indicator === 'ebitda') {
            $value = $base['corporate']['ebitda'];

            return abs($value) < 0.005 ? null : [
                'label' => 'Corporativo / sin sucursal',
                'value' => round($value, 2),
                'count' => $base['corporate']['employees'] ?: null,
                'note' => 'Nómina y capital humano de colaboradores sin sucursal operativa. Entra al EBITDA consolidado y no se reparte entre sucursales.',
            ];
        }

        $sum = array_sum(array_map(fn (array $b) => $b['values'][$indicator], $base['branches']));
        $diff = $base['consolidated'][$indicator] - $sum;

        if ($indicator === 'clientes') {
            return $diff === 0 ? null : [
                'label' => 'Fuera de las sucursales operativas',
                'value' => $diff,
                'count' => null,
                'note' => 'Créditos de la cartera consolidada en rutas que no pertenecen a una sucursal operativa.',
            ];
        }

        return abs($diff) < 0.005 ? null : [
            'label' => 'No atribuido a una sucursal operativa',
            'value' => round($diff, 2),
            'count' => null,
            'note' => 'Diferencia entre el total oficial del reporte y la suma de las sucursales operativas.',
        ];
    }

    // ── Nivel 2: sucursal (gestores) ───────────────────────────────────────

    /**
     * Pareto del indicador entre los gestores de una sucursal.
     *
     * @return array<string, mixed>
     */
    public function branch(Period $period, string $indicator, string $branch, User $user): array
    {
        $meta = self::INDICATORS[$indicator];
        $allowed = $this->allowedNames($user);
        $norm = BranchRouteCatalog::normalize($branch);
        abort_unless($allowed === null || in_array($norm, $allowed, true), 403, "Tu rol solo puede consultar el Análisis de Pareto de {$this->scope->describe($user, self::MODULE)['label']}.");

        $base = $this->companyBase($period);
        $official = collect($base['branches'])->first(fn (array $b) => BranchRouteCatalog::normalize($b['name']) === $norm);
        $branchName = $official['name'] ?? mb_strtoupper(trim($branch));

        $payload = array_replace($this->envelope($period, $indicator, 'sucursal', $user), [
            'calculated_at' => $base['calculated_at'],
            'branch' => ['key' => $branchName, 'label' => $branchName],
            'branches' => collect($base['branches'])
                ->filter(fn (array $b) => $allowed === null || in_array(BranchRouteCatalog::normalize($b['name']), $allowed, true))
                ->map(fn (array $b) => ['key' => $b['name'], 'label' => $b['name']])->values()->all(),
        ]);

        if ($base['status'] !== PeriodBranchKpiService::STATUS_OK) {
            return array_replace($payload, ['available' => false, 'message' => $base['message'] ?? 'Este periodo no tiene una radiografía vigente.']);
        }

        if (! in_array('sucursal', $meta['levels'], true)) {
            return array_replace($payload, [
                'available' => false,
                'message' => 'Por gestor no hay ID de cliente ni un conteo de créditos que concilie con la sucursal. Consulta este indicador en la vista de sucursales.',
            ]);
        }

        $data = $this->hardData->rowsFor($period, $this->scope->allowedBranchIds($user, self::MODULE));
        $field = ['ebitda' => 'ebitda', 'recuperacion' => 'recovery', 'colocacion' => 'placement', 'opex' => 'opex'][$indicator];
        $rows = array_values(array_filter($data['rows'], fn (array $r) => BranchRouteCatalog::normalize($r['branch'] ?? '') === $norm));

        $items = array_map(fn (array $r) => ['key' => (string) $r['id'], 'label' => (string) $r['name'], 'value' => (float) $r[$field]], $rows);
        $pareto = ParetoCalculator::calculate($items, 'gestores', $meta['measure'], false);

        $details = [];
        foreach ($rows as $r) {
            $details[(string) $r['id']] = [
                'position' => $r['position'] ?? null,
                'category' => $r['category'] ?? null,
                'category_label' => $r['category_label'] ?? null,
                'category_color' => $r['category_color'] ?? null,
                'support' => (bool) ($r['support'] ?? false),
            ];
        }

        $branchValue = $official['values'][$indicator] ?? null;
        $sum = array_sum(array_column($items, 'value'));
        $diff = $branchValue === null ? 0.0 : round($branchValue - $sum, 2);

        return array_replace($payload, [
            'available' => true,
            'message' => null,
            'pareto' => $pareto,
            'details' => (object) $details,
            'universe' => [
                'count' => count($items),
                'label' => sprintf('%d %s de %s', count($items), count($items) === 1 ? 'colaborador' : 'colaboradores', $branchName),
            ],
            'unassigned' => abs($diff) < 0.005 ? null : [
                'label' => 'No imputado a gestores',
                'value' => $diff,
                'count' => null,
                'note' => $indicator === 'ebitda'
                    ? 'El EBITDA oficial de la sucursal incluye OPEX y nómina que no se imputan a un colaborador; por eso no coincide con la suma por gestor.'
                    : 'Diferencia entre la cifra oficial de la sucursal y la suma de sus colaboradores en Rentabilidad individual.',
            ],
            'official_total' => $branchValue,
            'drillable' => false,
            'note' => $indicator === 'ebitda' ? 'Según la imputación de Rentabilidad individual' : null,
            'source' => 'Rentabilidad individual: cifras por colaborador del mismo periodo.',
        ]);
    }

    /** Campos comunes de cualquier respuesta. */
    private function envelope(Period $period, string $indicator, string $level, User $user): array
    {
        $meta = self::INDICATORS[$indicator];

        return [
            'level' => $level,
            'indicator' => [
                'key' => $indicator,
                'label' => $meta['label'],
                'unit' => $meta['unit'],
                'unit_label' => $meta['unit_label'],
                'negative_label' => $meta['negative_label'],
            ],
            'period' => $this->hardData->describePeriod($period),
            'generated_at' => now()->toIso8601String(),
            'scope' => $this->scopeSummary($user),
            'threshold' => ParetoCalculator::THRESHOLD,
            'pareto' => null,
            'details' => (object) [],
            'universe' => null,
            'unassigned' => null,
            'official_total' => null,
            'drillable' => false,
            'note' => null,
            'source' => null,
        ];
    }
}
