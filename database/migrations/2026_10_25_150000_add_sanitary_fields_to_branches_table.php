<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos sanitarios por unidad (decisión de producto, 2026-10-24): el PDF de interpretación y la carta al
 * médico llevan la licencia sanitaria o el aviso de funcionamiento COFEPRIS y el responsable sanitario de
 * la SEDE donde se hizo el estudio. Vacíos = se usan los de la marca (BRAND_*), como hasta ahora, y
 * Catálogos avisa que faltan. Se capturan en Catálogos → Unidades; aquí no va ningún dato real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->string('sanitary_license_kind', 16)->nullable()->after('pacs_codes'); // licencia | aviso
            $table->string('sanitary_license', 120)->nullable()->after('sanitary_license_kind');
            $table->string('sanitary_responsible', 160)->nullable()->after('sanitary_license');
            $table->string('sanitary_responsible_specialty', 120)->nullable()->after('sanitary_responsible');
            $table->string('sanitary_responsible_license', 30)->nullable()->after('sanitary_responsible_specialty');
            $table->string('sanitary_responsible_specialty_license', 30)->nullable()->after('sanitary_responsible_license');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['sanitary_license_kind', 'sanitary_license', 'sanitary_responsible', 'sanitary_responsible_specialty',
                'sanitary_responsible_license', 'sanitary_responsible_specialty_license']);
        });
    }
};
