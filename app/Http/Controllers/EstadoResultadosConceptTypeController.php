<?php

namespace App\Http\Controllers;

use App\Models\EstadoResultados\EstadoResultadosConceptType;
use App\Services\Access\DataScopeService;
use App\Services\EstadoResultados\Classification\ConceptTypeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Tipos de gasto e ingreso del Estado de Resultados (global, 02-dic-2026).
 *
 * Lectura: cualquiera con el módulo (los diálogos de clasificación los ofrecen). Escritura:
 * permiso `estado_resultados,catalogo` (ruta) + alcance general (los tipos valen para todas las
 * sucursales y periodos). Cambiar el tratamiento de un tipo cambia la firma del catálogo: los
 * periodos abiertos se reprocesan solos; los aprobados nunca se tocan.
 */
class EstadoResultadosConceptTypeController extends Controller
{
    /**
     * @param  ConceptTypeService  $types  Lógica de los tipos (CRUD, bitácora, propagación).
     * @param  DataScopeService  $dataScope  Exige alcance general para escribir.
     */
    public function __construct(
        private readonly ConceptTypeService $types,
        private readonly DataScopeService $dataScope,
    ) {}

    /**
     * Lista todos los tipos (activos e inactivos) y las opciones del formulario.
     */
    public function index(): JsonResponse
    {
        return response()->json(['types' => $this->types->list(), 'options' => ConceptTypeService::options()]);
    }

    /**
     * Crea un tipo (requiere alcance general).
     *
     * @return JsonResponse 201 con mensaje y el tipo; 422 si se rechaza.
     */
    public function store(Request $request): JsonResponse
    {
        $this->dataScope->requireGeneral($request->user(), 'Los tipos de gasto e ingreso');
        $data = $this->validateType($request);

        return $this->write(function () use ($data, $request) {
            $type = $this->types->create($data, $request->user()?->id);

            return ['message' => 'Tipo «'.$type->name.'» creado. Ya puedes elegirlo al clasificar o en una regla del catálogo.',
                'type' => $this->types->present($type->fresh(['creator', 'editor']))];
        }, 201);
    }

    /**
     * Edita un tipo (requiere alcance general). Si cambia su tratamiento, lo propaga a sus reglas
     * y a las clasificaciones manuales de periodos abiertos.
     *
     * @param  EstadoResultadosConceptType  $type  Tipo a editar (route model binding).
     */
    public function update(Request $request, EstadoResultadosConceptType $type): JsonResponse
    {
        $this->dataScope->requireGeneral($request->user(), 'Los tipos de gasto e ingreso');
        $data = $this->validateType($request);

        return $this->write(function () use ($type, $data, $request) {
            $res = $this->types->update($type, $data, $request->user()?->id);
            $message = 'Tipo «'.$res['type']->name.'» actualizado.';
            if ($res['rules'] > 0 || $res['classifications'] > 0) {
                $message .= ' Nuevo destino aplicado a '.$res['rules'].' regla(s) y '.$res['classifications'].' clasificación(es) manual(es) de periodos abiertos; esos periodos se actualizan al abrirlos.';
            }
            if ($res['locked_periods'] > 0) {
                $message .= ' '.$res['locked_periods'].' periodo(s) aprobado(s) no cambian.';
            }

            return ['message' => $message, 'rules' => $res['rules'], 'classifications' => $res['classifications'],
                'type' => $this->types->present($res['type']->fresh(['creator', 'editor']))];
        });
    }

    /**
     * Activa o desactiva un tipo. Desactivado deja de ofrecerse; lo ya clasificado con él sigue igual.
     *
     * @param  Request  $request  `active` booleano obligatorio.
     * @param  EstadoResultadosConceptType  $type  Tipo a cambiar.
     */
    public function toggle(Request $request, EstadoResultadosConceptType $type): JsonResponse
    {
        $this->dataScope->requireGeneral($request->user(), 'Los tipos de gasto e ingreso');
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];
        $type = $this->types->setActive($type, $active, $request->user()?->id);

        return response()->json([
            'message' => $type->active ? 'Tipo «'.$type->name.'» activado.' : 'Tipo «'.$type->name.'» desactivado: ya no se ofrece al clasificar (lo ya clasificado con él no cambia).',
            'type' => $this->types->present($type->fresh(['creator', 'editor'])),
        ]);
    }

    /**
     * Borra (lógico) un tipo que nadie usa; si está en uso responde 422 y sugiere desactivarlo.
     *
     * @param  EstadoResultadosConceptType  $type  Tipo a borrar.
     */
    public function destroy(Request $request, EstadoResultadosConceptType $type): JsonResponse
    {
        $this->dataScope->requireGeneral($request->user(), 'Los tipos de gasto e ingreso');
        $name = $type->name;

        return $this->write(function () use ($type, $name, $request) {
            $this->types->delete($type, $request->user()?->id);

            return ['message' => 'Tipo «'.$name.'» borrado. Queda en la bitácora.'];
        });
    }

    /**
     * Historial de cambios de un tipo (lectura).
     *
     * @param  EstadoResultadosConceptType  $type  Tipo consultado.
     */
    public function logs(EstadoResultadosConceptType $type): JsonResponse
    {
        return response()->json(['logs' => $this->types->logs($type)]);
    }

    /**
     * Valida los datos de un tipo con mensajes en español.
     *
     * @throws ValidationException 422 si algún campo no es válido.
     */
    private function validateType(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'kind' => ['required', 'string', 'in:'.implode(',', array_keys(ConceptTypeService::KINDS))],
            'treatment' => ['required', 'string', 'in:'.implode(',', ConceptTypeService::treatments())],
            'description' => ['nullable', 'string', 'max:1000'],
            'color' => ['nullable', 'string', 'in:'.implode(',', ConceptTypeService::COLORS)],
            'icon' => ['nullable', 'string', 'max:40'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Escribe el nombre del tipo.',
            'name.min' => 'El nombre del tipo debe tener al menos 3 caracteres.',
            'kind.required' => 'Elige si es gasto, ingreso u otro.',
            'kind.in' => 'Elige si es gasto, ingreso u otro.',
            'treatment.required' => 'Elige a qué sección del Estado de Resultados va.',
            'treatment.in' => 'Ese destino no se puede asignar a un tipo.',
        ]);
    }

    /**
     * Ejecuta una escritura y convierte \InvalidArgumentException del servicio en 422.
     *
     * @param  callable  $fn  Escritura que devuelve el cuerpo JSON de éxito.
     * @param  int  $status  Código HTTP de éxito.
     */
    private function write(callable $fn, int $status = 200): JsonResponse
    {
        try {
            return response()->json($fn(), $status);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
