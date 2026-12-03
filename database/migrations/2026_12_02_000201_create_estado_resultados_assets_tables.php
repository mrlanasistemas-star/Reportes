<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activos del Estado de Resultados (02-dic-2026): depreciación y amortización automáticas.
 *
 *  - estado_resultados_assets: activo registrado (tangible ⇒ depreciación, intangible ⇒
 *    amortización) con costo, valor residual, mes de inicio y vida útil en meses. La cuota
 *    mensual en línea recta se reconoce periodo por periodo hasta completar el costo.
 *  - estado_resultados_asset_sources: movimientos bancarios CAPEX que pagaron el activo
 *    (clave ÚNICA por huella: un movimiento sólo se liga a un activo).
 *  - estado_resultados_asset_logs: bitácora append-only de altas, cambios, bajas y vínculos.
 *
 * Aditiva: no toca tablas existentes. El pago bancario sigue fuera del ER (CAPEX).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estado_resultados_assets')) {
            Schema::create('estado_resultados_assets', function (Blueprint $table) {
                $table->id();
                $table->string('name', 160);
                $table->string('kind', 20);                              // depreciacion | amortizacion
                $table->string('category', 30);
                $table->decimal('cost', 14, 2);
                $table->decimal('residual_value', 14, 2)->default(0);
                $table->date('start_date');                              // primer mes que se reconoce (día 1)
                $table->unsignedSmallInteger('useful_life_months');
                $table->string('status', 12)->default('activo');         // activo | baja
                $table->date('disposed_at')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['status', 'start_date'], 'er_assets_status_start_idx');
            });
        }

        if (! Schema::hasTable('estado_resultados_asset_sources')) {
            Schema::create('estado_resultados_asset_sources', function (Blueprint $table) {
                $table->id();
                $table->foreignId('asset_id')->constrained('estado_resultados_assets')->cascadeOnDelete();
                $table->string('movement_fingerprint', 64)->unique('er_asset_sources_movement_unique');
                $table->foreignId('period_id')->constrained('periods')->cascadeOnDelete();
                $table->decimal('amount', 14, 2);
                $table->date('movement_date')->nullable();
                $table->string('description', 255)->nullable();
                $table->timestamps();

                $table->index(['period_id'], 'er_asset_sources_period_idx');
            });
        }

        if (! Schema::hasTable('estado_resultados_asset_logs')) {
            Schema::create('estado_resultados_asset_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('asset_id');
                $table->string('action', 20);                            // alta | edicion | baja | reactivacion | eliminacion | ligar
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();

                $table->index(['asset_id', 'id'], 'er_asset_logs_asset_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('estado_resultados_asset_logs');
        Schema::dropIfExists('estado_resultados_asset_sources');
        Schema::dropIfExists('estado_resultados_assets');
    }
};
