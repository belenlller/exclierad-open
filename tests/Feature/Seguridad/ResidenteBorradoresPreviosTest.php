<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-05. Al contexto del Residente entraba la interpretación vigente de cada estudio
 * previo aunque fuera un borrador, y InterpretationPolicy::view reserva los borradores a quien escribe
 * interpretaciones: un técnico, un administrativo o una dependencia recibían en la respuesta del modelo el texto
 * de un reporte que aún no es resultado oficial y que no pueden abrir en pantalla. Ahora de cada estudio previo
 * entra solo una interpretación que esa persona puede ver (la última aprobada, para quien no escribe). El
 * proveedor está simulado: se revisa lo que se le mandó. Datos ficticios.
 */
class ResidenteBorradoresPreviosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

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
            '*/models/gemini-3.1-pro-preview:generateContent' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Resumen ficticio.']]]]],
                'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
            ]),
        ]);

        $this->paciente = $this->patient();
    }

    private function estudio(string $fecha): Study
    {
        $study = Study::create([
            'patient_id' => $this->paciente->id, 'branch_id' => $this->main->id, 'payer_id' => $this->payer->id,
            'study_date' => $fecha, 'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($this->studyType->id);

        return $study;
    }

    /** Versiones viejas con is_current = NULL, como las deja el sistema (nunca false). */
    private function interpretacion(Study $study, string $texto, int $version, bool $vigente, StudyStatus $status): void
    {
        Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => "<p>{$texto}</p>",
            'is_current' => $vigente ? true : null, 'version' => $version, 'status' => $status->value,
        ]);
    }

    private function contextoPara(User $user, Study $abierto): string
    {
        $this->actingAs($user)->postJson(route('interpretations.resident-chat'), [
            'study_id' => $abierto->id, 'message' => '¿Qué dicen los estudios previos?',
        ])->assertOk();

        Http::assertSentCount(1);
        $enviado = '';
        Http::assertSent(function (HttpRequest $r) use (&$enviado) {
            $enviado = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return true;
        });

        return $enviado;
    }

    public function test_al_tecnico_no_le_llega_el_borrador_de_un_estudio_previo(): void
    {
        $abierto = $this->estudio('2026-11-30 10:00:00');
        $previo = $this->estudio('2026-10-01 10:00:00');
        $this->interpretacion($previo, 'BORRADOR SIN FIRMAR FICTICIO', 1, true, StudyStatus::EN_PROCESO);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $contexto = $this->contextoPara($tecnico, $abierto);

        $this->assertStringNotContainsString('BORRADOR SIN FIRMAR FICTICIO', $contexto);
        // El estudio previo sí aparece (su unidad es la del técnico), sin texto de reporte.
        $this->assertStringContainsString('[2026-10-01]', $contexto);
        $this->assertStringContainsString('(sin interpretación aprobada)', $contexto);
    }

    public function test_si_la_version_vigente_es_borrador_entra_la_ultima_aprobada(): void
    {
        $abierto = $this->estudio('2026-11-30 10:00:00');
        $previo = $this->estudio('2026-10-01 10:00:00');
        $this->interpretacion($previo, 'VERSION UNO APROBADA FICTICIA', 1, false, StudyStatus::APROBADO);
        $this->interpretacion($previo, 'VERSION DOS EN CORRECCION FICTICIA', 2, true, StudyStatus::EN_REVISION);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $contexto = $this->contextoPara($tecnico, $abierto);

        $this->assertStringContainsString('VERSION UNO APROBADA FICTICIA', $contexto);
        $this->assertStringNotContainsString('VERSION DOS EN CORRECCION FICTICIA', $contexto);
    }

    public function test_el_administrativo_que_ve_todas_las_unidades_tampoco_recibe_borradores(): void
    {
        // Ve todos los estudios (StudyPolicy::view), pero no escribe interpretaciones: el filtro de unidad no lo
        // cubre, solo el de borradores.
        $abierto = $this->estudio('2026-11-30 10:00:00');
        $previo = $this->estudio('2026-10-01 10:00:00');
        $this->interpretacion($previo, 'BORRADOR SIN FIRMAR FICTICIO', 1, true, StudyStatus::EN_PROCESO);
        $administrativo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);

        $this->assertStringNotContainsString('BORRADOR SIN FIRMAR FICTICIO', $this->contextoPara($administrativo, $abierto));
    }

    public function test_el_medico_que_escribe_interpretaciones_sigue_viendo_el_borrador(): void
    {
        $abierto = $this->estudio('2026-11-30 10:00:00');
        $previo = $this->estudio('2026-10-01 10:00:00');
        $this->interpretacion($previo, 'VERSION UNO APROBADA FICTICIA', 1, false, StudyStatus::APROBADO);
        $this->interpretacion($previo, 'VERSION DOS EN CORRECCION FICTICIA', 2, true, StudyStatus::EN_REVISION);
        $medico = $this->staff(UserRole::MEDICO, $this->main);

        $contexto = $this->contextoPara($medico, $abierto);

        // Para quien interpreta nada cambia: la versión vigente, aunque sea borrador.
        $this->assertStringContainsString('VERSION DOS EN CORRECCION FICTICIA', $contexto);
    }

    public function test_un_estudio_sin_interpretaciones_se_sigue_marcando_asi(): void
    {
        $abierto = $this->estudio('2026-11-30 10:00:00');
        $this->estudio('2026-10-01 10:00:00');
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $this->assertStringContainsString('(sin interpretación registrada)', $this->contextoPara($tecnico, $abierto));
    }
}
