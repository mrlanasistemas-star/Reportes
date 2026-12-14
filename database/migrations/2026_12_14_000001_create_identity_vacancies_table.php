<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuarios VACANTE (14-dic-2026): nombres de Lendus/NOI que no son una persona
 * sino un usuario creado para cubrir una ruta sin gestor. Sus ingresos y
 * gastos se muestran como «Vacante», no como de un colaborador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_vacancies', function (Blueprint $table) {
            $table->id();
            $table->string('normalized_name', 191)->unique();
            $table->string('name', 255);
            $table->string('branch_name', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_vacancies');
    }
};
