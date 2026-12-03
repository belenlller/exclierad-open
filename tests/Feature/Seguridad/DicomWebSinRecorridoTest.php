<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23. El proxy DICOMweb del personal mandaba al Orthanc `studies/../series` con un
 * StudyInstanceUID «..» (o %2E%2E): quien ve todas las sedes pasaba assertPacsAccess (no se compara el UID) y, si
 * el Orthanc o un proxy resuelve el segmento, recibía la lista de series de todo el PACS, que es justo lo que esa
 * regla prohíbe. Datos ficticios.
 */
class DicomWebSinRecorridoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_un_uid_hecho_de_puntos_no_llega_al_orthanc(): void
    {
        Setting::flushCache();
        config(['services.pacs.base_url' => 'http://127.0.0.1:8042', 'services.pacs.user' => 'u', 'services.pacs.password' => 'p']);
        Http::fake(['*' => Http::response('[]', 200, ['Content-Type' => 'application/dicom+json'])]);
        $medico = $this->staff(UserRole::MEDICO, null);

        foreach ([
            '/api/dicomweb/studies/../series',
            '/api/dicomweb/studies/%2E%2E/series',
            '/api/dicomweb/studies/./metadata',
            '/api/dicomweb/studies/1.2.3/series/../metadata',
            '/api/dicomweb/studies/../series/1.2/instances/3.4/frames/1',
        ] as $url) {
            $this->actingAs($medico)->get($url, ['Accept' => 'application/dicom+json'])->assertNotFound();
        }
        Http::assertNothingSent();

        // Un UID normal sí pasa al Orthanc.
        $this->actingAs($medico)->get('/api/dicomweb/studies/1.2.840.99/series', ['Accept' => 'application/dicom+json'])->assertOk();
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/dicom-web/studies/1.2.840.99/series'));
    }
}
