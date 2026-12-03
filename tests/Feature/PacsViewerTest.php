<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\PatientUser;
use App\Models\PatientUserLink;
use App\Models\ResultToken;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Support\PacsViewerGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Visores con estudios ligados desde Orthanc: el del personal (sistema.) con expediente radiológico,
 * comparativos y miniaturas, y el del paciente (resultados.) por enlace HMAC atado al estudio, que cubre
 * todos sus StudyInstanceUID y nada más. Orthanc simulado; datos ficticios.
 */
class PacsViewerTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private StudyType $rm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('RM', 'Resonancia magnética de rodilla');
    }

    /** Paciente con dos estudios ligados (uno de ellos con dos StudyInstanceUID) y un paciente ajeno ligado. */
    private function linkedPatient(): array
    {
        $patient = $this->patient(['first_name' => 'Fernanda', 'paternal_last_name' => 'Ríos', 'maternal_last_name' => 'Mora']);
        $previo = $this->appStudy($patient, '2022-02-01', [$this->rm]);
        $actual = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->approvedReport($actual);
        $name = 'RIOS MORA^FERNANDA';
        $this->orthancStudy(['uid' => '1.2.826.0.3.1', 'patient_id' => (string) $patient->id, 'name' => $name, 'date' => '20220201']);
        $this->orthancStudy(['uid' => '1.2.826.0.3.2', 'patient_id' => (string) $patient->id, 'name' => $name, 'date' => '20230510', 'description' => 'RODILLA']);
        $this->orthancStudy(['uid' => '1.2.826.0.3.3', 'patient_id' => (string) $patient->id, 'name' => $name, 'date' => '20230510', 'description' => 'RODILLA (serie extra)']);

        $ajeno = $this->patient(['first_name' => 'Gerardo', 'paternal_last_name' => 'Luna', 'maternal_last_name' => 'Paz']);
        $deAjeno = $this->appStudy($ajeno, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.3.9', 'patient_id' => (string) $ajeno->id, 'name' => 'LUNA PAZ^GERARDO', 'date' => '20230510']);

        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $this->assertSame(['1.2.826.0.3.2', '1.2.826.0.3.3'], $actual->fresh()->pacsUids());

        return [$patient, $previo->fresh(), $actual->fresh(), $deAjeno->fresh()];
    }

    // ── Personal (sistema.<dominio>) ─────────────────────────────────────

    public function test_ver_imagenes_del_personal_abre_todos_los_uid_del_estudio_con_bitacora(): void
    {
        [$patient, , $actual] = $this->linkedPatient();
        $this->actingAs($this->staff(UserRole::MEDICO));

        $this->getJson("/imagenes/estudios/{$actual->id}")->assertOk()
            ->assertJsonPath('uids', ['1.2.826.0.3.2', '1.2.826.0.3.3'])
            ->assertJsonPath('patient_pacs_count', 3)
            ->assertJsonPath('matched_by_name', false)
            ->assertJsonPath('expediente_url', route('imagenes.expediente', ['patient' => $patient->id, 'estudio' => $actual->id]));

        $this->get("/imagenes/estudios/{$actual->id}/ver")
            ->assertRedirect('/ohif/viewer?StudyInstanceUIDs='.rawurlencode('1.2.826.0.3.2,1.2.826.0.3.3'));
        $this->assertDatabaseHas('audit_log', ['action' => 'STAFF_IMAGES_VIEW', 'study_id' => $actual->id, 'patient_id' => $patient->id]);
    }

    public function test_expediente_radiologico_con_miniaturas_y_comparativo_del_mismo_paciente(): void
    {
        [$patient, $previo, $actual, $deAjeno] = $this->linkedPatient();
        $this->actingAs($this->staff(UserRole::TECNICO));

        $this->get("/imagenes/expediente/{$patient->id}?estudio={$actual->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('PacsExpediente')
                ->has('entries', 3)
                ->where('entries.0.uid', '1.2.826.0.3.3') // lo más reciente primero
                ->where('entries.2.uid', '1.2.826.0.3.1')
                ->where('entries.2.studies.0.id', $previo->id)
                ->where('highlightStudyId', $actual->id));
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_EXPEDIENTE_VIEW', 'patient_id' => $patient->id]);

        // Comparar el actual con el previo: un solo visor con los dos.
        $this->get("/imagenes/expediente/{$patient->id}/abrir?uids=1.2.826.0.3.2,1.2.826.0.3.1")
            ->assertRedirect('/ohif/viewer?StudyInstanceUIDs='.rawurlencode('1.2.826.0.3.2,1.2.826.0.3.1'));
        // Un estudio de otro paciente no entra en el comparativo; más de 4, tampoco.
        $this->get("/imagenes/expediente/{$patient->id}/abrir?uids=1.2.826.0.3.2,1.2.826.0.3.9")->assertForbidden();
        $this->get("/imagenes/expediente/{$patient->id}/abrir?uids=1.1,1.2,1.3,1.4,1.5")->assertStatus(422);

        // Miniatura: Orthanc la reescala; la app la sirve privada.
        $pacs = PacsStudy::where('study_instance_uid', '1.2.826.0.3.2')->sole();
        $thumb = $this->get("/imagenes/miniatura/{$pacs->id}")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringStartsWith("\xFF\xD8\xFF", $thumb->getContent());
        $this->assertStringContainsString('private', (string) $thumb->headers->get('Cache-Control'));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/rendered') && str_contains($r->url(), 'width=320'));
    }

    public function test_dependencia_y_medico_referente_no_ven_el_pacs(): void
    {
        [, , $actual] = $this->linkedPatient();

        foreach ([UserRole::DEPENDENCIA, UserRole::DOCTOR] as $role) {
            $this->actingAs($this->staff($role));
            $this->getJson("/imagenes/estudios/{$actual->id}")->assertForbidden();
            $this->get("/imagenes/estudios/{$actual->id}/ver")->assertForbidden();
            $this->getJson('/api/dicomweb/studies/1.2.826.0.3.2/metadata')->assertForbidden();
            $this->getJson('/api/dicomweb/studies?PatientID=1')->assertForbidden();
        }
    }

    public function test_proxy_reescribe_bulkdata_al_mismo_host_y_lo_sirve_con_control_de_acceso(): void
    {
        $this->linkedPatient();
        $this->actingAs($this->staff(UserRole::MEDICO));

        $meta = $this->getJson('http://sistema.centro.test/api/dicomweb/studies/1.2.826.0.3.2/metadata')->assertOk();
        $uri = $meta->json('0.00420011.BulkDataURI');
        $this->assertSame('http://sistema.centro.test/api/dicomweb/studies/1.2.826.0.3.2/series/1.2/instances/1.2.3/bulk/00420011', $uri);
        $this->assertStringNotContainsString('8042', $meta->getContent());

        $pdf = $this->get('/api/dicomweb/studies/1.2.826.0.3.2/series/1.2/instances/1.2.3/bulk/00420011')->assertOk();
        $this->assertSame('%PDF-ficticio', $pdf->streamedContent());
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    public function test_el_documento_del_visor_lleva_aislamiento_de_origen_solo_si_se_enciende(): void
    {
        $this->actingAs($this->staff(UserRole::MEDICO));

        // Apagado (por defecto, hasta aplicar nginx): sin COOP/COEP, los workers cargan como hoy.
        $this->get('/ohif/viewer?StudyInstanceUIDs=1.2.3')->assertOk()->assertHeaderMissing('Cross-Origin-Embedder-Policy');

        config(['services.pacs.viewer_isolation' => true]);
        $this->get('/ohif/viewer?StudyInstanceUIDs=1.2.3')->assertOk()
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Embedder-Policy', 'require-corp');
    }

    public function test_el_documento_del_visor_lleva_su_propia_csp_y_no_la_de_la_app(): void
    {
        $this->actingAs($this->staff(UserRole::MEDICO));

        $response = $this->get('/ohif/viewer?StudyInstanceUIDs=1.2.3')->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy');

        $this->assertCount(1, $response->headers->all('content-security-policy'));
        $this->assertStringContainsString("'wasm-unsafe-eval'", $csp);
        $this->assertStringContainsString("worker-src 'self' blob:", $csp);
        $this->assertStringNotContainsString("'nonce-", $csp, 'no es la política de la app');
    }

    // ── Paciente (resultados.<dominio>) ──────────────────────────────────

    public function test_enlace_hmac_cubre_todos_los_uid_de_su_estudio_y_nada_mas(): void
    {
        [, $previo, $actual] = $this->linkedPatient();
        $token = ResultToken::issueFor($actual);
        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));
        $session = $this->app['session.store']->getId();
        $this->withCookie(config('session.cookie'), $session);

        $toValidator = $this->get(route('results.images', $actual->id))->assertRedirect();
        $toViewer = $this->get($toValidator->headers->get('Location'))
            ->assertRedirect('/ohif/viewer?StudyInstanceUIDs='.rawurlencode('1.2.826.0.3.2,1.2.826.0.3.3'));
        $grant = collect($toViewer->headers->getCookies())->first(fn ($c) => $c->getName() === PacsViewerGrant::COOKIE)->getValue();
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);

        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.2/metadata')->assertOk();
        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.3/series')->assertOk();
        $this->getJson('/api/dicomweb/studies?StudyInstanceUID=1.2.826.0.3.2,1.2.826.0.3.3')->assertOk();
        // Su estudio previo (otro folio), el de otro paciente y listar el PACS: 403.
        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.1/metadata')->assertForbidden();
        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.9/metadata')->assertForbidden();
        $this->getJson('/api/dicomweb/studies?PatientID='.$actual->patient_id)->assertForbidden();
        // El personal de la app (sistema.) tampoco se abre con esta cookie: no hay listados.
        $this->getJson('/imagenes/estudios/'.$actual->id)->assertUnauthorized();

        // Si el personal quita una de las ligas en la bandeja, el permiso deja de valer al instante.
        $extra = PacsStudy::where('study_instance_uid', '1.2.826.0.3.3')->sole();
        $this->actingAs($this->staff(UserRole::ADMIN))->post("/imagenes/revision/{$extra->id}/reasignar", ['study_id' => $previo->id]);
        auth('web')->logout();
        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.2/metadata')->assertUnauthorized();
    }

    public function test_hmac_vencido_da_401_y_el_paciente_con_cuenta_ve_sus_uid_ligados(): void
    {
        [$patient, , $actual, $deAjeno] = $this->linkedPatient();

        $grants = app(PacsViewerGrant::class);
        $grant = $grants->issue($actual->id, '1.2.826.0.3.2', 'sesion-vieja', null, ['1.2.826.0.3.2', '1.2.826.0.3.3']);
        $this->travel(31)->minutes();
        $this->assertNull($grants->verify($grant, 'sesion-vieja'));
        $this->travelBack();

        $account = PatientUser::create(['name' => 'Cuenta ficticia']);
        PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $patient->id, 'relationship' => 'self', 'consent_at' => now()]);
        $this->actingAs($account, 'patient');
        // El UID ligado que no es el principal también es suyo.
        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.3/metadata')->assertOk();
        $this->getJson('/api/dicomweb/studies/1.2.826.0.3.9/metadata')->assertForbidden();
        $this->get(route('results.images', $deAjeno->id))->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', 'STAFF_IMAGES_VIEW')->count());
    }
}
