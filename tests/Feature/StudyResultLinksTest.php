<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ResultToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Lado del personal: reemitir enlace, imprimir ficha con QR y revocar (con bitácora y por rol).
 * Es el camino de recepción para quien trae un resultado del sistema anterior o no tiene correo.
 */
class StudyResultLinksTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpPortalFixtures();
    }

    public function test_recepcion_reemite_un_enlace_que_se_ve_una_sola_vez(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $previo = ResultToken::issueFor($study);
        $recepcion = $this->staff(UserRole::RECEPCION);

        $res = $this->actingAs($recepcion)->postJson(route('studies.links.store', $study->id), ['revoke_previous' => true])
            ->assertOk()->assertJsonStructure(['url', 'expires_at']);

        $this->assertStringContainsString('/resultados/ver/', $res->json('url'));
        $plain = basename(parse_url($res->json('url'), PHP_URL_PATH));
        $nuevo = ResultToken::findByPlainToken($plain);
        $this->assertSame('staff', $nuevo->channel);
        $this->assertSame($recepcion->id, $nuevo->issued_by_user_id);
        $this->assertTrue($previo->fresh()->isRevoked(), 'Con «revocar anteriores», el enlace previo deja de abrir.');
        $this->assertSame($recepcion->id, $previo->fresh()->revoked_by_user_id);
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_TOKEN_REISSUED', 'model_id' => $nuevo->id, 'user_id' => $recepcion->id]);
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_TOKEN_REVOKED', 'model_id' => $previo->id, 'user_id' => $recepcion->id]);

        // La vista del personal lista los enlaces con su estado, nunca el valor ni su hash.
        $this->get(route('studies.links.index', $study->id))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('StudyResultLinks')
            ->has('tokens', 2)
            ->where('tokens.0.state', 'vigente')
            ->where('tokens.1.state', 'revocado')
            ->missing('tokens.0.token_hash')
            ->where('canRevoke', true));
        $this->assertStringNotContainsString($plain, json_encode(session()->all()), 'El enlace en claro no queda en la sesión.');
    }

    public function test_la_ficha_impresa_lleva_qr_y_ninguna_credencial(): void
    {
        config(['portal.url' => 'https://resultados.centro.test', 'portal.host' => 'resultados.centro.test']);
        $patient = $this->patient(['first_name' => 'Rosa', 'birth_date' => '1961-07-19']);
        $study = $this->study($patient);
        $recepcion = $this->staff(UserRole::RECEPCION);

        $html = $this->actingAs($recepcion)->post(route('studies.links.ficha', $study->id))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
            ->getContent();

        $token = ResultToken::where('study_id', $study->id)->where('channel', 'ficha')->sole();
        $this->assertStringContainsString('<svg', $html, 'QR en SVG.');
        $this->assertStringContainsString('https://resultados.centro.test/resultados/ver/', $html, 'El QR apunta al host del portal.');
        $this->assertStringContainsString('fecha de nacimiento', $html);
        $this->assertStringNotContainsString('19/07/1961', $html, 'La ficha no imprime la fecha de nacimiento.');
        $this->assertStringNotContainsString('1961-07-19', $html);
        // Nada de usuario ni contraseña impresos.
        $this->assertDoesNotMatchRegularExpression('/(usuario|contrase(ñ|n)a)\s*(es)?\s*:\s*\d/iu', $html);
        // El ID del paciente no se imprime como dato (el token aleatorio puede contener cualquier dígito).
        $this->assertDoesNotMatchRegularExpression('/>\s*#?'.$patient->id.'\s*</', $html);
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_FICHA_PRINTED', 'model_id' => $token->id, 'user_id' => $recepcion->id]);
    }

    public function test_revocar_uno_o_todos_queda_en_la_bitacora_y_corta_el_acceso(): void
    {
        $study = $this->study($this->patient());
        $a = ResultToken::issueFor($study);
        $b = ResultToken::issueFor($study);
        $c = ResultToken::issueFor($study);
        $admin = $this->staff(UserRole::ADMIN);

        $this->actingAs($admin)->post(route('studies.links.revoke', [$study->id, $a->id]), ['reason' => 'Ficha extraviada'])
            ->assertSessionHas('success');
        $a->refresh();
        $this->assertTrue($a->isRevoked());
        $this->assertSame('Ficha extraviada', $a->revoke_reason);
        $this->assertSame('revocado', $a->state());

        $this->post(route('studies.links.revoke-all', $study->id))->assertSessionHas('success', 'Se revocaron 2 enlaces.');
        $this->assertSame(3, ResultToken::where('study_id', $study->id)->whereNotNull('revoked_at')->count());
        $this->assertSame(3, AuditLog::where('action', 'RESULT_TOKEN_REVOKED')->where('user_id', $admin->id)->count());

        auth()->logout();
        $this->get('/resultados/ver/'.$b->plainToken())->assertRedirect(route('results.portal'));
        $this->get('/resultados/ver/'.$c->plainToken())->assertRedirect(route('results.portal'));
    }

    public function test_un_token_de_otro_estudio_no_se_revoca_desde_aqui(): void
    {
        $study = $this->study($this->patient());
        $ajeno = ResultToken::issueFor($this->study($this->patient(['first_name' => 'Otro'])));

        $this->actingAs($this->staff(UserRole::ADMIN))
            ->post(route('studies.links.revoke', [$study->id, $ajeno->id]))->assertNotFound();
        $this->assertFalse($ajeno->fresh()->isRevoked());
    }

    public function test_solo_el_personal_autorizado(): void
    {
        $study = $this->study($this->patient());
        $token = ResultToken::issueFor($study);

        // Médico: no entrega resultados en recepción.
        $this->actingAs($this->staff(UserRole::MEDICO))->get(route('studies.links.index', $study->id))->assertForbidden();
        // Capturista: no entrega resultados ni emite o revoca enlaces (solo captura, BX-22).
        $cap = $this->staff(UserRole::CAPTURISTA);
        $this->actingAs($cap)->postJson(route('studies.links.store', $study->id))->assertForbidden();
        $this->actingAs($cap)->post(route('studies.links.revoke', [$study->id, $token->id]))->assertForbidden();
        $this->assertFalse($token->fresh()->isRevoked());
        // Recepción de otra sucursal: StudyPolicy por sucursal.
        $otra = \App\Models\Branch::create(['name' => 'Sucursal Norte']);
        $ajena = $this->staff(UserRole::RECEPCION);
        $ajena->update(['branch_id' => $otra->id]);
        $this->actingAs($ajena)->post(route('studies.links.ficha', $study->id))->assertForbidden();
        // Sin sesión.
        auth()->logout();
        $this->post(route('studies.links.ficha', $study->id))->assertRedirect(route('login'));
    }

    public function test_el_enlace_de_interpretaciones_exige_permiso_sobre_el_estudio(): void
    {
        $study = $this->study($this->patient());

        $this->actingAs($this->staff(UserRole::MEDICO))->postJson(route('studies.token', $study->id))
            ->assertOk()->assertJsonMissingPath('token');
        $this->assertSame('whatsapp', ResultToken::where('study_id', $study->id)->sole()->channel);

        $this->actingAs($this->staff(UserRole::DOCTOR))->postJson(route('studies.token', $study->id))->assertForbidden();
    }
}
