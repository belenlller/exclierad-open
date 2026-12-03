<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cédula 103, 106, 120, 138 y 139: generador de formularios. Una definición (campos de texto, número,
 * cálculo, vocabulario, mapa anatómico) sirve de cuestionario de paciente o de plantilla estructurada
 * por examen; sus respuestas se guardan por estudio y se exportan a DICOM SR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_vocabularies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('coding_scheme', 20)->default('99LOCAL'); // designador para el SR
            $table->json('items');                                   // [{code, label}]
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('form_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('purpose', 20); // cuestionario | estructurada
            $table->foreignId('study_type_id')->nullable()->constrained('study_types')->nullOnDelete();
            $table->json('fields');
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['purpose', 'active']);
        });

        Schema::create('form_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_definition_id')->constrained('form_definitions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('study_type_id')->nullable()->constrained('study_types')->restrictOnDelete();
            // Copia de los campos al momento de contestar: si la definición cambia, la respuesta se lee igual.
            $table->json('fields_snapshot');
            $table->json('data');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('answered_by', 20)->default('personal'); // personal | paciente
            $table->timestamps();
            $table->index(['study_id', 'form_definition_id']);
        });

        // Enlace para que el paciente conteste en su teléfono: token opaco, guardado con hash y con caducidad.
        Schema::create('form_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_definition_id')->constrained('form_definitions')->restrictOnDelete();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_invites');
        Schema::dropIfExists('form_responses');
        Schema::dropIfExists('form_definitions');
        Schema::dropIfExists('form_vocabularies');
    }
};
