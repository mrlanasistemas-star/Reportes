<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reparto interés/capital en reglas del catálogo (02-dic-2026). ADITIVA.
 *
 * Una regla «Pago de crédito» (treatment = capital_deuda) puede decir cuánto de cada pago es
 * interés/comisión: `split_mode` porcentaje | monto (null = sin reparto, todo capital) y
 * `split_value` (porcentaje 0–100 o pesos por pago). Esa parte va a «Gasto financiero» (EBT) y
 * el resto queda como capital (fuera del ER). Reglas existentes: null ⇒ sin cambio en su firma.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estado_resultados_concept_rules') || Schema::hasColumn('estado_resultados_concept_rules', 'split_mode')) {
            return;
        }
        Schema::table('estado_resultados_concept_rules', function (Blueprint $table) {
            $table->string('split_mode', 20)->nullable()->after('treatment');
            $table->decimal('split_value', 15, 4)->nullable()->after('split_mode');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('estado_resultados_concept_rules', 'split_mode')) {
            return;
        }
        Schema::table('estado_resultados_concept_rules', function (Blueprint $table) {
            $table->dropColumn(['split_mode', 'split_value']);
        });
    }
};
