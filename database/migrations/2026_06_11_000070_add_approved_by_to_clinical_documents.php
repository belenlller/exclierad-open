<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Separar APROBADOR de AUTOR en documentos clínicos (NOM-004: quién valida
     * puede no ser quien capturó). approved_by nullable + backfill: en los
     * registros ya aprobados/finalizados, el único dato disponible es el autor,
     * así que aprobador histórico = autor. Las aprobaciones nuevas registran
     * al usuario real que aprueba.
     */
    public function up(): void
    {
        foreach (['interpretations', 'clinical_notes', 'surgical_notes', 'anesthesia_records'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        // Backfill (sin tocar nada más de los datos existentes):
        // interpretations aprobadas → autor (user_id).
        DB::table('interpretations')
            ->where('status', 11)->orWhereNotNull('approved_at')
            ->update(['approved_by' => DB::raw('user_id')]);

        // clinical_notes finalizadas → autor (user_id).
        DB::table('clinical_notes')->whereNotNull('finalized_at')
            ->update(['approved_by' => DB::raw('user_id')]);

        // surgical_notes finalizadas → autor (created_by).
        DB::table('surgical_notes')->whereNotNull('finalized_at')
            ->update(['approved_by' => DB::raw('created_by')]);

        // anesthesia_records finalizados → anestesiólogo responsable.
        DB::table('anesthesia_records')->whereNotNull('finalized_at')
            ->update(['approved_by' => DB::raw('anesthesiologist_id')]);
    }

    public function down(): void
    {
        foreach (['interpretations', 'clinical_notes', 'surgical_notes', 'anesthesia_records'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('approved_by');
            });
        }
    }
};
