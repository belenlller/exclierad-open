<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\ProcedureCode;
use App\Models\Setting;
use App\Models\StudyAcquisition;
use App\Models\StudyProcedureCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglón 15: el acceso temporal a un estudio «solo agrega visibilidad, nunca edición». La segunda
 * revisión 2.0 (rama seguridad/revision-2-0-segunda, AccesoTemporalEscrituraTest) demostró que dejaba reescribir
 * la adquisición (incluida la dosis) y los códigos de procedimiento de un estudio de otra sede, porque esas
 * escrituras pedían StudyPolicy::view. Esta es esa prueba invertida: las escrituras piden StudyPolicy::update.
 * Datos ficticios.
 */
class AccesoTemporalSoloLecturaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_el_acceso_temporal_deja_ver_pero_no_escribir_en_el_estudio_de_otra_sede(): void
    {
        Setting::flushCache();
        $study = $this->studyIn($this->main);
        StudyAcquisition::create(['study_id' => $study->id, 'notes' => 'Nota original']);
        $medico = $this->staff(UserRole::MEDICO, null);
        $tecnico = $this->staff(UserRole::TECNICO, $this->other);
        $code = ProcedureCode::create(['system' => 'CIE9MC', 'code' => '88.38', 'description' => 'TC de otras regiones']);

        $this->actingAs($medico)->postJson("/estudios/{$study->id}/accesos", ['user_id' => $tecnico->id, 'hours' => 2, 'reason' => 'Solo revisar'])
            ->assertCreated();
        $tecnico = $tecnico->fresh();

        // Ver, sí (lo que concede el acceso).
        $this->assertTrue($tecnico->can('view', $study));
        $this->actingAs($tecnico)->getJson("/estudios/{$study->id}/adquisicion")->assertOk();
        $this->actingAs($tecnico)->getJson("/estudios/{$study->id}/procedimientos-cie")->assertOk();

        // Escribir, no.
        $this->assertFalse($tecnico->can('update', $study));
        $this->actingAs($tecnico)->putJson("/estudios/{$study->id}/adquisicion", ['notes' => 'Texto de otra sede', 'ctdivol_mgy' => '999'])->assertForbidden();
        $this->assertSame('Nota original', StudyAcquisition::where('study_id', $study->id)->value('notes'));
        $this->actingAs($tecnico)->postJson("/estudios/{$study->id}/procedimientos-cie", ['system' => 'CIE9MC', 'code' => '88.38'])->assertForbidden();
        $this->assertFalse(StudyProcedureCode::where('study_id', $study->id)->exists());

        // Quien es de la sede del estudio sigue escribiendo.
        $local = $this->staff(UserRole::TECNICO, $this->main);
        $this->actingAs($local)->putJson("/estudios/{$study->id}/adquisicion", ['notes' => 'Nota de la sede'])->assertOk();
        $this->actingAs($local)->postJson("/estudios/{$study->id}/procedimientos-cie", ['system' => 'CIE9MC', 'code' => $code->code])->assertOk();
    }
}
