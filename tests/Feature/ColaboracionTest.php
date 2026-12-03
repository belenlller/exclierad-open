<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Events\Colaboracion\CollabBroadcast;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CollabMessage;
use App\Models\CollabParticipant;
use App\Models\CollabSession;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\ContentSecurityPolicy;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Colaboración en tiempo real (cédula 55 a 59, 63, 64 y 68; docs/COLABORACION.md): quién entra al canal, el modo
 * «solo el anfitrión» hecho valer en el servidor, la validación de las notas de voz, los mensajes, la foto del
 * estado para quien entra tarde y el aviso de cambio de estado del estudio. Datos ficticios.
 */
class ColaboracionTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    private const UID = '1.2.826.0.1.3680043.10.1999.88.1';

    private Study $study;

    private User $host;

    private User $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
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
            'colaboracion.voice.disk' => 'local',
        ]);
        // Los canales se registraron al arrancar con el broadcaster nulo de phpunit.xml: se vuelven a registrar
        // en el de Reverb con llaves de prueba (firma local, sin servidor).
        app(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');
        Storage::fake('local');
        // Sin servidor de Reverb en las pruebas: lo que se reparte se revisa con Event::fake.
        Event::fake([CollabBroadcast::class]);

        $patient = $this->patient(['first_name' => 'Fantoma', 'paternal_last_name' => 'Colaboración']);
        $this->study = $this->study($patient, ['pacs_study_uid' => self::UID]);
        $this->host = $this->staff(UserRole::MEDICO);
        $this->guest = $this->staff(UserRole::RADIOLOGO_MAESTRO);
    }

    private function openSession(array $extra = []): CollabSession
    {
        $res = $this->actingAs($this->host)->postJson('/colaboracion', $extra + [
            'study_id' => $this->study->id,
            'user_ids' => [$this->guest->id],
        ])->assertCreated();

        return CollabSession::where('uuid', $res->json('uuid'))->firstOrFail();
    }

    private function authChannel(User $user, CollabSession $session)
    {
        return $this->actingAs($user)->post('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'presence-collab.'.$session->uuid,
        ], ['Accept' => 'application/json']);
    }

    private function webm(int $bytes = 4000): UploadedFile
    {
        // Cabecera EBML con DocType «webm», como la que escribe MediaRecorder; el resto, relleno.
        $head = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02";

        return UploadedFile::fake()->createWithContent('nota.webm', $head.str_repeat("\0", max(0, $bytes - strlen($head))));
    }

    public function test_apagada_por_omision_responde_404(): void
    {
        config(['colaboracion.enabled' => false]);
        // Las pantallas solo preguntan si está encendida: sin 404 en su consola, y sin datos.
        $this->actingAs($this->host)->getJson('/colaboracion/invitaciones')->assertOk()->assertExactJson(['enabled' => false, 'sessions' => []]);
        $this->actingAs($this->host)->getJson('/colaboracion/usuarios?study_id='.$this->study->id)->assertNotFound();
        $this->actingAs($this->host)->postJson('/colaboracion', ['study_id' => $this->study->id])->assertNotFound();
        $this->actingAs($this->host)->post('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'presence-collab.x'])->assertNotFound();
    }

    public function test_anfitrion_abre_sesion_e_invita_solo_a_quien_puede_ver_el_estudio(): void
    {
        $otherBranch = Branch::create(['name' => 'Sucursal Norte']);
        $recepOtra = $this->staff(UserRole::RECEPCION);
        $recepOtra->update(['branch_id' => $otherBranch->id]);
        $capturista = $this->staff(UserRole::CAPTURISTA);

        $users = $this->actingAs($this->host)->getJson('/colaboracion/usuarios?study_id='.$this->study->id)->assertOk()->json('users');
        $ids = array_column($users, 'id');
        $this->assertContains($this->guest->id, $ids);
        $this->assertNotContains($recepOtra->id, $ids, 'recepción de otra sede no ve las imágenes de esta sede');
        $this->assertNotContains($this->host->id, $ids);

        $res = $this->actingAs($this->host)->postJson('/colaboracion', [
            'study_id' => $this->study->id,
            'user_ids' => [$this->guest->id, $recepOtra->id, $capturista->id],
        ])->assertCreated();
        $session = CollabSession::where('uuid', $res->json('uuid'))->firstOrFail();
        $this->assertSame(self::UID, $session->study_instance_uid);
        $this->assertSame('all', $session->mode);
        $this->assertContains($this->guest->id, $res->json('invited'));
        $this->assertNotContains($recepOtra->id, $res->json('invited'));
        $this->assertTrue(AuditLog::where('action', 'COLLAB_SESSION_CREATED')->where('study_id', $this->study->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'COLLAB_INVITED')->exists());

        // Uno a varios: el anfitrión suma a otro radiólogo después.
        $third = $this->staff(UserRole::RADIOLOGO_RESIDENTE);
        $this->actingAs($this->host)->postJson("/colaboracion/{$session->uuid}/invitar", ['user_ids' => [$third->id]])
            ->assertOk()->assertJsonPath('invited', [$third->id]);
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/invitar", ['user_ids' => [$third->id]])->assertForbidden();

        // El invitado ve la invitación y la liga de entrada lleva al visor con la sesión.
        $inv = $this->actingAs($this->guest)->getJson('/colaboracion/invitaciones')->assertOk()->json('sessions');
        $this->assertSame($session->uuid, $inv[0]['uuid']);
        $this->actingAs($this->guest)->get("/colaboracion/{$session->uuid}/entrar")
            ->assertRedirect('/ohif/viewer?StudyInstanceUIDs='.self::UID.'&collab='.$session->uuid);
    }

    public function test_no_se_abre_sesion_sobre_un_estudio_que_no_ve_o_con_imagenes_ajenas(): void
    {
        $otherBranch = Branch::create(['name' => 'Sucursal Norte']);
        $recepOtra = $this->staff(UserRole::RECEPCION);
        $recepOtra->update(['branch_id' => $otherBranch->id]);
        $this->actingAs($recepOtra)->postJson('/colaboracion', ['study_id' => $this->study->id])->assertForbidden();
        $this->actingAs($this->host)->postJson('/colaboracion', ['study_id' => $this->study->id, 'study_instance_uid' => '1.2.3.4.5'])->assertStatus(422);
        $this->actingAs($this->staff(UserRole::CAPTURISTA))->postJson('/colaboracion', ['study_id' => $this->study->id])->assertForbidden();
    }

    public function test_autorizacion_del_canal_solo_para_participantes_con_acceso_y_bitacora_de_entrada(): void
    {
        $session = $this->openSession();

        $ok = $this->authChannel($this->guest, $session)->assertOk();
        $data = json_decode($ok->json('channel_data'), true);
        $this->assertSame($this->guest->id, (int) $data['user_id']);
        $this->assertFalse($data['user_info']['host']);
        $this->assertNotEmpty($ok->json('auth'));
        $p = CollabParticipant::where('collab_session_id', $session->id)->where('user_id', $this->guest->id)->first();
        $this->assertSame(1, $p->join_count);
        $this->assertNotNull($p->first_joined_at);
        $this->assertTrue(AuditLog::where('action', 'COLLAB_JOINED')->where('user_id', $this->guest->id)->where('study_id', $this->study->id)->exists());

        $this->authChannel($this->host, $session)->assertOk();

        // Con permiso de ver imágenes pero sin invitación: fuera.
        $this->authChannel($this->staff(UserRole::MEDICO), $session)->assertForbidden();

        // Invitado que pierde el acceso al estudio (cambia a un puesto de su sede sin la sede del estudio): fuera.
        $recep = $this->staff(UserRole::RECEPCION);
        CollabParticipant::create(['collab_session_id' => $session->id, 'user_id' => $recep->id, 'invited_by' => $this->host->id, 'invited_at' => now()]);
        $this->authChannel($recep, $session)->assertOk();
        $recep->update(['branch_id' => Branch::create(['name' => 'Sucursal Sur'])->id]);
        $this->authChannel($recep->fresh(), $session)->assertForbidden();

        // Cuenta desactivada (la app además cierra su sesión: 401) y sesión terminada: fuera.
        $this->guest->update(['active' => false]);
        $this->assertContains($this->authChannel($this->guest->fresh(), $session)->status(), [401, 403]);
        $this->guest->update(['active' => true]);
        $session->update(['status' => 'ended']);
        $this->authChannel($this->guest->fresh(), $session)->assertForbidden();
    }

    public function test_sin_sesion_no_se_autoriza_el_canal(): void
    {
        $session = $this->openSession();
        // actingAs dura toda la prueba: se olvida la sesión del anfitrión para pedir como visitante.
        $this->app['auth']->forgetGuards();
        $this->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'presence-collab.'.$session->uuid], ['Accept' => 'application/json'])
            ->assertUnauthorized();
    }

    public function test_modo_solo_anfitrion_se_hace_valer_en_el_servidor(): void
    {
        Event::fake([CollabBroadcast::class]);
        $session = $this->openSession();
        $view = ['c' => 'abc12345', 's' => 1, 'k' => 'view', 'p' => ['k' => 'p0', 't' => 's', 'i' => 3, 'cam' => ['f' => [0, 0, 1], 's' => 120]]];

        // Modo «todos»: el invitado publica y se reparte a los demás.
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/estado", $view)->assertNoContent();
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'state' && $e->data['u'] === $this->guest->id);

        // Muchos cambios del visor no agotan el límite del modo (cada ruta lleva su propio contador).
        foreach (range(2, 40) as $seq) {
            $this->actingAs($this->host)->postJson("/colaboracion/{$session->uuid}/estado", ['c' => 'host0001', 's' => $seq] + $view)->assertNoContent();
        }

        // El invitado no puede cambiar el modo; el anfitrión sí.
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/modo", ['mode' => 'host'])->assertForbidden();
        $this->actingAs($this->host)->postJson("/colaboracion/{$session->uuid}/modo", ['mode' => 'host'])->assertOk()->assertJsonPath('mode', 'host');
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'mode' && $e->data['mode'] === 'host');
        $this->assertTrue(AuditLog::where('action', 'COLLAB_MODE_CHANGED')->exists());

        // Modo «solo el anfitrión»: el invitado recibe 403 y su cambio no se reparte; el anfitrión sí publica.
        Event::fake([CollabBroadcast::class]);
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/estado", ['s' => 2] + $view)->assertForbidden();
        Event::assertNotDispatched(CollabBroadcast::class);
        $this->actingAs($this->host)->postJson("/colaboracion/{$session->uuid}/estado", ['c' => 'host0001'] + $view)->assertNoContent();
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'state' && $e->data['u'] === $this->host->id);

        // Los mensajes de texto siguen abiertos a todos (el modo controla la imagen, no la conversación).
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/mensajes", ['body' => 'Revisemos el lóbulo superior.'])->assertCreated();

        // Quien no participa no publica en ningún modo.
        $this->actingAs($this->staff(UserRole::MEDICO))->postJson("/colaboracion/{$session->uuid}/estado", $view)->assertForbidden();
    }

    public function test_estado_validado_con_tope_de_tamano_y_foto_para_quien_entra_tarde(): void
    {
        Event::fake([CollabBroadcast::class]);
        $session = $this->openSession();
        $url = "/colaboracion/{$session->uuid}/estado";

        $this->actingAs($this->host)->postJson($url, ['c' => 'abc12345', 's' => 1, 'k' => 'otra', 'p' => ['x' => 1]])->assertStatus(422);
        $this->actingAs($this->host)->postJson($url, ['c' => 'ABC!', 's' => 1, 'k' => 'view', 'p' => ['x' => 1]])->assertStatus(422);
        $this->actingAs($this->host)->postJson($url, ['c' => 'abc12345', 's' => 1, 'k' => 'ann', 'p' => ['op' => 'add', 'a' => ['u' => 'x', 'd' => str_repeat('a', 9000)]]])->assertStatus(413);

        $layout = ['proto' => 'mpr', 'stage' => 0, 'rows' => 1, 'cols' => 3, 'act' => 'p0', 'vps' => [['k' => 'p0', 'ser' => '1.2.3', 'type' => 'volume', 'ori' => 'axial']]];
        $this->actingAs($this->host)->postJson($url, ['c' => 'abc12345', 's' => 2, 'k' => 'layout', 'p' => $layout])->assertNoContent();
        $this->actingAs($this->guest)->postJson($url, ['c' => 'gst12345', 's' => 1, 'k' => 'view', 'p' => ['k' => 'p0', 't' => 'o', 'cam' => ['f' => [0, 0, -1.5], 's' => 380]]])->assertNoContent();
        $ann = ['u' => '4513c242-4afc-4d96-99ce-d831a6df87fd', 'md' => ['toolName' => 'Length'], 'd' => ['handles' => ['points' => [[0, 0, 0], [10, 0, 0]]]]];
        $this->actingAs($this->guest)->postJson($url, ['c' => 'gst12345', 's' => 2, 'k' => 'ann', 'p' => ['op' => 'add', 'a' => $ann]])->assertNoContent();

        $show = $this->actingAs($this->guest)->getJson("/colaboracion/{$session->uuid}")->assertOk();
        $this->assertSame('mpr', $show->json('state.layout.proto'));
        $this->assertSame(380, $show->json('state.views.p0.cam.s'));
        $this->assertSame('Length', $show->json('state.anns.'.$ann['u'].'.md.toolName'));
        $this->assertSame('presence-collab.'.$session->uuid, $show->json('channel'));
        $this->assertSame('llave-de-prueba', $show->json('ws.key'));
        $this->assertFalse($show->json('me.is_host'));

        $this->actingAs($this->host)->postJson($url, ['c' => 'abc12345', 's' => 3, 'k' => 'ann', 'p' => ['op' => 'del', 'u' => $ann['u']]])->assertNoContent();
        $this->assertSame([], $this->actingAs($this->guest)->getJson("/colaboracion/{$session->uuid}")->json('state.anns'));

        // Al terminar, la foto se borra y nadie entra ni publica.
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/terminar")->assertForbidden();
        $this->actingAs($this->host)->postJson("/colaboracion/{$session->uuid}/terminar")->assertOk()->assertJsonPath('status', 'ended');
        $this->actingAs($this->guest)->getJson("/colaboracion/{$session->uuid}")->assertStatus(410);
        $this->actingAs($this->host)->postJson($url, ['c' => 'abc12345', 's' => 4, 'k' => 'layout', 'p' => $layout])->assertStatus(410);
        $this->assertTrue(AuditLog::where('action', 'COLLAB_ENDED')->exists());
    }

    public function test_nota_de_voz_validada_guardada_con_el_alcance_de_la_sesion(): void
    {
        Event::fake([CollabBroadcast::class]);
        $session = $this->openSession();
        $url = "/colaboracion/{$session->uuid}/voz";

        $res = $this->actingAs($this->guest)->post($url, ['audio' => $this->webm(4000), 'duration_ms' => 2500], ['Accept' => 'application/json'])->assertCreated();
        $msg = CollabMessage::findOrFail($res->json('id'));
        $this->assertSame('voice', $msg->type);
        $this->assertSame('audio/webm', $msg->audio_mime);
        $this->assertSame(2500, $msg->duration_ms);
        $this->assertStringStartsWith('colaboracion/'.$session->uuid.'/', $msg->audio_path);
        Storage::disk('local')->assertExists($msg->audio_path);
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'voice' && $e->data['id'] === $msg->id);
        $this->assertTrue(AuditLog::where('action', 'COLLAB_VOICE_NOTE')->exists());

        // La escucha el anfitrión; alguien de fuera, no.
        $file = $this->actingAs($this->host)->get($res->json('url'))->assertOk();
        $this->assertSame('audio/webm', $file->headers->get('Content-Type'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));
        $this->actingAs($this->staff(UserRole::MEDICO))->get($res->json('url'))->assertForbidden();
        // Una nota de otra sesión no se sirve por esta.
        $other = $this->openSession();
        $this->actingAs($this->host)->get("/colaboracion/{$other->uuid}/voz/{$msg->id}")->assertNotFound();

        // Tipo falso (PNG con nombre .webm), demasiado grande, demasiado larga y tamaño que no cuadra con la duración.
        $png = UploadedFile::fake()->createWithContent('nota.webm', "\x89PNG\r\n\x1a\n".str_repeat("\0", 2000));
        $this->actingAs($this->guest)->post($url, ['audio' => $png, 'duration_ms' => 2000], ['Accept' => 'application/json'])->assertStatus(422);
        $text = UploadedFile::fake()->createWithContent('nota.ogg', 'OggS esto no es audio'.str_repeat('x', 500));
        $this->actingAs($this->guest)->post($url, ['audio' => $text, 'duration_ms' => 2000], ['Accept' => 'application/json'])->assertStatus(422);
        config(['colaboracion.voice.max_bytes' => 50_000]);
        $this->actingAs($this->guest)->post($url, ['audio' => $this->webm(60_000), 'duration_ms' => 10_000], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($this->guest)->post($url, ['audio' => $this->webm(4000), 'duration_ms' => 121_000], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($this->guest)->post($url, ['audio' => $this->webm(40_000), 'duration_ms' => 1000], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, CollabMessage::where('type', 'voice')->count());

        // Quien no participa no sube.
        $this->actingAs($this->staff(UserRole::MEDICO))->post($url, ['audio' => $this->webm(4000), 'duration_ms' => 2500], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_mensaje_de_texto_a_todos_y_estado_del_estudio_en_linea_cedula_68(): void
    {
        Event::fake([CollabBroadcast::class]);
        $session = $this->openSession();
        $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/mensajes", ['body' => '   '])->assertStatus(422);
        $res = $this->actingAs($this->guest)->postJson("/colaboracion/{$session->uuid}/mensajes", ['body' => 'Nódulo de 8 mm ficticio.'])->assertCreated();
        $this->assertSame('Nódulo de 8 mm ficticio.', $res->json('body'));
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'chat' && $e->data['body'] === 'Nódulo de 8 mm ficticio.');
        $this->assertSame('Nódulo de 8 mm ficticio.', $this->actingAs($this->host)->getJson("/colaboracion/{$session->uuid}")->json('messages.0.body'));

        $this->study->update(['status' => StudyStatus::EN_REVISION]);
        Event::assertDispatched(CollabBroadcast::class, fn (CollabBroadcast $e) => $e->name === 'study' && $e->uuid === $session->uuid && $e->data['status'] === StudyStatus::EN_REVISION->value);
    }

    public function test_csp_del_visor_admite_el_websocket_configurado(): void
    {
        config(['colaboracion.ws.host' => '127.0.0.1', 'colaboracion.ws.port' => 8080, 'colaboracion.ws.scheme' => 'ws']);
        $this->assertStringContainsString('ws://127.0.0.1:8080', ContentSecurityPolicy::forOhif('<html></html>'));
        config(['colaboracion.enabled' => false]);
        $this->assertStringNotContainsString('ws://', ContentSecurityPolicy::forOhif('<html></html>'));
    }
}
