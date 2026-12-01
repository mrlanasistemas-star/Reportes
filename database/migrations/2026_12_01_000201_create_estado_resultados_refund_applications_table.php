<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de aplicación de devoluciones de requisiciones (01-dic-2026).
 *
 * Una fila por movimiento bancario de devolución («DEVOLUCION REQ …»), con clave ÚNICA por
 * huella del movimiento: la misma devolución nunca se aplica dos veces, aunque se reprocese el
 * periodo o el movimiento cambie de periodo. Conserva la evidencia de cada aplicación:
 * requisición ERP, escenario (ERP ya neteado / bruto / total / varias), importe aplicado,
 * periodo del gasto y periodo de la devolución. Aditiva: no toca tablas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('estado_resultados_refund_applications')) {
            return;
        }

        Schema::create('estado_resultados_refund_applications', function (Blueprint $table) {
            $table->id();
            $table->string('movement_fingerprint', 64)->unique('er_refund_app_movement_unique');
            $table->foreignId('period_id')->constrained('periods')->cascadeOnDelete();
            $table->unsignedBigInteger('run_id')->nullable();
            $table->date('movement_date')->nullable();
            $table->string('folio_raw', 80)->nullable();
            $table->string('folio_normalized', 40)->nullable();
            $table->decimal('refund_amount', 14, 2)->default(0);
            $table->decimal('applied_amount', 14, 2)->default(0);   // lo que reduce el gasto en el ER
            $table->string('status', 20);                           // aplicada | informativa | revision | anulada
            $table->string('scenario', 30);                         // erp_neteado | erp_bruto | devolucion_total | varias_devoluciones | banco | sin_gasto…
            $table->string('origin', 12)->default('auto');          // auto | manual
            $table->string('target_type', 10)->nullable();          // erp | banco
            $table->string('target_fingerprint', 64)->nullable();
            $table->unsignedBigInteger('erp_expense_id')->nullable();
            $table->unsignedBigInteger('target_period_id')->nullable();
            $table->string('target_universe', 20)->nullable();
            $table->string('target_branch', 120)->nullable();
            $table->decimal('target_amount', 14, 2)->nullable();
            $table->string('treatment', 40)->nullable();
            $table->string('suggested_treatment', 40)->nullable();
            $table->text('missing')->nullable();                    // qué dato falta (revisión)
            $table->json('evidence')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['folio_normalized', 'status'], 'er_refund_app_folio_status_idx');
            $table->index(['period_id', 'status'], 'er_refund_app_period_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estado_resultados_refund_applications');
    }
};
