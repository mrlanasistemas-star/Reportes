<?php

namespace App\Services\Catalog;

use App\Services\BranchResolverService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Sucursales cuyos datos NO se guardan (módulo Sucursales, 14-dic-2026; caso:
 * Aguascalientes). Se marcan con branches.excludes_data.
 *
 * - preview(): cuántos registros hay guardados de ellas, por tipo.
 * - purge(): los borra (cartera, cobranza, colocación, gastos, nómina por
 *   sucursal, IMSS, rotación, resúmenes, asignaciones y directorio de Lendus).
 * - ReportAnalysisService llama purgeSafely() al terminar cada importación,
 *   así lo que llegue de ellas en un archivo no se queda guardado.
 *
 * Se borra por branch_id: la sucursal y todas sus rutas (lo que el resolver
 * lleva a la misma sucursal real). El registro de la sucursal se conserva
 * para seguir reconociéndola en las próximas cargas.
 */
class ExcludedBranchDataService
{
    /** Tabla => etiqueta legible. Todas filtran por branch_id. */
    public const TABLES = [
        'fact_portfolios' => 'Cartera',
        'fact_portfolio_snapshot_rows' => 'Foto de cartera',
        'fact_recoveries' => 'Cobranza',
        'fact_placements' => 'Colocación',
        'fact_expenses' => 'Gastos',
        'expense_review_decisions' => 'Revisión de gastos',
        'fact_imss' => 'IMSS',
        'fact_rotacion' => 'Rotación',
        'fact_period_employee_summary' => 'Resumen por colaborador',
        'period_employee_rosters' => 'Plantilla del periodo',
        'period_branch_summaries' => 'Resumen de sucursal',
        'employee_branch_assignments' => 'Asignaciones de colaboradores',
    ];

    private const DIRECTORY = 'lendus_employee_directory';

    public function __construct(private BranchResolverService $resolver) {}

    /** @return list<string> Claves (BranchLifecycleService::key) de las sucursales excluidas. */
    public function excludedKeys(): array
    {
        if (! Schema::hasColumn('branches', 'excludes_data')) {
            return [];
        }

        return DB::table('branches')->where('excludes_data', true)->pluck('name')
            ->map(fn ($n) => BranchLifecycleService::key((string) $n))->unique()->values()->all();
    }

    /**
     * Ids de branches que son (o resuelven a) una sucursal excluida.
     *
     * @param  list<string>|null  $keys  Solo estas sucursales (por defecto todas las excluidas).
     * @return list<int>
     */
    public function branchIds(?array $keys = null): array
    {
        $keys ??= $this->excludedKeys();
        if ($keys === []) {
            return [];
        }

        $ids = [];
        foreach (DB::table('branches')->get(['id', 'name']) as $b) {
            $real = $this->resolver->resolveRealBranchFromRoute((string) $b->name) ?? (string) $b->name;
            if (in_array(BranchLifecycleService::key($real), $keys, true)
                || in_array(BranchLifecycleService::key((string) $b->name), $keys, true)) {
                $ids[] = (int) $b->id;
            }
        }

        return $ids;
    }

    /**
     * Registros guardados por tipo.
     *
     * @param  list<string>|null  $keys
     * @return array{total:int, items: list<array{label:string, count:int}>}
     */
    public function preview(?array $keys = null): array
    {
        $ids = $this->branchIds($keys);
        $items = [];
        $total = 0;
        foreach ($this->targets() as $table => $label) {
            $n = $ids === [] ? 0 : $this->query($table, $ids)->count();
            if ($n > 0) {
                $items[] = ['label' => $label, 'count' => $n];
                $total += $n;
            }
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Borra lo guardado de las sucursales excluidas.
     *
     * @param  list<string>|null  $keys
     * @return array{total:int, items: list<array{label:string, count:int}>}
     */
    public function purge(?array $keys = null): array
    {
        $ids = $this->branchIds($keys);
        $items = [];
        $total = 0;
        if ($ids !== []) {
            foreach ($this->targets() as $table => $label) {
                $n = 0;
                do {
                    $chunk = $this->query($table, $ids)->limit(5000)->pluck('id')->all();
                    if ($chunk !== []) {
                        $n += DB::table($table)->whereIn('id', $chunk)->delete();
                    }
                } while (count($chunk) === 5000);
                if ($n > 0) {
                    $items[] = ['label' => $label, 'count' => $n];
                    $total += $n;
                }
            }
        }

        if ($total > 0) {
            BranchLifecycleService::changed();
            Log::info('[ExcludedBranchData] registros borrados de sucursales excluidas', ['total' => $total, 'items' => $items]);
        }

        return ['total' => $total, 'items' => $items];
    }

    /** Igual que purge() pero nunca rompe la importación que la llama. */
    public function purgeSafely(): void
    {
        try {
            $this->purge();
        } catch (\Throwable $e) {
            Log::warning('[ExcludedBranchData] no se pudo limpiar tras la importación: '.$e->getMessage());
        }
    }

    /** @return array<string,string> Tablas existentes a revisar. */
    private function targets(): array
    {
        $out = [];
        foreach (self::TABLES as $table => $label) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'branch_id')) {
                $out[$table] = $label;
            }
        }
        if (Schema::hasTable(self::DIRECTORY)) {
            $out[self::DIRECTORY] = 'Directorio de Lendus';
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function query(string $table, array $ids)
    {
        return $table === self::DIRECTORY
            ? DB::table($table)->whereIn('inferred_branch_id', $ids)
            : DB::table($table)->whereIn('branch_id', $ids);
    }
}
