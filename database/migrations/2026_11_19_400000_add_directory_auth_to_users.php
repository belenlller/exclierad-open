<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autenticación con directorio LDAP o Active Directory (aditiva; docs/LDAP.md).
 *
 * - users.auth_source: 'local' (contraseña propia, incluida la del administrador de emergencia) o
 *   'ldap' (la contraseña la valida el directorio; la local es aleatoria y no sirve para entrar).
 *   Todas las cuentas existentes quedan 'local': nada cambia para ellas.
 * - users.directory_guid: identificador estable en el directorio (objectGUID o entryUUID). Evita que
 *   una cuenta nueva del directorio con el mismo usuario herede la de otra persona.
 * - users.directory_synced_at / directory_disabled_at: última lectura del directorio y, si la cuenta
 *   quedó inactiva porque el directorio la dio de baja, cuándo. Una cuenta desactivada a mano por el
 *   administrador no la reactiva el directorio.
 * - ldap_group_mappings: grupo del directorio → rol y unidad que ya existen en el sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'auth_source')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('auth_source', 16)->default('local');
                $table->string('directory_guid', 64)->nullable();
                $table->timestamp('directory_synced_at')->nullable();
                $table->timestamp('directory_disabled_at')->nullable();
                $table->unique('directory_guid');
            });
        }

        if (! Schema::hasTable('ldap_group_mappings')) {
            Schema::create('ldap_group_mappings', function (Blueprint $table) {
                $table->id();
                // DN completo del grupo o solo su nombre (CN). Se compara sin distinguir mayúsculas.
                $table->string('group', 500);
                $table->unsignedSmallInteger('role'); // App\Enums\UserRole
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                // Con varios grupos mapeados gana la prioridad más baja; a igual prioridad, el rol de
                // menor rango (el que da menos permisos).
                $table->unsignedSmallInteger('priority')->default(100);
                $table->timestamps();
                $table->unique('group');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ldap_group_mappings');

        if (Schema::hasColumn('users', 'auth_source')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['directory_guid']);
                $table->dropColumn(['auth_source', 'directory_guid', 'directory_synced_at', 'directory_disabled_at']);
            });
        }
    }
};
