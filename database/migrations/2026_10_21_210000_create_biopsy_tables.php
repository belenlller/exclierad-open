<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo de BIOPSIAS (procedimientos intervencionistas guiados por imagen). Aditiva.
 *
 *  - study_types.is_interventional: el tipo se agenda y se cobra como cualquier estudio, y además
 *    abre un caso de biopsia (lista de trabajo propia, tablero de seguridad).
 *  - pathology_labs: catálogo de laboratorios de patología externos (restrict desde los envíos).
 *  - biopsy_procedures: un caso por estudio (preprocedimiento, notificación y seguimiento).
 *  - biopsy_specimens: frascos/laminillas rotulados con código único (BX-<año>-<consecutivo>-<n>).
 *  - pathology_shipments: hoja de envío a patología, con su recepción por el laboratorio.
 *  - pathology_results: resultado histopatológico; corregir = nueva versión (is_current NULL).
 *  - radpath_correlations: correlación radio-patológica firmada y sellada; versionada igual.
 *
 * Lo que ya existía se REUTILIZA (no se duplica): consentimiento = consent_forms (tipo 'biopsia'),
 * pausa de seguridad = surgical_checklists.time_out, nota del procedimiento = clinical_notes
 * (tipo 'procedimiento_biopsia', NOM-004), insumos = study_material_consumptions, PDF del
 * resultado = clinical_files (tipo 'patologia').
 *
 * FKs: catálogos y datos clínicos con restrictOnDelete (un caso de biopsia no desaparece en
 * cascada: NOM-004 exige conservar el expediente). Usuarios con nullOnDelete (autoría histórica).
 * Versionado: unique (caso, is_current) admite varios NULL en MySQL 8 y en SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('study_types', 'is_interventional')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->boolean('is_interventional')->default(false)->after('is_interpretable');
                $table->index('is_interventional');
            });
        }

        Schema::create('pathology_labs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('contact_name', 150)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address', 255)->nullable();
            // Días naturales de respuesta pactados (referencia para el tablero de seguridad).
            $table->unsignedTinyInteger('turnaround_days')->default(7);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('biopsy_procedures', function (Blueprint $table) {
            $table->id();
            // restrict: el caso de biopsia es parte del expediente; el estudio no se borra en cascada.
            $table->foreignId('study_id')->unique()->constrained('studies')->restrictOnDelete();
            $table->string('folio', 20)->unique();                       // BX-2026-0001
            // Preprocedimiento
            $table->text('indication')->nullable();
            $table->string('target_organ', 30)->nullable();               // tiroides, mama, ganglio...
            $table->string('target_site', 150)->nullable();               // descripción de la lesión
            $table->string('laterality', 12)->nullable();                 // derecha/izquierda/bilateral/no_aplica
            $table->string('prior_classification_system', 10)->nullable(); // BI-RADS / TI-RADS
            $table->string('prior_classification', 10)->nullable();        // 4A, TR4...
            $table->string('anticoagulant_status', 20)->nullable();         // ninguno/suspendido/activo
            $table->string('anticoagulant_detail', 255)->nullable();
            $table->string('allergies', 255)->nullable();
            $table->foreignId('preprocedure_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('preprocedure_at')->nullable();
            // Realización (operador = radiólogo que toma la primera muestra)
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('performed_at')->nullable();
            // Notificación al paciente y cumplimiento de la recomendación
            $table->dateTime('patient_notified_at')->nullable();
            $table->foreignId('notified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notification_channel', 20)->nullable();
            $table->dateTime('recommendation_done_at')->nullable();
            $table->foreignId('recommendation_done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recommendation_note', 255)->nullable();
            $table->timestamps();

            $table->index('performed_at');
        });

        Schema::create('pathology_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biopsy_procedure_id')->constrained('biopsy_procedures')->restrictOnDelete();
            // restrict: catálogo.
            $table->foreignId('pathology_lab_id')->constrained('pathology_labs')->restrictOnDelete();
            $table->string('folio', 20)->unique();                       // ENV-2026-0001
            $table->dateTime('sent_at');
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('courier', 150)->nullable();
            $table->string('notes', 255)->nullable();
            // Recepción por el laboratorio (acuse)
            $table->dateTime('received_at')->nullable();
            $table->string('received_by_name', 150)->nullable();
            $table->foreignId('reception_registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('sent_at');
        });

        Schema::create('biopsy_specimens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biopsy_procedure_id')->constrained('biopsy_procedures')->restrictOnDelete();
            $table->foreignId('pathology_shipment_id')->nullable()->constrained('pathology_shipments')->restrictOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->string('code', 30)->unique();                        // BX-2026-0001-1
            $table->string('fixative', 20);                              // formol_10/alcohol/laminilla...
            $table->string('site', 150);
            $table->string('laterality', 12)->nullable();
            $table->unsignedTinyInteger('cores')->nullable();            // cilindros/pases en el frasco
            $table->string('description', 255)->nullable();
            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('collected_at');
            $table->timestamps();

            $table->unique(['biopsy_procedure_id', 'sequence']);
        });

        Schema::create('pathology_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biopsy_procedure_id')->constrained('biopsy_procedures')->restrictOnDelete();
            $table->foreignId('pathology_shipment_id')->nullable()->constrained('pathology_shipments')->restrictOnDelete();
            $table->text('diagnosis');
            $table->string('category', 20);                              // no_diagnostico/benigno/atipico/sospechoso/maligno
            $table->string('pathologist_name', 150);
            $table->string('lab_report_number', 50)->nullable();
            $table->date('reported_on');                                 // fecha del reporte del patólogo
            $table->dateTime('received_at');                             // cuándo llegó al centro
            $table->foreignId('clinical_file_id')->nullable()->constrained('clinical_files')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            // Versionado (patrón interpretations): vigente true, históricas NULL — nunca false.
            $table->boolean('is_current')->nullable()->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['biopsy_procedure_id', 'is_current']);
        });

        Schema::create('radpath_correlations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biopsy_procedure_id')->constrained('biopsy_procedures')->restrictOnDelete();
            $table->foreignId('pathology_result_id')->constrained('pathology_results')->restrictOnDelete();
            $table->string('concordance', 20);                           // concordante/discordante/no_diagnostica
            $table->string('final_category', 20)->nullable();             // BI-RADS / TI-RADS final
            $table->string('recommendation', 20);                        // alta/seguimiento_6m/rebiopsia/revision/cirugia
            $table->text('rationale')->nullable();
            $table->date('follow_up_due_on')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('signed_at');
            $table->boolean('is_current')->nullable()->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['biopsy_procedure_id', 'is_current']);
            $table->index('follow_up_due_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radpath_correlations');
        Schema::dropIfExists('pathology_results');
        Schema::dropIfExists('biopsy_specimens');
        Schema::dropIfExists('pathology_shipments');
        Schema::dropIfExists('biopsy_procedures');
        Schema::dropIfExists('pathology_labs');

        if (Schema::hasColumn('study_types', 'is_interventional')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->dropIndex(['is_interventional']);
                $table->dropColumn('is_interventional');
            });
        }
    }
};
