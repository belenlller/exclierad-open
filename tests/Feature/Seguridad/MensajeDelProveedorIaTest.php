<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\Setting;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-02. El Residente y la captura desde identificación devolvían al navegador, en
 * `detail`, el mensaje de la falla del proveedor de IA (errores de red con la dirección del servicio, estado
 * HTTP, configuración). Ahora el navegador recibe solo el mensaje genérico de siempre y el detalle queda en el
 * registro del servidor. Proveedor simulado; datos ficticios.
 */
class MensajeDelProveedorIaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const DETALLE = 'cURL error 6: Could not resolve host: proveedor-interno.prueba';

    /** @var list<string> */
    private array $registro = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        Setting::set('residente_ia_enabled', true);

        config(['services.gemini.api_key' => 'clave-de-prueba']);
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->clinicWallet()->update(['balance' => 100, 'grace_limit' => 0]);

        Http::preventStrayRequests();
        Log::listen(function ($event) {
            $this->registro[] = json_encode([$event->message, $event->context], JSON_UNESCAPED_UNICODE);
        });
    }

    private function assertSoloMensajeGenerico(TestResponse $res, string $generico): void
    {
        $res->assertStatus(422)->assertExactJson(['error' => $generico]);
        $this->assertStringNotContainsString('proveedor-interno', (string) $res->getContent());
        $this->assertStringNotContainsString('Gemini', (string) $res->getContent());
    }

    private function assertDetalleEnElRegistro(string $fragmento): void
    {
        $this->assertNotEmpty(array_filter($this->registro, fn ($linea) => str_contains($linea, $fragmento)),
            'El detalle del proveedor queda en el registro del servidor.');
    }

    public function test_el_residente_no_devuelve_el_detalle_de_una_falla_de_red(): void
    {
        Http::fake(fn () => throw new ConnectionException(self::DETALLE));
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $res = $this->actingAs($medico)->postJson(route('interpretations.resident-chat'), [
            'study_id' => $this->studyIn($this->main)->id, 'message' => '¿Tiene estudios previos?',
        ]);

        $this->assertSoloMensajeGenerico($res, 'El Residente no pudo responder. Intenta de nuevo.');
        $this->assertDetalleEnElRegistro('proveedor-interno');
    }

    public function test_el_residente_no_devuelve_el_estado_http_del_proveedor(): void
    {
        Http::fake(['*' => Http::response('caído', 503)]);
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $res = $this->actingAs($medico)->postJson(route('interpretations.resident-chat'), [
            'study_id' => $this->studyIn($this->main)->id, 'message' => '¿Tiene estudios previos?',
        ]);

        $this->assertSoloMensajeGenerico($res, 'El Residente no pudo responder. Intenta de nuevo.');
        $this->assertStringNotContainsString('503', (string) $res->getContent());
        $this->assertDetalleEnElRegistro('503');
    }

    public function test_la_captura_desde_identificacion_no_devuelve_el_detalle(): void
    {
        Http::fake(fn () => throw new ConnectionException(self::DETALLE));
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $res = $this->actingAs($recepcion)->post(route('patients.scan-id'), [
            'image' => UploadedFile::fake()->image('identificacion.jpg', 64, 40),
        ], ['Accept' => 'application/json']);

        $this->assertSoloMensajeGenerico($res, 'No se pudo leer la identificación. Intenta con una foto más clara.');
        $this->assertDetalleEnElRegistro('proveedor-interno');
    }
}
