<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Modality;
use App\Models\StudyType;
use App\Support\WorklistCatalogs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglón 51: dos catálogos de procedimientos separados (nombres y tipos distintos) con los datos del
 * paciente comunes. Ya existía como catálogo restringido por unidad (`branches.catalog_restricted` y
 * `branch_study_type`); esta prueba lo deja demostrado con dos unidades.
 */
class Matriz2CatalogosSeparadosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_dos_catalogos_separados_con_el_mismo_expediente(): void
    {
        $us = Modality::firstOrCreate(['code' => 'US'], ['name' => 'Ultrasonido']);
        $eco = StudyType::create(['modality_id' => $us->id, 'name' => 'Ecocardiograma transtorácico de prueba', 'active' => true]);
        $this->main->update(['catalog_restricted' => true]);
        $this->other->update(['catalog_restricted' => true]);
        $this->main->studyTypes()->sync([$this->studyType->id]);
        $this->other->studyTypes()->sync([$eco->id]);
        WorklistCatalogs::flush();

        $this->assertSame([$this->studyType->id], collect(WorklistCatalogs::studyTypes($this->main->id))->pluck('id')->all());
        $this->assertSame([$eco->id], collect(WorklistCatalogs::studyTypes($this->other->id))->pluck('id')->all());

        // El mismo paciente (datos comunes) se agenda en las dos, cada una con su catálogo.
        $patient = $this->patient();
        $admin = $this->staff(UserRole::ADMIN, null);
        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->main, ['patient_id' => $patient->id]))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->other, ['patient_id' => $patient->id, 'study_type_ids' => [$eco->id]]))->assertSessionHasNoErrors();
        // Lo de un catálogo no se agenda en la otra unidad.
        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->main, ['study_type_ids' => [$eco->id]]))->assertSessionHasErrors('study_type_ids');
        $this->assertSame(2, $patient->studies()->count());
    }
}
