<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ilustración para paciente en mastografía: el radiólogo marca una zona de una vista del estudio y
 * se genera una ILUSTRACIÓN de cómo se ve típicamente un hallazgo de ese tipo en etapas más
 * avanzadas, para explicárselo a la paciente. Aditiva: solo crea una tabla.
 *
 * Tabla PROPIA y no `study_images`, a propósito: el visor, el Apoyo IA, el PDF del informe y el
 * portal del paciente comen de `study_images` / `clinical_files` / Orthanc. Con una tabla aparte la
 * ilustración no puede colarse en ninguno de ellos por un `join` olvidado: la separación es por
 * construcción, que es lo que se pidió (nunca es imagen del estudio ni entra al PACS).
 *
 * Una ilustración no es solo una imagen: es sobre qué vista y qué zona se hizo, con qué instrucción
 * literal al modelo, cuánto se desvió del original, quién la generó y quién la aprobó.
 *
 * FKs: estudio, paciente y consentimiento con restrictOnDelete (constancia clínica, no se borra en
 * cascada); usuarios con nullOnDelete (autoría histórica). Columnas de texto indexadas con longitud
 * explícita para que corra igual en MySQL 8 y en SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_illustrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->restrictOnDelete();
            // Consentimiento firmado vigente al generarla (candado duro del servicio).
            $table->foreignId('consent_form_id')->nullable()->constrained('consent_forms')->restrictOnDelete();

            // Un lote son las etapas (hasta 3) de una misma zona y un mismo tipo de hallazgo.
            $table->char('batch_uid', 36)->index();
            $table->unsignedTinyInteger('stage_no')->default(1);

            // Tipo de hallazgo y etapa, congelados con su etiqueta: si el catálogo cambia, la
            // ilustración sigue diciendo qué mostró.
            $table->string('finding_key', 40);
            $table->string('finding_label', 120);
            $table->string('stage_key', 20);
            $table->string('stage_label', 60);

            // Vista de origen (instancia del PACS o PNG cargado) y zona marcada, ya validadas en el
            // servidor. `crop` guarda la geometría en píxeles del recorte que se mandó al modelo.
            $table->json('source');
            $table->string('source_label', 120)->nullable();
            $table->json('region');
            $table->json('crop')->nullable();
            $table->string('notes', 500)->nullable();

            // Instrucción LITERAL al modelo (en inglés) y modelo usado: permite reconstruir qué se pidió.
            $table->string('model_slug', 60)->nullable();
            $table->text('prompt_sent')->nullable();
            // Rótulo quemado en los píxeles, tal cual (aviso + médico, folio, fecha, hallazgo, etapa).
            $table->text('stamp_text')->nullable();

            // Deriva medida en el anillo exterior del recorte, por intento, y el umbral aplicado.
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->json('drift_scores')->nullable();
            $table->decimal('drift_threshold', 6, 4)->nullable();

            // processing | ready | rejected | error | approved | discarded
            $table->string('status', 20)->default('processing')->index();
            $table->string('refusal_reason', 500)->nullable();
            $table->string('error_message', 1000)->nullable();

            // Archivos en disco privado. input = recorte mandado al modelo; raw = salida CRUDA del
            // modelo (auditoría, nunca se sirve); stamped = la rotulada, la ÚNICA que se expone.
            $table->string('disk', 30)->nullable();
            $table->string('input_path', 1024)->nullable();
            $table->string('raw_path', 1024)->nullable();
            $table->string('stamped_path', 1024)->nullable();
            $table->string('mime', 50)->nullable();
            $table->unsignedInteger('width_px')->nullable();
            $table->unsignedInteger('height_px')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->char('content_sha256', 64)->nullable();

            // Costo real de IA (tokens de la respuesta) y bitácora de uso del monedero.
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('credits_charged', 10, 4)->default(0);
            $table->json('ai_usage_log_ids')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->string('approval_note', 500)->nullable();
            $table->dateTime('discarded_at')->nullable();

            $table->timestamps();

            $table->index(['study_id', 'status']);
        });
    }

    public function down(): void
    {
        // Nadie apunta a esta tabla con llave foránea; al soltarla completa, MySQL y SQLite sueltan
        // con ella sus propias llaves e índices. (La regla de soltar llaves antes aplica a columnas.)
        Schema::dropIfExists('study_illustrations');
    }
};
