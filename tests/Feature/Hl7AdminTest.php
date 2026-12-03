<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use App\Models\Hl7ServiceCode;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Pantalla /integraciones/hl7: acceso (gestionar-dicom), alta de sistemas, equivalencias y reenvío. */
class Hl7AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['hl7.enabled' => true]);
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->admin = $this->user(UserRole::ADMIN);
    }

    private function user(UserRole $role): User
    {
        return User::create(['name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('x'), 'role' => $role->value, 'branch_id' => $this->branch->id]);
    }

    public function test_only_who_manages_dicom_sees_the_screen(): void
    {
        $this->actingAs($this->admin)->get('/integraciones/hl7')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Hl7Admin')->where('config.enabled', true)->has('endpoints', 0));
        $this->actingAs($this->user(UserRole::RECEPCION))->get('/integraciones/hl7')->assertForbidden();
        $this->actingAs($this->user(UserRole::MEDICO))->post('/integraciones/hl7/sistemas', [])->assertForbidden();
    }

    public function test_creates_and_updates_systems_with_validation(): void
    {
        $this->actingAs($this->admin)->post('/integraciones/hl7/sistemas', [
            'name' => 'ECE', 'direction' => 'outbound', 'enabled' => true, 'hl7_version' => '2.5.1', 'max_attempts' => 5, 'timeout_seconds' => 10,
        ])->assertSessionHasErrors(['host', 'port']);

        $this->actingAs($this->admin)->post('/integraciones/hl7/sistemas', [
            'name' => 'ECE', 'direction' => 'outbound', 'enabled' => true, 'host' => '10.1.1.1', 'port' => 6661, 'events' => ['ORU'],
            'hl7_version' => '2.5.1', 'max_attempts' => 5, 'timeout_seconds' => 10, 'remote_application' => 'ECE',
        ])->assertSessionHasNoErrors();
        $e = Hl7Endpoint::sole();
        $this->assertSame(['ORU'], $e->events);

        $this->actingAs($this->admin)->post('/integraciones/hl7/sistemas', [
            'name' => 'HIS', 'direction' => 'inbound', 'enabled' => true, 'remote_application' => 'HIS', 'allowed_ips' => '10.0.0.0/8, nada',
            'hl7_version' => '2.5.1', 'max_attempts' => 5, 'timeout_seconds' => 10,
        ])->assertSessionHasErrors('allowed_ips');

        $this->actingAs($this->admin)->put("/integraciones/hl7/sistemas/{$e->id}", [
            'name' => 'ECE central', 'direction' => 'outbound', 'enabled' => false, 'host' => '10.1.1.2', 'port' => 6662, 'events' => ['ORU', 'ORM'],
            'hl7_version' => '2.3.1', 'max_attempts' => 3, 'timeout_seconds' => 5,
        ])->assertSessionHasNoErrors();
        $e->refresh();
        $this->assertSame(['ECE central', false, ['ORU', 'ORM'], '2.3.1'], [$e->name, $e->enabled, $e->events, $e->hl7_version]);
        $this->assertDatabaseHas('audit_log', ['action' => 'HL7_ENDPOINT_UPDATED', 'user_id' => $this->admin->id]);
    }

    public function test_service_code_mapping_and_inbound_reprocess(): void
    {
        $type = StudyType::create(['modality_id' => Modality::create(['name' => 'Rx', 'code' => 'RX'])->id, 'name' => 'Tórax PA', 'active' => true]);
        Payer::create(['name' => 'Público en General']);
        $his = Hl7Endpoint::create(['name' => 'HIS', 'direction' => 'inbound', 'enabled' => true, 'remote_application' => 'HIS', 'default_branch_id' => $this->branch->id, 'allowed_ips' => '10.0.0.5']);
        $order = "MSH|^~\\&|HIS|H|RIS|I|20261119||ORM^O01|R1|P|2.5.1\rPID|1||H-1^^^HIS^MR||DEMO^ANA||19900101|F\rORC|NW|P-1\rOBR|1|P-1||C-77^Placa de tórax";
        app(\App\Domain\Hl7\Inbound\InboundProcessor::class)->handle($order, '10.0.0.5');
        $failed = Hl7Message::sole();
        $this->assertSame(Hl7Message::ERROR, $failed->status);

        $this->actingAs($this->admin)->post('/integraciones/hl7/codigos', ['endpoint_id' => $his->id, 'code' => 'C-77', 'study_type_id' => $type->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/integraciones/hl7/codigos', ['endpoint_id' => $his->id, 'code' => 'C-77', 'study_type_id' => $type->id])->assertSessionHasErrors('code');

        $this->actingAs($this->admin)->post("/integraciones/hl7/mensajes/{$failed->id}/reenviar")->assertSessionHasNoErrors();
        $this->assertSame(1, Study::count());
        $this->assertSame(Hl7Message::PROCESSED, Hl7Message::latest('id')->first()->status);

        $code = Hl7ServiceCode::sole();
        $this->actingAs($this->admin)->delete("/integraciones/hl7/codigos/{$code->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, Hl7ServiceCode::count());
    }

    public function test_resend_outbound_puts_a_copy_in_the_queue(): void
    {
        $ece = Hl7Endpoint::create(['name' => 'ECE', 'direction' => 'outbound', 'enabled' => true, 'host' => '127.0.0.1', 'port' => 1, 'events' => ['ORU']]);
        $msg = Hl7Message::create(['endpoint_id' => $ece->id, 'direction' => 'out', 'message_type' => 'ORU^R01', 'control_id' => 'X1',
            'status' => Hl7Message::FAILED, 'payload' => "MSH|^~\\&|RIS|I|ECE|H|20261119||ORU^R01|X1|P|2.5.1\rPID|1"]);

        $this->actingAs($this->admin)->post("/integraciones/hl7/mensajes/{$msg->id}/reenviar")->assertSessionHasNoErrors();
        $copy = Hl7Message::latest('id')->first();
        $this->assertSame([Hl7Message::PENDING, 'ORU^R01'], [$copy->status, $copy->message_type]);
        $this->assertNotSame('X1', $copy->control_id);
        // Uno que sigue en cola no se duplica.
        $this->actingAs($this->admin)->post("/integraciones/hl7/mensajes/{$copy->id}/reenviar")->assertSessionHasErrors('resend');
        $this->actingAs($this->admin)->get('/integraciones/hl7?direccion=out&estado=pending')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('messages', 1)->where('messages.0.id', $copy->id));
    }
}
