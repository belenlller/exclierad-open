<?php

namespace Tests\Feature;

use App\Domain\Illustration\Services\IllustrationService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ConsentForm;
use App\Models\Study;
use App\Support\StudyAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBiopsyCases;
use Tests\TestCase;

/**
 * Consentimientos: quién puede generarlos y marcarlos firmados.
 *
 * El hueco que se cierra (2026-11-20): POST /consents/{id}/sign solo pedía `ver-interpretaciones`, así
 * que cualquier perfil con ese permiso —la capturista, por ejemplo— marcaba firmado el consentimiento
 * de CUALQUIER estudio con solo cambiar el id, incluido el de la ilustración para paciente, que es el
 * candado de ese módulo. POST /studies/{id}/consents tenía el mismo hueco al crear.
 */
class ConsentAuthorizationTest extends TestCase
{
    use BuildsBiopsyCases;
    use RefreshDatabase;

    private function study(?Branch $branch = null, ?int $radiologistId = null): Study
    {
        $study = $this->biopsyStudy($branch, interventional: false);
        $study->update(['radiologist_id' => $radiologistId]);

        return $study;
    }

    private function consent(Study $study, string $type = 'procedimiento'): ConsentForm
    {
        return ConsentForm::create([
            'patient_id' => $study->patient_id, 'study_id' => $study->id, 'type' => $type,
            'content' => 'Consentimiento ficticio pendiente de firma.',
        ]);
    }

    private function sign($user, ConsentForm $c)
    {
        return $this->actingAs($user)->post("/consents/{$c->id}/sign", ['witness' => 'Testigo Ficticio']);
    }

    // ── Firmar desde la pestaña genérica ─────────────────────────────────────

    public function test_la_capturista_y_dependencia_no_marcan_firmado_un_consentimiento(): void
    {
        $c = $this->consent($this->study());

        $this->sign($this->user(UserRole::CAPTURISTA), $c)->assertForbidden();
        $this->sign($this->user(UserRole::DEPENDENCIA), $c)->assertForbidden();

        $this->assertNull($c->fresh()->signed_at);
        $this->assertDatabaseMissing('audit_log', ['action' => 'CONSENT_SIGNED']);
    }

    public function test_un_consentimiento_de_otra_unidad_no_se_firma_cambiando_el_id(): void
    {
        $otra = Branch::create(['name' => 'Otra sucursal de prueba']);
        $ajeno = $this->consent($this->study($otra));

        $this->sign($this->user(UserRole::TECNICO), $ajeno)->assertForbidden();
        $this->sign($this->user(UserRole::ADMINISTRATIVO), $ajeno)->assertForbidden();
        $this->assertNull($ajeno->fresh()->signed_at);

        // Un id que no existe: 404.
        $this->actingAs($this->user(UserRole::TECNICO))->post('/consents/999999/sign')->assertNotFound();
    }

    public function test_el_radiologo_solo_firma_en_los_estudios_que_tiene_asignados(): void
    {
        // En exclierad-2.0 el radiólogo que solo ve sus asignados es el médico externo (el de planta ve todos).
        $asignado = $this->user(UserRole::DOCTOR_EXTERNO);
        $c = $this->consent($this->study(null, $asignado->id));

        $this->sign($this->user(UserRole::DOCTOR_EXTERNO), $c)->assertForbidden();
        $this->assertNull($c->fresh()->signed_at);

        $this->sign($asignado, $c)->assertRedirect();
        $this->assertNotNull($c->fresh()->signed_at);
    }

    public function test_el_flujo_legitimo_sigue_funcionando(): void
    {
        $c = $this->consent($this->study());

        $this->sign($this->user(UserRole::TECNICO), $c)->assertRedirect()->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertNotNull($c->signed_at);
        $this->assertSame('Testigo Ficticio', $c->witness);
        $this->assertDatabaseHas('audit_log', ['action' => 'CONSENT_SIGNED', 'study_id' => $c->study_id]);

        // El admin alcanza cualquier unidad.
        $otra = $this->consent($this->study(Branch::create(['name' => 'Otra sucursal de prueba'])));
        $this->sign($this->user(UserRole::ADMIN), $otra)->assertRedirect();
        $this->assertNotNull($otra->fresh()->signed_at);
    }

    public function test_el_consentimiento_de_ilustracion_solo_se_firma_en_su_modulo(): void
    {
        $c = $this->consent($this->study(), IllustrationService::CONSENT_TYPE);

        // Ni siquiera el admin lo firma por la ruta genérica: su candado vive en el módulo.
        $this->sign($this->user(UserRole::ADMIN), $c)->assertForbidden();
        $this->sign($this->user(UserRole::TECNICO), $c)->assertForbidden();
        $this->assertNull($c->fresh()->signed_at);
    }

    public function test_el_consentimiento_de_biopsia_pide_el_permiso_del_modulo(): void
    {
        $c = $this->consent($this->study(), 'biopsia');

        // El residente ve la bandeja (y todos los procedimientos) pero no participa del caso de biopsia.
        $this->sign($this->user(UserRole::RADIOLOGO_RESIDENTE), $c)->assertForbidden();
        $this->assertNull($c->fresh()->signed_at);

        $this->sign($this->user(UserRole::ADMINISTRATIVO), $c)->assertRedirect();
        $this->assertNotNull($c->fresh()->signed_at);
    }

    // ── Generar desde la pestaña genérica ────────────────────────────────────

