<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-02. El interruptor «Residente IA» de Configuración (`residente_ia_enabled`,
 * apagado por omisión) solo ocultaba la pestaña: la ruta respondía y mandaba el historial al proveedor. Ahora,
 * apagado, la ruta responde 404 (como la ilustración para paciente) sin cobrar ni llamar al proveedor.
 */
class ResidenteInterruptorTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();

        config(['services.gemini.api_key' => 'clave-de-prueba']);
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->clinicWallet()->update(['balance' => 100, 'grace_limit' => 0]);

        Http::preventStrayRequests();
        Http::fake([
            '*/models/gemini-3.1-pro-preview:generateContent' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Resumen ficticio.']]]]],
                'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
            ]),
        ]);
    }

    private function preguntar(User $user, Study $study): TestResponse
    {
        return $this->actingAs($user)->postJson(route('interpretations.resident-chat'), [
            'study_id' => $study->id, 'message' => '¿Tiene estudios previos?',
        ]);
    }

    public function test_sin_el_ajuste_el_residente_esta_apagado_y_responde_404(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $this->preguntar($medico, $this->studyIn($this->main))->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count(), 'No se cobra ni se registra uso de IA.');
    }

    public function test_apagado_en_configuracion_responde_404_para_todos(): void
    {
        Setting::set('residente_ia_enabled', false);
        $study = $this->studyIn($this->main);

        foreach ([UserRole::ADMIN, UserRole::MEDICO, UserRole::TECNICO] as $role) {
            $this->preguntar($this->staff($role, $this->main), $study)->assertNotFound();
        }

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count());
    }

    public function test_encendido_sigue_respondiendo(): void
    {
        Setting::set('residente_ia_enabled', true);
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $this->preguntar($medico, $this->studyIn($this->main))->assertOk()->assertJsonPath('reply', 'Resumen ficticio.');

        Http::assertSentCount(1);
    }
}
