<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tres capacidades HIS (multimodal):
     * 1. document_seals — sello criptográfico de documentos clínicos finalizados:
     *    SHA-256 del contenido canónico + encadenamiento con el sello anterior
     *    (tamper-evident: alterar un documento o un sello rompe la cadena).
     * 2. cie_codes + study_diagnoses — codificación de diagnósticos (patrón
     *    Exclie ConsultationDiagnosisCie11: código+título por diagnóstico).
     * 3. beds/bed_assignments + crash_carts/crash_cart_checks — camas de
     *    recuperación/observación con asignación de paciente, y carro rojo con
     *    checklist diario regulatorio (sello, caducidades, conforme/no conforme).
     */
    public function up(): void
    {
        Schema::create('document_seals', function (Blueprint $table) {
            $table->id();
            $table->string('sealable_type');             // clase del documento
            $table->unsignedBigInteger('sealable_id');
            $table->string('algorithm', 20)->default('sha256');
            $table->string('content_hash', 64);           // hash del contenido canónico
            $table->string('prev_hash', 64)->nullable();  // cadena: hash del sello anterior
            $table->string('seal_hash', 64);               // sha256(content_hash + prev_hash + meta)
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('sealed_at');
            $table->timestamps();

            $table->index(['sealable_type', 'sealable_id']);
        });

        Schema::create('cie_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('title');
            $table->string('edition', 10)->default('CIE-11');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('study_diagnoses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->string('cie_code', 20)->nullable();   // del catálogo (o null si es libre)
            $table->string('cie_title');                  // título al momento de capturar
            $table->string('kind', 20)->default('principal'); // preoperatorio/postoperatorio/principal
            $table->boolean('is_primary')->default(false);
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['study_id', 'kind']);
        });

        Schema::create('beds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('name');                       // ej. REC-1
            $table->string('area', 30)->default('recuperacion'); // recuperacion/observacion/quirofano
            $table->string('status', 20)->default('disponible'); // disponible/ocupada/limpieza/mantenimiento
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['branch_id', 'name']);
        });

        Schema::create('bed_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bed_id')->constrained('beds')->restrictOnDelete();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at');
            $table->dateTime('released_at')->nullable(); // null = el paciente sigue en la cama
            $table->timestamps();

            $table->index(['bed_id', 'released_at']);
        });

        Schema::create('crash_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('location');                   // ej. "Quirófano 1", "Recuperación"
            $table->string('seal_number')->nullable();    // número de sello vigente
            $table->string('status', 20)->default('sellado'); // sellado/abierto
            $table->dateTime('last_check_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('crash_cart_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crash_cart_id')->constrained('crash_carts')->cascadeOnDelete();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('check_date');
            // {item: {ok: bool, lote, caducidad, nota}} sobre el checklist canónico
            $table->json('items');
            $table->boolean('all_ok')->default(false);
            $table->string('new_seal_number')->nullable(); // re-sellado tras la revisión
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['crash_cart_id', 'check_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crash_cart_checks');
        Schema::dropIfExists('crash_carts');
        Schema::dropIfExists('bed_assignments');
        Schema::dropIfExists('beds');
        Schema::dropIfExists('study_diagnoses');
        Schema::dropIfExists('cie_codes');
        Schema::dropIfExists('document_seals');
    }
};
