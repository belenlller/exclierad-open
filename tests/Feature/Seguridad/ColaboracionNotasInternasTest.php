<?php

namespace Tests\Feature\Seguridad;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Events\Colaboracion\CollabBroadcast;
use App\Models\Setting;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Las notas internas (solo médicos radiólogos) salían completas por la colaboración: en la foto de la sesión
 * (CollabSessionController::studyNotes sin visibleTo) y en el aviso por WebSocket a todos los participantes. Es la
 * prueba de la segunda revisión 2.0 (ColaboracionSegundaTest) invertida. Datos ficticios.
 */
class ColaboracionNotasInternasTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        config([
            'colaboracion.enabled' => true,
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'llave-de-prueba',
            'broadcasting.connections.reverb.secret' => 'secreto-de-prueba',
            'broadcasting.connections.reverb.app_id' => '1001',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 9,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        app(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');
        Event::fake([CollabBroadcast::class]);
    }

    public function test_la_nota_interna_no_llega_al_tecnico_por_la_sesion_de_colaboracion(): void
    {
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $study->forceFill(['pacs_study_uid' => '2.25.900000000000000000079', 'radiologist_id' => $medico->id])->save();

        $uuid = $this->actingAs($medico)->postJson('/colaboracion', ['study_id' => $study->id, 'user_ids' => [$tecnico->id]])
            ->assertCreated()->json('uuid');
        $this->actingAs($medico)->postJson(route('informes.notes.store', $study->id), ['body' => 'Sospecha interna a confirmar', 'internal' => true])
            ->assertCreated();
        $this->actingAs($medico)->postJson(route('informes.notes.store', $study->id), ['body' => 'Nota para todos', 'internal' => false])
            ->assertCreated();

        // La foto al entrar: el técnico ve la nota para todos y no la interna; el médico, las dos.
        $snapshot = (string) $this->actingAs($tecnico)->getJson("/colaboracion/{$uuid}")->assertOk()->getContent();
        $this->assertStringNotContainsString('Sospecha interna', $snapshot);
        $this->assertStringContainsString('Nota para todos', $snapshot);
        $this->assertStringContainsString('Sospecha interna', (string) $this->actingAs($medico)->getJson("/colaboracion/{$uuid}")->getContent());

        // El canal de la sesión es uno para todos: la interna no sale por ahí; la otra, sí.
        Event::assertNotDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'note'
            && ($e->data['body'] ?? null) === 'Sospecha interna a confirmar');
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'note' && $e->uuid === $uuid
            && ($e->data['body'] ?? null) === 'Nota para todos');
    }
}
