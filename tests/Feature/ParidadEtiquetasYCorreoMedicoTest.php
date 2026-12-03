<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Mail\InterpretationResultMail;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 11 (PA-08): etiqueta del sobre y carátula del CD en PDF desde la Lista de
 * trabajo para estudios aprobados, y el correo al médico que envía además del paciente. Todo ficticio.
 */
class ParidadEtiquetasYCorreoMedicoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function approved(?Doctor $doctor = null): Study
    {
        $study = $this->studyIn($this->main, StudyStatus::APROBADO);
        $study->update(['doctor_id' => $doctor?->id]);
        Interpretation::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Reporte ficticio',
            'kind' => 'oficial', 'is_current' => true, 'version' => 1, 'status' => StudyStatus::APROBADO->value, 'approved_at' => now()]);

        return $study->fresh();
    }

    public function test_recepcion_imprime_la_etiqueta_del_sobre_y_la_caratula_del_cd(): void
    {
        $study = $this->approved();
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        foreach (['studies.label.envelope', 'studies.label.cd'] as $route) {
            $res = $this->actingAs($recepcion)->get(route($route, $study))->assertOk();
            $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        }
        $this->assertSame(2, AuditLog::where('action', 'STUDY_LABEL_PRINT')->where('study_id', $study->id)->count());
    }

    public function test_sin_reporte_aprobado_o_de_otra_sede_no_se_imprime(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $enProceso = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->actingAs($recepcion)->get(route('studies.label.envelope', $enProceso))->assertNotFound();

        $ajeno = $this->studyIn($this->other, StudyStatus::APROBADO);
        $this->actingAs($recepcion)->get(route('studies.label.cd', $ajeno))->assertForbidden();
        $this->actingAs($this->staff(UserRole::DOCTOR, $this->main))->get(route('studies.label.cd', $this->approved()))->assertForbidden();
    }

    public function test_el_correo_va_tambien_al_medico_que_envia(): void
    {
        Mail::fake();
        $doctor = Doctor::create(['name' => 'Médico Referente Ficticio', 'email' => 'referente@ejemplo.test', 'active' => true]);
        $study = $this->approved($doctor);
        $study->patient->update(['email' => 'paciente@ejemplo.test']);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->post(route('studies.deliver', $study->id), [
            'delivered_to' => 'Correo', 'channel' => 'email', 'notify_doctor' => true,
        ])->assertSessionHasNoErrors();

        Mail::assertSent(InterpretationResultMail::class, fn ($m) => $m->hasTo('paciente@ejemplo.test') && ! $m->toDoctor && $m->portalUrl);
        Mail::assertSent(InterpretationResultMail::class, fn ($m) => $m->hasTo('referente@ejemplo.test') && $m->toDoctor && $m->portalUrl === null);
        $log = AuditLog::where('action', 'RESULT_EMAIL_SENT')->firstOrFail();
        $this->assertSame(['paciente', 'medico'], array_keys($log->new_values));
    }

    public function test_solo_al_medico_y_sin_correo_registrado(): void
    {
        Mail::fake();
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $sinCorreo = Doctor::create(['name' => 'Médico sin correo', 'active' => true]);
        $study = $this->approved($sinCorreo);

        $this->actingAs($recepcion)->post(route('studies.deliver', $study->id), [
            'delivered_to' => 'Correo del médico', 'channel' => 'email', 'notify_patient' => false, 'notify_doctor' => true,
        ])->assertSessionHasErrors('error');
        Mail::assertNothingSent();

        $sinCorreo->update(['email' => 'medico@ejemplo.test']);
        $this->actingAs($recepcion)->post(route('studies.deliver', $study->id), [
            'delivered_to' => 'Correo del médico', 'channel' => 'email', 'notify_patient' => false, 'notify_doctor' => true,
        ])->assertSessionHasNoErrors();
        Mail::assertSent(InterpretationResultMail::class, 1);
        Mail::assertSent(InterpretationResultMail::class, fn ($m) => $m->hasTo('medico@ejemplo.test'));
    }

    public function test_paciente_sin_correo_el_aviso_es_texto_legible_y_no_json(): void
    {
        // BX-15: el aviso salía como `[ "El paciente no tiene correo registrado." ]`.
        Mail::fake();
        $study = $this->approved();
        $study->patient->update(['email' => null]);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->from('/main')->followingRedirects()
            ->post(route('studies.deliver', $study->id), ['delivered_to' => 'Correo del paciente', 'channel' => 'email'])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('errors.error', 'El paciente no tiene correo registrado.'));
        Mail::assertNothingSent();
    }

    public function test_el_correo_del_medico_se_rinde_sin_enlace_del_paciente(): void
    {
        $doctor = Doctor::create(['name' => 'Médico Referente Ficticio', 'email' => 'referente@ejemplo.test', 'active' => true]);
        $study = $this->approved($doctor);
        $html = (new InterpretationResultMail($study->interpretations()->first(), null, toDoctor: true))->render();

        $this->assertStringContainsString('Médico Referente Ficticio', $html);
        $this->assertStringNotContainsString('Ver mis resultados en línea', $html);
    }

    public function test_la_migracion_toma_el_correo_valido_de_los_datos_de_origen(): void
    {
        $valido = Doctor::create(['name' => 'Con correo', 'active' => true]);
        $invalido = Doctor::create(['name' => 'Correo roto', 'active' => true]);
        \Illuminate\Support\Facades\DB::table('doctors')->where('id', $valido->id)->update(['legacy_data' => json_encode(['email' => ' Medico@Ejemplo.test '])]);
        \Illuminate\Support\Facades\DB::table('doctors')->where('id', $invalido->id)->update(['legacy_data' => json_encode(['email' => 'sin-arroba'])]);

        (require database_path('migrations/2026_10_26_130000_add_email_to_doctors_table.php'))->up();

        $this->assertSame('medico@ejemplo.test', $valido->fresh()->email);
        $this->assertNull($invalido->fresh()->email);
    }
}
