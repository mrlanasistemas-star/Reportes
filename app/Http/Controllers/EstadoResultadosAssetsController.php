<?php

namespace App\Http\Controllers;

use App\Models\EstadoResultados\EstadoResultadosAsset;
use App\Models\Period;
use App\Services\Access\DataScopeService;
use App\Services\EstadoResultados\Assets\AssetService;
use App\Services\EstadoResultados\Assets\DepreciationSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Activos del Estado de Resultados (02-dic-2026): depreciación y amortización automáticas.
 * Son de la empresa ⇒ alcance general (sólo existen en el consolidado).
 *
 *  GET    /estado-resultados/{period}/activos                   panel del periodo (módulo)
 *  GET    /estado-resultados/activos/{asset}/calendario         calendario mes a mes + bitácora (módulo)
 *  POST   /estado-resultados/{period}/activos                   registrar: uno (individual/agrupado) o uno por movimiento (ajustes)
 *  POST   /estado-resultados/{period}/activos/{asset}/ligar     ligar movimientos CAPEX a un activo existente (ajustes)
 *  PUT    /estado-resultados/activos/{asset}                    editar (ajustes)
 *  POST   /estado-resultados/activos/{asset}/baja               dar de baja (ajustes)
 *  POST   /estado-resultados/activos/{asset}/reactivar          revertir la baja (ajustes)
 *  DELETE /estado-resultados/activos/{asset}                    eliminar (registrado por error; ajustes)
 */
class EstadoResultadosAssetsController extends Controller
{
    public function __construct(
        private readonly DataScopeService $dataScope,
        private readonly AssetService $assets,
    ) {}

    /** Panel de la pestaña «Activos (D&A)». */
    public function show(Request $request, Period $period): JsonResponse
    {
        $this->guardPeriod($request, $period);

        return response()->json($this->assets->panel($period));
    }

    /** Calendario completo de un activo. */
    public function schedule(Request $request, int $asset): JsonResponse
    {
        $this->guard($request);

        return response()->json($this->assets->schedule($this->find($asset)));
    }

    /** Registra activos: `mode` uno (un activo con 0..n movimientos) o cada (uno por movimiento). */
    public function store(Request $request, Period $period): JsonResponse
    {
        $this->guardPeriod($request, $period);
        $data = $request->validate($this->rules() + [
            'mode' => ['required', 'in:uno,cada'],
            'fingerprints' => ['sometimes', 'array', 'max:200'],
            'fingerprints.*' => ['string', 'max:64'],
        ], $this->messages());
        $fps = $data['fingerprints'] ?? [];

        return $this->attempt(function () use ($request, $period, $data, $fps) {
            if ($data['mode'] === 'cada') {
                $created = $this->assets->createEach($period, $data, $fps, $request->user()?->id);

                return ['message' => count($created).' activo(s) registrados: uno por movimiento.', 'ids' => array_map(fn ($a) => $a->id, $created)];
            }
            $asset = $this->assets->create($fps === [] ? null : $period, $data, $fps, $request->user()?->id);

            return ['message' => $this->registeredMessage($asset), 'ids' => [$asset->id]];
        });
    }

    /** Liga movimientos CAPEX del periodo a un activo existente. */
    public function link(Request $request, Period $period, int $asset): JsonResponse
    {
        $this->guardPeriod($request, $period);
        $model = $this->find($asset);
        $data = $request->validate([
            'fingerprints' => ['required', 'array', 'min:1', 'max:200'],
            'fingerprints.*' => ['string', 'max:64'],
            'add_to_cost' => ['sometimes', 'boolean'],
        ], ['fingerprints.required' => 'Selecciona al menos un movimiento.']);

        return $this->attempt(function () use ($request, $period, $model, $data) {
            $a = $this->assets->link($period, $model, $data['fingerprints'], (bool) ($data['add_to_cost'] ?? false), $request->user()?->id);

            return ['message' => 'Movimientos ligados a «'.$a->name.'».', 'ids' => [$a->id]];
        });
    }

    /** Edita un activo. */
    public function update(Request $request, int $asset): JsonResponse
    {
        $this->guard($request);
        $model = $this->find($asset);
        $data = $request->validate($this->rules() + ['change_notes' => ['nullable', 'string', 'max:2000']], $this->messages());

        return $this->attempt(function () use ($request, $model, $data) {
            $a = $this->assets->update($model, $data, $data['change_notes'] ?? null, $request->user()?->id);

            return ['message' => 'Activo actualizado. '.$this->quotaText($a), 'ids' => [$a->id]];
        });
    }

