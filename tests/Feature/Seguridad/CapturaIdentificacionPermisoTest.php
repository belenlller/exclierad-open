<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\User;
use App\Models\UserViewOverride;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-02. La captura de datos desde la foto de una identificación (`patients.scan-id`)
 * estaba abierta a cualquier perfil con sesión: un médico o un residente mandaba fotos al proveedor de IA y
 * gastaba créditos, aunque el botón solo aparece donde se da de alta un paciente. Ahora la piden las mismas
 * reglas de esas dos pantallas: Pacientes (`ver-pacientes` + crear) o la Lista de trabajo (`operar-worklist` +
 * crear). El proveedor está simulado. Imagen y datos ficticios.
 */
class CapturaIdentificacionPermisoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.api_key' => 'clave-de-prueba']);
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->clinicWallet()->update(['balance' => 100, 'grace_limit' => 0]);

        Http::preventStrayRequests();
        Http::fake([
            '*/models/gemini-3.8-flash:generateContent' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([
                    'document_type' => 'INE', 'curp' => null,
                    'fields' => ['first_name' => 'Nombre Ficticio', 'paternal_last_name' => 'Apellido Ficticio'],
                    'confidence' => ['first_name' => 0.9, 'paternal_last_name' => 0.9],
                ])]]]]],
                'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
            ]),
        ]);
    }

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value,
        ]);
    }

    private function escanear(User $user): TestResponse
    {
        return $this->actingAs($user)->post(route('patients.scan-id'), [
            'image' => UploadedFile::fake()->image('identificacion.jpg', 64, 40),
        ], ['Accept' => 'application/json']);
    }

    public function test_quien_no_da_de_alta_pacientes_recibe_403_sin_llamar_al_proveedor(): void
    {
        foreach ([UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE,
            UserRole::DEPENDENCIA, UserRole::DOCTOR] as $role) {
            $this->escanear($this->user($role))->assertForbidden();
        }

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count(), 'No se cobra ni se registra uso de IA.');
    }

    public function test_sin_crear_en_pacientes_ni_en_la_lista_de_trabajo_tampoco(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        foreach (['menu.pacientes', 'menu.worklist'] as $vista) {
            UserViewOverride::create(['user_id' => $recepcion->id, 'view_key' => $vista, 'capability' => 'crear', 'enabled' => false]);
        }

        $this->escanear($recepcion)->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count());
    }

    public function test_los_perfiles_que_dan_de_alta_pacientes_siguen_usandola(): void
    {
        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::CAPTURISTA, UserRole::ADMINISTRATIVO, UserRole::ADMIN] as $role) {
            $this->escanear($this->user($role))->assertOk()
                ->assertJsonPath('fields.first_name', 'Nombre Ficticio')
                ->assertJsonPath('document_type', 'INE');
        }

        Http::assertSentCount(5);
    }

    public function test_basta_una_de_las_dos_pantallas_de_alta(): void
    {
        // Sin crear en Pacientes, pero sí en la Lista de trabajo (paciente nuevo al registrar el estudio).
        $soloLista = $this->user(UserRole::RECEPCION);
        UserViewOverride::create(['user_id' => $soloLista->id, 'view_key' => 'menu.pacientes', 'capability' => 'crear', 'enabled' => false]);
        $this->escanear($soloLista)->assertOk();

        // Sin crear en la Lista de trabajo, pero sí en Pacientes.
        $soloPacientes = $this->user(UserRole::RECEPCION);
        UserViewOverride::create(['user_id' => $soloPacientes->id, 'view_key' => 'menu.worklist', 'capability' => 'crear', 'enabled' => false]);
        $this->escanear($soloPacientes)->assertOk();

        Http::assertSentCount(2);
    }
}
