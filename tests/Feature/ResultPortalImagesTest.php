<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PatientUser;
use App\Models\PatientUserLink;
use App\Models\ResultToken;
use App\Models\Study;
use App\Support\PacsViewerGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * «Ver imágenes» desde el QR (D-11): enlace firmado HMAC ≤30 min atado a UN estudio y a la sesión,
 * proxy DICOMweb con credenciales de Orthanc solo del lado del servidor (Orthanc simulado con
 * Http::fake), validador para el `auth_request` de nginx y JPEG del sistema anterior.
 */
class ResultPortalImagesTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    private const UID = '1.2.840.113619.2.55.3.1';

    private const OTHER_UID = '1.2.840.113619.2.55.3.2';

    /** Id de la sesión del navegador del paciente (el enlace firmado va atado a ella). */
    private ?string $browserSession = null;

    protected function setUp(): void
    {
        parent::setUp();
        // /pacs/authcheck solo responde a nginx, con el secreto compartido (revisión de seguridad 2.0, I8).
        config(['services.pacs.authcheck_secret' => 'secreto-authcheck-de-prueba']);
        $this->withHeader('X-Authcheck-Secret', 'secreto-authcheck-de-prueba');
        $this->withoutVite();
        $this->withCredentials(); // las peticiones JSON del visor también llevan las cookies
        $this->setUpPortalFixtures();

        config([
            'services.pacs.base_url' => 'http://127.0.0.1:8042',
            'services.pacs.user' => 'orthanc-usuario',
            'services.pacs.password' => 'orthanc-secreto-de-prueba',
            'services.pacs.viewer_secret' => 'secreto-hmac-de-prueba',
        ]);

        Http::fake([
            '127.0.0.1:8042/dicom-web/*' => Http::response([['0020000D' => ['vr' => 'UI', 'Value' => [self::UID]]]], 200, ['Content-Type' => 'application/dicom+json']),
        ]);
    }

    /** Paciente con estudio en el PACS, sesión de enlace abierta; devuelve [estudio, token]. */
    private function openStudyWithImages(): array
    {
        $study = $this->study($this->patient(), ['pacs_study_uid' => self::UID]);
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);
        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));
        $this->keepSession();

        return [$study, $token];
    }

    /** El navegador conserva su cookie de sesión entre peticiones (el enlace firmado va atado a ella). */
    private function keepSession(): void
    {
        $this->browserSession ??= $this->app['session.store']->getId();
        $this->withCookie(config('session.cookie'), $this->browserSession);
    }

    /** «Ver imágenes» → /pacs/ver → cookie + visor. Devuelve el valor de la cookie pacs_gw. */
    private function launchViewer(Study $study): string
    {
        $toValidator = $this->get(route('results.images', $study->id))->assertRedirect();
        $location = $toValidator->headers->get('Location');
        $this->assertStringContainsString('/pacs/ver?t=', $location);

        $toViewer = $this->get($location)->assertRedirect('/ohif/viewer?StudyInstanceUIDs='.self::UID);
        $cookie = collect($toViewer->headers->getCookies())->first(fn ($c) => $c->getName() === PacsViewerGrant::COOKIE);
        $this->assertNotNull($cookie, 'El validador deja la cookie del visor.');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertLessThanOrEqual(now()->getTimestamp() + 1800, $cookie->getExpiresTime());

        return $cookie->getValue();
    }

    public function test_ver_imagenes_abre_el_visor_solo_para_su_estudio_y_sin_credenciales_en_el_navegador(): void
    {
        [$study] = $this->openStudyWithImages();
        $grant = $this->launchViewer($study);
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);

        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_IMAGES_VIEW', 'study_id' => $study->id]);

        // Su estudio: metadata y frames pasan por el proxy, que pone la basic-auth del lado del servidor.
        $meta = $this->get('/api/dicomweb/studies/'.self::UID.'/metadata')->assertOk();
        $this->assertStringNotContainsString('orthanc-secreto-de-prueba', $meta->getContent());
        $this->assertStringContainsString('no-store', (string) $meta->headers->get('Cache-Control'));
        $meta->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $this->get('/api/dicomweb/studies?StudyInstanceUID='.self::UID)->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'http://127.0.0.1:8042/dicom-web/studies/'.self::UID)
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('orthanc-usuario:orthanc-secreto-de-prueba')));
        $this->get('/ohif/viewer?StudyInstanceUIDs='.self::UID)->assertSuccessful();

        // Otro estudio, un listado del PACS o un ZIP local del personal: 403.
        Http::fake(); // nada debe llegar a Orthanc desde aquí
        $this->get('/api/dicomweb/studies/'.self::OTHER_UID.'/metadata')->assertForbidden();
        $this->get('/api/dicomweb/studies/'.self::UID.'9/series')->assertForbidden();
        $this->get('/api/dicomweb/studies')->assertForbidden();
        $this->get('/api/dicomweb/studies?StudyInstanceUID='.self::UID.','.self::OTHER_UID)->assertForbidden();
        $this->getJson('/api/dicomweb/launch/1')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_hmac_alterado_vencido_o_de_otra_sesion_da_401(): void
    {
        [$study] = $this->openStudyWithImages();
        $grant = $this->launchViewer($study);
        [$p64, $s64] = explode('.', $grant);

        // Firma alterada.
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $p64.'.'.strrev($s64));
        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertUnauthorized();

        // Carga alterada (otro UID) con la firma original.
        $payload = json_decode(base64_decode(strtr($p64, '-_', '+/')), true);
        $payload['uid'] = self::OTHER_UID;
        $forged = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=').'.'.$s64;
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $forged);
        $this->getJson('/api/dicomweb/studies/'.self::OTHER_UID.'/metadata')->assertUnauthorized();
        $this->get('/pacs/ver?t='.urlencode($forged))->assertUnauthorized();

        // Basura.
        $this->get('/pacs/ver?t=no-es-un-enlace')->assertUnauthorized();

        // Otra sesión (el enlace copiado a otro navegador).
        $this->withCookie(config('session.cookie'), str_repeat('a', 40));
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);
        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertUnauthorized();

        // Vencido: a los 31 minutos ya no sirve aunque la firma sea buena.
        $this->keepSessionAs($grant);
        $this->travel(31)->minutes();
        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertUnauthorized();
    }

    /** Restaura la sesión original y la cookie del visor. */
    private function keepSessionAs(string $grant): void
    {
        $this->keepSession();
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);
        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertOk();
    }

    public function test_el_enlace_firmado_nunca_dura_mas_de_30_minutos(): void
    {
        config(['services.pacs.viewer_ttl' => 86400]);
        $grants = app(PacsViewerGrant::class);
        $this->assertSame(1800, $grants->ttl());

        $grant = $grants->issue(1, self::UID, 'sesion-x');
        $payload = $grants->verify($grant, 'sesion-x');
        $this->assertLessThanOrEqual(now()->getTimestamp() + 1800, $payload['exp']);
        $this->assertNull($grants->verify($grant, 'sesion-y'));
    }

    public function test_revocar_el_token_corta_tambien_el_visor(): void
    {
        [$study, $token] = $this->openStudyWithImages();
        $grant = $this->launchViewer($study);
        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);
        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertOk();

        $token->revoke(null, 'Prueba');

        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertUnauthorized();
    }

    public function test_sin_sesion_ni_cookie_el_visor_y_el_proxy_no_abren(): void
    {
        $this->study($this->patient(), ['pacs_study_uid' => self::UID]);

        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertUnauthorized();
        $this->get('/ohif/viewer?StudyInstanceUIDs='.self::UID)->assertRedirect(route('login'));
        $this->get(route('results.images', Study::first()->id))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_authcheck_para_nginx_ata_la_cookie_al_estudio(): void
    {
        [$study] = $this->openStudyWithImages();
        $grant = $this->launchViewer($study);

        $this->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies/'.self::UID.'/metadata'])->assertUnauthorized();

        $this->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);
        $this->get('/pacs/authcheck', ['X-Original-URI' => '/orthanc/dicom-web/studies/'.self::UID.'/series'])->assertOk();
        $this->get('/pacs/authcheck', ['X-Original-URI' => '/ohif-cr/viewer?StudyInstanceUIDs='.self::UID])->assertOk();
        $this->get('/pacs/authcheck', ['X-Original-URI' => '/ohif-cr/app.bundle.js'])->assertOk();
        $this->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies/'.self::OTHER_UID.'/metadata'])->assertForbidden();
        $this->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies'])->assertForbidden();
    }

    public function test_la_cuenta_del_paciente_abre_imagenes_por_el_mismo_camino_con_bitacora(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient, ['pacs_study_uid' => self::UID]);
        $ajeno = $this->study($this->patient(['first_name' => 'Otro']), ['pacs_study_uid' => self::OTHER_UID]);
        $account = PatientUser::create(['name' => 'Cuenta ficticia']);
        PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $patient->id, 'relationship' => 'self', 'consent_at' => now()]);

        $this->actingAs($account, 'patient');
        $this->get(route('results.images', $study->id))->assertRedirect();
        $this->assertSame('account', AuditLog::where('action', 'RESULT_IMAGES_VIEW')->sole()->new_values['via']);
        $this->get(route('results.images', $ajeno->id))->assertForbidden();
        $this->getJson('/api/dicomweb/studies/'.self::OTHER_UID.'/metadata')->assertForbidden();
        $this->getJson('/api/dicomweb/studies/'.self::UID.'/metadata')->assertOk();
    }

    // ── Sin galería de JPEG de otro sistema ───────────────────────────────────

    public function test_no_hay_ruta_ni_galeria_de_imagenes_fuera_del_visor(): void
    {
        $patient = $this->patient();
        $mine = $this->study($patient);

        // La ruta que servía JPEG de una carpeta externa ya no existe: ni sin sesión ni con ella.
        $this->get('/resultados/imagenes/1/0')->assertNotFound();

        $this->openWithBirthDate(ResultToken::issueFor($mine));
        $this->get(route('results.dashboard'))->assertInertia(fn ($p) => $p->missing('images.legacy')->has('images.pacs'));
        $this->get('/resultados/imagenes/1/0')->assertNotFound();
    }
}
