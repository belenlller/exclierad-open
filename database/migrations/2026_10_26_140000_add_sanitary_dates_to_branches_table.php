<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vigencias de los datos sanitarios de cada sede (decisión de producto, 2026-10-24): fecha de emisión y de vencimiento
 * de la licencia sanitaria o del aviso de funcionamiento COFEPRIS, y fecha (y vigencia, si aplica) del
 * aviso de responsable sanitario. El resto (tipo, número, responsable, cédulas) ya vive en `branches`
 * (2026_10_25_150000): se capturan en Configuración › Empresa y en Catálogos › Unidades, un solo origen.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'sanitary_license_issued_at',
        'sanitary_license_expires_at',
        'sanitary_responsible_notice_at',
        'sanitary_responsible_notice_expires_at',
    ];

    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                if (! Schema::hasColumn('branches', $column)) {
                    $table->date($column)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        $existing = array_values(array_filter(self::COLUMNS, fn ($c) => Schema::hasColumn('branches', $c)));
        if ($existing !== []) {
            Schema::table('branches', fn (Blueprint $table) => $table->dropColumn($existing));
        }
    }
};
