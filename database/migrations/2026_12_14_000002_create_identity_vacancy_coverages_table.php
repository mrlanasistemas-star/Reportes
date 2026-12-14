<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quién cubrió una vacante y de qué fecha a qué fecha (14-dic-2026). En los
 * periodos que toca el rango, los datos del usuario vacante cuentan para esa
 * persona (gestor, subgerente o gerente que cubrió temporalmente).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_vacancy_coverages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('identity_vacancy_id')->constrained('identity_vacancies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_vacancy_coverages');
    }
};
