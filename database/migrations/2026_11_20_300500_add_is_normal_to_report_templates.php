<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informe no patológico de un clic (matriz 2, renglón 63): una plantilla marcada como «normal» se
 * ofrece como botón en el editor del informe de su servicio. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('report_templates', 'is_normal')) {
            Schema::table('report_templates', function (Blueprint $table) {
                $table->boolean('is_normal')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('report_templates', 'is_normal')) {
            Schema::table('report_templates', function (Blueprint $table) {
                $table->dropColumn('is_normal');
            });
        }
    }
};
