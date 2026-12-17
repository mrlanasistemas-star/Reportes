<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caja de Lendus (17-dic-2026): el PDF y el Excel de gastos son las MISMAS transacciones.
 * El PDF da la sucursal; el Excel da concepto, categoría y observación completos.
 * `twin_expense_id` une cada renglón con su gemelo de la otra fuente (en ambos sentidos)
 * para que el reporte use la clasificación del Excel sin contar el gasto dos veces.
 * Lo llena LendusCajaTwinService al generar el reporte. No borra ni cambia montos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fact_expenses', function (Blueprint $table) {
            $table->unsignedBigInteger('twin_expense_id')->nullable()->after('report_upload_id');
            $table->index('twin_expense_id');
        });
    }

    public function down(): void
    {
        Schema::table('fact_expenses', function (Blueprint $table) {
            $table->dropIndex(['twin_expense_id']);
            $table->dropColumn('twin_expense_id');
        });
    }
};
