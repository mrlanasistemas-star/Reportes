<?php

namespace App\Services\Access;

use App\Models\Branch;
use App\Models\User;
use App\Services\Catalog\BranchRouteCatalog;
use App\Services\Okr\OkrEmployeeBranchResolver;
use App\Services\Reporting\OperativeBranchService;

/**
 * Alcance por sucursal POR MÓDULO (30-nov-2026) — generaliza la regla que nació
 * en «Rentabilidad individual» (ProfitabilityScope) a Dashboard, Reportes, OKR,
 * Colaboradores y Efectividad. Cada módulo tiene dos acciones de consulta en
 * Roles y permisos:
 *
 * - `{modulo}.ver_todas` («Ver todas las sucursales»): las sucursales de su
 *   alcance en Usuarios (DataScopeService; alcance general = todas). Es lo que
 *   cada módulo hacía antes de este cambio.
 * - Solo `{modulo}.ver_sucursal` («Ver su sucursal»): si su alcance en Usuarios
 *   está restringido, esas sucursales; si es general, la sucursal VIGENTE de su
 *   colaborador vinculado (`users.employee_id`). Sin colaborador ni sucursal = ninguna.
 * - Sin ninguna de las dos: sin acceso al módulo (ModuleAccessService lo quita
 *   del menú y EnsureModuleAccess responde 403).
 * - Administrador: todas, siempre.
 *
 * El resultado SIEMPRE es un subconjunto del alcance de Usuarios: este permiso
 * solo puede reducir lo que el usuario ve, nunca ampliarlo.
 *
 * Para aplicarlo sin reescribir cada controlador, forModule() devuelve un
 * DataScopeService (ModuleDataScope) cuyas sucursales permitidas son las del
 * módulo: resolveBranch(), authorizeBranch(), requireGeneral(),
 * filterBranchOptions(), authorizeEmployee()... funcionan igual, pero con el
 * alcance del módulo.
 */
class ModuleBranchScope
{
    /** Módulos con las acciones «Ver su sucursal» / «Ver todas las sucursales». */
    public const MODULES = ['dashboard', 'reportes', 'rentabilidad', 'pareto', 'efectividad', 'okr', 'colaboradores'];

    /**
     * Módulos en los que no tener ninguna de las dos acciones quita el acceso al
     * módulo completo (Rentabilidad conserva su propio 403 en HardDataController).
     */
    public const ENFORCED_MODULES = ['dashboard', 'reportes', 'pareto', 'efectividad', 'okr', 'colaboradores'];

    /** @var array<string, list<int>|null> memo "modulo:usuario" (solo esta instancia). */
    private array $memo = [];

    public function __construct(
        private readonly ActionPermissionService $actions,
        private readonly DataScopeService $scope,
        private readonly OkrEmployeeBranchResolver $resolver,
    ) {}

    /**
     * Atajo para controladores: DataScopeService con el alcance del módulo.
     *
     * @param  string  $module  Clave del módulo (dashboard, reportes, okr…).
     */
    public static function dataScope(string $module): DataScopeService
    {
        return app(self::class)->forModule($module);
    }

    /**
     * DataScopeService cuyas sucursales permitidas son las del módulo. Para un
     * módulo sin alcance propio devuelve el alcance de Usuarios tal cual.
     *
     * @param  string  $module  Clave del módulo.
     */
    public function forModule(string $module): DataScopeService
    {
        if (! $this->handles($module)) {
            return $this->scope;
        }

        return new ModuleDataScope(app(OperativeBranchService::class), $this, $module);
    }

    /** ¿El módulo tiene acciones de alcance por sucursal? */
    public function handles(string $module): bool
    {
        return in_array($module, self::MODULES, true);
    }

    /** Alcance de Usuarios (sin recorte por módulo). */
    public function base(): DataScopeService
    {
        return $this->scope;
    }

    /** ¿Puede consultar el módulo? (cualquiera de las dos acciones de consulta). */
    public function canView(User $user, string $module): bool
    {
        return $this->mode($user, $module) !== 'none';
    }

    /**
     * Modo de consulta: `all` = todas las sucursales de su alcance, `branch` =
     * solo su sucursal, `none` = sin permiso de consulta.
     *
     * @return 'all'|'branch'|'none'
     */
    public function mode(User $user, string $module): string
    {
        if ($user->isAdmin() || ! $this->handles($module) || $this->actions->canAction($user, $module, 'ver_todas')) {
            return 'all';
        }

        return $this->actions->canAction($user, $module, 'ver_sucursal') ? 'branch' : 'none';
    }

    /**
     * Sucursales que puede consultar en el módulo.
     *
     * @return list<int>|null null = todas las sucursales.
     */
    public function allowedBranchIds(User $user, string $module): ?array
    {
        $key = $module.':'.$user->id;
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        return $this->memo[$key] = $this->compute($user, $module);
    }

    /** @return list<int>|null */
    private function compute(User $user, string $module): ?array
    {
        if ($user->isAdmin()) {
            return null;
        }

        return match ($this->mode($user, $module)) {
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
     * ¿La restricción viene del ROL (solo «Ver su sucursal») y no del alcance de
     * Usuarios? Sirve para dar el mensaje correcto en los 403.
     */
    public function limitedByRole(User $user, string $module): bool
    {
        return $this->mode($user, $module) === 'branch';
    }

    /** Nombre visible del módulo para mensajes. */
    public function moduleLabel(string $module): string
    {
        return ModuleAccessService::MODULES[$module]['label'] ?? $module;
    }

    /**
     * Resumen legible del alcance para la pantalla y los exportes.
     *
     * @return array{mode:'all'|'branch'|'none', general:bool, label:string, branches:list<string>}
     */
    public function describe(User $user, string $module): array
    {
        $mode = $this->mode($user, $module);
        $allowed = $this->allowedBranchIds($user, $module);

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
