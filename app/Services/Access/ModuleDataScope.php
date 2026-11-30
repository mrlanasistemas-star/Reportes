<?php

namespace App\Services\Access;

use App\Models\Branch;
use App\Models\User;
use App\Services\Reporting\OperativeBranchService;

/**
 * DataScopeService con el alcance de UN módulo (ver ModuleBranchScope): las
 * sucursales permitidas salen de las acciones «Ver su sucursal» / «Ver todas
 * las sucursales» del rol, siempre dentro del alcance de Usuarios. Todos los
 * métodos derivados (isGeneral, resolveBranch, authorizeBranch, requireGeneral,
 * filterBranchOptions, allowsEmployee…) heredan ese recorte.
 *
 * Solo para CONSULTAR/validar datos dentro del módulo. Nunca se usa para
 * guardar o delegar alcances (eso sigue en DataScopeService de Usuarios).
 */
class ModuleDataScope extends DataScopeService
{
    public function __construct(
        OperativeBranchService $operative,
        private readonly ModuleBranchScope $modules,
        private readonly string $module,
    ) {
        parent::__construct($operative);
    }

    /** Clave del módulo cuyo alcance aplica esta instancia. */
    public function module(): string
    {
        return $this->module;
    }

    /** @return list<int>|null */
    public function allowedBranchIds(User $user): ?array
    {
        return $this->modules->allowedBranchIds($user, $this->module);
    }

    public function authorizeBranch(User $user, ?int $branchId): void
    {
        if ($branchId === null || $this->allows($user, $branchId)) {
            return;
        }

        if ($this->roleLimited($user) && $this->modules->base()->allows($user, $branchId)) {
            $name = Branch::query()->whereKey($branchId)->value('name') ?? 'la sucursal solicitada';
            abort(403, "No tienes acceso a la información de {$name} en {$this->moduleLabel()}: tu rol solo permite consultar tu sucursal ({$this->label($user)}). "
                .$this->askForAll());
        }

        parent::authorizeBranch($user, $branchId);
    }

    public function requireGeneral(User $user, string $what = 'Este reporte'): void
    {
        if ($this->isGeneral($user)) {
            return;
        }

        if ($this->roleLimited($user) && $this->modules->base()->isGeneral($user)) {
            abort(403, "{$what} incluye todas las sucursales y en {$this->moduleLabel()} tu rol solo permite consultar tu sucursal ({$this->label($user)}). "
                .$this->askForAll());
        }

        parent::requireGeneral($user, $what);
    }

    public function resolveBranch(User $user, ?int $requested): ?int
    {
        if (! $requested && ! $this->isGeneral($user) && $this->defaultBranchId($user) === null && $this->roleLimited($user)) {
            abort(403, "En {$this->moduleLabel()} tu rol solo permite consultar tu sucursal, pero tu usuario no tiene una sucursal asignada "
                .'(ni en su alcance de Usuarios ni en su colaborador vinculado). Pide a un administrador que te la asigne en Usuarios.');
        }

        return parent::resolveBranch($user, $requested);
    }

    public function authorizeEmployee(User $user, int $employeeId, ?int $periodId = null): void
    {
        if ($this->allowsEmployee($user, $employeeId, $periodId)) {
            return;
        }

        if ($this->roleLimited($user) && $this->modules->base()->allowsEmployee($user, $employeeId, $periodId)) {
            abort(403, "Ese colaborador no pertenece a tu sucursal ({$this->label($user)}) y en {$this->moduleLabel()} tu rol solo permite consultar tu sucursal. "
                .$this->askForAll());
        }

        parent::authorizeEmployee($user, $employeeId, $periodId);
    }

    private function roleLimited(User $user): bool
    {
        return $this->modules->limitedByRole($user, $this->module);
    }

    private function moduleLabel(): string
    {
        return $this->modules->moduleLabel($this->module);
    }

    private function askForAll(): string
    {
        return "Si lo necesitas, pide a un administrador el permiso «Ver todas las sucursales» de {$this->moduleLabel()} en Roles y permisos.";
    }
}
