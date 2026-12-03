<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** La lista de trabajo, la bandeja, los reportes y el corte filtran por fecha: esas columnas llevan índice. */
class DateIndexesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_indices_por_fecha_existen(): void
    {
        $this->assertTrue(Schema::hasIndex('studies', 'studies_study_date_index'));
        $this->assertTrue(Schema::hasIndex('studies', 'studies_branch_id_study_date_index'));
        $this->assertTrue(Schema::hasIndex('payments', 'payments_created_at_index'));
    }
}
