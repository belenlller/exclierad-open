<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices por fecha para las pantallas de todos los días. Aditiva: solo agrega índices, no toca datos.
 *
 * - studies(study_date) y studies(branch_id, study_date): la lista de trabajo y la bandeja de interpretación
 *   filtran por rango de `study_date` (y por unidad) y ordenan por esa columna; el KPI «estudios de hoy» y
 *   los reportes también. Hasta hoy `studies` solo tenía índices de llaves foráneas.
 * - payments(created_at): el corte maestro, el corte de la unidad y el cobro del día en la lista de trabajo
 *   filtran pagos por `created_at` sin cajero; el índice existente (collected_by, created_at) solo sirve
 *   cuando se filtra por cajero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            if (! Schema::hasIndex('studies', 'studies_study_date_index')) {
                $table->index('study_date', 'studies_study_date_index');
            }
            if (! Schema::hasIndex('studies', 'studies_branch_id_study_date_index')) {
                $table->index(['branch_id', 'study_date'], 'studies_branch_id_study_date_index');
            }
        });

        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasIndex('payments', 'payments_created_at_index')) {
                $table->index('created_at', 'payments_created_at_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (Schema::hasIndex('payments', 'payments_created_at_index')) {
                $table->dropIndex('payments_created_at_index');
            }
        });

        // MySQL puede haber soltado el índice implícito de la llave foránea de branch_id al existir el compuesto;
        // sin otro índice que empiece por branch_id, quitar el compuesto falla (error 1553). Se repone antes.
        if (Schema::hasIndex('studies', 'studies_branch_id_study_date_index')
            && ! Schema::hasIndex('studies', ['branch_id'])) {
            Schema::table('studies', function (Blueprint $table) {
                $table->index('branch_id', 'studies_branch_id_index');
            });
        }

        Schema::table('studies', function (Blueprint $table) {
            if (Schema::hasIndex('studies', 'studies_branch_id_study_date_index')) {
                $table->dropIndex('studies_branch_id_study_date_index');
            }
            if (Schema::hasIndex('studies', 'studies_study_date_index')) {
                $table->dropIndex('studies_study_date_index');
            }
        });
    }
};
