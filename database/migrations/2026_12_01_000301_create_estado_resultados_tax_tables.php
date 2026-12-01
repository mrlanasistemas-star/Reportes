<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Impuestos pagados dentro del Estado de Resultados (01-dic-2026).
 *
 * El archivo de impuestos (hoja RESUMEN: MES, IMPUESTO, FECHA DE PAGO, IMPUESTO PAGADO,
 * ACTUALIZACIÓN, RECARGOS, TOTAL PAGADO) es de la EMPRESA y abarca muchos periodos: cada renglón
 * se ubica en el periodo del ER que contiene su FECHA DE PAGO real (se calcula al leer, no se
 * guarda un periodo fijo). Cargarlo nunca escribe en un periodo aprobado: su versión es un
 * snapshot congelado y la firma de insumos detecta el cambio.
 *
 *  - estado_resultados_tax_uploads: bitácora de archivos (hash, quién, cuándo, totales). Una carga
 *    «sustituida» se conserva (archivo y renglones) como historial.
 *  - estado_resultados_tax_rows: renglones; `row_key` = huella del renglón (concepto + fecha +
 *    importes) para no contar dos veces el mismo pago aunque se suba en otro archivo.
 *  - estado_resultados_tax_rules: catálogo AMPLIABLE de clasificación por texto del concepto
 *    (las reglas base viven en código: TaxRuleCatalog::DEFAULTS; aquí sólo las que agrega el usuario).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estado_resultados_tax_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('original_name');
            $table->char('file_hash', 64);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('stored_path')->nullable();
            $table->string('status', 20)->default('vigente');      // vigente | sustituida
            $table->string('mode', 20)->default('sustituir');      // sustituir | agregar
            $table->unsignedInteger('rows_count')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->date('first_payment_date')->nullable();
            $table->date('last_payment_date')->nullable();
            $table->decimal('total_principal', 16, 2)->default(0);
            $table->decimal('total_update', 16, 2)->default(0);
            $table->decimal('total_surcharge', 16, 2)->default(0);
            $table->decimal('total_paid', 16, 2)->default(0);
            $table->json('column_map')->nullable();
            $table->json('warnings')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('uploaded_from_period_id')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->unsignedBigInteger('superseded_by_upload_id')->nullable();
            $table->timestamps();

            $table->index(['status'], 'er_tax_up_status_idx');
            $table->index(['file_hash'], 'er_tax_up_hash_idx');
        });

        Schema::create('estado_resultados_tax_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_id')->constrained('estado_resultados_tax_uploads')->cascadeOnDelete();
            $table->unsignedInteger('source_row')->nullable();
            $table->char('row_key', 64);
            $table->string('concept_raw', 250);
            $table->string('concept_normalized', 250);
            $table->string('month_raw', 60)->nullable();
            $table->date('payment_date');
            $table->char('fiscal_period', 7)->nullable();                  // YYYY-MM
            $table->string('fiscal_period_status', 20)->default('desconocido'); // sugerido | fijado | desconocido
            $table->decimal('principal', 16, 2)->default(0);
            $table->decimal('update_amount', 16, 2)->default(0);
            $table->decimal('surcharge', 16, 2)->default(0);
            $table->decimal('total_paid', 16, 2)->default(0);
            $table->string('category_at_import', 30)->nullable();
            $table->string('category_manual', 30)->nullable();
            $table->foreignId('category_set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('category_set_at')->nullable();
            $table->foreignId('fiscal_set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('fiscal_set_at')->nullable();
            // Copia de un renglón que ya cuenta desde otra carga (modo «agregar»): no suma.
            $table->unsignedBigInteger('duplicate_of_row_id')->nullable();
            $table->timestamps();

            $table->index(['upload_id'], 'er_tax_rows_upload_idx');
            $table->index(['payment_date'], 'er_tax_rows_date_idx');
            $table->index(['row_key'], 'er_tax_rows_key_idx');
        });

        Schema::create('estado_resultados_tax_rules', function (Blueprint $table) {
            $table->id();
            $table->string('pattern', 160);                     // texto normalizado (contiene) o expresión regular
            $table->string('match_type', 20)->default('contiene'); // contiene | exacto | regex
            $table->string('category', 30);
            $table->string('label', 120)->nullable();
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['active', 'priority'], 'er_tax_rules_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estado_resultados_tax_rules');
        Schema::dropIfExists('estado_resultados_tax_rows');
        Schema::dropIfExists('estado_resultados_tax_uploads');
    }
};
