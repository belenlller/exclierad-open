<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Informes\FormSchema;
use App\Enums\UserRole;
use App\Models\FormDefinition;
use App\Models\FormInvite;
use App\Models\FormResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, menores de pocas líneas: M3 (cuestionario de un uso con dos envíos a la vez),
 * M6 (CSV que se abre en hoja de cálculo) y M7 (`can:ver-imagenes` en la ruta del visor). M2 está en
 * Hl7OrigenTest. Datos ficticios.
 */
class MenoresTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    public function test_m3_dos_envios_a_la_vez_del_cuestionario_guardan_una_sola_respuesta(): void
    {
        $this->withoutVite();
        $form = FormDefinition::create(['name' => 'Seguridad en resonancia', 'purpose' => 'cuestionario', 'active' => true,
            'fields' => FormSchema::normalizeFields([['key' => 'marcapasos', 'label' => '¿Tiene marcapasos?', 'type' => 'yesno', 'required' => true]])]);
        $study = $this->study([$this->service('Resonancia')]);
        $url = $this->actingAs($this->user(UserRole::RECEPCION))->postJson("/studies/{$study->id}/forms/{$form->id}/invite")->assertOk()->json('url');
        $token = basename($url);
        auth()->guard('web')->logout();
        $inviteId = (int) FormInvite::query()->value('id');

        // El otro envío gana justo después de que este leyó el enlace como vigente (findUsable).
        $raced = false;
        DB::listen(function ($query) use (&$raced, $inviteId) {
            if (! $raced && str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'form_invites')) {
                $raced = true;
                $invite = FormInvite::find($inviteId);
                FormResponse::create(['form_definition_id' => $invite->form_definition_id, 'study_id' => $invite->study_id,
                    'study_type_id' => $invite->definition->study_type_id, 'data' => ['marcapasos' => false],
                    'fields_snapshot' => [], 'user_id' => null, 'answered_by' => 'paciente']);
                DB::table('form_invites')->where('id', $inviteId)->update(['used_at' => now()]);
            }
        });
        $this->post("/cuestionario/{$token}", ['data' => ['marcapasos' => true]])->assertStatus(410);
        $this->assertTrue($raced);
        $this->assertSame(1, FormResponse::count(), 'Solo la respuesta del envío que ganó.');
    }

    public function test_m6_el_csv_neutraliza_formulas_tras_tabulador_o_retorno(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        // El nombre del servicio sale tal cual en la columna «servicio» (lo captura quien gestiona catálogos).
        foreach (["\t=HYPERLINK(\"http://ejemplo.test\")", "\r+1+1", '=1+1'] as $name) {
            $this->study([$this->service($name)])->update(['study_date' => now()]);
        }
        $def = ['source' => 'estudios', 'columns' => ['folio', 'servicio'], 'group_by' => [], 'filters' => ['from' => now()->subDay()->toDateString()]];

        $csv = $this->actingAs($admin)->postJson('/informes/reportes/export', ['definition' => $def])->assertOk()->getContent();
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, str_replace("\u{FEFF}", '', $csv));
        rewind($fh);
        $cells = [];
        fgetcsv($fh, escape: '\\');
        while (($row = fgetcsv($fh, escape: '\\')) !== false) {
            $cells[] = $row[1] ?? '';
        }
        $this->assertCount(3, $cells);
        foreach ($cells as $cell) {
            $this->assertMatchesRegularExpression('/^[^=+\-@\t\r]/', (string) $cell, 'Ninguna celda empieza con algo que la hoja de cálculo ejecute.');
        }
    }

    public function test_m7_la_ruta_del_visor_exige_ver_imagenes_antes_del_controlador(): void
    {
        $route = app('router')->getRoutes()->getByName('viewer.objects');
        $this->assertContains('can:ver-imagenes', $route->gatherMiddleware());
        foreach (['viewer.priors', 'viewer.report', 'viewer.film', 'viewer.secondary-captures', 'viewer.key-objects', 'viewer.presentation-states', 'viewer.original'] as $name) {
            $this->assertContains('can:ver-imagenes', app('router')->getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
        // Un puesto sin el permiso recibe 403 aun con un UID mal formado (antes, 404 desde el controlador).
        $sinPermiso = $this->user(UserRole::DEPENDENCIA);
        $this->assertFalse($sinPermiso->can('ver-imagenes'));
        $this->actingAs($sinPermiso)->getJson('/api/viewer/objects?study=x')->assertForbidden();
    }
}
