<?php

use App\Services\EstadoResultados\Classification\ConceptTypeDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tipos de gasto e ingreso del Estado de Resultados (02-dic-2026). ADITIVA.
 *
 * Catálogo GLOBAL administrable: «Software y suscripciones», «Publicidad», «Renta»,
 * «Intereses bancarios cobrados»… Cada tipo dice a qué tratamiento/sección del ER va
 * (Treatment::ASSIGNABLE). Las reglas del catálogo de conceptos y las clasificaciones manuales
 * pueden apuntar a un tipo (concept_type_id); sin tipo funcionan exactamente como antes.
 *
 *  - estado_resultados_concept_types: tipos (borrado lógico; quién creó/editó).
 *  - estado_resultados_concept_type_logs: bitácora append-only de cada cambio.
 *  - concept_type_id (nullable) en estado_resultados_concept_rules y estado_resultados_classifications.
 *
 * Semilla: tipos iniciales SIN cifras (ConceptTypeDefaults); en pruebas no se insertan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estado_resultados_concept_types')) {
            Schema::create('estado_resultados_concept_types', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);                        // «Software y suscripciones»
                $table->string('kind', 10)->default('gasto');       // gasto | ingreso | otro
                $table->string('treatment', 40);                    // Treatment::ASSIGNABLE
                $table->text('description')->nullable();
                $table->string('color', 20)->nullable();            // tono visual opcional (success, info…)
                $table->string('icon', 40)->nullable();             // ícono opcional (nombre lucide)
                $table->integer('sort')->default(100);
                $table->boolean('active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['active', 'kind', 'sort'], 'er_concept_types_active_idx');
            });
        }

        if (! Schema::hasTable('estado_resultados_concept_type_logs')) {
            Schema::create('estado_resultados_concept_type_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('type_id');
                $table->string('action', 20);                       // creado | editado | activado | desactivado | borrado
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->index('type_id', 'er_concept_type_logs_type_idx');
            });
        }

        if (Schema::hasTable('estado_resultados_concept_rules') && ! Schema::hasColumn('estado_resultados_concept_rules', 'concept_type_id')) {
            Schema::table('estado_resultados_concept_rules', function (Blueprint $table) {
                $table->unsignedBigInteger('concept_type_id')->nullable()->after('treatment');
                $table->index('concept_type_id', 'er_concept_rules_type_idx');
            });
        }

        if (Schema::hasTable('estado_resultados_classifications') && ! Schema::hasColumn('estado_resultados_classifications', 'concept_type_id')) {
            Schema::table('estado_resultados_classifications', function (Blueprint $table) {
                $table->unsignedBigInteger('concept_type_id')->nullable()->after('treatment');
                $table->index('concept_type_id', 'er_classifications_type_idx');
            });
        }

        if (app()->runningUnitTests()) {
            return;
        }
        try {
            Log::info('estado_resultados.tipos_iniciales', ['tipos_creados' => ConceptTypeDefaults::install()]);
        } catch (Throwable $e) {
            Log::warning('estado_resultados.tipos_iniciales_fallo', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        foreach (['estado_resultados_classifications' => 'er_classifications_type_idx', 'estado_resultados_concept_rules' => 'er_concept_rules_type_idx'] as $tableName => $index) {
            if (Schema::hasColumn($tableName, 'concept_type_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($index) {
                    $table->dropIndex($index);
                    $table->dropColumn('concept_type_id');
                });
            }
        }
        Schema::dropIfExists('estado_resultados_concept_type_logs');
        Schema::dropIfExists('estado_resultados_concept_types');
    }
};
