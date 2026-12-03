<?php

namespace Tests\Feature\Matriz2;

use App\Enums\UserRole;
use App\Models\StudyCollabNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/** Matriz 2, renglón 22: notas internas que solo ven y escriben los médicos radiólogos. */
class NotasInternasTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    public function test_la_nota_interna_solo_la_ven_los_radiologos(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study([$this->service('TC de cráneo')], $medico);
        $this->actingAs($medico)->postJson(route('informes.notes.store', $study->id), ['body' => 'Nota para todo el equipo'])->assertCreated();
        $this->actingAs($medico)->postJson(route('informes.notes.store', $study->id), ['body' => 'Sospecha a confirmar con previos', 'internal' => true])
            ->assertCreated()->assertJsonCount(2, 'notes');
        $this->assertTrue(StudyCollabNote::where('internal', true)->exists());

        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $residente = $this->user(UserRole::RADIOLOGO_RESIDENTE);
        foreach ([$maestro, $residente] as $u) {
            $this->actingAs($u)->getJson(route('informes.notes', $study->id))->assertOk()->assertJsonCount(2, 'notes')->assertJsonPath('can_internal', true);
        }
        foreach ([UserRole::TECNICO, UserRole::RECEPCION, UserRole::ADMIN] as $role) {
            $res = $this->actingAs($this->user($role))->getJson(route('informes.notes', $study->id))->assertOk()
                ->assertJsonCount(1, 'notes')->assertJsonPath('can_internal', false);
            $this->assertStringNotContainsString('Sospecha', $res->getContent());
        }

        // El aviso de notas nuevas tampoco cuenta la interna para quien no es radiólogo.
        $since = now()->subMinute()->toIso8601String();
        $this->actingAs($this->user(UserRole::TECNICO))->getJson(route('informes.feed', ['ids' => [$study->id], 'since' => $since]))
            ->assertOk()->assertJsonPath('new_notes.'.$study->id, 1);
        $this->actingAs($maestro)->getJson(route('informes.feed', ['ids' => [$study->id], 'since' => $since]))
            ->assertOk()->assertJsonPath('new_notes.'.$study->id, 2);
    }

    public function test_solo_un_radiologo_escribe_una_nota_interna(): void
    {
        $study = $this->study([$this->service('RX de tórax')], $this->user(UserRole::MEDICO));
        foreach ([UserRole::TECNICO, UserRole::RECEPCION, UserRole::ADMIN] as $role) {
            $this->actingAs($this->user($role))->postJson(route('informes.notes.store', $study->id), ['body' => 'x', 'internal' => true])->assertForbidden();
        }
        $this->assertSame(0, StudyCollabNote::count());
    }
}
