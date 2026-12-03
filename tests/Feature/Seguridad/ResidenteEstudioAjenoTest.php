<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyAccessGrant;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-02. El Residente (asistente clínico con IA) recibía cualquier `study_id`:
 * con `ver-interpretaciones` un técnico pedía el resumen del historial del paciente de un estudio de otra
 * unidad, y el servicio armaba el contexto (nombre, edad, estudios previos e interpretaciones) y lo
 * mandaba al modelo. Ahora rige StudyPolicy::viewResults en el controlador, antes de llamar al servicio.
 * El proveedor está simulado y cualquier petición no simulada revienta la prueba. Datos ficticios.
 */
class ResidenteEstudioAjenoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const GEMINI = '*/models/gemini-3.1-pro-preview:generateContent';

    private const RESPUESTA = 'Resumen ficticio del Residente.';

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        // El Residente responde solo con su interruptor encendido (apagado por omisión; ResidenteInterruptorTest).
        Setting::set('residente_ia_enabled', true);

        config(['services.gemini.api_key' => 'clave-de-prueba']);
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->clinicWallet()->update(['balance' => 100, 'grace_limit' => 0]);

        Http::preventStrayRequests();
        Http::fake([
            self::GEMINI => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => self::RESPUESTA]]]]],
                'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
            ]),
        ]);
    }

    private function preguntar(User $user, Study $study): TestResponse
    {
        return $this->actingAs($user)->postJson(route('interpretations.resident-chat'), [
            'study_id' => $study->id,
            'message' => '¿Tiene estudios previos?',
        ]);
    }

    private function nombreDelPaciente(Study $study): string
    {
        return (string) $study->patient->first_name.' '.$study->patient->paternal_last_name;
    }

    public function test_un_tecnico_no_pide_el_resumen_de_un_estudio_de_otra_unidad(): void
    {
        $ajeno = $this->studyIn($this->other);
        $ajeno->patient->update(['first_name' => 'Paciente Ajeno']);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $res = $this->preguntar($tecnico, $ajeno);

        $res->assertForbidden();
        $this->assertStringNotContainsString('Paciente Ajeno', (string) $res->getContent());
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count(), 'No se cobra ni se registra uso de IA.');
    }

    public function test_un_tecnico_sin_unidad_tampoco(): void
    {
        $ajeno = $this->studyIn($this->other);
        $tecnico = $this->staff(UserRole::TECNICO, null);

        $this->preguntar($tecnico, $ajeno)->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count());
    }

    public function test_en_su_unidad_el_tecnico_sigue_usando_al_residente(): void
    {
        $propio = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $this->preguntar($tecnico, $propio)->assertOk()->assertJsonPath('reply', self::RESPUESTA);

        // El servicio sí armó el contexto del paciente de ese estudio y lo mandó al modelo simulado.
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-3.1-pro-preview')
            && str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), $this->nombreDelPaciente($propio)));
        $this->assertSame(1, AiUsageLog::count());
    }

    public function test_con_acceso_temporal_vigente_el_tecnico_si_lo_consulta(): void
    {
        $ajeno = $this->studyIn($this->other);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $acceso = StudyAccessGrant::create([
            'study_id' => $ajeno->id, 'user_id' => $tecnico->id, 'granted_by' => $admin->id,
            'reason' => 'Interconsulta ficticia', 'expires_at' => now()->subMinute(),
        ]);

        // Vencido: no basta.
        $this->preguntar($tecnico, $ajeno)->assertForbidden();
        Http::assertNothingSent();

        // Vigente (matriz 2, renglón 15: ver el estudio y sus resultados).
        $acceso->update(['expires_at' => now()->addHour()]);
        $this->preguntar($tecnico, $ajeno)->assertOk()->assertJsonPath('reply', self::RESPUESTA);
        Http::assertSentCount(1);
    }

    public function test_el_medico_sigue_consultando_estudios_de_cualquier_unidad(): void
    {
        // Los radiólogos interpretan estudios de cualquier sede (StudyPolicy::view).
        $ajeno = $this->studyIn($this->other);
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $this->preguntar($medico, $ajeno)->assertOk()->assertJsonPath('reply', self::RESPUESTA);
        Http::assertSentCount(1);
    }
}
