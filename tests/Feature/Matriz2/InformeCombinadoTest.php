<?php

namespace Tests\Feature\Matriz2;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DocumentSeal;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\ReportGroup;
use App\Models\Study;
use App\Models\StudyType;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Matriz 2, renglones 14 y 25: combinar estudios de dos modalidades del mismo paciente bajo un solo
 * informe (caso oncológico) y dividirlos, con una interpretación vigente por estudio y servicio.
 */
class InformeCombinadoTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    /** Dos folios del mismo paciente: TC de tórax y PET-CT. */
    private function oncologyCase(): array
    {
        $medico = $this->user(UserRole::MEDICO);
        $ct = $this->service('TC de tórax');
        $pet = StudyType::create(['modality_id' => Modality::firstOrCreate(['code' => 'PT'], ['name' => 'PET'])->id,
            'name' => 'PET-CT cuerpo entero', 'is_interpretable' => true, 'active' => true]);
        $a = $this->study([$ct], $medico);
        $b = $this->study([$pet], $medico);
        $b->update(['patient_id' => $a->patient_id]);

        return compact('medico', 'ct', 'pet', 'a', 'b');
    }

    private function combine($user, Study $study, StudyType $type, array $members)
    {
        return $this->actingAs($user)->postJson(route('informes.groups.store', $study->id), [
            'study_type_id' => $type->id,
            'members' => array_map(fn ($m) => ['study_id' => $m[0]->id, 'study_type_id' => $m[1]->id], $members),
        ]);
    }

    public function test_combinar_informar_una_vez_y_firmar_para_los_dos_folios(): void
    {
        ['medico' => $m, 'ct' => $ct, 'pet' => $pet, 'a' => $a, 'b' => $b] = $this->oncologyCase();

        $this->actingAs($m)->getJson(route('informes.groups.show', $a->id).'?study_type_id='.$ct->id)
            ->assertOk()->assertJsonPath('group', null)->assertJsonPath('candidates.0.service', 'PET-CT cuerpo entero');
        $this->combine($m, $a, $ct, [[$b, $pet]])->assertCreated()->assertJsonPath('role', 'principal');
        $this->assertSame(1, AuditLog::where('action', 'REPORT_GROUP_CREATED')->count());

        // El miembro no se informa ni se firma por separado.
        $this->saveReport($m, $b, $pet, 'Intento por separado.')->assertSessionHasErrors('study_type_id');
        $this->actingAs($m)->getJson(route('informes.groups.show', $b->id).'?study_type_id='.$pet->id)->assertJsonPath('role', 'miembro');

        $this->saveReport($m, $a, $ct, 'Nódulo pulmonar de 14 mm con captación de FDG (SUV máx. 6.2).')->assertSessionHasNoErrors();
        $primary = $this->current($a, $ct);
        $html = app(InterpretationPdfService::class)->html($a->fresh(), collect([$primary]));
        $this->assertStringContainsString('Informe combinado con: Folio #'.$b->id, $html);

        $this->approveReport($m, $primary)->assertSessionHas('success');
        $copy = $this->current($b, $pet);
        $this->assertNotNull($copy);
        $this->assertSame($primary->id, (int) $copy->combined_from_id);
        $this->assertSame($primary->text, $copy->text);
        $this->assertSame(StudyStatus::APROBADO->value, (int) $copy->status);
        $this->assertSame(StudyStatus::APROBADO, $b->fresh()->status);
        $this->assertSame(StudyStatus::APROBADO, $a->fresh()->status);
        $this->assertTrue(DocumentSeal::where('sealable_type', Interpretation::class)->where('sealable_id', $copy->id)->exists());
        $this->assertSame(1, AuditLog::where('action', 'REPORT_GROUP_APPROVED_COPY')->count());
        // Una sola vigente por estudio y servicio.
        foreach ([[$a, $ct], [$b, $pet]] as [$s, $t]) {
            $this->assertSame(1, Interpretation::where('study_id', $s->id)->where('study_type_id', $t->id)->where('is_current', true)->count());
        }
        $html = app(InterpretationPdfService::class)->html($b->fresh(), collect([$copy]));
        $this->assertStringContainsString('Informe combinado con: Folio #'.$a->id, $html);
    }

    public function test_dividir_separa_y_lo_firmado_se_conserva(): void
    {
        ['medico' => $m, 'ct' => $ct, 'pet' => $pet, 'a' => $a, 'b' => $b] = $this->oncologyCase();
        $groupId = $this->combine($m, $a, $ct, [[$b, $pet]])->json('group.id');
        $group = ReportGroup::findOrFail($groupId);

        $this->actingAs($this->user(UserRole::TECNICO))->postJson(route('informes.groups.remove', $groupId), ['study_id' => $b->id, 'study_type_id' => $pet->id])->assertForbidden();
        $this->actingAs($this->user(UserRole::RADIOLOGO_RESIDENTE))->postJson(route('informes.groups.dissolve', $groupId))->assertForbidden();

        $this->actingAs($m)->postJson(route('informes.groups.remove', $groupId), ['study_id' => $b->id, 'study_type_id' => $pet->id])
            ->assertOk()->assertJsonPath('group', null);
        $this->assertNotNull($group->fresh()->dissolved_at, 'Sin miembros, la combinación se deshace');
        $this->assertSame(1, AuditLog::where('action', 'REPORT_GROUP_MEMBER_REMOVED')->count());
        $this->assertSame(1, AuditLog::where('action', 'REPORT_GROUP_DISSOLVED')->count());

        // Cada uno se informa por separado.
        $this->saveReport($m, $b, $pet, 'PET informado por separado.')->assertSessionHasNoErrors();
        $this->approveReport($m, $this->current($b, $pet))->assertSessionHas('success');
        $this->assertNull($this->current($a, $ct));
    }

    public function test_reglas_de_combinacion(): void
    {
        ['medico' => $m, 'ct' => $ct, 'pet' => $pet, 'a' => $a, 'b' => $b] = $this->oncologyCase();
        // Otro paciente: no se combina.
        $other = $this->study([$pet], $m);
        $other->update(['patient_id' => Patient::create(['first_name' => 'Otra', 'paternal_last_name' => 'Persona', 'birth_date' => '1980-01-01',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000001'])->id]);
        $this->combine($m, $a, $ct, [[$other, $pet]])->assertStatus(422);
        // Un servicio que no es del folio.
        $this->combine($m, $a, $ct, [[$b, $ct]])->assertStatus(422);
        // Ya firmado: no se combina.
        $this->saveReport($m, $b, $pet, 'Firmado antes.');
        $this->approveReport($m, $this->current($b, $pet));
        $this->combine($m, $a, $ct, [[$b, $pet]])->assertStatus(422);
        // Recepción y residente no combinan; nadie combina un estudio que no ve.
        $c = $this->study([$pet], $m);
        $c->update(['patient_id' => $a->patient_id]);
        $this->combine($this->user(UserRole::RECEPCION), $a, $ct, [[$c, $pet]])->assertForbidden();
        $this->combine($this->user(UserRole::RADIOLOGO_RESIDENTE), $a, $ct, [[$c, $pet]])->assertForbidden();
        $this->combine($this->user(UserRole::DOCTOR_EXTERNO), $a, $ct, [[$c, $pet]])->assertNotFound();
        // En una combinación a la vez.
        $this->combine($m, $a, $ct, [[$c, $pet]])->assertCreated();
        $d = $this->study([$ct], $m);
        $d->update(['patient_id' => $a->patient_id]);
        $this->combine($m, $d, $ct, [[$c, $pet]])->assertStatus(422);
        $this->assertSame(1, ReportGroup::count());
    }
}
