<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Endurece los enlaces del portal de resultados:
 *  - el token se guarda como SHA-256 (`token_hash`); el valor en claro deja de existir en la base;
 *  - revocación por el staff (quién, cuándo, por qué);
 *  - contador del 2º factor POR TOKEN (antes vivía en la sesión y se reiniciaba al reabrir el enlace);
 *  - registro de uso (primer uso, último uso, número de usos) y canal de emisión.
 *
 * Los tokens vigentes siguen funcionando: su hash se calcula aquí antes de soltar la columna en claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('result_tokens', function (Blueprint $table) {
            $table->string('token_hash', 64)->nullable()->after('study_id');
            $table->string('channel', 20)->nullable()->after('token_hash');
            $table->foreignId('issued_by_user_id')->nullable()->after('channel')->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('failed_attempts')->default(0)->after('used_at');
            $table->dateTime('locked_at')->nullable()->after('failed_attempts');
            $table->dateTime('last_used_at')->nullable()->after('locked_at');
            $table->unsignedInteger('use_count')->default(0)->after('last_used_at');
            $table->dateTime('revoked_at')->nullable()->after('use_count');
            $table->foreignId('revoked_by_user_id')->nullable()->after('revoked_at')->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 255)->nullable()->after('revoked_by_user_id');
        });

        DB::table('result_tokens')->whereNull('token_hash')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('result_tokens')->where('id', $row->id)->update(['token_hash' => hash('sha256', (string) $row->token)]);
            }
        });

        Schema::table('result_tokens', function (Blueprint $table) {
            $table->unique('token_hash');
            $table->index(['study_id', 'revoked_at']);
        });

        // El valor en claro no se conserva en ninguna forma.
        Schema::table('result_tokens', function (Blueprint $table) {
            $table->dropUnique(['token']);
        });
        Schema::table('result_tokens', function (Blueprint $table) {
            $table->dropColumn('token');
        });
    }

    public function down(): void
    {
        // Los tokens en claro no se pueden reconstruir: tras revertir, los enlaces emitidos ya no abren.
        Schema::table('result_tokens', function (Blueprint $table) {
            $table->string('token', 64)->nullable()->unique()->after('study_id');
        });

        Schema::table('result_tokens', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropIndex(['study_id', 'revoked_at']);
            $table->dropForeign(['issued_by_user_id']);
            $table->dropForeign(['revoked_by_user_id']);
        });

        Schema::table('result_tokens', function (Blueprint $table) {
            $table->dropColumn([
                'token_hash', 'channel', 'issued_by_user_id', 'failed_attempts', 'locked_at',
                'last_used_at', 'use_count', 'revoked_at', 'revoked_by_user_id', 'revoke_reason',
            ]);
        });
    }
};
