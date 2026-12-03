<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Hospital Escuela: marca si la interpretación se redactó partiendo de una plantilla (para los
// logros de eficiencia por plantilla vs "Residente Creativo" por escritura libre).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->boolean('used_template')->nullable()->after('draft_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('interpretations', function (Blueprint $table) {
            $table->dropColumn('used_template');
        });
    }
};