    public function test_generar_pide_el_estudio_al_alcance_y_el_tipo_permitido(): void
    {
        $study = $this->study();
        $payload = ['type' => 'procedimiento', 'content' => 'Texto ficticio.'];

        // Otra unidad: 403.
        $this->actingAs($this->user(UserRole::TECNICO, Branch::create(['name' => 'Otra sucursal de prueba'])))
            ->post("/studies/{$study->id}/consents", $payload)->assertForbidden();
        // Radiólogo externo no asignado: 403.
        $this->actingAs($this->user(UserRole::DOCTOR_EXTERNO))->post("/studies/{$study->id}/consents", $payload)->assertForbidden();
        // Biopsia por un perfil sin el permiso del módulo: 403.
        $this->actingAs($this->user(UserRole::RADIOLOGO_RESIDENTE))
            ->post("/studies/{$study->id}/consents", ['type' => 'biopsia', 'content' => 'x'])->assertForbidden();
        // El de ilustración no se crea con texto libre: ni está entre los tipos genéricos.
        $this->actingAs($this->user(UserRole::ADMIN))
            ->post("/studies/{$study->id}/consents", ['type' => IllustrationService::CONSENT_TYPE, 'content' => 'x'])
            ->assertSessionHasErrors('type');
        $this->assertSame(0, ConsentForm::count());

        // Cuenta externa (dependencia): en exclierad-2.0 no escribe nada (CuentaExternaSoloConsulta).
        $this->actingAs($this->user(UserRole::DEPENDENCIA))->post("/studies/{$study->id}/consents", $payload)->assertForbidden();
        // En exclierad-2.0 la capturista ya no entra a Procedimientos.
        $this->actingAs($this->user(UserRole::CAPTURISTA))->post("/studies/{$study->id}/consents", $payload)->assertForbidden();
        $this->assertSame(0, ConsentForm::count());

        // Legítimo: el técnico de la unidad y el médico lo generan.
        $this->actingAs($this->user(UserRole::TECNICO))->post("/studies/{$study->id}/consents", $payload)->assertRedirect();
        $this->actingAs($this->user(UserRole::MEDICO))->post("/studies/{$study->id}/consents", $payload)->assertRedirect();
        $this->assertSame(2, ConsentForm::where('study_id', $study->id)->whereNull('signed_at')->count());
    }

    public function test_el_alcance_comun_respeta_las_cuentas_externas(): void
    {
        // AccountScope (exclierad-2.0): la dependencia solo alcanza los estudios de su convenio.
        $study = $this->study();
        $dep = $this->user(UserRole::DEPENDENCIA);
        $this->assertFalse(StudyAccess::canAttend($dep, $study), 'Sin convenio asignado no alcanza ninguno.');
        $dep->forceFill(['payer_id' => $study->payer_id])->save();
        $this->assertTrue(StudyAccess::canAttend($dep->fresh(), $study));
    }

    // ── Rutas gemelas de Biopsias ────────────────────────────────────────────

    public function test_en_biopsias_la_capturista_no_firma_y_otra_unidad_no_alcanza(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->biopsyStudy();
        $this->actingAs($medico)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure())->assertSessionHasNoErrors();

        // En exclierad-2.0 la capturista ya no participa de Biopsias: ni genera ni firma.
        $this->actingAs($this->user(UserRole::CAPTURISTA))->post(route('biopsias.consent.store', $study->id))->assertForbidden();
        $this->actingAs($medico)->post(route('biopsias.consent.store', $study->id))->assertSessionHasNoErrors();
        $consent = ConsentForm::where('study_id', $study->id)->where('type', 'biopsia')->sole();

        $this->actingAs($this->user(UserRole::CAPTURISTA))
            ->post(route('biopsias.consent.sign', [$study->id, $consent->id]))->assertForbidden();
        $otra = Branch::create(['name' => 'Otra sucursal de prueba']);
        $this->actingAs($this->user(UserRole::RECEPCION, $otra))
            ->post(route('biopsias.consent.sign', [$study->id, $consent->id]))->assertNotFound();
        // Un consentimiento de OTRO estudio por la ruta de este: 404.
        $ajeno = $this->consent($this->biopsyStudy(), 'biopsia');
        $this->actingAs($medico)->post(route('biopsias.consent.sign', [$study->id, $ajeno->id]))->assertNotFound();
        $this->assertNull($consent->fresh()->signed_at);
        $this->assertNull($ajeno->fresh()->signed_at);

        // Legítimo: el médico lo firma.
        $this->actingAs($medico)->post(route('biopsias.consent.sign', [$study->id, $consent->id]), ['witness' => 'Testigo'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($consent->fresh()->signed_at);
    }

    // ── Lo que ve la pantalla ────────────────────────────────────────────────

    public function test_la_bandeja_solo_ofrece_firmar_lo_que_el_perfil_puede(): void
    {
        $perm = fn ($role) => $this->actingAs($this->user($role))->get('/interpretations')
            ->assertOk()->viewData('page')['props']['consentPermissions'];

        // Dependencia: consulta, no edita (ni firma).
        $dep = $perm(UserRole::DEPENDENCIA);
        $this->assertFalse($dep['procedimiento']['sign']);
        $this->assertFalse($dep[IllustrationService::CONSENT_TYPE]['sign']);

        $tec = $perm(UserRole::TECNICO);
        $this->assertTrue($tec['procedimiento']['sign']);
        $this->assertTrue($tec['biopsia']['sign']);
        $this->assertFalse($tec[IllustrationService::CONSENT_TYPE]['sign']);

        $this->assertFalse($perm(UserRole::RADIOLOGO_RESIDENTE)['biopsia']['create']);
    }
}
