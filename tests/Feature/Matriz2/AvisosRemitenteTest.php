<?php

namespace Tests\Feature\Matriz2;

use App\Domain\Informes\ReferrerStatusEmails;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Mail\ReferrerStatusMail;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Matriz 2, renglón 33: correo automático al médico remitente con el estatus de sus estudios.
 * Apagado por omisión, con plantilla, solo datos indispensables y baja. Mail::fake: nada sale.
 */
class AvisosRemitenteTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Setting::flushCache();
    }

    private function enable(array $over = []): void
    {
        Setting::set(ReferrerStatusEmails::KEY, array_merge(ReferrerStatusEmails::DEFAULTS, ['enabled' => true, 'statuses' => [11, 1]], $over));
    }

    private function referred(Doctor $doctor, StudyStatus $status)
    {
        $study = $this->study([$this->service('Ultrasonido '.uniqid())]);
        $study->update(['doctor_id' => $doctor->id, 'status' => $status]);

        return $study;
    }

    public function test_apagado_por_omision_no_envia_nada(): void
    {
        $doctor = Doctor::create(['name' => 'Médico Remitente Ficticio', 'email' => 'remitente@test.local', 'active' => true]);
        $this->referred($doctor, StudyStatus::APROBADO);
        $this->artisan('informes:avisos-remitentes')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertFalse(ReferrerStatusEmails::enabled());
    }

    public function test_un_resumen_por_medico_sin_datos_clinicos_y_sin_repetir(): void
    {
        $this->enable(['subject' => 'Sus estudios', 'intro' => 'Texto de prueba de la plantilla.']);
        $doctor = Doctor::create(['name' => 'Médico Remitente Ficticio', 'email' => 'remitente@test.local', 'active' => true]);
        $sinCorreo = Doctor::create(['name' => 'Sin Correo', 'email' => null, 'active' => true]);
        $a = $this->referred($doctor, StudyStatus::APROBADO);
        $this->referred($doctor, StudyStatus::EN_PROCESO);
        $this->referred($doctor, StudyStatus::EN_REVISION); // estatus que no se avisa
        $this->referred($sinCorreo, StudyStatus::APROBADO);
        $medico = $this->user(UserRole::MEDICO);
        $service = $a->studyTypes()->first();
        $this->saveReport($medico, $a, $service, 'TEXTO CLÍNICO SECRETO del informe');

        $this->artisan('informes:avisos-remitentes')->assertSuccessful();
        Mail::assertSent(ReferrerStatusMail::class, 1);
        Mail::assertSent(ReferrerStatusMail::class, function (ReferrerStatusMail $mail) use ($a) {
            $html = $mail->render();
            $this->assertTrue($mail->hasTo('remitente@test.local'));
            $this->assertCount(2, $mail->rows);
            $this->assertStringContainsString('Texto de prueba de la plantilla.', $html);
            $this->assertStringContainsString('#'.$a->id, $html);
            $this->assertStringContainsString('P. F. P.', $html, 'Iniciales del paciente');
            $this->assertStringNotContainsString('Ficticio Prueba', $html, 'Sin nombre completo');
            $this->assertStringNotContainsString('SECRETO', $html, 'Sin el informe');
            $this->assertStringContainsString('/avisos-remitente/baja/', $html);
            $this->assertStringContainsString('Sus estudios', $mail->envelope()->subject);

            return true;
        });

        // No se repite el mismo estatus.
        $this->artisan('informes:avisos-remitentes')->assertSuccessful();
        Mail::assertSent(ReferrerStatusMail::class, 1);
        // Un estatus nuevo sí se avisa.
        $a->update(['status' => StudyStatus::EN_PROCESO]);
        $this->artisan('informes:avisos-remitentes');
        Mail::assertSent(ReferrerStatusMail::class, 2);
    }

    public function test_baja_con_enlace_firmado_y_confirmacion(): void
    {
        $this->enable();
        $doctor = Doctor::create(['name' => 'Médico Remitente Ficticio', 'email' => 'remitente@test.local', 'active' => true]);
        $url = URL::temporarySignedRoute('referrer.unsubscribe', now()->addDay(), ['doctor' => $doctor->id]);

        $this->get(route('referrer.unsubscribe', $doctor->id))->assertForbidden(); // sin firma
        $this->get($url)->assertOk()->assertSee('Darme de baja');
        $this->assertNull($doctor->fresh()->status_emails_opt_out_at, 'Abrir el enlace no da de baja');
        $this->post($url)->assertOk()->assertSee('Ya no recibirá avisos');
        $this->assertNotNull($doctor->fresh()->status_emails_opt_out_at);
        $this->assertSame(1, AuditLog::where('action', 'REFERRER_STATUS_EMAILS_OPT_OUT')->count());

        $this->referred($doctor, StudyStatus::APROBADO);
        $this->artisan('informes:avisos-remitentes');
        Mail::assertNothingSent();
    }

    public function test_solo_el_administrador_configura(): void
    {
        $payload = ['enabled' => true, 'subject' => 'Asunto', 'intro' => 'Texto', 'statuses' => [11], 'lookback_days' => 3];
        foreach ([UserRole::MEDICO, UserRole::ADMINISTRATIVO, UserRole::RECEPCION, UserRole::CAPTURISTA] as $role) {
            $this->actingAs($this->user($role))->put(route('informes.referrer-emails.update'), $payload)->assertForbidden();
        }
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->get(route('informes.referrer-emails'))->assertOk();
        $this->actingAs($admin)->put(route('informes.referrer-emails.update'), ['statuses' => [99]] + $payload)->assertSessionHasErrors('statuses.0');
        $this->actingAs($admin)->put(route('informes.referrer-emails.update'), $payload)->assertSessionHas('success');
        Setting::flushCache();
        $this->assertTrue(ReferrerStatusEmails::enabled());
        $this->assertSame(1, AuditLog::where('action', 'REFERRER_STATUS_EMAILS_CONFIG')->count());
    }
}
