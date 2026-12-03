<?php

namespace Tests\Feature;

use App\Domain\Hl7\Inbound\InboundProcessor;
use App\Domain\Hl7\Parser;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use App\Models\Hl7Order;
use App\Models\Hl7PatientIdentifier;
use App\Models\Hl7ServiceCode;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Entrada HL7 v2.x: ADT A01/A04/A08 (alta y actualización), A40 (fusión con la unificación de
 * expedientes), ORM^O01 y OMI^O23 (orden → estudio AGENDADO, cambio y cancelación), reenvíos, orígenes
 * desconocidos y errores con su ACK. Todo con datos ficticios.
 */
class Hl7InboundTest extends TestCase
{
    use RefreshDatabase;

    private Hl7Endpoint $his;

    private Branch $branch;

    private Payer $payer;

    private StudyType $chest;

    private User $integration;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hl7.enabled' => true, 'hl7.assigning_authority' => 'RIS']);
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->payer = Payer::create(['name' => 'Aseguradora Demo']);
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'RX']);
        $this->chest = StudyType::create(['modality_id' => $modality->id, 'name' => 'Tórax PA', 'is_interpretable' => true, 'active' => true]);
        $this->integration = User::create([
            'name' => 'Integración HIS', 'email' => 'integracion@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $this->branch->id,
        ]);
        $this->his = Hl7Endpoint::create([
            'name' => 'HIS de prueba', 'direction' => Hl7Endpoint::INBOUND, 'enabled' => true,
            'remote_application' => 'HIS', 'remote_facility' => 'HOSP', 'assigning_authority' => 'HIS',
            'default_branch_id' => $this->branch->id, 'default_payer_id' => $this->payer->id,
            'system_user_id' => $this->integration->id,
            // La lista de IP es obligatoria desde la revisión de seguridad 2.0 (H1).
            'allowed_ips' => '10.0.0.5',
        ]);
        Hl7ServiceCode::create(['endpoint_id' => $this->his->id, 'code' => 'RX-TX01', 'study_type_id' => $this->chest->id]);
    }

    private function send(string $text, string $ip = '10.0.0.5'): \App\Domain\Hl7\Message
    {
        return Parser::parse(app(InboundProcessor::class)->handle(str_replace("\n", "\r", $text), $ip));
    }

    private function adt(string $event, string $control, string $pid): string
    {
        return "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119103000||ADT^{$event}^ADT_A01|{$control}|P|2.5.1\nEVN|{$event}|20261119103000\n{$pid}\nPV1|1|O";
    }

    private const PID = 'PID|1||EXP-1001^^^HIS^MR||PRUEBA&&FICTICIA^ANA^MARIA||19930620|F|||CALLE DEMO 1^^CIUDAD DEMO^ESTADO DEMO^01000^MEX||^PRN^PH^^^55^12345678';

    public function test_a04_creates_patient_with_identifier_and_audit(): void
    {
        $ack = $this->send($this->adt('A04', 'C-1', self::PID));

        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame('C-1', $ack->get('MSA-2'));
        $this->assertSame('ACK', $ack->get('MSH-9.1'));
        $p = Patient::where('paternal_last_name', 'PRUEBA')->firstOrFail();
        $this->assertSame('ANA MARIA', $p->first_name);
        $this->assertSame('FICTICIA', $p->maternal_last_name);
        $this->assertSame('1993-06-20', $p->birth_date->format('Y-m-d'));
        $this->assertSame('F', $p->gender);
        $this->assertSame('CIUDAD DEMO', $p->municipality);
        $this->assertSame('5512345678', $p->phone_primary);
        $this->assertDatabaseHas('hl7_patient_identifiers', ['patient_id' => $p->id, 'authority' => 'HIS', 'value' => 'EXP-1001']);
        $this->assertDatabaseHas('audit_log', ['action' => 'HL7_PATIENT_CREATED', 'patient_id' => $p->id, 'user_id' => $this->integration->id]);
        $log = Hl7Message::where('direction', 'in')->sole();
        $this->assertSame([Hl7Message::PROCESSED, 'ADT^A04', 'C-1', $p->id, '10.0.0.5'], [$log->status, $log->message_type, $log->control_id, $log->patient_id, $log->peer]);
    }

    public function test_a01_then_a08_updates_the_same_patient_without_duplicates(): void
    {
        $this->send($this->adt('A01', 'C-1', self::PID));
        $ack = $this->send($this->adt('A08', 'C-2', str_replace(['^ANA^MARIA', '^55^12345678'], ['^ANA^LUCIA', '^55^87654321'], self::PID)));

        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame(1, Patient::count());
        $p = Patient::first();
        $this->assertSame('ANA LUCIA', $p->first_name);
        $this->assertSame('5587654321', $p->phone_primary);
        $audit = AuditLog::where('action', 'HL7_PATIENT_UPDATED')->sole();
        $this->assertSame('ANA MARIA', $audit->old_values['first_name']);
    }

    public function test_a08_never_blanks_existing_data_and_finds_by_curp(): void
    {
        $p = Patient::create(['first_name' => 'LUIS', 'paternal_last_name' => 'DEMO', 'birth_date' => '1990-01-01',
            'municipality' => 'X', 'phone_primary' => '5511112222', 'curp' => 'FIMD930620MCHRNN03']);

        $ack = $this->send($this->adt('A08', 'C-9', 'PID|1||FIMD930620MCHRNN03^^^RENAPO^CURP~H-77^^^HIS^MR||DEMO^LUIS||19900101|M'));

        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame(1, Patient::count());
        $this->assertSame('5511112222', $p->fresh()->phone_primary, 'Un dato que no viene no se borra.');
        $this->assertSame('M', $p->fresh()->gender);
        $this->assertDatabaseHas('hl7_patient_identifiers', ['patient_id' => $p->id, 'value' => 'H-77']);
    }

    public function test_our_own_record_number_resolves_the_patient(): void
    {
        $p = Patient::create(['first_name' => 'EVA', 'paternal_last_name' => 'DEMO', 'birth_date' => '1980-02-02', 'municipality' => 'X', 'phone_primary' => '1']);
        // Solo con el permiso del origen para usar nuestro folio (revisión de seguridad 2.0, H1).
        $this->his->update(['allow_internal_ids' => true]);
        $this->send($this->adt('A08', 'C-3', "PID|1||{$p->id}^^^RIS^MR||DEMO^EVA ROSA||19800202|F"));
        $this->assertSame(1, Patient::count());
        $this->assertSame('EVA ROSA', $p->fresh()->first_name);
    }

    public function test_new_patient_without_birth_date_is_an_application_error(): void
    {
        $ack = $this->send($this->adt('A04', 'C-4', 'PID|1||EXP-2^^^HIS^MR||DEMO^SIN FECHA'));

        $this->assertSame('AE', $ack->get('MSA-1'));
        $this->assertSame('101', $ack->get('ERR-3.1'));
        $this->assertSame('PID', $ack->get('ERR-2.1'));
        $this->assertSame(0, Patient::count());
        $this->assertSame(Hl7Message::ERROR, Hl7Message::sole()->status);
    }

    public function test_a40_merges_with_patient_unification(): void
    {
        $this->his->update(['allow_merge' => true]);
        $this->send($this->adt('A04', 'C-1', self::PID));
        $this->assertSame('AA', $this->send($this->adt('A04', 'C-2', 'PID|1||EXP-2002^^^HIS^MR||PRUEBA&&FICTICIA^ANA||19930620|F'))->get('MSA-1'));
        [$keep, $old] = [Hl7PatientIdentifier::where('value', 'EXP-1001')->value('patient_id'), Hl7PatientIdentifier::where('value', 'EXP-2002')->value('patient_id')];
        $study = Study::create(['patient_id' => $old, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id, 'study_date' => now(), 'status' => StudyStatus::AGENDADO]);

        $ack = $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A40^ADT_A39|C-3|P|2.5.1\nEVN|A40|20261119\n"
            .'PID|1||EXP-1001^^^HIS^MR||PRUEBA&&FICTICIA^ANA^MARIA||19930620|F'."\nMRG|EXP-2002^^^HIS^MR");

        $this->assertSame('AA', $ack->get('MSA-1'));
        $merge = PatientMerge::sole();
        $this->assertSame([(int) $old, (int) $keep, true], [(int) $merge->source_patient_id, (int) $merge->target_patient_id, (bool) $merge->is_active]);
        $this->assertSame((int) $keep, (int) $study->fresh()->patient_id, 'El estudio del alias pasa al expediente que sobrevive.');
        $this->assertSame($this->integration->id, (int) $merge->merged_by);
        // Un mensaje posterior con el número viejo cae en el expediente vigente.
        $this->send($this->adt('A08', 'C-4', 'PID|1||EXP-2002^^^HIS^MR||PRUEBA&&FICTICIA^ANA||19930620|F'));
        $this->assertSame((int) $keep, (int) Hl7Message::where('control_id', 'C-4')->value('patient_id'));
        // Repetir la fusión no hace nada nuevo.
        $again = $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A40^ADT_A39|C-5|P|2.5.1\nPID|1||EXP-1001^^^HIS^MR\nMRG|EXP-2002^^^HIS^MR");
        $this->assertSame('AA', $again->get('MSA-1'));
        $this->assertSame(1, PatientMerge::count());
    }

    public function test_a40_with_unknown_prior_record_is_rejected_with_ae(): void
    {
        $this->his->update(['allow_merge' => true]);
        $this->send($this->adt('A04', 'C-1', self::PID));
        $ack = $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A40|C-2|P|2.5.1\nPID|1||EXP-1001^^^HIS^MR\nMRG|NO-EXISTE^^^HIS^MR");
        $this->assertSame('AE', $ack->get('MSA-1'));
        $this->assertSame('204', $ack->get('ERR-3.1'));
        $this->assertSame(0, PatientMerge::count());
    }

    private function orm(string $control, string $orc, string $obr, string $type = 'ORM^O01'): string
    {
        return "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119103000||{$type}|{$control}|P|2.5.1\n".self::PID."\nPV1|1|O\n{$orc}\n{$obr}";
    }

    public function test_orm_new_order_creates_scheduled_study_with_costs(): void
    {
        PriceList::create(['study_type_id' => $this->chest->id, 'payer_id' => $this->payer->id, 'price' => 450]);
        $doctor = Doctor::create(['name' => 'Dra. Demo Ficticia', 'professional_id' => '1234567']);

        $ack = $this->send($this->orm('O-1',
            'ORC|NW|PED-555^HIS||GRP-1|||^^^20261120090000|||||1234567^DEMO^DRA',
            'OBR|1|PED-555^HIS||RX-TX01^Tórax PA^L|||20261119||||||Tos persistente (ficticio)|||1234567^DEMO^DRA|||||||||||||||^Descartar neumonía'));

        $this->assertSame('AA', $ack->get('MSA-1'));
        $study = Study::sole();
        $this->assertSame(StudyStatus::AGENDADO, $study->status);
        $this->assertSame($this->branch->id, (int) $study->branch_id);
        $this->assertSame($this->payer->id, (int) $study->payer_id);
        $this->assertSame($doctor->id, (int) $study->doctor_id);
        $this->assertSame('2026-11-20 09:00', $study->study_date->format('Y-m-d H:i'));
        $this->assertSame([$this->chest->id], $study->studyTypes->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertStringContainsString('Descartar neumonía', $study->notes);
        $this->assertEquals(450.0, (float) StudyCost::where('study_id', $study->id)->value('price'), 'El precio sale de la lista del servidor.');
        $this->assertDatabaseHas('hl7_orders', ['study_id' => $study->id, 'placer_order_number' => 'PED-555', 'placer_group_number' => 'GRP-1', 'last_control' => 'NW']);
        $this->assertDatabaseHas('audit_log', ['action' => 'HL7_ORDER_RECEIVED', 'study_id' => $study->id]);
        $this->assertSame($study->id, (int) Hl7Message::sole()->study_id);
    }

    public function test_omi_order_maps_service_by_name_and_tq1_timing(): void
    {
        Hl7ServiceCode::query()->delete();
        $ack = $this->send($this->orm('O-2', "ORC|NW|PED-9\nTQ1|1||||||20261121083000", 'OBR|1|PED-9||X99^tórax pa^L', 'OMI^O23^OMI_O23'));

        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame('2026-11-21 08:30', Study::sole()->study_date->format('Y-m-d H:i'));
    }

    public function test_resent_order_is_not_duplicated_and_change_moves_the_date(): void
    {
        $orc = 'ORC|NW|PED-1|||||^^^20261120090000';
        $obr = 'OBR|1|PED-1||RX-TX01^Tórax PA';
        $first = $this->send($this->orm('O-1', $orc, $obr));
        // Mismo MSH-10: reenvío del mismo mensaje → mismo ACK sin procesar otra vez.
        $dup = $this->send($this->orm('O-1', $orc, $obr));
        $this->assertSame($first->toString(), $dup->toString());
        $this->assertSame(Hl7Message::DUPLICATE, Hl7Message::latest('id')->first()->status);
        // Otro MSH-10 con la misma orden NW: se actualiza, no se duplica.
        $this->send($this->orm('O-2', $orc, $obr));
        $this->assertSame(1, Study::count());

        $ack = $this->send($this->orm('O-3', 'ORC|XO|PED-1|||||^^^20261122100000', $obr));
        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame('2026-11-22 10:00', Study::sole()->study_date->format('Y-m-d H:i'));
        $this->assertSame('XO', Hl7Order::sole()->last_control);
    }

    public function test_cancel_order_cancels_the_study(): void
    {
        $this->send($this->orm('O-1', 'ORC|NW|PED-7', 'OBR|1|PED-7||RX-TX01^Tórax PA'));
        $ack = $this->send($this->orm('O-2', 'ORC|CA|PED-7||||||||||||||^Paciente dado de alta', 'OBR|1|PED-7||RX-TX01^Tórax PA'));

        $this->assertSame('AA', $ack->get('MSA-1'));
        $study = Study::sole();
        $this->assertSame(StudyStatus::CANCELADO, $study->status);
        $this->assertSame('Paciente dado de alta', $study->cancel_reason);
        $this->assertSame($this->integration->id, (int) $study->cancelled_by);
    }

    public function test_unknown_service_is_ae_and_nothing_is_created(): void
    {
        $ack = $this->send($this->orm('O-1', 'ORC|NW|PED-8', 'OBR|1|PED-8||ZZZ^Servicio inexistente'));
        $this->assertSame('AE', $ack->get('MSA-1'));
        $this->assertSame('103', $ack->get('ERR-3.1'));
        $this->assertSame(0, Study::count());
        $this->assertSame(0, Patient::count(), 'La transacción se revierte completa.');
    }

    public function test_unknown_origin_and_bad_ip_are_rejected(): void
    {
        $ack = $this->send(str_replace('|HIS|HOSP|', '|OTRO|HOSP|', $this->adt('A04', 'C-1', self::PID)));
        $this->assertSame('AR', $ack->get('MSA-1'));

        $this->his->update(['allowed_ips' => '192.168.10.0/24']);
        $ack = $this->send($this->adt('A04', 'C-2', self::PID), '10.0.0.5');
        $this->assertSame('AR', $ack->get('MSA-1'));
        $ack = $this->send($this->adt('A04', 'C-3', self::PID), '192.168.10.20');
        $this->assertSame('AA', $ack->get('MSA-1'));
        $this->assertSame(1, Patient::count());
    }

    public function test_unsupported_types_and_garbage(): void
    {
        $ack = $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||SIU^S12|C-1|P|2.5.1\nSCH|1");
        $this->assertSame(['AR', '200'], [$ack->get('MSA-1'), $ack->get('ERR-3.1')]);
        $ack = $this->send("MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119||ADT^A03|C-2|P|2.5.1\n".self::PID);
        $this->assertSame(['AR', '201'], [$ack->get('MSA-1'), $ack->get('ERR-3.1')]);
        $ack = $this->send('esto no es HL7');
        $this->assertSame('AR', $ack->get('MSA-1'));
        $this->assertSame(3, Hl7Message::where('status', Hl7Message::REJECTED)->count());
    }
}
