<?php

namespace App\Services\HardData;

use App\Models\User;
use App\Services\Access\ActionPermissionService;
use App\Services\Access\DataScopeService;
use App\Services\Access\ModuleBranchScope;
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
 * La regla vive en ModuleBranchScope (genérica, la usan también Dashboard,
 * Reportes, OKR, Colaboradores y Efectividad); esta clase solo la fija al módulo
 * `rentabilidad` y agrega el permiso de exportar.
 *
 * El filtro por fila se sigue aplicando contra la sucursal HISTÓRICA de cada
 * periodo (HardDataService::visibilityFilter), así que un gerente de sucursal
 * ve a todos los que estuvieron en su sucursal en cualquier periodo.
 */
class ProfitabilityScope
{
    public const MODULE = 'rentabilidad';

    private readonly ModuleBranchScope $modules;

    public function __construct(
        private readonly ActionPermissionService $actions,
        DataScopeService $scope,
        OkrEmployeeBranchResolver $resolver,
    ) {
        $this->modules = new ModuleBranchScope($actions, $scope, $resolver);
    }

    /** ¿Puede consultar el módulo? (cualquiera de las dos acciones de consulta). */
    public function canView(User $user): bool
    {
        return $this->modules->canView($user, self::MODULE);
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
        return $this->modules->mode($user, self::MODULE);
    }

    /**
     * Sucursales que puede consultar en este módulo.
     *
     * @return list<int>|null null = todas las sucursales.
     */
    public function allowedBranchIds(User $user): ?array
    {
        return $this->modules->allowedBranchIds($user, self::MODULE);
    }

    /**
     * Resumen legible del alcance para la pantalla y los exportes.
     *
     * @return array{mode:'all'|'branch'|'none', general:bool, label:string, branches:list<string>}
     */
    public function describe(User $user): array
    {
        return $this->modules->describe($user, self::MODULE);
    }
}
