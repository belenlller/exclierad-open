<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Support\PacsViewerGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Metadata DICOMweb sin decodificar en PHP (C-4 de la prueba de carga): el JSON de Orthanc pasa tal cual y
 * solo cambian sus direcciones por las del proxy. El control de acceso no cambia: sede para el personal y
 * enlace HMAC atado al estudio para el paciente, siempre ANTES de pedirle nada a Orthanc. Datos ficticios.
 */
class DicomWebMetadataTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private Branch $norte;

    private StudyType $tc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->tc = $this->studyTypeFor('CT', 'Angiotomografía coronaria');
        $this->branch->update(['is_main' => true]);
        $this->norte = Branch::create(['name' => 'Segunda sede de prueba']);
    }

    /** Un paciente con un estudio ligado en cada sede: 1.2.8.1 en la principal y 1.2.8.2 en la segunda. */
    private function linked(): array
    {
        $patient = $this->patient(['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15']);
        $matriz = $this->appStudy($patient, '2023-05-10', [$this->tc]);
        $norte = $this->appStudy($patient, '2024-09-02', [$this->tc], ['branch_id' => $this->norte->id]);
        $this->orthancStudy(['uid' => '1.2.8.1', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ^ANA', 'dob' => '19800315', 'date' => '20230510', 'modalities' => ['CT']]);
        $this->orthancStudy(['uid' => '1.2.8.2', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ^ANA', 'dob' => '19800315', 'date' => '20240902', 'modalities' => ['CT']]);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $this->assertSame(['1.2.8.1'], $matriz->fresh()->pacsUids());
        $this->assertSame(['1.2.8.2'], $norte->fresh()->pacsUids());

        return [$matriz->fresh(), $norte->fresh()];
    }

    private function user(UserRole $role, Branch $branch): User
    {
        return User::create(['name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value, 'branch_id' => $branch->id]);
    }

    /** Metadata como la escribe Orthanc: sin escapar diagonales, con su propia dirección y con decimales. */
    private static function rawMetadata(string $uid, string $base = 'http://127.0.0.1:8042'): string
    {
        return '[ {"00080005":{"vr":"CS","Value":["ISO_IR 192"]},"00100010":{"vr":"PN","Value":[{"Alphabetic":"MUÑOZ^ANA"}]},'
            .'"00180050":{"vr":"DS","Value":[0.50]},"00281050":{"vr":"DS","Value":[40.0]},'
            .'"0020000D":{"vr":"UI","Value":["'.$uid.'"]},'
            .'"00081190":{"vr":"UR","Value":["'.$base.'/dicom-web/studies/'.$uid.'"]},'
            .'"7FE00010":{"vr":"OB","BulkDataURI":"'.$base.'/dicom-web/studies/'.$uid.'/series/1.9/instances/1.9.1/bulk/7fe00010"}} ]';
    }

    private function serveRaw(callable $body): void
    {
        $this->orthancDicomWebBody = \Closure::fromCallable($body);
    }

    private function assertOrthancNotAskedFor(string $uid): void
    {
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), "/dicom-web/studies/{$uid}"));
    }

    // ── Cuerpo crudo ─────────────────────────────────────────────────────────

    public function test_la_metadata_pasa_tal_cual_y_solo_cambian_las_direcciones_de_orthanc(): void
    {
        $this->linked();
        $this->serveRaw(fn (string $path) => str_ends_with($path, '/metadata') ? self::rawMetadata('1.2.8.1') : null);
        $this->actingAs($this->user(UserRole::MEDICO, $this->branch));

        $response = $this->get('http://sistema.centro.test/api/dicomweb/studies/1.2.8.1/metadata')->assertOk();

        $expected = str_replace('http://127.0.0.1:8042/dicom-web/', 'http://sistema.centro.test/api/dicomweb/', self::rawMetadata('1.2.8.1'));
        $this->assertSame($expected, $response->getContent(), 'mismos bytes: sin decodificar ni volver a codificar');
        $this->assertStringContainsString('[0.50]', $response->getContent());
        $this->assertStringNotContainsString('8042', $response->getContent());
        $this->assertSame('application/dicom+json', $response->headers->get('Content-Type'));
        $this->assertSame(
            'http://sistema.centro.test/api/dicomweb/studies/1.2.8.1/series/1.9/instances/1.9.1/bulk/7fe00010',
            $response->json('0.7FE00010.BulkDataURI'),
        );
    }

    public function test_tambien_reescribe_diagonales_escapadas_y_la_metadata_de_una_serie(): void
    {
        $this->linked();
        $escaped = str_replace('/', '\/', self::rawMetadata('1.2.8.1'));
        $this->serveRaw(fn (string $path) => str_ends_with($path, '/metadata') ? $escaped : null);
        $this->actingAs($this->user(UserRole::MEDICO, $this->branch));

        $response = $this->get('http://sistema.centro.test/api/dicomweb/studies/1.2.8.1/series/1.9/metadata')->assertOk();

        $this->assertStringNotContainsString('8042', $response->getContent());
        $this->assertSame(
            'http://sistema.centro.test/api/dicomweb/studies/1.2.8.1/series/1.9/instances/1.9.1/bulk/7fe00010',
            $response->json('0.7FE00010.BulkDataURI'),
        );
    }

    public function test_si_orthanc_se_anuncia_con_otra_direccion_reescribe_los_bulkdatauri_uno_por_uno(): void
    {
        $this->linked();
        $this->serveRaw(fn (string $path) => str_ends_with($path, '/metadata') ? self::rawMetadata('1.2.8.1', 'http://localhost:8042') : null);
        $this->actingAs($this->user(UserRole::MEDICO, $this->branch));

        $response = $this->get('http://sistema.centro.test/api/dicomweb/studies/1.2.8.1/metadata')->assertOk();

        $this->assertSame(
            'http://sistema.centro.test/api/dicomweb/studies/1.2.8.1/series/1.9/instances/1.9.1/bulk/7fe00010',
            $response->json('0.7FE00010.BulkDataURI'),
        );
    }

    public function test_un_cuerpo_que_no_es_json_da_lista_vacia(): void
    {
        $this->linked();
        $this->serveRaw(fn () => '<html>error</html>');
        $this->actingAs($this->user(UserRole::MEDICO, $this->branch));

        $this->getJson('/api/dicomweb/studies/1.2.8.1/metadata')->assertOk()->assertExactJson([]);
    }

    public function test_una_metadata_grande_no_multiplica_la_memoria(): void
    {
        $this->linked();
        // Angiotomografía coronaria ficticia: 4,500 cortes con ~40 etiquetas cada uno.
        $instance = fn (int $i) => '{'.implode(',', array_map(
            fn (int $t) => sprintf('"0019%04X":{"vr":"LO","Value":["valor ficticio %d-%d"]}', $t, $i, $t),
            range(1, 40),
        )).',"7FE00010":{"vr":"OB","BulkDataURI":"http://127.0.0.1:8042/dicom-web/studies/1.2.8.1/series/1.9/instances/1.9.'.$i.'/bulk/7fe00010"}}';
        $big = '['.implode(',', array_map($instance, range(1, 4500))).']';
        $this->serveRaw(fn (string $path) => str_ends_with($path, '/metadata') ? $big : null);
        $this->actingAs($this->user(UserRole::MEDICO, $this->branch));

        $size = strlen($big);
        $this->assertGreaterThan(8_000_000, $size);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $response = $this->get('/api/dicomweb/studies/1.2.8.1/metadata')->assertOk();

        $peak = memory_get_peak_usage() - $before;
        // Decodificado en PHP pedía ~19 veces el JSON; crudo, unas pocas copias del texto.
        $this->assertLessThan(6 * $size, $peak, sprintf('pico de %.1f MB para %.1f MB de JSON', $peak / 1e6, $size / 1e6));
        $this->assertSame(4500, substr_count($response->getContent(), 'http://localhost/api/dicomweb/studies/1.2.8.1/'));
    }

    // ── Control de acceso (sin cambios) ──────────────────────────────────────

    public function test_el_tecnico_ve_la_metadata_de_su_sede_y_no_la_de_otra_sin_llegar_a_orthanc(): void
    {
        $this->linked();
        $this->serveRaw(fn (string $path) => preg_match('#^/dicom-web/studies/([0-9.]+)/#', $path, $m) ? self::rawMetadata($m[1]) : null);
        $this->actingAs($this->user(UserRole::TECNICO, $this->norte));

        $this->getJson('/api/dicomweb/studies/1.2.8.2/metadata')->assertOk()->assertJsonPath('0.0020000D.Value.0', '1.2.8.2');
        $this->getJson('/api/dicomweb/studies/1.2.8.2/series/1.9/metadata')->assertOk();

        $this->getJson('/api/dicomweb/studies/1.2.8.1/metadata')->assertForbidden();
        $this->getJson('/api/dicomweb/studies/1.2.8.1/series/1.9/metadata')->assertForbidden();
        $this->getJson('/api/dicomweb/studies?StudyInstanceUID=1.2.8.1')->assertForbidden();
        $this->assertOrthancNotAskedFor('1.2.8.1');
    }

    public function test_recepcion_de_otra_sede_no_ve_la_metadata_y_el_medico_si(): void
    {
        $this->linked();
        $this->serveRaw(fn (string $path) => preg_match('#^/dicom-web/studies/([0-9.]+)/#', $path, $m) ? self::rawMetadata($m[1]) : null);

        $this->actingAs($this->user(UserRole::RECEPCION, $this->branch));
        $this->getJson('/api/dicomweb/studies/1.2.8.2/metadata')->assertForbidden();
        $this->assertOrthancNotAskedFor('1.2.8.2');

        $this->actingAs($this->user(UserRole::MEDICO, $this->branch));
        $this->getJson('/api/dicomweb/studies/1.2.8.2/metadata')->assertOk();
    }

    public function test_el_enlace_hmac_del_paciente_solo_abre_la_metadata_de_su_estudio(): void
    {
        [, $norte] = $this->linked();
        $this->serveRaw(fn (string $path) => preg_match('#^/dicom-web/studies/([0-9.]+)/#', $path, $m) ? self::rawMetadata($m[1]) : null);

        // Sin sesión ni enlace: 401.
        $this->getJson('http://resultados.centro.test/api/dicomweb/studies/1.2.8.2/metadata')->assertUnauthorized();

        $session = Str::random(40);
        $grant = app(PacsViewerGrant::class)->issue($norte->id, '1.2.8.2', $session);
        $this->withCookie(config('session.cookie'), $session)->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);

        $own = $this->get('http://resultados.centro.test/api/dicomweb/studies/1.2.8.2/metadata')->assertOk();
        $this->assertSame(
            'http://resultados.centro.test/api/dicomweb/studies/1.2.8.2/series/1.9/instances/1.9.1/bulk/7fe00010',
            $own->json('0.7FE00010.BulkDataURI'),
            'los BulkDataURI vuelven al mismo host del portal, donde se vuelve a validar el enlace',
        );
        $this->assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));

        // El otro estudio del mismo paciente y el listado del PACS: 403, sin preguntar a Orthanc.
        $this->getJson('http://resultados.centro.test/api/dicomweb/studies/1.2.8.1/metadata')->assertForbidden();
        $this->getJson('http://resultados.centro.test/api/dicomweb/studies?PatientID=1')->assertForbidden();
        $this->assertOrthancNotAskedFor('1.2.8.1');
    }

    public function test_un_enlace_hmac_de_otra_sesion_da_401(): void
    {
        [, $norte] = $this->linked();
        $grant = app(PacsViewerGrant::class)->issue($norte->id, '1.2.8.2', Str::random(40));

        $this->withCookie(config('session.cookie'), Str::random(40))->withUnencryptedCookie(PacsViewerGrant::COOKIE, $grant);
        $this->getJson('/api/dicomweb/studies/1.2.8.2/metadata')->assertUnauthorized();
        $this->assertOrthancNotAskedFor('1.2.8.2');
    }

    public function test_poco_ancho_de_banda_cuadros_comprimidos_y_metadata_con_gzip_cedula_62(): void
    {
        [$matriz] = $this->linked();
        $medico = $this->user(UserRole::MEDICO, $this->branch);
        $this->serveRaw(fn (string $path) => str_ends_with($path, '/metadata') ? '['.str_repeat(self::rawMetadata('1.2.8.1').',', 40).'{}]' : null);
        $frame = '/api/dicomweb/studies/1.2.8.1/series/1.9/instances/1.9.1/frames/1';
        $ohif = ['Accept' => 'multipart/related; type=application/octet-stream; transfer-syntax=*', 'Accept-Encoding' => 'gzip, deflate, br'];

        // Apagado (por omisión): todo como antes.
        $plain = $this->actingAs($medico)->get('/api/dicomweb/studies/1.2.8.1/metadata', $ohif)->assertOk();
        $this->assertNull($plain->headers->get('Content-Encoding'));
        $this->actingAs($medico)->get($frame, $ohif)->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/frames/1') && $r->header('Accept')[0] === $ohif['Accept']);

        // Encendido: Orthanc entrega los cuadros en JPEG-LS sin pérdida y la metadata sale comprimida.
        config(['viewer.frames_transfer_syntax' => '1.2.840.10008.1.2.4.80', 'viewer.gzip_metadata' => true]);
        $gz = $this->actingAs($medico)->get('/api/dicomweb/studies/1.2.8.1/metadata', $ohif)->assertOk();
        $this->assertSame('gzip', $gz->headers->get('Content-Encoding'));
        $this->assertSame($plain->getContent(), gzdecode($gz->getContent()));
        $this->assertLessThan(strlen($plain->getContent()) / 5, strlen($gz->getContent()));
        // Sin Accept-Encoding: sin gzip.
        $this->assertNull($this->actingAs($medico)->get('/api/dicomweb/studies/1.2.8.1/metadata')->headers->get('Content-Encoding'));

        $this->actingAs($medico)->get($frame, $ohif)->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/frames/1')
            && $r->header('Accept')[0] === 'multipart/related; type="application/octet-stream"; transfer-syntax=1.2.840.10008.1.2.4.80');
        $this->assertNotNull($matriz);
    }
}
