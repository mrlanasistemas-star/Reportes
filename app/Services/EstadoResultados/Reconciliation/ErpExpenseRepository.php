<?php

namespace App\Services\EstadoResultados\Reconciliation;

use App\Services\EstadoResultados\Classification\ErpOutsideClassifier;
use App\Services\EstadoResultados\Support\FolioNormalizer;
use App\Services\EstadoResultados\Support\Money;
use App\Services\EstadoResultados\Support\OtherBrands;
use App\Services\Radiography\BranchRadiographyCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Lectura de SÓLO LECTURA del ERP de gastos (fact_expenses de la fuente gastos_erp),
 * con el MISMO universo e importe que usa Radiografía:
 *   - period_id ∈ dataIds del periodo,
 *   - importe = COALESCE(NULLIF(paid_amount,0), amount),
 *   - sucursal real vía BranchRadiographyCalculator::buildBranchMap() (método público,
 *     consumido sin cambiar su semántica).
 *
 * Cada fila se etiqueta con su "universo":
 *   radiografia  → sucursal operativa: YA está dentro del EBITDA de sucursales.
 *   corporativo  → CORPORATIVO: Radiografía la excluye por diseño; candidata a OPEX corporativo.
 *   sin_sucursal / no_operativa → fuera de Radiografía; requiere revisión en el ER.
 */
class ErpExpenseRepository
{
    /** @param  BranchRadiographyCalculator  $branchCalculator  mapa de sucursales de Radiografía */
    public function __construct(private readonly BranchRadiographyCalculator $branchCalculator) {}

    /**
     * Filas ERP del universo con su universo (radiografia/corporativo/sin_sucursal/no_operativa),
     * folio normalizado, importe, fechas, categoría y huella. Sólo lectura.
     *
     * @param  list<int>  $dataIds  universo de period_id
     * @return list<array<string,mixed>> [] si no hay fuente gastos_erp o universo vacío
     */
    public function forDataIds(array $dataIds): array
    {
        $sourceId = DB::table('data_sources')->where('code', 'gastos_erp')->value('id');
        if (! $sourceId || $dataIds === []) {
            return [];
        }

        $maps = $this->branchCalculator->buildBranchMap();
        $operative = $maps['operative'];
        $corporativo = array_flip($maps['corporativo']);
        $branchNames = DB::table('branches')->pluck('name', 'id')->all();

        $rows = DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->whereIn('e.period_id', $dataIds)
            ->where('ru.data_source_id', $sourceId)
            ->orderBy('e.id')
            ->get(['e.id', 'e.period_id', 'e.report_upload_id', 'e.branch_id', 'e.category', 'e.concept', 'e.amount', 'e.paid_amount', 'e.expense_date', 'e.observations', 'e.raw_payload']);

        return $this->present($rows, $operative, $corporativo, $branchNames);
    }

    /**
     * Filas ERP de CUALQUIER periodo con alguno de los folios normalizados dados (misma forma que
     * forDataIds + `period_id`). Para emparejar devoluciones con la requisición original aunque el
     * gasto sea de otro periodo. Sólo lectura; recorre en bloques de 1000.
     *
     * @param  list<string>  $folios  folios normalizados
     * @return list<array<string,mixed>>
     */
    public function byFolios(array $folios): array
    {
        $wanted = array_flip(array_values(array_unique(array_filter($folios))));
        $sourceId = DB::table('data_sources')->where('code', 'gastos_erp')->value('id');
        if (! $sourceId || $wanted === []) {
            return [];
        }
        $maps = $this->branchCalculator->buildBranchMap();
        $branchNames = DB::table('branches')->pluck('name', 'id')->all();
        $hits = collect();
        DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->where('ru.data_source_id', $sourceId)
            ->select(['e.id', 'e.period_id', 'e.report_upload_id', 'e.branch_id', 'e.category', 'e.concept', 'e.amount', 'e.paid_amount', 'e.expense_date', 'e.observations', 'e.raw_payload'])
            ->orderBy('e.id')
            ->chunk(1000, function ($chunk) use (&$hits, $wanted) {
                foreach ($chunk as $r) {
                    $payload = is_string($r->raw_payload) ? (json_decode($r->raw_payload, true) ?: []) : (array) $r->raw_payload;
                    $folio = FolioNormalizer::normalize($payload['folio'] ?? null);
                    if ($folio !== null && isset($wanted[$folio])) {
                        $hits->push($r);
                    }
                }
            });

        return $this->present($hits, $maps['operative'], array_flip($maps['corporativo']), $branchNames);
    }

