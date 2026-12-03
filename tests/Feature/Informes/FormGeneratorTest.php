<?php

namespace Tests\Feature\Informes;

use App\Domain\Informes\FormCalculator;
use App\Enums\UserRole;
use App\Models\FormDefinition;
use App\Models\FormInvite;
use App\Models\FormResponse;
use App\Models\FormVocabulary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Cédula 103, 106, 120, 138 y 139: generador de formularios con texto, número, cálculo,
 * vocabularios propios y mapas anatómicos; cuestionarios para el paciente por enlace.
 */
class FormGeneratorTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private function fields(int $vocabId): array
    {
        return [
            ['key' => 'datos', 'label' => 'Datos', 'type' => 'section'],
            ['key' => 'peso', 'label' => 'Peso', 'type' => 'number', 'unit' => 'kg', 'min' => 1, 'max' => 300, 'required' => true],
            ['key' => 'talla', 'label' => 'Talla', 'type' => 'number', 'unit' => 'm'],
            ['key' => 'imc', 'label' => 'IMC', 'type' => 'calc', 'expression' => 'peso / (talla * talla)', 'unit' => 'kg/m2'],
            ['key' => 'densidad', 'label' => 'Densidad mamaria', 'type' => 'select', 'vocabulary_id' => $vocabId],
            ['key' => 'lesiones', 'label' => 'Lesiones', 'type' => 'anatomy', 'map' => 'mama'],
            ['key' => 'notas', 'label' => 'Notas', 'type' => 'textarea'],
        ];
    }

    private function vocab(): FormVocabulary
    {
        return FormVocabulary::create(['name' => 'Densidad', 'coding_scheme' => '99DEMO', 'items' => [
            ['code' => 'A', 'label' => 'Grasa'], ['code' => 'C', 'label' => 'Heterogénea'],
        ]]);
    }

    public function test_solo_quien_gestiona_catalogos_crea_formularios_y_se_validan(): void
    {
        $v = $this->vocab();
        $body = ['name' => 'Mastografía estructurada', 'purpose' => 'estructurada', 'fields' => $this->fields($v->id)];
        $this->actingAs($this->user(UserRole::MEDICO))->post('/informes/formularios', $body)->assertForbidden();
        $this->actingAs($this->user(UserRole::ADMIN))->post('/informes/formularios', $body)->assertSessionHasNoErrors();
        $this->assertSame(1, FormDefinition::count());

        $bad = $body;
        $bad['fields'][3]['expression'] = 'peso * system(1)';
        $this->actingAs($this->user(UserRole::ADMIN))->post('/informes/formularios', $bad)->assertSessionHasErrors('fields');
        $bad['fields'][3]['expression'] = 'peso / notas';
        $this->actingAs($this->user(UserRole::ADMIN))->post('/informes/formularios', $bad)->assertSessionHasErrors('fields');
        $bad = $body;
        $bad['fields'][5]['map'] = 'rodilla';
        $this->actingAs($this->user(UserRole::ADMIN))->post('/informes/formularios', $bad)->assertSessionHasErrors('fields');
        $this->assertSame(1, FormDefinition::count());
    }

    public function test_respuesta_estructurada_recalcula_en_servidor_y_guarda_mapa(): void
    {
        $v = $this->vocab();
        $service = $this->service('Mastografía');
        $form = FormDefinition::create(['name' => 'Masto', 'purpose' => 'estructurada', 'study_type_id' => $service->id,
            'fields' => \App\Domain\Informes\FormSchema::normalizeFields($this->fields($v->id)), 'active' => true]);
        $m = $this->user(UserRole::MEDICO);
        $study = $this->study([$service], $m);

        $this->actingAs($m)->getJson("/studies/{$study->id}/forms")->assertOk()
            ->assertJsonPath('forms.0.fields.4.resolved_options.1.label', 'Heterogénea');
        $this->actingAs($m)->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => ['peso' => 'x']])->assertStatus(422);
        $this->actingAs($m)->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => ['peso' => 70, 'densidad' => 'Z']])->assertStatus(422);
        $this->actingAs($m)->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => [
            'peso' => 80, 'talla' => 2, 'imc' => 999, 'densidad' => 'C',
            'lesiones' => [['x' => 0.25, 'y' => 1.7, 'text' => 'Nódulo de 8 mm']], 'extra' => 'se ignora',
        ]])->assertCreated()->assertJsonPath('text', "DATOS\nPeso: 80 kg\nTalla: 2 m\nIMC: 20 kg/m2\nDensidad mamaria: Heterogénea\nLesiones: 1) Nódulo de 8 mm");

        $r = FormResponse::firstOrFail();
        $this->assertSame(20.0, (float) $r->data['imc']);
        $this->assertSame(1.0, (float) $r->data['lesiones'][0]['y']); // acotado a 0..1
        $this->assertArrayNotHasKey('extra', $r->data);
        $this->assertSame($form->fields, $r->fields_snapshot);

        // Recepción no llena la plantilla estructurada (es parte del reporte).
        $this->actingAs($this->user(UserRole::RECEPCION))->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => ['peso' => 70]])->assertForbidden();
    }

    public function test_cuestionario_por_enlace_de_un_solo_uso(): void
    {
        $service = $this->service('Resonancia');
        $form = FormDefinition::create(['name' => 'Seguridad en resonancia', 'purpose' => 'cuestionario', 'active' => true,
            'fields' => \App\Domain\Informes\FormSchema::normalizeFields([
                ['key' => 'marcapasos', 'label' => '¿Tiene marcapasos?', 'type' => 'yesno', 'required' => true],
                ['key' => 'peso', 'label' => 'Peso', 'type' => 'number'],
            ])]);
        $recepcion = $this->user(UserRole::RECEPCION);
        $study = $this->study([$service]);

        $url = $this->actingAs($recepcion)->postJson("/studies/{$study->id}/forms/{$form->id}/invite")->assertOk()->json('url');
        $token = basename($url);
        $this->assertSame(48, strlen($token));
        $this->assertNull(FormInvite::where('token_hash', $token)->first(), 'El token no se guarda en claro');

        auth()->logout();
        $this->get("/cuestionario/{$token}")->assertOk()->assertSee('Seguridad en resonancia')->assertDontSee('Ficticio');
        $this->post("/cuestionario/{$token}", ['data' => []])->assertSessionHasErrors('data.marcapasos');
        $this->post("/cuestionario/{$token}", ['data' => ['marcapasos' => false, 'peso' => 61]])->assertOk();
        $this->assertSame('paciente', FormResponse::firstOrFail()->answered_by);
        $this->post("/cuestionario/{$token}", ['data' => ['marcapasos' => true]])->assertStatus(410);
        $this->get("/cuestionario/{$token}")->assertOk()->assertSee('"expired":true', false);

        // 106: el personal lo consulta en la ventana del estudio.
        $this->actingAs($recepcion)->getJson("/studies/{$study->id}/forms")->assertOk()
            ->assertJsonPath('responses.0.answered_by', 'paciente')->assertJsonPath('responses.0.text', "¿Tiene marcapasos?: No\nPeso: 61");
        // Un enlace vencido no sirve.
        [$inv, $t2] = FormInvite::issue($form, $study, null);
        $inv->update(['expires_at' => now()->subMinute()]);
        $this->post("/cuestionario/{$t2}", ['data' => ['marcapasos' => true]])->assertStatus(410);
    }

    public function test_calculadora_sin_eval(): void
    {
        $c = new FormCalculator;
        $this->assertSame(7.0, $c->evaluate('1 + 2 * 3', []));
        $this->assertSame(9.0, $c->evaluate('(1 + 2) * a', ['a' => 3]));
        $this->assertSame(-2.0, $c->evaluate('-a + 1', ['a' => 3]));
        $this->assertNull($c->evaluate('a / b', ['a' => 1, 'b' => 0]));
        $this->assertNull($c->evaluate('a + 1', ['a' => null]));
        $this->expectException(\InvalidArgumentException::class);
        $c->evaluate('phpinfo()', []);
    }
}
