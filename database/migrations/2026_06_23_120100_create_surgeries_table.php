<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SURGERIES — registro quirúrgico que agenda la AgendaQX (entidad NUEVA, independiente de `studies`).
 * Núcleo del punto #1 (Hoja de Programación Quirúrgica). Campos extensibles: el set completo lo
 * define el equipo de papelería/normativa (NOM-004/006/026) y se añade como migraciones aditivas
 * (ayudante, instrumentista, circulante, requerimientos especiales, tiempos transoperatorios, etc.).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surgeries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('operating_room_id')->nullable()->constrained('operating_rooms')->nullOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('surgeon_id')->nullable()->constrained('users')->nullOnDelete();   // cirujano principal
            $table->foreignId('payer_id')->nullable()->constrained('payers')->nullOnDelete();

            // Programación
            $table->dateTime('scheduled_start');
            $table->dateTime('scheduled_end')->nullable();
            $table->unsignedSmallInteger('estimated_minutes')->nullable();
            $table->string('status')->default('por_confirmar'); // por_confirmar|confirmada|programada|en_sala|en_curso|recuperacion|finalizada|cancelada|reprogramada
            $table->string('priority')->default('electiva');    // electiva|urgente

            // Clínico (núcleo; se enriquece con la papelería normativa)
            $table->string('asa')->nullable();                  // I..VI (+E)
            $table->string('diagnosis_pre')->nullable();        // dx preoperatorio (texto; CIE-10/11 después)
            $table->string('procedure_planned')->nullable();    // procedimiento planeado (texto; CIE-9-MC después)
            $table->string('laterality')->nullable();           // izquierda/derecha/bilateral/n_a
            $table->string('anesthesia_type')->nullable();      // general/regional/local/sedacion
            $table->json('requirements')->nullable();           // {rayos_x, hemoderivados, equipo[]}

            $table->string('cancellation_reason')->nullable();  // paciente/administrativo/medico (+ submotivo)
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'scheduled_start']);
            $table->index(['operating_room_id', 'scheduled_start']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('surgeries');
    }
};