    /**
     * Forma común de una fila ERP (universo, folio normalizado, importe, fechas, huella y, si el
     * importador lo guardó, el desglose Total items + Ajuste neto = Total final).
     *
     * @param  iterable<object>  $rows  filas de fact_expenses
     * @param  array<int,string>  $operative  sucursales operativas (id ⇒ nombre)
     * @param  array<int,int|string>  $corporativo  ids de Corporativo (volteados)
     * @param  array<int,string>  $branchNames  nombres de sucursal por id
     * @return list<array<string,mixed>>
     */
    private function present(iterable $rows, array $operative, array $corporativo, array $branchNames): array
    {
        $out = [];
        $occurrence = [];
        foreach ($rows as $r) {
            $payload = is_string($r->raw_payload) ? (json_decode($r->raw_payload, true) ?: []) : (array) $r->raw_payload;
            $amount = (float) $r->paid_amount != 0.0 ? $r->paid_amount : $r->amount;
            $folio = FolioNormalizer::normalize($payload['folio'] ?? null);
            $fechaPago = $payload['fecha_pago'] ?? null;
            $fechaCaptura = $payload['fecha_captura'] ?? null;
            $primary = $fechaPago ?: ($fechaCaptura ?: ($r->expense_date ? substr((string) $r->expense_date, 0, 10) : null));

            $branchId = $r->branch_id !== null ? (int) $r->branch_id : null;
            $universe = match (true) {
                $branchId === null => 'sin_sucursal',
                isset($operative[$branchId]) => 'radiografia',
                isset($corporativo[$branchId]) => 'corporativo',
                default => 'no_operativa',
            };

            $key = implode('|', [$folio ?? '', Money::cents($amount), $fechaPago ?? '', $fechaCaptura ?? '', mb_strtoupper((string) $r->concept)]);
            $occurrence[$key] = ($occurrence[$key] ?? 0) + 1;

            $out[] = [
                'id' => (int) $r->id,
                // Huella estable entre re-importaciones del ERP (los id cambian al reimportar).
                'fingerprint' => 'erp:'.sha1($key.'|#'.$occurrence[$key]),
                'folio' => $payload['folio'] ?? null,
                'folio_normalized' => $folio,
                'amount' => Money::str2($amount),
                'fecha_pago' => $fechaPago,
                'fecha_captura' => $fechaCaptura,
                'date' => $primary,
                'date_source' => $fechaPago ? 'fecha_pago' : ($fechaCaptura ? 'fecha_captura' : 'expense_date'),
                'branch_id' => $branchId,
                'branch_name' => $universe === 'radiografia' ? $operative[$branchId] : ($branchId !== null ? ($branchNames[$branchId] ?? null) : null),
                'universe' => $universe,
                // Fuera de Radiografía, el software sale con su nombre real (licencia, dominio, servidor…), no «Póliza Anual».
                'category' => ($universe !== 'radiografia' ? ErpOutsideClassifier::softwareKind($r->category, $r->concept, $r->observations) : null) ?? $r->category,
                'concept' => $r->concept,
                'observations' => $r->observations,
                // Otra marca (razón social u observación): su gasto no es de Mr. Lana.
                'marca' => OtherBrands::of(json_encode($payload, JSON_UNESCAPED_UNICODE), $r->concept, $r->observations),
                'status_raw' => $payload['estatus'] ?? null,
                'sucursal_raw' => $payload['sucursal_raw'] ?? null,
                // ── Aditivo (devoluciones de requisiciones, 01-dic-2026) ──
                'period_id' => (int) $r->period_id,
                'report_upload_id' => isset($r->report_upload_id) ? (int) $r->report_upload_id : null,
                'total_items' => array_key_exists('total_items', $payload) && $payload['total_items'] !== null ? Money::str2($payload['total_items']) : null,
                'ajuste_neto' => array_key_exists('ajuste_neto', $payload) ? Money::str2($payload['ajuste_neto'] ?? 0) : null,
            ];
        }

        return $out;
    }

    /**
     * Folios normalizados que existen en el ERP FUERA de los dataIds del periodo
     * (para avisar "folio registrado en ERP de otro periodo" en lugar de tratarlo como nuevo).
     *
     * Recorre en bloques de 1000 todas las filas ERP fuera del universo (sólo lectura).
     *
     * @param  list<int>  $dataIds  universo del periodo (se excluye)
     * @param  list<string>  $folios  folios normalizados a buscar
     * @return array<string, list<array{period_code:string, amount:string, date:?string}>>
     */
    public function foliosOutside(array $dataIds, array $folios): array
    {
        $folios = array_values(array_unique(array_filter($folios)));
        $sourceId = DB::table('data_sources')->where('code', 'gastos_erp')->value('id');
        if (! $sourceId || $folios === []) {
            return [];
        }
        $wanted = array_flip($folios);
        $out = [];
        DB::table('fact_expenses as e')
            ->join('report_uploads as ru', 'e.report_upload_id', '=', 'ru.id')
            ->join('periods as p', 'p.id', '=', 'e.period_id')
            ->where('ru.data_source_id', $sourceId)
            ->whereNotIn('e.period_id', $dataIds)
            ->select(['e.id', 'e.amount', 'e.paid_amount', 'e.raw_payload', 'p.code', 'p.id as pid', 'p.start_date as pstart'])
            ->orderBy('e.id')
            ->chunk(1000, function ($chunk) use (&$out, $wanted) {
                foreach ($chunk as $r) {
                    $payload = is_string($r->raw_payload) ? (json_decode($r->raw_payload, true) ?: []) : (array) $r->raw_payload;
                    $folio = FolioNormalizer::normalize($payload['folio'] ?? null);
                    if ($folio !== null && isset($wanted[$folio])) {
                        $out[$folio][] = [
                            'period_code' => (string) $r->code,
                            'period_id' => (int) $r->pid,
                            'period_start' => substr((string) $r->pstart, 0, 10),
                            'amount' => Money::str2((float) $r->paid_amount != 0.0 ? $r->paid_amount : $r->amount),
                            'date' => $payload['fecha_pago'] ?? ($payload['fecha_captura'] ?? null),
                        ];
                    }
                }
            });

        return $out;
    }

    /** Firma del ERP del periodo: cambia si el ERP se re-importa con otro contenido. */
    public static function signature(array $erpRows): string
    {
        $fps = array_column($erpRows, 'fingerprint');
        sort($fps);

        return sha1(implode(',', $fps));
    }
}
