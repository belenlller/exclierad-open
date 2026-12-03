<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyAccessGrant;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-02. El Residente armaba su contexto con los 8 estudios previos más recientes del
 * paciente sin ninguna regla de acceso: un técnico con un estudio de su unidad recibía en la respuesta las
 * interpretaciones de estudios de otra unidad que no puede abrir. Ahora cada estudio previo pasa por
 * StudyPolicy::viewResults, la misma regla que el estudio abierto; para quien ve todos nada cambia.
 * El proveedor está simulado: se revisa lo que se le mandó. Datos ficticios.
 */
class ResidenteEstudiosPreviosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const GEMINI = '*/models/gemini-3.1-pro-preview:generateContent';

    private Patient $paciente;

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
            self::GEMINI => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Resumen ficticio.']]]]],
                'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
            ]),
        ]);

        $this->paciente = $this->patient();
    }

    /**
     * Estudio del mismo paciente en esa unidad, con su interpretación vigente y aprobada (los borradores de estudios
     * previos se prueban aparte en ResidenteBorradoresPreviosTest: aquí solo cuenta la unidad).
     */
    private function estudio(Branch $branch, string $fecha, ?string $hallazgo = null): Study
    {
        $study = Study::create([
            'patient_id' => $this->paciente->id, 'branch_id' => $branch->id, 'payer_id' => $this->payer->id,
            'study_date' => $fecha, 'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($this->studyType->id);
        if ($hallazgo !== null) {
            Interpretation::create([
                'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => "<p>{$hallazgo}</p>",
                'is_current' => true, 'version' => 1, 'status' => StudyStatus::APROBADO->value,
            ]);
        }

        return $study;
    }

    /** Lo que recibió el modelo simulado en la única petición. */
    private function preguntarYLeerContexto(User $user, Study $abierto): string
    {
        $this->actingAs($user)->postJson(route('interpretations.resident-chat'), [
            'study_id' => $abierto->id, 'message' => '¿Qué estudios previos tiene?',
        ])->assertOk();

        Http::assertSentCount(1);
        $enviado = '';
        Http::assertSent(function (HttpRequest $r) use (&$enviado) {
            $enviado = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return true;
        });

        return $enviado;
    }

    public function test_al_tecnico_no_le_llegan_interpretaciones_de_estudios_de_otra_unidad(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        $this->estudio($this->main, '2026-10-01 10:00:00', 'HALLAZGO PROPIO FICTICIO');
        $this->estudio($this->other, '2026-11-01 10:00:00', 'HALLAZGO DE OTRA UNIDAD FICTICIO');
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $contexto = $this->preguntarYLeerContexto($tecnico, $abierto);

        $this->assertStringContainsString('HALLAZGO PROPIO FICTICIO', $contexto);
        $this->assertStringNotContainsString('HALLAZGO DE OTRA UNIDAD FICTICIO', $contexto);
        $this->assertStringNotContainsString('2026-11-01', $contexto, 'Ni la fecha del estudio ajeno.');
    }

    public function test_con_acceso_temporal_vigente_ese_estudio_si_entra(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        $ajeno = $this->estudio($this->other, '2026-11-01 10:00:00', 'HALLAZGO COMPARTIDO FICTICIO');
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        StudyAccessGrant::create([
            'study_id' => $ajeno->id, 'user_id' => $tecnico->id, 'granted_by' => $admin->id,
            'reason' => 'Interconsulta ficticia', 'expires_at' => now()->addHour(),
        ]);

        $this->assertStringContainsString('HALLAZGO COMPARTIDO FICTICIO', $this->preguntarYLeerContexto($tecnico, $abierto));
    }

    public function test_el_tope_de_ocho_se_llena_con_los_que_puede_ver(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        // Nueve recientes de otra unidad y dos más antiguos de la suya: el tope se cuenta solo con los que puede ver.
        for ($i = 1; $i <= 9; $i++) {
            $this->estudio($this->other, sprintf('2026-11-%02d 10:00:00', $i + 10), "AJENO {$i} FICTICIO");
        }
        $this->estudio($this->main, '2026-03-01 10:00:00', 'PROPIO ANTIGUO UNO');
        $this->estudio($this->main, '2026-02-01 10:00:00', 'PROPIO ANTIGUO DOS');
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $contexto = $this->preguntarYLeerContexto($tecnico, $abierto);

        $this->assertStringContainsString('PROPIO ANTIGUO UNO', $contexto);
        $this->assertStringContainsString('PROPIO ANTIGUO DOS', $contexto);
        $this->assertStringNotContainsString('AJENO', $contexto);
    }

    public function test_para_el_medico_que_ve_todos_el_contexto_no_cambia(): void
    {
        $abierto = $this->estudio($this->main, '2026-11-30 10:00:00');
        for ($i = 1; $i <= 10; $i++) {
            $this->estudio($i % 2 ? $this->other : $this->main, sprintf('2026-10-%02d 10:00:00', $i + 10), "PREVIO {$i}X FICTICIO");
        }
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $contexto = $this->preguntarYLeerContexto($medico, $abierto);

        // Los ocho más recientes de cualquier unidad, como antes; los dos más antiguos quedan fuera.
        for ($i = 3; $i <= 10; $i++) {
            $this->assertStringContainsString("PREVIO {$i}X FICTICIO", $contexto);
        }
        $this->assertStringNotContainsString('PREVIO 1X FICTICIO', $contexto);
        $this->assertStringNotContainsString('PREVIO 2X FICTICIO', $contexto);
    }
}
