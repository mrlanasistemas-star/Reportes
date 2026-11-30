<?php

namespace App\Services\HardData;

use App\Models\Branch;
use App\Models\User;
use App\Services\Access\ActionPermissionService;
use App\Services\Access\DataScopeService;
use App\Services\Catalog\BranchRouteCatalog;
use App\Services\Okr\OkrEmployeeBranchResolver;

/**
 * Alcance del módulo «Rentabilidad individual» (30-nov-2026) — fuente ÚNICA de
 * qué sucursales puede consultar cada usuario en este módulo.
 *
 * - Administrador: todas.
 * - `rentabilidad.ver_todas`: las sucursales de su alcance en Usuarios
 *   (DataScopeService; alcance general = todas).
 * - Solo `rentabilidad.ver_sucursal`: si su alcance en Usuarios está
 *   restringido, esas sucursales; si es general, la sucursal VIGENTE de su
 *   colaborador vinculado (`users.employee_id`). Sin colaborador ni sucursal
 *   asignada = ninguna.
 * - Sin ninguna de las dos: sin acceso (el controlador responde 403).
 *
 * El filtro por fila se sigue aplicando contra la sucursal HISTÓRICA de cada
 * periodo (HardDataService::visibilityFilter), así que un gerente de sucursal
 * ve a todos los que estuvieron en su sucursal en cualquier periodo.
 */
class ProfitabilityScope
{
    public const MODULE = 'rentabilidad';

    /** @var array<int, list<int>|null> memo por usuario (solo esta instancia). */
    private array $memo = [];

    public function __construct(
        private readonly ActionPermissionService $actions,
        private readonly DataScopeService $scope,
        private readonly OkrEmployeeBranchResolver $resolver,
    ) {}

    /** ¿Puede consultar el módulo? (cualquiera de las dos acciones de consulta). */
    public function canView(User $user): bool
    {
        return $this->mode($user) !== 'none';
    }

    /** ¿Puede descargar Excel/PDF? */
    public function canExport(User $user): bool
    {
        return $this->actions->canAction($user, self::MODULE, 'exportar');
    }

    /**
     * Modo de consulta: `all` = ver todas las sucursales de su alcance,
     * `branch` = solo su sucursal, `none` = sin permiso.
     *
     * @return 'all'|'branch'|'none'
     */
    public function mode(User $user): string
    {
        if ($user->isAdmin() || $this->actions->canAction($user, self::MODULE, 'ver_todas')) {
            return 'all';
        }

        return $this->actions->canAction($user, self::MODULE, 'ver_sucursal') ? 'branch' : 'none';
    }

    /**
     * Sucursales que puede consultar en este módulo.
     *
     * @return list<int>|null null = todas las sucursales.
     */
    public function allowedBranchIds(User $user): ?array
    {
        if (array_key_exists($user->id, $this->memo)) {
            return $this->memo[$user->id];
        }

        return $this->memo[$user->id] = $this->compute($user);
    }

    private function compute(User $user): ?array
    {
        if ($user->isAdmin()) {
            return null;
        }

        return match ($this->mode($user)) {
            'all' => $this->scope->allowedBranchIds($user),
            'branch' => $this->ownBranchIds($user),
            default => [],
        };
    }

    /** @return list<int> */
    private function ownBranchIds(User $user): array
    {
        $restricted = $this->scope->allowedBranchIds($user);
        if ($restricted !== null) {
            return array_values(array_map('intval', $restricted));
        }

        if (! $user->employee_id) {
            return [];
        }

        $own = $this->resolver->currentBranchIdFor((int) $user->employee_id);

        return $own ? [(int) $own] : [];
    }

    /**
     * Resumen legible del alcance para la pantalla y los exportes.
     *
     * @return array{mode:'all'|'branch'|'none', general:bool, label:string, branches:list<string>}
     */
    public function describe(User $user): array
    {
        $mode = $this->mode($user);
        $allowed = $this->allowedBranchIds($user);

        if ($allowed === null) {
            return ['mode' => $mode, 'general' => true, 'label' => 'Todas las sucursales', 'branches' => []];
        }

        $branches = Branch::query()->whereIn('id', $allowed)->pluck('name')
            ->map(fn ($name) => BranchRouteCatalog::officialBranchFor($name) ?? $name)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $label = match (true) {
            $branches === [] => 'Sin sucursal asignada',
            count($branches) === 1 => 'Sucursal '.$branches[0],
            default => 'Sucursales '.implode(', ', $branches),
        };

        return ['mode' => $mode, 'general' => false, 'label' => $label, 'branches' => $branches];
    }
}