    /** Da de baja un activo (se reconoce hasta el mes de la baja). */
    public function dispose(Request $request, int $asset): JsonResponse
    {
        $this->guard($request);
        $model = $this->find($asset);
        $data = $request->validate([
            'month' => ['required', 'string', 'max:7'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['month.required' => 'Elige el mes de la baja.']);

        return $this->attempt(function () use ($request, $model, $data) {
            $a = $this->assets->dispose($model, $data['month'], $data['notes'] ?? null, $request->user()?->id);

            return ['message' => '«'.$a->name.'» quedó dado de baja: se reconoce hasta '.DepreciationSchedule::label($data['month']).'.', 'ids' => [$a->id]];
        });
    }

    /** Revierte la baja. */
    public function reactivate(Request $request, int $asset): JsonResponse
    {
        $this->guard($request);
        $a = $this->assets->reactivate($this->find($asset), $request->user()?->id);

        return response()->json(['message' => '«'.$a->name.'» vuelve a reconocerse hasta completar su vida útil.', 'ids' => [$a->id]]);
    }

    /** Elimina un activo registrado por error (sus movimientos vuelven a «por registrar»). */
    public function destroy(Request $request, int $asset): JsonResponse
    {
        $this->guard($request);
        $model = $this->find($asset);
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);
        $this->assets->delete($model, $data['notes'] ?? null, $request->user()?->id);

        return response()->json(['message' => '«'.$model->name.'» se eliminó; sus movimientos vuelven a «Por registrar».']);
    }

    // ── Internos ────────────────────────────────────────────────────────

    /** Reglas comunes de los datos de un activo (el detalle lo valida AssetService). */
    private function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:160'],
            'kind' => ['required', 'string', 'max:20'],
            'category' => ['required', 'string', 'max:30'],
            'cost' => ['nullable', 'numeric'],
            'residual_value' => ['nullable', 'numeric', 'min:0'],
            'start_month' => ['required', 'string', 'max:7'],
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:600'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** Mensajes de validación en español. */
    private function messages(): array
    {
        return [
            'kind.required' => 'Elige si es depreciación o amortización.',
            'category.required' => 'Elige la categoría del activo.',
            'start_month.required' => 'Elige el mes de inicio.',
            'useful_life_months.required' => 'Captura la vida útil.',
            'useful_life_months.min' => 'La vida útil debe ser de al menos 1 mes.',
            'useful_life_months.max' => 'La vida útil no puede pasar de 50 años.',
            'cost.numeric' => 'El costo debe ser un importe.',
            'residual_value.min' => 'El valor residual no puede ser negativo.',
        ];
    }

    /**
     * Ejecuta una escritura y responde 422 con el mensaje si los datos no son válidos.
     *
     * @param  callable(): array<string,mixed>  $fn
     */
    private function attempt(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** «Activo registrado. $60,000.00 ÷ 24 meses = $2,500.00 por mes, de abr 2026 a mar 2028.» */
    private function registeredMessage(EstadoResultadosAsset $a): string
    {
        return '«'.$a->name.'» registrado. '.$this->quotaText($a);
    }

    /** Texto de la cuota mensual resultante. */
    private function quotaText(EstadoResultadosAsset $a): string
    {
        $s = DepreciationSchedule::forAsset($a);

        return '$'.number_format((float) $s['base'], 2).' ÷ '.$a->useful_life_months.' meses = $'.number_format((float) $s['quota'], 2)
            .' por mes, de '.DepreciationSchedule::label($s['start_month']).' a '.DepreciationSchedule::label($s['end_month']).'.';
    }

    /** Activo vigente (no eliminado) o 404. */
    private function find(int $id): EstadoResultadosAsset
    {
        return EstadoResultadosAsset::query()->findOrFail($id);
    }

    /** Sesión, alcance general y migración aplicada. */
    private function guard(Request $request): void
    {
        $user = $request->user();
        abort_if($user === null, 403, 'Inicia sesión para consultar el Estado de Resultados.');
        $this->dataScope->requireGeneral($user, 'Los activos (sólo existen en el consolidado)');
        abort_unless(AssetService::available(), 503, 'Falta aplicar la migración de activos (php artisan migrate).');
    }

    /** guard() + el periodo debe ser mensual. */
    private function guardPeriod(Request $request, Period $period): void
    {
        abort_unless($period->type === 'monthly', 422, 'El Estado de Resultados se genera sobre periodos mensuales.');
        $this->guard($request);
    }
}
