<?php

namespace Tests\Feature\Informes;

use App\Enums\UserRole;
use App\Models\ReportCode;
use App\Models\ReportTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Cédula 117, 124, 125 y 142: plantillas y frases por médico en árbol, públicas o privadas,
 * administradas por él mismo y ligadas a BI-RADS, CIE-10 o ACR.
 */
class TemplateTreeTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    public function test_el_medico_publica_su_frase_y_solo_el_la_edita(): void
    {
        $a = $this->user(UserRole::MEDICO);
        $b = $this->user(UserRole::MEDICO);

        $this->actingAs($a)->postJson('/report-templates', [
            'name' => 'Calcificaciones benignas', 'folder' => 'Mama/Tamizaje', 'kind' => 'frase', 'is_public' => true,
            'body' => 'Calcificaciones de aspecto benigno.', 'codes' => [['system' => 'BIRADS', 'code' => '2', 'description' => 'Hallazgo benigno']],
        ])->assertCreated();
        $this->actingAs($a)->postJson('/report-templates', ['name' => 'Privada', 'kind' => 'plantilla', 'body' => 'x'])->assertCreated();
        // Un médico no crea institucionales.
        $this->actingAs($a)->postJson('/report-templates', ['name' => 'Inst', 'scope' => 'global', 'body' => 'x'])->assertCreated();
        $this->assertSame(0, ReportTemplate::where('scope', 'global')->where('name', 'Inst')->count());

        $seen = collect($this->actingAs($b)->getJson('/report-templates')->assertOk()->json('templates'));
        $frase = $seen->firstWhere('name', 'Calcificaciones benignas');
        $this->assertNotNull($frase);
        $this->assertSame('Mama/Tamizaje', $frase['folder']);
        $this->assertSame('frase', $frase['kind']);
        $this->assertSame('2', $frase['codes'][0]['code']);
        $this->assertFalse($frase['mine']);
        $this->assertNull($seen->firstWhere('name', 'Privada'), 'La privada no la ve otro médico');

        $this->actingAs($b)->putJson("/report-templates/{$frase['id']}", ['name' => 'Cambio'])->assertForbidden();
        $this->actingAs($b)->deleteJson("/report-templates/{$frase['id']}")->assertForbidden();
        $this->actingAs($a)->putJson("/report-templates/{$frase['id']}", ['name' => 'Calcificaciones', 'kind' => 'frase', 'is_public' => false, 'folder' => 'Mama'])->assertOk();
        $this->assertNull(collect($this->actingAs($b)->getJson('/report-templates')->json('templates'))->firstWhere('id', $frase['id']));
        $this->actingAs($a)->postJson('/report-templates', ['name' => 'Mala', 'folder' => '/Mama/'])->assertStatus(422);
    }

    public function test_admin_crea_institucional_y_recepcion_no_escribe(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->postJson('/report-templates', ['name' => 'Inst', 'scope' => 'global', 'body' => 'x'])->assertCreated();
        $this->assertSame(1, ReportTemplate::where('scope', 'global')->where('name', 'Inst')->count());
        $this->actingAs($this->user(UserRole::RECEPCION))->postJson('/report-templates', ['name' => 'x'])->assertForbidden();
    }

    public function test_buscador_de_codigos_birads_y_acr_cargado_por_el_cliente(): void
    {
        $m = $this->user(UserRole::MEDICO);
        $this->actingAs($m)->getJson('/report-codes/search?system=BIRADS&q=4')->assertOk()
            ->assertJsonFragment(['code' => '4A'])->assertJsonPath('loaded', true);
        $this->actingAs($m)->getJson('/report-codes/search?system=ACR&q=')->assertOk()->assertJsonPath('loaded', false);

        // El cliente carga su catálogo ACR desde CSV (datos ficticios de prueba).
        $csv = tempnam(sys_get_temp_dir(), 'acr');
        file_put_contents($csv, "codigo,descripcion\nZ01.1,Código ficticio uno\nZ01.2,\"Código ficticio, dos\"\n");
        $this->artisan('informes:cargar-codigos', ['system' => 'ACR', 'file' => $csv])->assertSuccessful();
        $this->artisan('informes:cargar-codigos', ['system' => 'ACR', 'file' => $csv])->assertSuccessful(); // idempotente
        unlink($csv);
        $this->assertSame(2, ReportCode::where('system', 'ACR')->count());
        $this->actingAs($m)->getJson('/report-codes/search?system=ACR&q=Z01')->assertOk()
            ->assertJsonPath('loaded', true)->assertJsonFragment(['description' => 'Código ficticio, dos']);
        // Las 10 categorías BI-RADS viven en código y coinciden con las de la doble lectura.
        $this->assertSame(array_map('strval', array_keys(\App\Domain\Informes\DoubleReading::CATEGORIES)), array_map('strval', array_keys(\App\Domain\Informes\Birads::CATEGORIES)));
        $this->actingAs($m)->getJson('/report-codes/search?system=BIRADS&q=benigno')->assertOk()->assertJsonCount(2, 'results');
    }
}
