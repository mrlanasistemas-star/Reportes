<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Models\EstadoResultados\EstadoResultadosPayrollUpload;
use App\Services\EstadoResultados\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lectura del NOI de corporativo vigente del periodo (tablas propias del ER), agregado por
 * colaborador. Costo reconocido = Σ percepciones (mismo criterio que el NOI de sucursales).
 *
 * Desde el 02-dic-2026 hay DOS ranuras por periodo: «NOI fiscal» (variant = fiscal) y «NOI»
 * (variant = noi). Se SUMAN: percepciones por colaborador = fiscal + NOI, con el desglose.
 * Antes de aplicar la migración 2026_11_06_0000D1 devuelve vacío; antes de 2026_12_02_000401
 * (sin columna `variant`) toda carga cuenta como «noi» (lectura tolerante).
 */
class CorporatePayrollRepository
{
    /**
     * NOI de corporativo vigente del periodo: la última carga activa de cada ranura y los
     * colaboradores agregados (llave de nombre) con percepciones por ranura y su suma. Sólo lectura.
     *
     * `upload` se conserva por compatibilidad: la carga vigente más reciente de cualquier ranura
     * (null si no hay ninguna). `uploads` trae ambas ranuras (null la que falte).
     *
     * @param  int  $periodId  periodo
     * @return array{upload:?EstadoResultadosPayrollUpload, uploads:array{fiscal:?EstadoResultadosPayrollUpload, noi:?EstadoResultadosPayrollUpload}, employees:list<array{key:string, name:string, code:?string, percepciones:string, percepciones_fiscal:string, percepciones_noi:string, deducciones:string, lines:int}>}
     */
    public function forPeriod(int $periodId): array
    {
        $uploads = [EstadoResultadosPayrollUpload::VARIANT_FISCAL => null, EstadoResultadosPayrollUpload::VARIANT_NOI => null];
        if (! Schema::hasTable('estado_resultados_payroll_uploads')) {
            return ['upload' => null, 'uploads' => $uploads, 'employees' => []];
        }
        $hasVariant = Schema::hasColumn('estado_resultados_payroll_uploads', 'variant');
        $active = EstadoResultadosPayrollUpload::query()->with('uploader:id,name')->active()
            ->where('period_id', $periodId)->where('kind', EstadoResultadosPayrollUpload::KIND_NOI_CORPORATIVO)
            ->orderByDesc('id')->get();
        foreach ($active as $u) {
            $variant = $hasVariant ? (string) ($u->variant ?: EstadoResultadosPayrollUpload::VARIANT_NOI) : EstadoResultadosPayrollUpload::VARIANT_NOI;
            if (array_key_exists($variant, $uploads) && $uploads[$variant] === null) {
                $uploads[$variant] = $u;
            }
        }
        $present = array_filter($uploads);
        if ($present === []) {
            return ['upload' => null, 'uploads' => $uploads, 'employees' => []];
        }
        $latest = collect($present)->sortByDesc('id')->first();

        $variantOf = [];
        foreach ($present as $variant => $u) {
            $variantOf[$u->id] = $variant;
        }
        $rows = DB::table('estado_resultados_payroll_lines')->whereIn('upload_id', array_keys($variantOf))
            ->orderBy('upload_id')->orderBy('source_row')
            ->get(['upload_id', 'employee_name', 'employee_code', 'name_key', 'concept_type', 'amount']);
        $by = [];
        foreach ($rows as $r) {
            $key = (string) ($r->name_key ?: mb_strtoupper(trim((string) $r->employee_name)));
            $by[$key] ??= ['key' => $key, 'name' => (string) $r->employee_name, 'code' => $r->employee_code,
                'fiscal' => Money::zero(), 'noi' => Money::zero(), 'deducciones' => Money::zero(), 'lines' => 0];
            $by[$key]['code'] ??= $r->employee_code;
            $by[$key]['lines']++;
            if ($r->concept_type === 'percepcion') {
                $v = $variantOf[$r->upload_id];
                $by[$key][$v] = $by[$key][$v]->plus(Money::of($r->amount));
            } elseif ($r->concept_type === 'deduccion') {
                $by[$key]['deducciones'] = $by[$key]['deducciones']->plus(Money::of($r->amount));
            }
        }
        ksort($by, SORT_STRING);

        return [
            'upload' => $latest,
            'uploads' => $uploads,
            'employees' => array_values(array_map(fn ($e) => [
                'key' => $e['key'], 'name' => $e['name'], 'code' => $e['code'],
                'percepciones' => Money::str2($e['fiscal']->plus($e['noi'])),
                'percepciones_fiscal' => Money::str2($e['fiscal']),
                'percepciones_noi' => Money::str2($e['noi']),
                'deducciones' => Money::str2($e['deducciones']),
                'lines' => $e['lines'],
            ], $by)),
        ];
    }
}
