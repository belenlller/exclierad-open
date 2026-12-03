<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Punto #1 (AgendaQX): enlaza la cirugía con los catálogos SEPARADOS de personal quirúrgico,
 * agrega los TIEMPOS quirúrgicos (control transoperatorio) y la CONFIRMACIÓN del paciente.
 * surgeon_id pasa de apuntar a `users` → catálogo `surgeons`.
 */
return new class extends Migration
{
    public function up(): void
    {
        // surgeon_id: re-apuntar de users → surgeons (la tabla aún no tiene datos reales).
        Schema::table('surgeries', function (Blueprint $table) {
            $table->dropForeign(['surgeon_id']);
        });
        DB::table('surgeries')->update(['surgeon_id' => null]); // limpia refs previas a users (datos de prueba)

        Schema::table('surgeries', function (Blueprint $table) {
            $table->foreign('surgeon_id')->references('id')->on('surgeons')->nullOnDelete();

            // Equipo quirúrgico (catálogos separados)
            $table->foreignId('assistant_surgeon_id')->nullable()->after('surgeon_id')->constrained('surgeons')->nullOnDelete();
            $table->foreignId('anesthesiologist_id')->nullable()->after('assistant_surgeon_id')->constrained('anesthesiologists')->nullOnDelete();
            $table->foreignId('instrumentista_id')->nullable()->after('anesthesiologist_id')->constrained('nurses')->nullOnDelete();
            $table->foreignId('circulante_id')->nullable()->after('instrumentista_id')->constrained('nurses')->nullOnDelete();

            // Tiempos quirúrgicos (timestamps del control transoperatorio)
            $table->dateTime('entered_room_at')->nullable();
            $table->dateTime('anesthesia_start')->nullable();
            $table->dateTime('incision_at')->nullable();
            $table->dateTime('closure_at')->nullable();
            $table->dateTime('exit_at')->nullable();

            // Confirmación de paciente (pase de ingreso 24–48h)
            $table->dateTime('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('patient_arrived_at')->nullable();
            $table->boolean('fasting_confirmed')->nullable();
            $table->boolean('financial_ok')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->dropForeign(['surgeon_id']);
            $table->dropConstrainedForeignId('assistant_surgeon_id');
            $table->dropConstrainedForeignId('anesthesiologist_id');
            $table->dropConstrainedForeignId('instrumentista_id');
            $table->dropConstrainedForeignId('circulante_id');
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn([
                'entered_room_at', 'anesthesia_start', 'incision_at', 'closure_at', 'exit_at',
                'confirmed_at', 'patient_arrived_at', 'fasting_confirmed', 'financial_ok',
            ]);
            $table->foreign('surgeon_id')->references('id')->on('users')->nullOnDelete();
        });
    }
};
