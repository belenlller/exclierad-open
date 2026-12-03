<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Correo del médico referente (PA-08: se le envía copia del reporte). Si la fila trae un correo en
 * `legacy_data.email` (datos de origen), se copia solo si es una dirección válida.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('doctors', 'email')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->string('email', 255)->nullable()->after('specialty');
            });
        }
        if (! Schema::hasColumn('doctors', 'legacy_data')) {
            return;
        }

        DB::table('doctors')->whereNotNull('legacy_data')->whereNull('email')->orderBy('id')
            ->chunkById(500, function ($doctors) {
                foreach ($doctors as $d) {
                    $email = trim((string) (json_decode((string) $d->legacy_data, true)['email'] ?? ''));
                    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        DB::table('doctors')->where('id', $d->id)->update(['email' => mb_strtolower($email)]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('doctors', 'email')) {
            Schema::table('doctors', fn (Blueprint $table) => $table->dropColumn('email'));
        }
    }
};
