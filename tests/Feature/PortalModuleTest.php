<?php

namespace Tests\Feature;

use App\Enums\BranchModule;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\ResultToken;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Módulo PORTAL por unidad (D-16; también decide lo que saldrá a Exclie): una unidad sin portal no emite
 * enlaces ni QR, y sus resultados no se abren en resultados.<dominio> aunque el enlace se haya
 * emitido antes. Con el portal encendido (NULL = todos los módulos) todo sigue igual.
 */
class PortalModuleTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function sinPortal(): void
    {
        $all = array_map(fn (BranchModule $m) => $m->value, BranchModule::cases());
        $this->branch->update(['modules' => array_values(array_diff($all, ['portal']))]);
    }

    public function test_sin_portal_no_se_emiten_enlaces_ni_qr(): void
    {
        $study = $this->study($this->patient());
        $interp = $this->approvedReport($study);
        $this->sinPortal();

        $this->assertFalse($study->fresh()->portalEnabled());
        $this->actingAs($this->staff(UserRole::RECEPCION))->getJson(route('studies.result-link', $study->id))->assertStatus(422);
        $html = app(InterpretationPdfService::class)->html($study->fresh(), collect([$interp]));
        $this->assertStringNotContainsString('QR de acceso', $html);
        $this->assertSame(0, ResultToken::count());

        // Última defensa: el modelo tampoco emite el enlace.
        $this->expectException(\DomainException::class);
        ResultToken::issueFor($study->fresh());
    }

    public function test_un_enlace_emitido_antes_deja_de_abrir_al_apagar_el_portal(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);
        $this->sinPortal();

        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.portal'))->assertSessionHas('error');
    }

    public function test_con_portal_todo_sigue_igual(): void
    {
        $study = $this->study($this->patient(), ['status' => StudyStatus::APROBADO]);
        $interp = $this->approvedReport($study);

        $this->assertTrue($study->portalEnabled());
        $this->actingAs($this->staff(UserRole::RECEPCION))->getJson(route('studies.result-link', $study->id))->assertOk();
        $this->assertStringContainsString('QR de acceso', app(InterpretationPdfService::class)->html($study->fresh(), collect([$interp])));
    }
}
