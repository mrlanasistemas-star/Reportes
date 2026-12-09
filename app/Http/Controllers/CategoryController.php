<?php

namespace App\Http\Controllers;

use App\Models\CategoryScheme;
use App\Models\Period;
use App\Services\Access\ActionPermissionService;
use App\Services\Categories\CategorySchemeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Módulo «Categorías» (/categorias): reglas con las que se asigna la categoría
 * de las sucursales (mínimos de EBITDA) y de los colaboradores (esquemas por
 * puesto con sus niveles y condiciones).
 *
 * module:categorias para entrar; `permission:categorias,editar` (en la ruta)
 * para cualquier cambio.
 */
class CategoryController extends Controller
{
    public function __construct(private readonly CategorySchemeService $schemes) {}

    public function index(Request $request, ActionPermissionService $permissions): Response
    {
        return Inertia::render('Categorias/Index', $this->schemes->payload() + [
            'canEdit' => $permissions->canAction($request->user(), 'categorias', 'editar'),
        ]);
    }

    public function updateBranch(Request $request): RedirectResponse
    {
        $this->schemes->updateBranch((array) $request->input('thresholds', []), $request->user());

        return back()->with('success', 'Categorías de sucursal guardadas. Las radiografías ya generadas toman los nuevos mínimos al volver a generarse.');
    }

    public function restoreBranch(Request $request): RedirectResponse
    {
        $this->schemes->restoreBranchDefaults($request->user());

        return back()->with('success', 'Categorías de sucursal restablecidas a sus valores predeterminados.');
    }

    public function storeEmployee(Request $request): RedirectResponse
    {
        $scheme = $this->schemes->saveEmployee($request->all(), null, $request->user());

        return back()->with('success', "Esquema «{$scheme->name}» creado.");
    }

    public function updateEmployee(Request $request, CategoryScheme $scheme): RedirectResponse
    {
        abort_unless($scheme->target === CategoryScheme::TARGET_EMPLOYEE, 404);
        $this->schemes->saveEmployee($request->all(), $scheme, $request->user());

        return back()->with('success', "Esquema «{$scheme->name}» guardado.");
    }

    public function destroyEmployee(CategoryScheme $scheme): RedirectResponse
    {
        abort_unless($scheme->target === CategoryScheme::TARGET_EMPLOYEE, 404);
        $name = $scheme->name;
        $this->schemes->deleteEmployee($scheme);

        return back()->with('success', "Esquema «{$name}» eliminado. Sus puestos vuelven al esquema General.");
    }

    /** Cómo quedaría el personal de un periodo con el esquema en edición (no guarda). */
    public function preview(Request $request): JsonResponse
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $scheme = $request->filled('scheme_id')
            ? CategoryScheme::query()->where('target', CategoryScheme::TARGET_EMPLOYEE)->findOrFail($request->integer('scheme_id'))
            : null;
        $period = Period::query()->findOrFail($request->integer('period_id'));

        return response()->json($this->schemes->preview($request->all(), $scheme, $period), 200, ['Cache-Control' => 'private, no-store']);
    }
}
