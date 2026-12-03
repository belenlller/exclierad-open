<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Models\UserViewOverride;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-05. La ruta del Residente solo pedía `ver-interpretaciones`: a diferencia de la
 * ilustración y de las demás rutas de Procedimientos, no revisaba la pestaña `proc.residente` (que Configuración
 * puede quitar a un rol o a una persona) ni el módulo de interpretación de la unidad. Quien no veía la pestaña o
 * trabajaba en una unidad sin interpretación seguía mandando el historial del paciente al proveedor con un POST
 * directo. Ahora la ruta responde 404 en esos casos, sin cobrar ni llamar al proveedor. Proveedor simulado; datos
 * ficticios.
 */
class ResidenteRutaPestanaYModuloTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        Setting::set('residente_ia_enabled', true);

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

    private function assertNadaSalio(): void
    {
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count(), 'No se cobra ni se registra uso de IA.');
    }

    public function test_sin_la_pestana_por_override_personal_responde_404(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        UserViewOverride::create(['user_id' => $tecnico->id, 'view_key' => 'proc.residente', 'capability' => 'ver', 'enabled' => false]);

        $this->preguntar($tecnico, $this->studyIn($this->main))->assertNotFound();

        $this->assertNadaSalio();
    }

    public function test_sin_la_pestana_por_plantilla_del_rol_responde_404(): void
    {
        RoleViewSetting::create(['role' => UserRole::MEDICO->value, 'view_key' => 'proc.residente', 'capability' => 'ver', 'enabled' => false]);
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $this->preguntar($medico, $this->studyIn($this->main))->assertNotFound();

        $this->assertNadaSalio();
    }

    public function test_en_una_unidad_sin_interpretacion_responde_404(): void
    {
        $this->main->update(['modules' => ['agenda', 'worklist']]);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $this->preguntar($tecnico, $this->studyIn($this->main))->assertNotFound();

        $this->assertNadaSalio();
    }

    public function test_con_la_pestana_y_el_modulo_sigue_respondiendo(): void
    {
        $this->main->update(['modules' => ['agenda', 'worklist', 'interpretacion']]);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $this->preguntar($tecnico, $this->studyIn($this->main))->assertOk()->assertJsonPath('reply', 'Resumen ficticio.');

        Http::assertSentCount(1);
    }

    public function test_sin_ver_interpretaciones_sigue_siendo_403(): void
    {
        // Recepción consulta resultados, pero no usa al Residente (`ver-interpretaciones`).
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->preguntar($recepcion, $this->studyIn($this->main))->assertForbidden();

        $this->assertNadaSalio();
    }
}
