<?php

namespace App\Http\Controllers;

use App\Models\Period;
use App\Services\Access\DataScopeService;
use App\Services\EstadoResultados\Import\EstadoResultadosImportException;
use App\Services\EstadoResultados\Reporting\EstadoResultadosAbilities;
use App\Services\EstadoResultados\Taxes\TaxImportService;
use App\Services\EstadoResultados\Taxes\TaxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Impuestos pagados del Estado de Resultados (01-dic-2026). Son de la empresa ⇒ alcance general.
 *
 *  GET   /estado-resultados/{period}/impuestos                    panel del periodo (módulo)
 *  POST  /estado-resultados/{period}/impuestos/vista-previa       valida y previsualiza (cargar)
 *  POST  /estado-resultados/{period}/impuestos/confirmar          importa lo previsualizado (cargar)
 *  POST  /estado-resultados/{period}/impuestos/periodo-fiscal     fija el mes fiscal (ajustes)
 *  POST  /estado-resultados/{period}/impuestos/clasificar         clasifica lo que no tiene regla (ajustes; recordar = catalogo)
 */
class EstadoResultadosTaxesController extends Controller
{
    public function __construct(private readonly DataScopeService $dataScope) {}

    /** Panel de la pestaña Impuestos. */
    public function show(Request $request, Period $period, TaxService $service): JsonResponse
    {
        $this->guard($request, $period);

        return response()->json($service->panel($period));
    }

    /** Valida el archivo y devuelve la vista previa (no importa nada). */
    public function preview(Request $request, Period $period, TaxImportService $import): JsonResponse
    {
        $this->guard($request, $period);
        $data = $request->validate(['file' => ['required', 'file']], [
            'file.required' => 'Selecciona el archivo de impuestos.',
            'file.file' => 'No se recibió el archivo completo. Vuelve a intentarlo.',
        ]);
        try {
            $file = $data['file'];

            return response()->json($import->preview($period, (string) $file->getRealPath(), $file->getClientOriginalName(), $file->getSize() ?: null));
        } catch (EstadoResultadosImportException $e) {
            return response()->json(['message' => $e->getMessage(), 'details' => $e->details(), 'errors' => $e->errors()], $e->status());
        }
    }

    /** Importa el archivo previsualizado. */
    public function confirm(Request $request, Period $period, TaxImportService $import): JsonResponse
    {
        $this->guard($request, $period);
        $data = $request->validate([
            'token' => ['required', 'string', 'max:80'],
            'mode' => ['required', 'in:sustituir,agregar'],
            'name' => ['nullable', 'string', 'max:250'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['mode.in' => 'Elige si el archivo sustituye a lo cargado o se agrega.']);
        try {
            $res = $import->confirm($period, $data['token'], $data['mode'], $data['name'] ?? null, $data['notes'] ?? null, $request->user()?->id);
        } catch (EstadoResultadosImportException $e) {
            return response()->json(['message' => $e->getMessage(), 'details' => $e->details(), 'errors' => $e->errors()], $e->status());
        }

        return response()->json([
            'message' => $res['idempotent']
                ? 'Ese archivo ya estaba cargado y vigente: no se duplicó nada.'
                : 'Impuestos cargados: '.$res['inserted'].' renglón(es)'.($res['duplicates'] ? ', '.$res['duplicates'].' ya existían (no se suman dos veces)' : '')
                    .($res['replaced'] ? '; la carga anterior quedó como sustituida' : '').'.',
            'idempotent' => $res['idempotent'],
            'inserted' => $res['inserted'],
            'duplicates' => $res['duplicates'],
            'replaced' => $res['replaced'],
            'inherited' => $res['inherited'],
            'upload' => TaxService::uploadPayload($res['upload']->load('uploader:id,name')),
        ]);
    }

    /** Fija (o borra) el periodo fiscal de varios renglones. */
    public function fiscalPeriod(Request $request, Period $period, TaxImportService $import): JsonResponse
    {
        $this->guard($request, $period);
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*' => ['integer'],
            'fiscal_period' => ['nullable', 'string', 'max:7'],
        ], ['rows.required' => 'Selecciona al menos un renglón.']);
        try {
            $n = $import->setFiscalPeriod($data['rows'], $data['fiscal_period'] ?? null, $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => $n.' renglón(es) actualizados.', 'updated' => $n]);
    }

    /** Clasifica renglones sin regla; «recordar» agrega la regla al catálogo (permiso catalogo). */
    public function classify(Request $request, Period $period, TaxImportService $import, EstadoResultadosAbilities $abilities): JsonResponse
    {
        $this->guard($request, $period);
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*' => ['integer'],
            'category' => ['required', 'string', 'max:30'],
            'remember' => ['sometimes', 'boolean'],
        ], ['rows.required' => 'Selecciona al menos un renglón.']);
        $remember = (bool) ($data['remember'] ?? false);
        abort_if($remember && ! $abilities->can($request->user(), 'catalogo'), 403, 'Para guardar la regla en el catálogo necesitas el permiso «Catálogo de conceptos».');
        try {
            $res = $import->classify($data['rows'], $data['category'], $remember, $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $res['classified'].' renglón(es) clasificados'.($res['skipped_with_rule'] ? '; '.$res['skipped_with_rule'].' ya tenían regla y no se tocaron' : '').($res['rule_id'] ? '; la regla quedó en el catálogo' : '').'.',
        ] + $res);
    }

    /** Sesión, periodo mensual y alcance general (los impuestos son de la empresa). */
    private function guard(Request $request, Period $period): void
    {
        abort_unless($period->type === 'monthly', 422, 'El Estado de Resultados se genera sobre periodos mensuales.');
        $user = $request->user();
        abort_if($user === null, 403, 'Inicia sesión para consultar el Estado de Resultados.');
        $this->dataScope->requireGeneral($user, 'Los impuestos (sólo existen en el consolidado)');
        abort_unless(TaxService::available(), 503, 'Falta aplicar la migración de impuestos (php artisan migrate).');
    }
}
