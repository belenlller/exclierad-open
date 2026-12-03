<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PatientUser;
use App\Models\PatientUserLink;
use App\Models\ResultToken;
use App\Support\ClinicalHtmlSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Portal de resultados por enlace/QR (docs/portal-resultados.md): token como hash, 2º factor con
 * contador en la base, sesión acotada al estudio, semántica de uso, caducidad, revocación,
 * bitácora, enlaces que el portal no reconoce y nunca ID + fecha de nacimiento.
 */
class ResultPortalAccessTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpPortalFixtures();
    }

    // ── 1. Token como hash ──────────────────────────────────────────────────

    public function test_el_token_se_guarda_como_sha256_y_nunca_en_claro(): void
    {
        $study = $this->study($this->patient());
        $token = ResultToken::issueFor($study);
        $plain = $token->plainToken();

        $this->assertSame(40, strlen($plain));
        $this->assertFalse(Schema::hasColumn('result_tokens', 'token'), 'La columna en claro ya no existe.');
        $row = (array) DB::table('result_tokens')->where('id', $token->id)->first();
        $this->assertSame(hash('sha256', $plain), $row['token_hash']);
        $this->assertStringNotContainsString($plain, json_encode($row));
        $this->assertArrayNotHasKey('token_hash', $token->fresh()->toArray(), 'El hash tampoco viaja al serializar.');

        // Desde la base no se puede reconstruir el valor en claro.
        $this->expectException(\LogicException::class);
        ResultToken::find($token->id)->plainToken();
    }

    public function test_cada_emision_es_un_token_nuevo_y_queda_en_la_bitacora(): void
    {
        $study = $this->study($this->patient());
        $a = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_PDF);
        $b = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_EMAIL);

        $this->assertNotSame($a->plainToken(), $b->plainToken());
        $this->assertSame(2, AuditLog::where('action', 'RESULT_TOKEN_ISSUED')->where('study_id', $study->id)->count());
        $this->assertSame('qr_pdf', $a->channel);
        $this->assertEqualsWithDelta(now()->addHours(72)->getTimestamp(), $a->expires_at->getTimestamp(), 5);
    }

    // ── 2. 2º factor con contador por token en la base ─────────────────────

    public function test_cinco_fallos_bloquean_el_token_aunque_se_reabra_el_enlace(): void
    {
        $study = $this->study($this->patient());
        $token = ResultToken::issueFor($study);

        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.verify'));
        foreach (range(1, 3) as $i) {
            $this->post('/resultados/verificar', ['birth_date' => '2000-01-0'.$i])->assertRedirect(route('results.verify'));
        }

        // Reabrir el enlace NO reinicia el contador (antes vivía en la sesión).
        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.verify'));
        $this->assertSame(3, $token->fresh()->failed_attempts);
        $this->get(route('results.verify'))->assertInertia(fn (Assert $p) => $p->component('ResultPortalVerify')->where('attemptsLeft', 2));

        $this->post('/resultados/verificar', ['birth_date' => '2000-01-04'])->assertRedirect(route('results.verify'));
        $this->post('/resultados/verificar', ['birth_date' => '2000-01-05'])->assertRedirect(route('results.locked'));

        $token->refresh();
        $this->assertTrue($token->isLocked());
        $this->assertSame(5, $token->failed_attempts);
        $this->assertSame(5, AuditLog::where('action', 'PATIENT_PORTAL_2FA_FAILED')->where('model_id', $token->id)->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_PORTAL_TOKEN_LOCKED', 'model_id' => $token->id]);

        // Bloqueado: ni con la fecha correcta. Reabrirlo lleva al flujo de reemisión.
        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.locked'));
        $this->post('/resultados/verificar', ['birth_date' => '1985-04-12'])->assertRedirect(route('results.portal'));
        $this->get(route('results.dashboard'))->assertRedirect(route('results.portal'));
        $this->get(route('results.locked'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('ResultPortalLocked')->where('maxAttempts', 5));
    }

    public function test_tras_el_bloqueo_la_reemision_por_correo_da_un_enlace_que_si_abre(): void
    {
        Mail::fake();
        $patient = $this->patient(['email' => 'paciente@ejemplo.test']);
        $study = $this->study($patient);
        $locked = ResultToken::issueFor($study);
        foreach (range(1, 5) as $i) {
            $locked->registerFailedAttempt();
        }
        $this->assertTrue($locked->fresh()->isLocked());

        $this->post('/resultados/solicitar-enlace', ['email' => 'PACIENTE@ejemplo.test'])->assertRedirect(route('results.portal'));

        $fresh = ResultToken::where('study_id', $study->id)->where('channel', 'self_service')->sole();
        $this->assertTrue($fresh->isValid());
        $this->assertEqualsWithDelta(now()->addHours(168)->getTimestamp(), $fresh->expires_at->getTimestamp(), 5);
        Mail::assertSent(\App\Mail\PortalAccessLinkMail::class);
    }

    // ── 3. Sesión acotada al estudio del token ──────────────────────────────

    public function test_el_enlace_solo_abre_su_estudio_y_no_el_historial(): void
    {
        $patient = $this->patient();
        $viejo = $this->study($patient, ['study_date' => now()->subYear()]);
        $nuevo = $this->study($patient);
        $this->approvedReport($viejo, '<p>Reporte del estudio viejo.</p>');
        $this->approvedReport($nuevo, '<p>Reporte del estudio nuevo.</p>');

        $this->openWithBirthDate(ResultToken::issueFor($nuevo))->assertRedirect(route('results.dashboard'));

        $this->get(route('results.dashboard'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('ResultPortalDashboard')
            ->where('via', 'token')
            ->where('study.id', $nuevo->id)
            ->has('reports', 1)
            ->where('reports.0.text_html', '<p>Reporte del estudio nuevo.</p>')
            ->missing('studies'));

        // El otro estudio del MISMO paciente necesita cuenta (historial, norma §2.1).
        $this->get(route('results.pdf', $viejo->id))->assertForbidden();
        $this->get(route('results.study', $viejo->id))->assertForbidden();
        $this->get(route('results.study', $nuevo->id))->assertOk();
    }

    public function test_intento_cruzado_el_token_de_a_no_abre_lo_de_b(): void
    {
        $a = $this->patient(['first_name' => 'Ana', 'birth_date' => '1985-04-12']);
        $b = $this->patient(['first_name' => 'Beto', 'birth_date' => '1970-09-30']);
        $studyA = $this->study($a);
        $studyB = $this->study($b, ['pacs_study_uid' => '1.2.840.99.2']);
        $this->approvedReport($studyA);
        $this->approvedReport($studyB);

        // La fecha de B no abre el token de A.
        $tokenA = ResultToken::issueFor($studyA);
        $this->get('/resultados/ver/'.$tokenA->plainToken());
        $this->post('/resultados/verificar', ['birth_date' => '1970-09-30'])->assertRedirect(route('results.verify'));
        $this->assertSame(1, $tokenA->fresh()->failed_attempts);

        // Con la sesión de A: nada de B (resultado, PDF, imágenes).
        $this->post('/resultados/verificar', ['birth_date' => '1985-04-12'])->assertRedirect(route('results.dashboard'));
        $this->get(route('results.study', $studyB->id))->assertForbidden();
        $this->get(route('results.pdf', $studyB->id))->assertForbidden();
        $this->get(route('results.images', $studyB->id))->assertForbidden();
        $this->get(route('results.dashboard'))->assertInertia(fn (Assert $p) => $p->where('study.id', $studyA->id));
    }

    // ── 4. Semántica de uso ─────────────────────────────────────────────────

    public function test_el_enlace_es_de_un_solo_uso_y_la_sesion_que_lo_canjeo_sigue(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);

        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));
        $token->refresh();
        $this->assertNotNull($token->used_at, 'El canje queda sellado.');
        $this->assertSame(1, $token->use_count);

        // La misma sesión vuelve a abrir el enlace (recarga, otra pestaña): sigue en su resultado.
        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.dashboard'));
        $this->get(route('results.dashboard'))->assertOk();

        // Otro navegador (sesión nueva) con el mismo enlace: ya no entra, ni pidiendo el 2º factor.
        $this->flushSession();
        $this->get('/resultados/ver/'.$token->plainToken())
            ->assertRedirect(route('results.portal'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'un solo uso'));
        $this->get(route('results.verify'))->assertRedirect(route('results.portal'));
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_PORTAL_TOKEN_REJECTED', 'model_id' => $token->id]);
        $this->assertSame(1, $token->fresh()->use_count);
    }

    public function test_dos_aperturas_pendientes_del_mismo_enlace_solo_una_canjea(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);

        // Navegador A abre el enlace (pendiente del 2º factor); navegador B lo abre también y canjea primero.
        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.verify'));
        $pendingA = session()->all();
        $this->assertSame($token->id, $pendingA['pending_token_id'] ?? null);
        $this->flushSession();
        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));

        // A contesta después: el sello atómico ya no es suyo.
        $this->flushSession();
        $this->withSession($pendingA)->post('/resultados/verificar', ['birth_date' => '1985-04-12'])
            ->assertRedirect(route('results.portal'));
        $this->assertSame(1, $token->fresh()->use_count);
        $this->assertFalse($token->fresh()->markAsUsed(), 'Un token ya sellado no se vuelve a sellar.');
    }

    public function test_con_el_modo_de_un_solo_uso_apagado_reabrir_vuelve_a_pedir_el_segundo_factor(): void
    {
        config(['portal.token_single_use' => false]);
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);

        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));
        $token->refresh();
        $this->assertNotNull($token->used_at, 'Primer uso marcado.');
        $firstUse = $token->used_at;
        $this->assertSame(1, $token->use_count);
        $this->get(route('results.dashboard'))->assertOk();

        // Escanear de nuevo cierra la sesión abierta y vuelve a pedir la fecha.
        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.verify'));
        $this->get(route('results.dashboard'))->assertRedirect(route('results.portal'));

        $this->travel(2)->hours();
        $this->post('/resultados/verificar', ['birth_date' => '1985-04-12'])->assertRedirect(route('results.dashboard'));
        $token->refresh();
        $this->assertSame(2, $token->use_count);
        $this->assertTrue($token->used_at->equalTo($firstUse), 'El primer uso no se pisa.');
        $this->assertTrue($token->last_used_at->greaterThan($firstUse));
        $this->assertSame(2, AuditLog::where('action', 'PATIENT_PORTAL_TOKEN_ACCESS')->where('model_id', $token->id)->count());
    }

    public function test_el_token_vence_a_las_72_horas_y_la_sesion_con_el(): void
    {
        $study = $this->study($this->patient());
        $token = ResultToken::issueFor($study);

        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));
        $this->travel(61)->minutes();
        $this->get(route('results.dashboard'))->assertRedirect(route('results.portal')); // sesión ≤ 60 min

        $this->travel(72)->hours();
        $this->get('/resultados/ver/'.$token->plainToken())
            ->assertRedirect(route('results.portal'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'venció'));
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_PORTAL_TOKEN_REJECTED', 'model_id' => $token->id]);
    }

    public function test_un_token_desconocido_no_revela_nada(): void
    {
        $this->get('/resultados/ver/'.str_repeat('x', 40))->assertRedirect(route('results.portal'));
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_PORTAL_TOKEN_REJECTED', 'patient_id' => null]);
    }

    // ── 1. Revocación (efecto en el portal) ─────────────────────────────────

    public function test_revocar_corta_la_sesion_abierta_y_el_enlace(): void
    {
        $study = $this->study($this->patient());
        $this->approvedReport($study);
        $token = ResultToken::issueFor($study);

        $this->openWithBirthDate($token)->assertRedirect(route('results.dashboard'));
        $this->get(route('results.dashboard'))->assertOk();

        $token->revoke(null, 'Prueba');

        $this->get(route('results.dashboard'))->assertRedirect(route('results.portal'));
        $this->get(route('results.pdf', $study->id))->assertForbidden();
        $this->get('/resultados/ver/'.$token->plainToken())
            ->assertRedirect(route('results.portal'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'desactivó'));
    }

    // ── 5. Pantalla de resultado ────────────────────────────────────────────

    public function test_la_interpretacion_llega_saneada_y_el_pdf_se_ve_y_se_descarga(): void
    {
        $study = $this->study($this->patient(), ['pacs_study_uid' => '1.2.840.99.1']);
        config(['services.pacs.password' => 'secreto-de-prueba']);
        $report = $this->approvedReport($study, '<p onclick="robar()">Hallazgo <strong>ficticio</strong></p><script>alert(1)</script><img src=x onerror=alert(2)><iframe src="https://ejemplo.test"></iframe>');

        $this->openWithBirthDate(ResultToken::issueFor($study));
        $this->get(route('results.dashboard'))->assertInertia(fn (Assert $p) => $p
            ->where('reports.0.text_html', '<p>Hallazgo <strong>ficticio</strong></p>')
            ->where('reports.0.impresion', 'Estudio normal (ficticio).')
            ->where('study.has_report', true)
            ->where('images.pacs', true));
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_REPORT_VIEW', 'study_id' => $study->id]);

        $view = $this->get(route('results.pdf', $study->id))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('inline', (string) $view->headers->get('content-disposition'));
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_PDF_VIEW', 'study_id' => $study->id]);

        $download = $this->get(route('results.pdf', ['studyId' => $study->id, 'descargar' => 1]))->assertOk();
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('content-disposition'));
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_PDF_DOWNLOAD', 'study_id' => $study->id]);

        // El QR del PDF bajado en la sesión no alarga el acceso: vence con el enlace que la abrió.
        $sessionToken = ResultToken::find(session('portal_token_id'));
        $qr = ResultToken::where('study_id', $study->id)->where('channel', 'qr_pdf')->latest('id')->first();
        $this->assertTrue($qr->expires_at->lessThanOrEqualTo($sessionToken->expires_at));
        $this->assertSame($report->id, AuditLog::where('action', 'RESULT_PDF_VIEW')->value('new_values')['interpretation_id']);
    }

    public function test_el_saneador_descarta_lo_peligroso_y_conserva_el_formato(): void
    {
        $clean = app(ClinicalHtmlSanitizer::class)->clean(
            '<table><tr><td colspan="2" style="x" onmouseover="y">a</td><td rowspan="zz">b</td></tr></table>'
            .'<svg><script>1</script></svg><!-- c --><a href="javascript:alert(1)">liga</a><style>p{}</style>'
            .'<ul><li>uno</li></ul><p>&lt;b&gt; texto</p>'
        );

        $this->assertSame(
            '<table><tbody><tr><td colspan="2">a</td><td>b</td></tr></tbody></table>liga<ul><li>uno</li></ul><p>&lt;b&gt; texto</p>',
            $clean
        );
        $this->assertSame("Línea 1<br>\nLínea &lt;2&gt;", app(ClinicalHtmlSanitizer::class)->clean("Línea 1\nLínea <2>"));
    }

    // ── 6. Bitácora visible para el paciente con cuenta ─────────────────────

    public function test_el_paciente_con_cuenta_ve_sus_propios_accesos(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient);
        $this->approvedReport($study);
        $other = $this->study($this->patient(['first_name' => 'Otra']));
        $this->approvedReport($other);

        $this->openWithBirthDate(ResultToken::issueFor($study));
        $this->get(route('results.pdf', $study->id))->assertOk();
        $this->openWithBirthDate(ResultToken::issueFor($other), '2000-02-02'); // fallo ajeno

        $account = PatientUser::create(['name' => 'Cuenta ficticia']);
        PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $patient->id, 'relationship' => 'self', 'consent_at' => now()]);

        $this->actingAs($account, 'patient')->get(route('portal.home'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('accessLog', function ($log) use ($study) {
                $actions = collect($log)->pluck('action');

                return $actions->contains('PATIENT_PORTAL_TOKEN_OPENED')
                    && $actions->contains('PATIENT_PORTAL_TOKEN_ACCESS')
                    && $actions->contains('RESULT_PDF_VIEW')
                    && $actions->contains('RESULT_TOKEN_ISSUED')
                    && collect($log)->every(fn ($row) => $row['study_id'] === $study->id);
            }));
    }

    // ── 7. Nunca ID + fecha de nacimiento ───────────────────────────────────

    public function test_no_existe_entrada_por_id_y_fecha_de_nacimiento(): void
    {
        $patient = $this->patient();
        $this->study($patient);

        foreach (['/resultados', '/resultados/login', '/login/paciente', '/portal/login'] as $uri) {
            $this->post($uri, ['usuario' => $patient->id, 'password' => '1985-04-12', 'id' => $patient->id, 'birth_date' => '1985-04-12']);
            $this->assertNull(session('patient_auth_id'), "{$uri} no debe abrir una sesión de paciente.");
            $this->assertFalse(auth('patient')->check());
        }

        // Sin un token abierto, la fecha correcta no sirve de nada.
        $this->post('/resultados/verificar', ['birth_date' => '1985-04-12'])->assertRedirect(route('results.portal'));
        $this->get(route('results.dashboard'))->assertRedirect(route('results.portal'));
    }

    public function test_un_enlace_no_reconocido_explica_como_pedir_uno_nuevo(): void
    {
        $this->get('/resultados')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('ResultPortal')->where('unrecognizedLink', false));

        // Un enlace que el portal no reconoce (?c=, ?token=) aterriza en el aviso; el valor no se guarda.
        $this->get('/resultados?c=QWxndW5hQ29zYQ%3D%3D')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('unrecognizedLink', true));
        $row = AuditLog::where('action', 'PORTAL_UNRECOGNIZED_LINK_SEEN')->sole();
        $this->assertSame(['c'], $row->new_values['params']);
        $this->assertStringNotContainsString('QWxndW5hQ29zYQ', json_encode($row->toArray()));
        $this->assertNull(session('patient_auth_id'));

        $vue = file_get_contents(resource_path('js/Pages/ResultPortal.vue'));
        $this->assertStringContainsString('¿Su enlace o código QR no funciona?', $vue);
        $this->assertStringContainsString('El enlace que abrió ya no es válido.', $vue);
        $this->assertStringContainsString('En recepción', $vue);
        // El aviso no describe cómo se entraba en otro sistema.
        $this->assertStringNotContainsString('número de paciente', $vue);
        $this->assertStringNotContainsString('sistema anterior', $vue);
    }

    // ── Alta de cuenta desde la sesión de enlace ────────────────────────────

    public function test_crear_cuenta_requiere_una_sesion_de_enlace_vigente(): void
    {
        $study = $this->study($this->patient());
        $token = ResultToken::issueFor($study);

        $this->get('/portal/crear-cuenta')->assertRedirect(route('results.portal'));

        $this->openWithBirthDate($token);
        $this->get('/portal/crear-cuenta')->assertOk();

        $token->revoke(null);
        $this->post('/portal/crear-cuenta', ['email' => 'nuevo@ejemplo.test'])->assertRedirect(route('results.portal'));
        $this->assertDatabaseMissing('patient_user_channels', ['value' => 'nuevo@ejemplo.test']);
    }
}
