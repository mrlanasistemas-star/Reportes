<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NOI de corporativo en DOS archivos por periodo (02-dic-2026). ADITIVA.
 *
 * `variant` distingue la ranura dentro del mismo `kind` = noi_corporativo:
 *  - fiscal: «NOI fiscal»
 *  - noi:    «NOI» (a secas)
 * Cada ranura tiene su archivo vigente, su sustitución y su idempotencia por sha256. El costo de
 * nómina corporativa por colaborador es la SUMA de las dos. Las cargas existentes quedan como
 * «noi» (default), así que periodos y snapshots ya aprobados no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estado_resultados_payroll_uploads') || Schema::hasColumn('estado_resultados_payroll_uploads', 'variant')) {
            return;
        }
        Schema::table('estado_resultados_payroll_uploads', function (Blueprint $table) {
            $table->string('variant', 10)->default('noi')->after('kind');
            $table->index(['period_id', 'kind', 'variant', 'status'], 'er_payroll_uploads_period_kind_variant');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('estado_resultados_payroll_uploads') || ! Schema::hasColumn('estado_resultados_payroll_uploads', 'variant')) {
            return;
        }
        Schema::table('estado_resultados_payroll_uploads', function (Blueprint $table) {
            $table->dropIndex('er_payroll_uploads_period_kind_variant');
            $table->dropColumn('variant');
        });
    }
};
