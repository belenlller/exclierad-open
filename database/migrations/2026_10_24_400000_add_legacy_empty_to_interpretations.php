<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de interpretación vacía de origen (aditiva). Esta versión no trae importador ni comando
 * que la ponga: la columna queda en false y la app no la lee.
 *
 * Reversible: down() devuelve la vigencia a las que eran vigentes al marcarse (legacy_data →
 * vigente_al_marcar) si su servicio no tiene otra vigente, y luego quita la columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('interpretations', 'legacy_empty')) {
            Schema::table('interpretations', function (Blueprint $table) {
                $table->boolean('legacy_empty')->default(false)->after('status');
                $table->index(['legacy_empty', 'study_id']);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('interpretations', 'legacy_empty')) {
            return;
        }

        DB::table('interpretations')->where('legacy_empty', true)->orderBy('id')
            ->chunkById(1000, function ($rows) {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->legacy_data, true) ?: [];
                    $taken = DB::table('interpretations')->where('study_id', $row->study_id)
                        ->where('study_type_id', $row->study_type_id)->where('is_current', true)->exists();
                    if (($data['vigente_al_marcar'] ?? false) && ! $taken) {
                        DB::table('interpretations')->where('id', $row->id)->update(['is_current' => true]);
                    }
                }
            });

        Schema::table('interpretations', function (Blueprint $table) {
            $table->dropIndex(['legacy_empty', 'study_id']);
            $table->dropColumn('legacy_empty');
        });
    }
};
