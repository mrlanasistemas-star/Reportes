<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Política de reconocimiento del costo financiero POR CRÉDITO (01-dic-2026). ADITIVA: no toca
 * importes, tablas de amortización, movimientos ni versiones aprobadas.
 *
 *  - interest_policy / commission_policy: programado | pagado | excluir
 *    (ver App\Services\EstadoResultados\FinancialExpenses\CreditRecognitionPolicy).
 *  - policy_status: pendiente_aprobar (default) | aprobada; policy_approved_by/at y policy_notes
 *    dejan rastro de quién la aprobó.
 *
 * Datos: LEROM ⇒ comisión «programado» (la comisión proporcional ES costo financiero del préstamo;
 * se reconoce por las fechas de la tabla dentro del periodo) e interés «programado» (la tabla no
 * trae interés); BBVA ⇒ interés «programado» y comisión «excluir» (no trae comisión). Todo queda
 * «pendiente_aprobar»: el EBT lo muestra como PRELIMINAR hasta que Finanzas lo apruebe. Sólo
 * llena valores nulos (nunca pisa una política editada a mano).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estado_resultados_credits')) {
            return;
        }
        Schema::table('estado_resultados_credits', function (Blueprint $table) {
            if (! Schema::hasColumn('estado_resultados_credits', 'commission_policy')) {
                $table->string('interest_policy', 20)->nullable()->after('commission_concept');
                $table->string('commission_policy', 20)->nullable()->after('interest_policy');
                $table->string('policy_status', 20)->default('pendiente_aprobar')->after('commission_policy');
                $table->text('policy_notes')->nullable()->after('policy_status');
                $table->foreignId('policy_approved_by')->nullable()->after('policy_notes')->constrained('users')->nullOnDelete();
                $table->timestamp('policy_approved_at')->nullable()->after('policy_approved_by');
            }
        });

        $now = now();
        $note = 'Propuesta 01-dic-2026: reconocer por fechas de la tabla (devengo) dentro del periodo; pendiente de aprobar por Finanzas.';
        DB::table('estado_resultados_credits')->where('key', 'lerom')->whereNull('commission_policy')
            ->update(['commission_policy' => 'programado', 'interest_policy' => 'programado', 'policy_notes' => $note, 'updated_at' => $now]);
        DB::table('estado_resultados_credits')->where('key', 'bbva')->whereNull('interest_policy')
            ->update(['interest_policy' => 'programado', 'commission_policy' => 'excluir', 'policy_notes' => $note, 'updated_at' => $now]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('estado_resultados_credits', 'commission_policy')) {
            return;
        }
        Schema::table('estado_resultados_credits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('policy_approved_by');
            $table->dropColumn(['interest_policy', 'commission_policy', 'policy_status', 'policy_notes', 'policy_approved_at']);
        });
    }
};
