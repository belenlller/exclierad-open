<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Hl7\Inbound\InboundProcessor;
use App\Domain\Hl7\Mllp;
use App\Domain\Hl7\MllpServer;
use App\Domain\Hl7\Parser;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, H1, I6, I7 y M2 (la versión de la revisión, en la rama seguridad/revision-2-0, pasaba
 * mientras el defecto existía; esta afirma el comportamiento seguro). Datos ficticios.
 */
class Hl7OrigenTest extends TestCase
{
    use RefreshDatabase;

    private Hl7Endpoint $his;

    private User $integration;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hl7.enabled' => true, 'hl7.assigning_authority' => 'RIS']);
        $branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->integration = User::create(['name' => 'Integración HIS', 'email' => 'integracion@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $branch->id]);
        // Origen dado de alta como antes de la revisión: sin «IP permitidas».
        $this->his = Hl7Endpoint::create(['name' => 'HIS de prueba', 'direction' => Hl7Endpoint::INBOUND, 'enabled' => true,
            'remote_application' => 'HIS', 'remote_facility' => 'HOSP', 'assigning_authority' => 'HIS',
            'default_branch_id' => $branch->id, 'default_payer_id' => Payer::create(['name' => 'Demo'])->id,
            'system_user_id' => $this->integration->id]);
    }

    private function send(string $text, ?string $ip): \App\Domain\Hl7\Message
    {
        return Parser::parse(app(InboundProcessor::class)->handle(str_replace("\n", "\r", $text), $ip));
    }

    /** @return array{0: Patient, 1: Patient, 2: Study} */
    private function twoPatients(): array
    {
        $a = Patient::create(['first_name' => 'ANA', 'paternal_last_name' => 'UNO', 'birth_date' => '1980-01-01', 'municipality' => 'X', 'phone_primary' => '1']);
        $b = Patient::create(['first_name' => 'BETO', 'paternal_last_name' => 'DOS', 'birth_date' => '1970-01-01', 'municipality' => 'X', 'phone_primary' => '2']);
        $study = Study::create(['patient_id' => $b->id, 'branch_id' => Branch::first()->id, 'payer_id' => Payer::first()->id, 'study_date' => now(), 'status' => StudyStatus::AGENDADO]);

        return [$a, $b, $study];
    }

    private function a08(Patient $p, string $control, string $name = 'ALTERADO^NOMBRE', string $authority = 'RIS'): string
    {
        return "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A08^ADT_A01|{$control}|P|2.5.1\nPID|1||{$p->id}^^^{$authority}^MR||{$name}||19800101|F";
    }

    private function a40(Patient $survivor, Patient $absorbed, string $control): string
    {
        return "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A40^ADT_A39|{$control}|P|2.5.1\nPID|1||{$survivor->id}^^^RIS^MR\nMRG|{$absorbed->id}^^^RIS^MR";
    }

    private function assertUntouched(Patient $a, Patient $b, Study $study): void
    {
        $this->assertSame('ANA', $a->fresh()->first_name);
        $this->assertSame(0, PatientMerge::count());
        $this->assertSame($b->id, (int) $study->fresh()->patient_id);
    }

    public function test_h1_un_origen_sin_ip_permitidas_no_cambia_ni_fusiona_expedientes(): void
    {
        [$a, $b, $study] = $this->twoPatients();

        // El escenario de la revisión: una IP cualquiera que dice ser el HIS.
        $this->assertSame('AR', $this->send($this->a08($a, 'X-1'), '203.0.113.66')->get('MSA-1'));
        $this->assertSame('AR', $this->send($this->a40($a, $b, 'X-2'), '203.0.113.66')->get('MSA-1'));
        // Variantes: la IP «buena» del HIS, sin IP (resend sin peer) y loopback, mientras el origen no tenga lista.
        foreach (['10.0.0.5', null, '127.0.0.1', '::1'] as $i => $ip) {
            $this->assertSame('AR', $this->send($this->a08($a, 'V-'.$i), $ip)->get('MSA-1'));
        }
        $this->assertUntouched($a, $b, $study);
        $this->assertStringContainsString('no tiene IP permitidas', (string) Hl7Message::latest('id')->first()->note);
    }

    public function test_h1_con_ip_permitida_sin_permisos_no_usa_el_folio_interno_ni_fusiona(): void
    {
        [$a, $b, $study] = $this->twoPatients();
        $this->his->update(['allowed_ips' => '10.0.0.5']);

        // Otra IP: rechazo.
        $this->assertSame('AR', $this->send($this->a08($a, 'X-1'), '203.0.113.66')->get('MSA-1'));
        // La IP del HIS, pero sin permiso de folio interno: el PID con autoridad RIS no ubica el expediente y,
        // como era lo único, se rechaza (no se crea un duplicado).
        $ack = $this->send($this->a08($a, 'X-2'), '10.0.0.5');
        $this->assertSame(['AR', '204'], [$ack->get('MSA-1'), $ack->get('ERR-3.1')]);
        // Variante: autoridad en minúsculas (se compara sin mayúsculas).
        $this->assertSame('AR', $this->send($this->a08($a, 'X-3', authority: 'ris'), '10.0.0.5')->get('MSA-1'));
        // Sin permiso de unificar: A40 se rechaza aunque los identificadores fueran del propio HIS.
        $this->assertSame('AR', $this->send($this->a40($a, $b, 'X-4'), '10.0.0.5')->get('MSA-1'));
        $this->assertUntouched($a, $b, $study);
        $this->assertSame(2, Patient::count(), 'No se dio de alta un expediente con los datos del mensaje.');
    }

    public function test_h1_el_folio_interno_junto_al_del_his_resuelve_por_el_del_his(): void
    {
        [$a] = $this->twoPatients();
        $this->his->update(['allowed_ips' => '10.0.0.0/24']);
        \App\Models\Hl7PatientIdentifier::create(['patient_id' => $a->id, 'authority' => 'HIS', 'value' => 'EXP-1', 'endpoint_id' => $this->his->id]);
        // PID-3 con el folio de B (RIS, ignorado sin permiso) y el número del HIS de A: cambia A, nunca B.
        $b = Patient::where('first_name', 'BETO')->sole();
        $ack = $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A08^ADT_A01|Y-1|P|2.5.1\nPID|1||{$b->id}^^^RIS^MR~EXP-1^^^HIS^MR||UNO^ANA MARIA||19800101|F", '10.0.0.7');
        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame('ANA MARIA', $a->fresh()->first_name);
        $this->assertSame('BETO', $b->fresh()->first_name);
    }

    public function test_h1_con_los_dos_permisos_el_origen_autorizado_si_puede(): void
    {
        [$a, $b, $study] = $this->twoPatients();
        $this->his->update(['allowed_ips' => '10.0.0.5', 'allow_internal_ids' => true, 'allow_merge' => true]);

        $this->assertSame('AA', $this->send($this->a08($a, 'Z-1'), '10.0.0.5')->get('MSA-1'));
        $this->assertSame('NOMBRE', $a->fresh()->first_name);
        $this->assertSame('AA', $this->send($this->a40($a, $b, 'Z-2'), '10.0.0.5')->get('MSA-1'));
        $this->assertSame($a->id, (int) $study->fresh()->patient_id);
    }

    public function test_h1_la_pantalla_exige_ip_para_un_origen(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => bcrypt('x'), 'role' => UserRole::ADMIN->value, 'branch_id' => Branch::first()->id]);
        $body = ['name' => 'HIS 2', 'direction' => 'inbound', 'enabled' => true, 'remote_application' => 'HIS2', 'hl7_version' => '2.5.1', 'max_attempts' => 5, 'timeout_seconds' => 10];
        $this->actingAs($admin)->post('/integraciones/hl7/sistemas', $body)->assertSessionHasErrors('allowed_ips');
        $this->actingAs($admin)->post('/integraciones/hl7/sistemas', $body + ['allowed_ips' => '10.0.0.9', 'allow_merge' => true])->assertSessionHasNoErrors();
        $e = Hl7Endpoint::where('name', 'HIS 2')->sole();
        $this->assertSame([true, false], [$e->allow_merge, $e->allow_internal_ids]);
        // Un destino no lleva permisos de entrada aunque se manden.
        $this->actingAs($admin)->post('/integraciones/hl7/sistemas', ['name' => 'ECE', 'direction' => 'outbound', 'host' => '10.1.1.1', 'port' => 6661,
            'events' => ['ORU'], 'hl7_version' => '2.5.1', 'max_attempts' => 5, 'timeout_seconds' => 10, 'allow_merge' => true])->assertSessionHasNoErrors();
        $this->assertFalse(Hl7Endpoint::where('name', 'ECE')->sole()->allow_merge);
    }

    public function test_h1_modo_abierto_registra_el_origen_pero_no_le_acepta_nada(): void
    {
        config(['hl7.accept_unknown_origins' => true]);
        [$a] = $this->twoPatients();
        $ack = $this->send(str_replace('|HIS|HOSP|', '|NUEVO|HOSP|', $this->a08($a, 'N-1', authority: 'NUEVO')), '203.0.113.66');
        $this->assertSame('AR', $ack->get('MSA-1'));
        $this->assertTrue(Hl7Endpoint::where('remote_application', 'NUEVO')->exists());
        $this->assertSame('ANA', $a->fresh()->first_name);
    }

    public function test_i7_lo_rechazado_sin_origen_conocido_guarda_solo_el_encabezado(): void
    {
        $big = str_repeat('Z', 2 * 1024 * 1024);
        $raw = "MSH|^~\\&|NADIE|NINGUNO|RIS|IMG|20261119||ADT^A04|Y-1|P|2.5.1\nNTE|1||{$big}";
        $this->assertSame('AR', $this->send($raw, '198.51.100.7')->get('MSA-1'));
        // Variantes: IP no permitida de un origen que sí existe, y texto que no es HL7.
        $this->his->update(['allowed_ips' => '10.0.0.5']);
        $this->send(str_replace('NADIE|NINGUNO', 'HIS|HOSP', $raw), '198.51.100.7');
        app(InboundProcessor::class)->handle('BASURA'.$big, '198.51.100.7');

        $rows = Hl7Message::orderBy('id')->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $m) {
            $this->assertSame(Hl7Message::REJECTED, $m->status);
            $this->assertLessThanOrEqual(1024, strlen($m->payload));
            $this->assertGreaterThan(2 * 1024 * 1024, $m->payload_bytes);
            $this->assertSame(64, strlen((string) $m->payload_hash));
            $this->assertFalse($m->payloadIsComplete());
        }
        $this->assertStringStartsWith('MSH|^~\\&|NADIE', $rows[0]->payload);
    }

    public function test_i7_lo_guardado_de_un_origen_autorizado_tiene_tope_y_no_se_reprocesa_recortado(): void
    {
        config(['hl7.max_logged_kb' => 4]);
        [$a] = $this->twoPatients();
        $this->his->update(['allowed_ips' => '10.0.0.5']);
        $raw = "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||SIU^S12|T-1|P|2.5.1\nNTE|1||".str_repeat('Q', 20000);
        $this->assertSame('AR', $this->send($raw, '10.0.0.5')->get('MSA-1'));
        $m = Hl7Message::sole();
        $this->assertSame(4096, strlen($m->payload));
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => bcrypt('x'), 'role' => UserRole::ADMIN->value, 'branch_id' => Branch::first()->id]);
        $this->actingAs($admin)->post("/integraciones/hl7/mensajes/{$m->id}/reenviar")->assertSessionHasErrors('resend');
        $this->assertSame(1, Hl7Message::count());
    }

    public function test_i6_msh10_repetido_con_otro_contenido_se_rechaza_y_el_reenvio_identico_no_se_reprocesa(): void
    {
        $this->his->update(['allowed_ips' => '10.0.0.5', 'allow_internal_ids' => true]);
        $p = Patient::create(['first_name' => 'EVA', 'paternal_last_name' => 'DEMO', 'birth_date' => '1980-02-02', 'municipality' => 'X', 'phone_primary' => '1']);
        $first = "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A08^ADT_A01|1001|P|2.5.1\nPID|1||{$p->id}^^^RIS^MR||DEMO^EVA||19800202|F";
        $this->assertSame('AA', $this->send($first, '10.0.0.5')->get('MSA-1'));

        // El escenario de la revisión: otro contenido con el mismo MSH-10 → error, no AA silencioso.
        $other = "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261120||ADT^A08^ADT_A01|1001|P|2.5.1\nPID|1||{$p->id}^^^RIS^MR||DEMO^EVA LUCIA||19800202|F";
        $ack = $this->send($other, '10.0.0.5');
        $this->assertSame(['AR', '205'], [$ack->get('MSA-1'), $ack->get('ERR-3.1')]);
        $this->assertSame(Hl7Message::REJECTED, Hl7Message::latest('id')->first()->status);
        $this->assertSame('EVA', $p->fresh()->first_name);

        // Variante: el mismo mensaje reenviado (aunque cambie MSH-7 y el fin de renglón) es reenvío: AA sin procesar.
        $resent = str_replace(['20261119', "\n"], ['20261119120000', "\r\n"], $first)."\r\n";
        $before = \App\Models\AuditLog::count();
        $this->assertSame('AA', $this->send($resent, '10.0.0.5')->get('MSA-1'));
        $this->assertSame(Hl7Message::DUPLICATE, Hl7Message::latest('id')->first()->status);
        $this->assertSame($before, \App\Models\AuditLog::count());

        // Tras depurar la bitácora, el reenvío se sigue reconociendo y lo distinto se sigue rechazando.
        $this->travel(100)->days();
        $this->artisan('hl7:depurar')->expectsOutputToContain('depurados=')->assertSuccessful();
        $this->assertSame(\App\Console\Commands\Hl7Purge::MARK, Hl7Message::orderBy('id')->first()->payload);
        $this->assertSame('AA', $this->send($first, '10.0.0.5')->get('MSA-1'));
        $this->assertSame(Hl7Message::DUPLICATE, Hl7Message::latest('id')->first()->status);
        $this->assertSame('AR', $this->send($other, '10.0.0.5')->get('MSA-1'));
        $this->assertSame('EVA', $p->fresh()->first_name);
    }

    public function test_i7_depurar_vacia_el_texto_viejo_sin_borrar_filas_ni_tocar_la_cola(): void
    {
        $this->his->update(['allowed_ips' => '10.0.0.5']);
        $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||SIU^S12|O-1|P|2.5.1\nSCH|1", '10.0.0.5');
        $pending = Hl7Message::create(['direction' => Hl7Message::OUT, 'status' => Hl7Message::PENDING, 'payload' => 'MSH|^~\\&|RIS|IMG|ECE|H|1||ORU^R01|Q-1|P|2.5.1', 'attempts' => 0]);
        $this->travel(91)->days();
        $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||SIU^S12|O-2|P|2.5.1\nSCH|1", '10.0.0.5');

        $this->artisan('hl7:depurar')->expectsOutput('depurados=1 dias=90')->assertSuccessful();
        $this->assertSame(3, Hl7Message::count());
        $old = Hl7Message::where('control_id', 'O-1')->sole();
        $this->assertSame([\App\Console\Commands\Hl7Purge::MARK, null], [$old->payload, $old->ack_payload]);
        $this->assertNotNull($old->payload_hash);
        $this->assertStringStartsWith('MSH', Hl7Message::where('control_id', 'O-2')->sole()->payload);
        $this->assertStringStartsWith('MSH', $pending->fresh()->payload);
    }

    /** Oyente real en un proceso hijo; regresa [pid, puerto]. */
    private function serve(MllpServer $server, float $seconds): array
    {
        $port = $server->listen();
        $pid = pcntl_fork();
        if ($pid === 0) {
            $server->run($seconds);
            exit(0);
        }

        return [$pid, $port];
    }

    private function connect(int $port)
    {
        $s = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $err, 2);
        $this->assertNotFalse($s, $err);
        stream_set_timeout($s, 3);

        return $s;
    }

    private function ackOf($sock): string
    {
        $buf = '';
        while (! str_contains($buf, Mllp::END) && ! feof($sock)) {
            $chunk = fread($sock, 65536);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($sock)['timed_out'])) {
                break;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    public function test_h1_y_m2_el_oyente_cierra_ip_desconocidas_y_pasado_el_tope_de_clientes(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Sin pcntl.');
        }
        $msg = Mllp::frame("MSH|^~\\&|HIS|HOSP|RIS|IMG|1||ADT^A08|1|P|2.5.1\rPID|1||1");
        // Filtro al aceptar que dice «no»: ni se lee el mensaje ni hay ACK.
        [$pid, $port] = $this->serve(new MllpServer('127.0.0.1', 0, fn () => 'ACK', accept: fn (?string $ip) => false), 2.0);
        try {
            $s = $this->connect($port);
            @fwrite($s, $msg);
            $this->assertSame('', $this->ackOf($s));
        } finally {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }

        // Tope de clientes: con uno conectado, el segundo se cierra; el primero sigue atendido.
        [$pid, $port] = $this->serve(new MllpServer('127.0.0.1', 0, fn () => 'ACK-OK', maxClients: 1), 3.0);
        try {
            $first = $this->connect($port);
            usleep(300000);
            $second = $this->connect($port);
            @fwrite($second, $msg);
            $this->assertSame('', $this->ackOf($second));
            fwrite($first, $msg);
            $this->assertStringContainsString('ACK-OK', $this->ackOf($first));
        } finally {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }

    public function test_m2_un_cliente_que_no_lee_su_ack_no_detiene_al_oyente(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Sin pcntl.');
        }
        // Al «lento» se le contesta un ACK enorme que nunca lee; al otro, uno corto.
        $handler = fn (string $m) => str_contains($m, 'LENTO') ? str_repeat('A', 32 * 1024 * 1024) : 'ACK-RAPIDO';
        [$pid, $port] = $this->serve(new MllpServer('127.0.0.1', 0, $handler, writeSeconds: 1.0), 8.0);
        try {
            $slow = $this->connect($port);
            fwrite($slow, Mllp::frame("MSH|^~\\&|LENTO|H|R|I|1||ADT^A08|1|P|2.5.1"));
            usleep(300000);
            $fast = $this->connect($port);
            fwrite($fast, Mllp::frame("MSH|^~\\&|RAPIDO|H|R|I|1||ADT^A08|2|P|2.5.1"));
            $t = microtime(true);
            $this->assertStringContainsString('ACK-RAPIDO', $this->ackOf($fast));
            $this->assertLessThan(3.0, microtime(true) - $t);
        } finally {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }
}
