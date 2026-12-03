<?php

namespace Tests\Feature;

use App\Domain\Hl7\Inbound\InboundProcessor;
use App\Domain\Hl7\MllpSender;
use App\Domain\Hl7\MllpServer;
use App\Domain\Hl7\MllpTransportException;
use App\Domain\Hl7\Outbound\Dispatcher;
use App\Domain\Hl7\Parser;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use App\Models\Hl7PatientIdentifier;
use App\Models\Hl7ServiceCode;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Salida HL7 v2.x: ORU^R01 al aprobar el informe (por la ruta real de aprobación), ORM^O01 de estado
 * para órdenes recibidas por HL7, cola con ACK, reintentos, rechazo y reenvío manual, y el envío por un
 * socket MLLP real. Datos ficticios.
 */
class Hl7OutboundTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private Hl7Endpoint $emr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['hl7.enabled' => true, 'hl7.assigning_authority' => 'RIS', 'hl7.sending_application' => 'RIS', 'hl7.sending_facility' => 'IMG']);
        $this->emr = Hl7Endpoint::create([
            'name' => 'Expediente de prueba', 'direction' => Hl7Endpoint::OUTBOUND, 'enabled' => true,
            'host' => '127.0.0.1', 'port' => 1, 'remote_application' => 'ECE', 'remote_facility' => 'HOSP',
            'events' => ['ORU', 'ORM'], 'max_attempts' => 3,
        ]);
    }

    /** Estudio con un servicio, informe guardado y aprobado por HTTP como en la pantalla. */
    private function approvedStudy(): array
    {
        $doctor = $this->user(UserRole::MEDICO);
        $doctor->update(['professional_id' => '7654321']);
        $service = $this->service('Tomografía de cráneo');
        $study = $this->study([$service], $doctor);
        $study->update(['pacs_study_uid' => '1.2.826.0.1.3680043.8.498.1']);
        $this->actingAs($doctor)->post(route('interpretations.store'), [
            'study_id' => $study->id, 'study_type_id' => $service->id,
            'text' => "<p>Parénquima sin lesiones | ficticio.</p><p>Línea media centrada.</p>",
            'impresion' => 'Estudio normal (ficticio).',
        ])->assertSessionHasNoErrors();
        $this->approveReport($doctor, $this->current($study, $service))->assertSessionHasNoErrors();

        return [$study->fresh(), $service, $doctor];
    }

    public function test_approving_a_report_queues_an_oru_r01_with_the_report(): void
    {
        [$study, $service, $doctor] = $this->approvedStudy();
        Hl7PatientIdentifier::create(['patient_id' => $study->patient_id, 'authority' => 'HIS', 'value' => 'EXP-55', 'type' => 'MR']);
        $this->assertSame(StudyStatus::APROBADO, $study->status);

        $msg = Hl7Message::where('message_type', 'ORU^R01')->sole();
        $this->assertSame([Hl7Message::OUT, Hl7Message::PENDING, $this->emr->id, $study->id], [$msg->direction, $msg->status, (int) $msg->endpoint_id, (int) $msg->study_id]);
        $oru = Parser::parse($msg->payload);
        $this->assertSame('ORU^R01', $oru->type());
        $this->assertSame($msg->control_id, $oru->controlId());
        $this->assertSame(['RIS', 'IMG', 'ECE', 'HOSP'], [$oru->get('MSH-3'), $oru->get('MSH-4'), $oru->get('MSH-5'), $oru->get('MSH-6')]);
        $this->assertSame((string) $study->patient_id, $oru->get('PID-3.1'));
        $this->assertSame('RIS', $oru->get('PID-3.4'));
        $this->assertSame('FICTICIO', mb_strtoupper($oru->get('PID-5.1')));
        $this->assertSame(['RE', 'CM', (string) $study->id], [$oru->get('ORC-1'), $oru->get('ORC-5'), $oru->get('ORC-3.1')]);
        $this->assertSame(['ST'.$service->id, 'Tomografía de cráneo', 'L'], [$oru->get('OBR-4.1'), $oru->get('OBR-4.2'), $oru->get('OBR-4.3')]);
        $this->assertSame('F', $oru->get('OBR-25'));
        $this->assertSame('7654321', $oru->get('OBR-32.1.1'));
        $obx = $oru->segments('OBX');
        $this->assertSame('18782-3', $obx[0]->get(3));
        $this->assertSame('Parénquima sin lesiones | ficticio.', $obx[0]->get(5), 'El texto viaja escapado y se recupera igual.');
        $texts = array_map(fn ($s) => $s->get(5), $obx);
        $this->assertContains('Línea media centrada.', $texts);
        $this->assertNotContains('', $texts, 'Sin OBX vacíos entre párrafos.');
        $impression = array_values(array_filter($obx, fn ($s) => $s->get(3) === '19005-8'));
        $this->assertSame('Estudio normal (ficticio).', $impression[0]->get(5));
        $uid = array_values(array_filter($obx, fn ($s) => $s->get(3) === '113014'));
        $this->assertSame('1.2.826.0.1.3680043.8.498.1', $uid[0]->get(5));
        $this->assertSame('F', $obx[0]->get(11));
        // Sin orden HL7, el cambio de estado no manda ORM.
        $this->assertSame(0, Hl7Message::where('message_type', 'ORM^O01')->count());
    }

    public function test_mapped_service_code_and_corrected_version(): void
    {
        [$study, $service, $doctor] = $this->approvedStudy();
        Hl7ServiceCode::create(['endpoint_id' => $this->emr->id, 'code' => 'TAC-CR', 'coding_system' => 'CAT', 'study_type_id' => $service->id]);
        // Corrección: versión nueva aprobada → ORU con estado C.
        $this->actingAs($doctor)->post(route('interpretations.store'), ['study_id' => $study->id, 'study_type_id' => $service->id, 'text' => '<p>Texto corregido.</p>']);
        $this->approveReport($doctor, $this->current($study, $service))->assertSessionHasNoErrors();

        $last = Parser::parse(Hl7Message::where('message_type', 'ORU^R01')->latest('id')->first()->payload);
        $this->assertSame('C', $last->get('OBR-25'));
        $this->assertSame(['TAC-CR', 'CAT'], [$last->get('OBR-4.1'), $last->get('OBR-4.3')]);
        $this->assertSame('Texto corregido.', $last->segments('OBX')[0]->get(5));
    }

    public function test_study_with_two_services_waits_for_both_reports(): void
    {
        $doctor = $this->user(UserRole::MEDICO);
        [$a, $b] = [$this->service('Tórax'), $this->service('Abdomen')];
        $study = $this->study([$a, $b], $doctor);
        foreach ([$a, $b] as $i => $svc) {
            $this->saveReport($doctor, $study, $svc, '<p>Normal (ficticio).</p>');
            $this->approveReport($doctor, $this->current($study, $svc));
            $this->assertSame($i === 0 ? 0 : 1, Hl7Message::where('message_type', 'ORU^R01')->count());
        }
        $oru = Parser::parse(Hl7Message::where('message_type', 'ORU^R01')->sole()->payload);
        $this->assertCount(2, $oru->segments('OBR'));
        $this->assertSame("{$study->id}-{$a->id}", $oru->segments('ORC')[0]->get(3));
    }

    public function test_nothing_is_queued_when_hl7_is_off_or_destination_does_not_subscribe(): void
    {
        $this->emr->update(['events' => ['ORM']]);
        $this->approvedStudy();
        config(['hl7.enabled' => false]);
        $this->emr->update(['events' => ['ORU']]);
        $this->approvedStudy();
        $this->assertSame(0, Hl7Message::count());
    }

    public function test_status_changes_of_hl7_orders_send_orm_but_inbound_cancel_does_not_echo(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $service = $this->service('Tórax PA');
        $his = Hl7Endpoint::create(['name' => 'HIS', 'direction' => Hl7Endpoint::INBOUND, 'enabled' => true, 'remote_application' => 'HIS',
            'default_branch_id' => $this->branch->id, 'system_user_id' => $admin->id, 'allowed_ips' => '10.0.0.5']);
        \App\Models\Payer::firstOrCreate(['name' => 'Público en General']);
        $pid = 'PID|1||H-1^^^HIS^MR||DEMO^ANA||19900101|F';
        $ack = Parser::parse(app(InboundProcessor::class)->handle("MSH|^~\\&|HIS|H|RIS|I|20261119||ORM^O01|M1|P|2.5.1\r{$pid}\rORC|NW|PED-1\rOBR|1|PED-1||X^Tórax PA", '10.0.0.5'));
        $this->assertSame('AA', $ack->get('MSA-1'));
        $study = Study::sole();
        $this->assertSame(0, Hl7Message::where('direction', 'out')->count(), 'Crear la orden no genera salida.');

        $study->update(['status' => StudyStatus::EN_PROCESO]);
        $orm = Parser::parse(Hl7Message::where('direction', 'out')->where('message_type', 'ORM^O01')->sole()->payload);
        $this->assertSame(['SC', 'IP', 'PED-1', (string) $study->id], [$orm->get('ORC-1'), $orm->get('ORC-5'), $orm->get('ORC-2.1'), $orm->get('ORC-3.1')]);
        $this->assertSame('HIS', $orm->get('ORC-2.2'));
        $this->assertSame('H-1', $orm->get('PID-3[2].1'));

        app(InboundProcessor::class)->handle("MSH|^~\\&|HIS|H|RIS|I|20261119||ORM^O01|M2|P|2.5.1\r{$pid}\rORC|CA|PED-1\rOBR|1|PED-1||X^Tórax PA", '10.0.0.5');
        $this->assertSame(StudyStatus::CANCELADO, $study->fresh()->status);
        $this->assertSame(1, Hl7Message::where('direction', 'out')->where('message_type', 'ORM^O01')->count(), 'La cancelación pedida por el origen no se le devuelve.');
    }

    private function fakeClient(\Closure $reply): Dispatcher
    {
        return new Dispatcher(fn (Hl7Endpoint $e) => new class($reply) implements MllpSender
        {
            public function __construct(private \Closure $reply) {}

            public function send(string $message): string
            {
                return ($this->reply)($message);
            }
        });
    }

    private function ackFor(string $message, string $code): string
    {
        $m = Parser::parse($message);

        return "MSH|^~\\&|ECE|HOSP|RIS|IMG|20261119||ACK^R01|A1|P|2.5.1\rMSA|{$code}|{$m->controlId()}|".($code === 'AA' ? '' : 'Paciente no encontrado')."\r";
    }

    public function test_dispatcher_acks_retries_and_fails(): void
    {
        $this->approvedStudy();
        $msg = Hl7Message::where('direction', 'out')->sole();

        // Sin conexión: se reprograma con espera.
        $stats = $this->fakeClient(fn () => throw new MllpTransportException('Sin conexión'))->run();
        $msg->refresh();
        $this->assertSame(['sent' => 0, 'retry' => 1, 'failed' => 0], $stats);
        $this->assertSame([Hl7Message::PENDING, 1], [$msg->status, $msg->attempts]);
        $this->assertTrue($msg->next_attempt_at->isFuture());
        // Mientras espera no se manda.
        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 0], $this->fakeClient(fn ($m) => $this->ackFor($m, 'AA'))->run());

        $this->travel(2)->minutes();
        $this->fakeClient(fn ($m) => $this->ackFor($m, 'AA'))->run();
        $msg->refresh();
        $this->assertSame([Hl7Message::ACKED, 'AA', 2], [$msg->status, $msg->ack_code, $msg->attempts]);
        $this->assertStringContainsString('MSA|AA|'.$msg->control_id, $msg->ack_payload);

        // Reenvío manual: copia nueva con otro MSH-10; el destino la rechaza (AE) → falla sin reintento.
        $copy = Dispatcher::requeue($msg);
        $this->assertNotSame($msg->control_id, $copy->control_id);
        $this->assertSame($copy->control_id, Parser::parse($copy->payload)->controlId());
        $this->fakeClient(fn ($m) => $this->ackFor($m, 'AE'))->run();
        $copy->refresh();
        $this->assertSame([Hl7Message::FAILED, 'AE'], [$copy->status, $copy->ack_code]);
        $this->assertStringContainsString('Paciente no encontrado', $copy->last_error);
    }

    public function test_gives_up_after_max_attempts(): void
    {
        $this->approvedStudy();
        $fail = $this->fakeClient(fn () => throw new MllpTransportException('Sin conexión'));
        foreach (range(1, 3) as $i) {
            $fail->run();
            $this->travel(2)->hours();
        }
        $msg = Hl7Message::where('direction', 'out')->sole();
        $this->assertSame([Hl7Message::FAILED, 3], [$msg->status, $msg->attempts]);
    }

    /** Envío por un socket MLLP real: un receptor en un proceso hijo contesta AA al MSH-10 recibido. */
    public function test_dispatcher_sends_over_a_real_mllp_socket(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Sin pcntl.');
        }
        $this->approvedStudy();
        $server = new MllpServer('127.0.0.1', 0, fn (string $m) => $this->ackFor($m, 'AA'));
        $port = $server->listen();
        $this->emr->update(['port' => $port]);
        $pid = pcntl_fork();
        if ($pid === 0) {
            $server->run(3.0);
            exit(0);
        }
        try {
            $stats = (new Dispatcher)->run();
        } finally {
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(1, $stats['sent']);
        $this->assertSame(Hl7Message::ACKED, Hl7Message::where('direction', 'out')->sole()->status);
    }
}
