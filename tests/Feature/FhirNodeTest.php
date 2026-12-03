<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\FhirAccessToken;
use App\Models\FhirAuditEntry;
use App\Models\FhirClient;
use App\Models\FhirConsent;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientAntecedent;
use App\Models\Setting;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Nodo FHIR R4 (docs/NODO_FHIR.md): client_credentials, Patient por CURP verificada,
 * DiagnosticReport / ImagingStudy / ServiceRequest, consentimiento (demo y estricto), puerta de emergencia,
 * 404 uniforme, límite por cliente, cabeceras privadas, enlaces firmados y proxy DICOMweb con UID explícito.
 * Todo con datos ficticios (CURP con estructura válida, no de una persona real).
 */
class FhirNodeTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private const CURP = 'FIMD930620MCHRNN03';

    private const HOST = 'nodo-demo.exclie.test';

    private FhirClient $client;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        config(['fhir.enabled' => true, 'fhir.consent_mode' => 'demo', 'fhir.rate_limit_per_minute' => 60]);
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        [$this->client, $this->secret] = $this->newClient('Exclie EMR demo');
    }

    // ── Ayudas ──────────────────────────────────────────────────────────────

    private function newClient(string $name, array $attrs = []): array
    {
        $secret = FhirClient::newSecret();
        $client = new FhirClient(['name' => $name, 'client_id' => FhirClient::newClientId()] + $attrs);
        $client->setSecret($secret);
        $client->save();

        return [$client, $secret];
    }

    private function url(string $path): string
    {
        return 'http://'.self::HOST.'/fhir/r4/'.ltrim($path, '/');
    }

    private function token(?FhirClient $client = null, ?string $secret = null): string
    {
        $client ??= $this->client;
        $resp = $this->withHeaders(['Authorization' => 'Basic '.base64_encode($client->client_id.':'.($secret ?? $this->secret))])
            ->post($this->url('oauth/token'), ['grant_type' => 'client_credentials']);
        $resp->assertOk();
        $this->flushHeaders();

        return (string) $resp->json('access_token');
    }

    private function fhirGet(string $path, string $token, array $headers = ['X-Exclie-Consent' => 'demo-consent-1']): TestResponse
    {
        $resp = $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/fhir+json'] + $headers)->get($this->url($path));
        $this->flushHeaders();

        return $resp;
    }

    private function verifiedPatient(array $attrs = []): Patient
    {
        return $this->patient($attrs + [
            'first_name' => 'Daniela',
            'paternal_last_name' => 'Fierro',
            'maternal_last_name' => 'Mendoza',
            'birth_date' => '1993-06-20',
            'curp' => self::CURP,
            'curp_verified_at' => now(),
        ]);
    }

    private function patientRef(string $token): string
    {
        return (string) $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $token)->assertOk()->json('entry.0.resource.id');
    }

    private function assertPrivate(TestResponse $resp): void
    {
        $this->assertStringContainsString('no-store', (string) $resp->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $resp->headers->get('X-Robots-Tag'));
    }

    private function assertOutcome(TestResponse $resp, int $status, string $code): void
    {
        $resp->assertStatus($status)->assertJsonPath('resourceType', 'OperationOutcome')->assertJsonPath('issue.0.code', $code);
        $this->assertPrivate($resp);
    }

    // ── Bandera, metadata y cabeceras ───────────────────────────────────────

    public function test_apagado_por_omision_todo_es_404(): void
    {
        config(['fhir.enabled' => false]);

        $this->assertOutcome($this->get($this->url('metadata')), 404, 'not-found');
        $this->assertOutcome($this->post($this->url('oauth/token'), ['grant_type' => 'client_credentials']), 404, 'not-found');
    }

    public function test_metadata_sin_token_publica_lo_que_soporta(): void
    {
        $resp = $this->get($this->url('metadata'))->assertOk()
            ->assertJsonPath('resourceType', 'CapabilityStatement')
            ->assertJsonPath('fhirVersion', '4.0.1')
            ->assertJsonPath('meta.source', 'https://'.self::HOST);
        $this->assertStringStartsWith('application/fhir+json', (string) $resp->headers->get('Content-Type'));
        $this->assertPrivate($resp);
        $types = collect($resp->json('rest.0.resource'))->pluck('type')->all();
        $this->assertContains('Patient', $types);
        $this->assertContains('ImagingStudy', $types);
        $this->assertStringContainsString('demo-', (string) $resp->json('rest.0.documentation'));
    }

    public function test_una_ruta_desconocida_es_operationoutcome_404(): void
    {
        $this->assertOutcome($this->get($this->url('Practitioner')), 404, 'not-found');
        $this->assertOutcome($this->get($this->url('Patient/123')), 404, 'not-found');
    }

    // ── Token client_credentials ────────────────────────────────────────────

    public function test_token_por_basic_y_por_cuerpo_y_solo_se_guarda_su_hash(): void
    {
        $basic = $this->token();
        $this->assertSame(64, strlen($basic));

        $resp = $this->post($this->url('oauth/token'), [
            'grant_type' => 'client_credentials', 'client_id' => $this->client->client_id, 'client_secret' => $this->secret,
        ])->assertOk()->assertJsonPath('token_type', 'Bearer')->assertJsonPath('expires_in', 900)->assertJsonPath('scope', 'system/*.read');
        $this->assertPrivate($resp);

        $this->assertDatabaseMissing('fhir_access_tokens', ['token_hash' => $basic]);
        $this->assertDatabaseHas('fhir_access_tokens', ['token_hash' => hash('sha256', $basic)]);
        $this->assertNotSame($this->secret, $this->client->fresh()->secret_hash);
    }

    public function test_token_rechaza_secreto_malo_grant_ajeno_cliente_deshabilitado_e_ip_no_permitida(): void
    {
        $this->post($this->url('oauth/token'), ['grant_type' => 'client_credentials', 'client_id' => $this->client->client_id, 'client_secret' => 'otro'])
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->post($this->url('oauth/token'), ['grant_type' => 'password', 'client_id' => $this->client->client_id, 'client_secret' => $this->secret])
            ->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');

        [$off, $offSecret] = $this->newClient('Cliente apagado', ['disabled_at' => now()]);
        $this->post($this->url('oauth/token'), ['grant_type' => 'client_credentials', 'client_id' => $off->client_id, 'client_secret' => $offSecret])
            ->assertStatus(401);

        [$ipOnly, $ipSecret] = $this->newClient('Cliente con IP', ['allowed_ips' => ['203.0.113.10']]);
        $this->post($this->url('oauth/token'), ['grant_type' => 'client_credentials', 'client_id' => $ipOnly->client_id, 'client_secret' => $ipSecret])
            ->assertStatus(401);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->post($this->url('oauth/token'), ['grant_type' => 'client_credentials', 'client_id' => $ipOnly->client_id, 'client_secret' => $ipSecret])
            ->assertOk();

        $this->assertSame(3, FhirAuditEntry::where('operation', 'token')->where('status', 401)->count());
    }

    public function test_el_token_vence_a_los_15_minutos_y_deshabilitar_lo_corta(): void
    {
        $this->verifiedPatient();
        $token = $this->token();
        $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $token)->assertOk();

        $this->travel(16)->minutes();
        $this->assertOutcome($this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $token), 401, 'login');

        $this->travelBack();
        $fresh = $this->token();
        $this->client->update(['disabled_at' => now()]);
        $this->assertOutcome($this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $fresh), 401, 'login');
        $this->assertOutcome($this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, 'no-es-un-token'), 401, 'login');
    }

    // ── Patient por CURP y 404 uniforme ─────────────────────────────────────

    public function test_patient_por_curp_verificada_con_consentimiento_demo(): void
    {
        $patient = $this->verifiedPatient();
        $resp = $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $this->token())->assertOk()
            ->assertJsonPath('resourceType', 'Bundle')->assertJsonPath('type', 'searchset')->assertJsonPath('total', 1)
            ->assertJsonPath('entry.0.resource.resourceType', 'Patient')
            ->assertJsonPath('entry.0.resource.identifier.0.system', 'http://www.renapo.gob.mx/curp')
            ->assertJsonPath('entry.0.resource.identifier.0.value', self::CURP)
            ->assertJsonPath('entry.0.resource.gender', 'female')
            ->assertJsonPath('entry.0.resource.birthDate', '1993-06-20')
            ->assertJsonPath('entry.0.resource.meta.source', 'https://'.self::HOST);
        $this->assertPrivate($resp);

        $id = (string) $resp->json('entry.0.resource.id');
        $this->assertNotSame((string) $patient->id, $id, 'El id es opaco, nunca el interno.');
        $this->assertMatchesRegularExpression('/^p[0-9a-f]{31}$/', $id);
        $this->assertDatabaseHas('fhir_audit_log', ['resource' => 'Patient', 'patient_id' => $patient->id, 'consent_ref' => 'demo-consent-1', 'status' => 200]);
    }

    public function test_no_existe_sin_consentimiento_y_curp_sin_verificar_responden_igual(): void
    {
        $this->verifiedPatient();
        $this->patient(['first_name' => 'Otra', 'curp' => 'OOVR650902HCHCLM05', 'curp_verified_at' => null]);
        $token = $this->token();

        $noExiste = $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|CABI971205MCHRRT08', $token);
        $sinConsent = $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $token, []);
        $noDemo = $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $token, ['X-Exclie-Consent' => 'consent-real-no-registrado']);
        $sinVerificar = $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|OOVR650902HCHCLM05', $token);

        foreach ([$noExiste, $sinConsent, $noDemo, $sinVerificar] as $resp) {
            $this->assertOutcome($resp, 404, 'not-found');
        }
        $this->assertSame($noExiste->getContent(), $sinConsent->getContent());
        $this->assertSame($noExiste->getContent(), $sinVerificar->getContent());
        $this->assertSame($noExiste->getContent(), $noDemo->getContent());
    }

    public function test_nunca_busca_por_nombre_y_exige_el_sistema_de_la_curp(): void
    {
        $this->verifiedPatient();
        $token = $this->token();

        $this->assertOutcome($this->fhirGet('Patient?name=Daniela', $token), 400, 'not-supported');
        $this->assertOutcome($this->fhirGet('Patient?identifier='.self::CURP, $token), 400, 'invalid');
        $this->assertOutcome($this->fhirGet('Patient?identifier=urn:otro|'.self::CURP, $token), 400, 'invalid');
        $this->fhirGet('Patient?identifier=urn:oid:2.16.840.1.113883.4.629|'.self::CURP, $token)->assertOk();
    }

    public function test_modo_estricto_solo_consentimientos_registrados_vigentes_y_del_cliente(): void
    {
        config(['fhir.consent_mode' => 'strict']);
        $patient = $this->verifiedPatient();
        [$otro] = $this->newClient('Otro consumidor');
        $token = $this->token();
        $q = 'Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP;

        $this->assertOutcome($this->fhirGet($q, $token, ['X-Exclie-Consent' => 'demo-x']), 404, 'not-found');

        FhirConsent::create(['patient_id' => $patient->id, 'fhir_client_id' => $otro->id, 'consent_ref' => 'c-otro', 'granted_at' => now()]);
        $this->assertOutcome($this->fhirGet($q, $token, ['X-Exclie-Consent' => 'c-otro']), 404, 'not-found');

        $mine = FhirConsent::create(['patient_id' => $patient->id, 'fhir_client_id' => $this->client->id, 'consent_ref' => 'c-123', 'granted_at' => now()]);
        $this->fhirGet($q, $token, ['X-Exclie-Consent' => 'c-123'])->assertOk()->assertJsonPath('total', 1);

        $mine->update(['revoked_at' => now()]);
        $this->assertOutcome($this->fhirGet($q, $token, ['X-Exclie-Consent' => 'c-123']), 404, 'not-found');

        FhirConsent::create(['patient_id' => $patient->id, 'fhir_client_id' => null, 'consent_ref' => 'c-todos', 'granted_at' => now(), 'expires_at' => now()->addDay()]);
        $this->fhirGet($q, $token, ['X-Exclie-Consent' => 'c-todos'])->assertOk();
        $this->travel(2)->days();
        $token = $this->token();
        $this->assertOutcome($this->fhirGet($q, $token, ['X-Exclie-Consent' => 'c-todos']), 404, 'not-found');
    }

    // ── Recursos del paciente ───────────────────────────────────────────────

    public function test_diagnostic_report_con_pdf_firmado_de_15_minutos(): void
    {
        $patient = $this->verifiedPatient();
        $study = $this->study($patient, ['study_date' => now()->subDays(3)]);
        $this->approvedReport($study);
        $this->study($patient, ['status' => StudyStatus::EN_PROCESO]); // sin informe: no sale
        $token = $this->token();
        $ref = $this->patientRef($token);

        $resp = $this->fhirGet('DiagnosticReport?patient='.$ref, $token)->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('entry.0.resource.resourceType', 'DiagnosticReport')
            ->assertJsonPath('entry.0.resource.status', 'final')
            ->assertJsonPath('entry.0.resource.subject.reference', 'Patient/'.$ref)
            ->assertJsonPath('entry.0.resource.conclusion', 'Estudio normal (ficticio).')
            ->assertJsonPath('entry.0.resource.presentedForm.0.contentType', 'application/pdf');

        $pdfUrl = (string) $resp->json('entry.0.resource.presentedForm.0.url');
        $this->assertStringStartsWith('https://'.self::HOST.'/fhir/r4/informes/'.$study->id.'/pdf?', $pdfUrl);
        $path = substr($pdfUrl, strlen('https://'.self::HOST));

        $pdf = $this->get('http://'.self::HOST.$path)->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertPrivate($pdf);
        $this->assertDatabaseHas('fhir_audit_log', ['operation' => 'pdf', 'patient_id' => $patient->id, 'status' => 200, 'fhir_client_id' => $this->client->id]);

        $this->assertOutcome($this->get('http://'.self::HOST.$path.'x'), 403, 'forbidden');
        // El mismo enlace en OTRO centro (mismo código y APP_KEY, otra base): no abre nada.
        $this->assertOutcome($this->get('http://otro-centro.exclie.test'.$path), 404, 'not-found');
        $this->travel(16)->minutes();
        $this->assertOutcome($this->get('http://'.self::HOST.$path), 403, 'forbidden');
    }

    public function test_imaging_study_con_endpoint_dicomweb_y_service_request_con_quien_lo_pidio(): void
    {
        $patient = $this->verifiedPatient();
        $doctor = Doctor::create(['name' => 'Dra. Mariana Soto Villalobos', 'professional_id' => '9900101', 'active' => true]);
        $study = $this->study($patient, ['pacs_study_uid' => '1.2.826.0.1.3680043.8.498.1', 'doctor_id' => $doctor->id]);
        $this->study($patient, ['status' => StudyStatus::CANCELADO, 'cancelled_at' => now()]);
        $token = $this->token();
        $ref = $this->patientRef($token);

        $img = $this->fhirGet('ImagingStudy?patient=Patient/'.$ref, $token)->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('entry.0.resource.identifier.0.system', 'urn:dicom:uid')
            ->assertJsonPath('entry.0.resource.identifier.0.value', 'urn:oid:1.2.826.0.1.3680043.8.498.1')
            ->assertJsonPath('entry.0.resource.modality.0.code', 'MR')
            ->assertJsonPath('entry.0.resource.endpoint.0.reference', '#dicomweb')
            ->assertJsonPath('entry.0.resource.contained.0.address', 'https://'.self::HOST.'/fhir/r4/dicomweb');
        $this->assertStringContainsString('/visor/firmado?', (string) $img->json('entry.0.resource.extension.0.valueUrl'));

        $sr = $this->fhirGet('ServiceRequest?patient='.$ref, $token)->assertOk()->assertJsonPath('total', 2);
        $byStatus = collect($sr->json('entry'))->keyBy('resource.status');
        $this->assertSame('Dra. Mariana Soto Villalobos', $byStatus['completed']['resource']['requester']['display']);
        $this->assertSame('9900101', $byStatus['completed']['resource']['requester']['identifier']['value']);
        $this->assertArrayHasKey('revoked', $byStatus->all());

        $this->fhirGet('Observation?patient='.$ref.'&category=laboratory', $token)->assertOk()->assertJsonPath('total', 0)->assertJsonPath('resourceType', 'Bundle');
        $this->assertOutcome($this->fhirGet('ImagingStudy', $token), 400, 'invalid');
        $this->assertOutcome($this->fhirGet('ImagingStudy?patient=p'.str_repeat('0', 31), $token), 404, 'not-found');
        $this->assertStringNotContainsString('"id":"'.$study->id.'"', $img->getContent(), 'Ningún id interno sale del nodo.');
    }

    // ── Puerta de emergencia ────────────────────────────────────────────────

    public function test_break_glass_abre_solo_lo_esencial_y_deja_bitacora_reforzada(): void
    {
        $patient = $this->verifiedPatient();
        PatientAllergy::create(['patient_id' => $patient->id, 'substance' => 'Penicilina', 'severity' => 'grave', 'reaction' => 'anafilaxia']);
        PatientAntecedent::create(['patient_id' => $patient->id, 'type' => 'patologico', 'description' => 'Asma (ficticio)']);
        PatientAntecedent::create(['patient_id' => $patient->id, 'type' => 'heredofamiliar', 'description' => 'No sale']);
        $reciente = $this->study($patient, ['study_date' => now()->subDays(2), 'pacs_study_uid' => '1.2.3.4.5']);
        $this->approvedReport($reciente);
        $viejo = $this->study($patient, ['study_date' => now()->subDays(90)]);
        $report = $this->approvedReport($viejo);
        $report->forceFill(['approved_at' => now()->subDays(89)])->save();

        $token = $this->token();
        $bg = ['X-Exclie-Break-Glass' => 'Código azul, accidente', 'X-Exclie-Actor' => 'cedula:9900601'];
        $ref = (string) $this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $token, $bg)->assertOk()->json('entry.0.resource.id');

        $this->fhirGet('AllergyIntolerance?patient='.$ref, $token, $bg)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('entry.0.resource.code.text', 'Penicilina')->assertJsonPath('entry.0.resource.criticality', 'high');
        $this->fhirGet('Condition?patient='.$ref, $token, $bg)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('entry.0.resource.code.text', 'Asma (ficticio)');
        $this->fhirGet('MedicationStatement?patient='.$ref, $token, $bg)->assertOk()->assertJsonPath('total', 0);
        $this->fhirGet('DiagnosticReport?patient='.$ref, $token, $bg)->assertOk()->assertJsonPath('total', 1);
        $this->fhirGet('DiagnosticReport?patient='.$ref, $token)->assertOk()->assertJsonPath('total', 2); // con consentimiento, todos

        $this->assertOutcome($this->fhirGet('ImagingStudy?patient='.$ref, $token, $bg), 403, 'forbidden');
        $this->assertOutcome($this->fhirGet('ServiceRequest?patient='.$ref, $token, $bg), 403, 'forbidden');
        $this->assertOutcome($this->fhirGet('dicomweb/studies?StudyInstanceUID=1.2.3.4.5', $token, $bg), 403, 'forbidden');

        $entry = FhirAuditEntry::where('break_glass', true)->where('resource', 'AllergyIntolerance')->first();
        $this->assertNotNull($entry);
        $this->assertSame('Código azul, accidente', $entry->break_glass_reason);
        $this->assertSame('cedula:9900601', $entry->actor);
        $this->assertNull($entry->consent_ref);
        $this->assertTrue(AuditLog::where('action', 'FHIR_BREAK_GLASS')->where('patient_id', $patient->id)->exists());
    }

    public function test_break_glass_tampoco_abre_una_curp_sin_verificar(): void
    {
        $this->verifiedPatient(['curp_verified_at' => null]);
        $this->assertOutcome($this->fhirGet('Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP, $this->token(), ['X-Exclie-Break-Glass' => 'urgencia']), 404, 'not-found');
    }

    // ── Límite, bitácora y proxy DICOMweb ───────────────────────────────────

    public function test_limite_de_peticiones_por_minuto_por_cliente(): void
    {
        config(['fhir.rate_limit_per_minute' => 3]);
        $this->verifiedPatient();
        $token = $this->token();
        $q = 'Patient?identifier=http://www.renapo.gob.mx/curp|'.self::CURP;
        foreach (range(1, 3) as $i) {
            $this->fhirGet($q, $token)->assertOk();
        }
        $resp = $this->fhirGet($q, $token);
        $this->assertOutcome($resp, 429, 'throttled');
        $this->assertNotNull($resp->headers->get('Retry-After'));

        // Otro cliente no comparte el cupo.
        [$otro, $otroSecret] = $this->newClient('Segundo cliente');
        $this->fhirGet($q, $this->token($otro, $otroSecret))->assertOk();
    }

    public function test_la_bitacora_del_nodo_es_append_only(): void
    {
        $entry = FhirAuditEntry::create(['operation' => 'search', 'status' => 200]);
        $this->expectException(\LogicException::class);
        $entry->update(['status' => 500]);
    }

    public function test_dicomweb_del_nodo_exige_uid_consentimiento_y_reescribe_bulkdata(): void
    {
        $patient = $this->verifiedPatient();
        $this->study($patient, ['pacs_study_uid' => '1.2.840.99.1']);
        $ajeno = $this->patient(['first_name' => 'Ajeno', 'curp' => 'LOAE810129HCHYRS04', 'curp_verified_at' => now()]);
        $this->study($ajeno, ['pacs_study_uid' => '1.2.840.99.2']);
        $token = $this->token();

        $this->assertOutcome($this->fhirGet('dicomweb/studies', $token), 403, 'forbidden');
        $this->assertOutcome($this->fhirGet('dicomweb/studies?PatientID=1', $token), 403, 'forbidden');
        $this->assertOutcome($this->fhirGet('dicomweb/studies?StudyInstanceUID=1.2.840.99.404', $token), 404, 'not-found');
        $this->assertOutcome($this->fhirGet('dicomweb/studies?StudyInstanceUID=1.2.840.99.1', $token, []), 404, 'not-found');
        $this->assertOutcome($this->fhirGet('dicomweb/series', $token), 404, 'not-found');

        $meta = $this->fhirGet('dicomweb/studies/1.2.840.99.1/metadata', $token)->assertOk();
        $this->assertSame('application/dicom+json', $meta->headers->get('Content-Type'));
        $this->assertStringContainsString('https:\/\/'.self::HOST.'\/fhir\/r4\/dicomweb\/studies\/1.2.840.99.1', $meta->getContent()
            .str_replace('/', '\/', $meta->getContent()));
        $this->assertStringNotContainsString('127.0.0.1:8042', $meta->getContent());
        $this->assertPrivate($meta);

        $this->fhirGet('dicomweb/studies/1.2.840.99.1/series/1.2/instances/1.2.3/bulk/00420011', $token)->assertOk();

        // En modo estricto, el estudio de otro paciente sin su consentimiento no se abre.
        config(['fhir.consent_mode' => 'strict']);
        FhirConsent::create(['patient_id' => $patient->id, 'fhir_client_id' => $this->client->id, 'consent_ref' => 'c-1', 'granted_at' => now()]);
        $this->fhirGet('dicomweb/studies?StudyInstanceUID=1.2.840.99.1', $token, ['X-Exclie-Consent' => 'c-1'])->assertOk();
        $this->assertOutcome($this->fhirGet('dicomweb/studies?StudyInstanceUID=1.2.840.99.2', $token, ['X-Exclie-Consent' => 'c-1']), 404, 'not-found');
        $this->assertOutcome($this->fhirGet('dicomweb/studies?StudyInstanceUID=1.2.840.99.1,1.2.840.99.2', $token, ['X-Exclie-Consent' => 'c-1']), 404, 'not-found');

        Http::assertNotSent(fn ($r) => ! str_contains((string) parse_url($r->url(), PHP_URL_QUERY), 'StudyInstanceUID') && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/dicom-web/studies'));
    }

    public function test_visor_firmado_de_un_solo_uso_que_caduca(): void
    {
        $patient = $this->verifiedPatient();
        $this->study($patient, ['pacs_study_uid' => '1.2.840.77.1']);
        $token = $this->token();
        $ref = $this->patientRef($token);
        $viewer = (string) $this->fhirGet('ImagingStudy?patient='.$ref, $token)->json('entry.0.resource.extension.0.valueUrl');
        $path = substr($viewer, strlen('https://'.self::HOST));

        $open = $this->get('http://'.self::HOST.$path);
        $open->assertRedirect();
        $this->assertStringContainsString('/pacs/ver?t=', (string) $open->headers->get('Location'));
        $this->assertDatabaseHas('fhir_audit_log', ['operation' => 'viewer', 'patient_id' => $patient->id, 'status' => 302]);

        $this->get('http://'.self::HOST.$path)->assertForbidden();

        $other = (string) $this->fhirGet('ImagingStudy?patient='.$ref, $token)->json('entry.0.resource.extension.0.valueUrl');
        $this->travel(16)->minutes();
        $this->get('http://'.self::HOST.substr($other, strlen('https://'.self::HOST)))->assertForbidden();
    }

    // ── Comando fhir:cliente ────────────────────────────────────────────────

    public function test_comando_crea_y_rota_y_escribe_el_secreto_en_archivo_0600_sin_imprimirlo(): void
    {
        $dir = sys_get_temp_dir().'/fhir-test-'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $file = $dir.'/cliente';

        $this->artisan('fhir:cliente', ['nombre' => 'Exclie EMR', '--secreto-a' => $file, '--ips' => '127.0.0.1,10.0.0.0/8'])
            ->expectsOutputToContain('client_id:')
            ->assertSuccessful();
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        parse_str(str_replace("\n", '&', trim((string) file_get_contents($file))), $creds);
        $client = FhirClient::where('name', 'Exclie EMR')->firstOrFail();
        $this->assertSame($creds['client_id'], $client->client_id);
        $this->assertTrue($client->secretMatches($creds['client_secret']));
        $this->assertSame(['127.0.0.1', '10.0.0.0/8'], $client->allowed_ips);

        $old = $this->token($client, $creds['client_secret']);
        $this->artisan('fhir:cliente', ['nombre' => 'Exclie EMR', '--secreto-a' => $file])->assertSuccessful();
        parse_str(str_replace("\n", '&', trim((string) file_get_contents($file))), $rotated);
        $this->assertSame($creds['client_id'], $rotated['client_id']);
        $this->assertNotSame($creds['client_secret'], $rotated['client_secret']);
        $this->assertNull(FhirAccessToken::findValid($old), 'Rotar revoca los tokens vigentes.');
        $this->assertFalse($client->fresh()->secretMatches($creds['client_secret']));

        $this->artisan('fhir:cliente', ['nombre' => 'Exclie EMR', '--deshabilitar' => true])->assertSuccessful();
        $this->assertTrue($client->fresh()->isDisabled());

        @unlink($file);
        @rmdir($dir);
    }
}
