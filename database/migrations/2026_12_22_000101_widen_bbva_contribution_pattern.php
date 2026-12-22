<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «DEPOSITO PRESTAMO BBVA» también es aportación de sucursal para el crédito BBVA (antes sólo se
 * reconocía «CREDITO BBVA»). Sólo cambia el patrón si nadie lo editó.
 */
return new class extends Migration
{
    private const OLD = '\bBBVA\b.*CREDITO|CREDITO\s+BBVA';

    private const NEW = '\bBBVA\b.*CREDITO|(CREDITO|PRESTAMO)\s+BBVA';

    public function up(): void
    {
        $this->swap(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->swap(self::NEW, self::OLD);
    }

    private function swap(string $from, string $to): void
    {
        if (Schema::hasColumn('estado_resultados_credits', 'contribution_pattern')) {
            DB::table('estado_resultados_credits')->where('contribution_pattern', $from)->update(['contribution_pattern' => $to, 'updated_at' => now()]);
        }
    }
};
