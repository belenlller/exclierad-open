<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Study;
use App\Models\User;
use App\Support\CrossBranchAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-05. El «Historial» de Pacientes (`patients.history`) devolvía cada estudio con sus
 * pagos completos (últimos dígitos de la tarjeta, banco, referencia, total) y la ficha entera de la unidad, a todo
 * perfil con `ver-pacientes`: también al técnico y al capturista, que no ven dinero (gate `cobrar`,
 * User::seesMoneyIn), y sin dejar rastro en la bitácora. La lista entre unidades se queda (el expediente es uno
 * solo, D-16); lo que cambia es que solo viaja lo que la pantalla muestra y la consulta queda registrada, como en
 * el expediente. Datos ficticios.
 */
class HistorialPacienteSinDineroTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private Study $ajeno;

    protected function setUp(): void
    {
        parent::setUp();

        // Estudio del paciente en OTRA unidad, cobrado con tarjeta.
        $this->ajeno = $this->studyIn($this->other);
        $cajera = $this->staff(UserRole::RECEPCION, $this->other);
        $pago = Payment::create([
            'branch_id' => $this->other->id, 'collected_by' => $cajera->id, 'payment_method' => 'tarjeta',
            'card_last4' => '4242', 'card_bank' => 'BANCO FICTICIO', 'reference' => 'REF-FICTICIA',
            'subtotal' => 1000, 'tax' => 160, 'total' => 1160,
        ]);
        $pago->studies()->attach($this->ajeno->id);
    }

    private function historial(User $user): TestResponse
    {
        return $this->actingAs($user)->getJson('/patients/history?id='.$this->ajeno->patient_id);
    }

    public function test_tecnico_y_capturista_de_otra_unidad_ven_la_lista_sin_dinero_y_queda_en_la_bitacora(): void
    {
        foreach ([UserRole::TECNICO, UserRole::CAPTURISTA] as $role) {
            $user = $this->staff($role, $this->main);

            $res = $this->historial($user)->assertOk();

            // La lista entre unidades se queda (D-16).
            $this->assertCount(1, $res->json('studies'), $role->name);
            foreach ($res->json('studies') as $study) {
                $this->assertArrayNotHasKey('payments', $study, $role->name);
                $this->assertSame(['id', 'name'], array_keys($study['branch']), $role->name.': la unidad solo con id y nombre.');
            }
            $cuerpo = (string) $res->getContent();
            foreach (['4242', 'BANCO FICTICIO', 'REF-FICTICIA', '1160'] as $dato) {
                $this->assertStringNotContainsString($dato, $cuerpo, $role->name);
            }

            $this->assertSame(1, AuditLog::where('user_id', $user->id)->where('action', 'PATIENT_HISTORY_VIEW')
                ->where('patient_id', $this->ajeno->patient_id)->count(), $role->name);
            $this->assertSame(1, AuditLog::where('user_id', $user->id)->where('action', CrossBranchAccess::ACTION)
                ->where('patient_id', $this->ajeno->patient_id)->count(), $role->name.': paciente solo de otra unidad.');
        }
    }

    public function test_el_paciente_va_solo_con_su_nombre(): void
    {
        $res = $this->historial($this->staff(UserRole::TECNICO, $this->main))->assertOk();

        $this->assertSame(['id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'full_name'], array_keys($res->json('patient')));
    }

    public function test_la_pantalla_sigue_teniendo_lo_que_muestra(): void
    {
        $res = $this->historial($this->staff(UserRole::RECEPCION, $this->main))->assertOk();

        $study = $res->json('studies.0');
        $this->assertSame(['id', 'study_date', 'status', 'branch', 'study_types'], array_keys($study));
        $this->assertSame($this->ajeno->id, $study['id']);
        $this->assertSame($this->ajeno->study_date->toDateString(), substr($study['study_date'], 0, 10));
        $this->assertSame('Otra unidad de prueba', $study['branch']['name']);
        $this->assertSame([['id' => $this->studyType->id, 'name' => 'RM de prueba']], $study['study_types']);
        $this->assertSame('Paciente', $res->json('patient.first_name'));
        $this->assertSame('De Prueba', $res->json('patient.paternal_last_name'));
    }

    public function test_en_su_propia_unidad_queda_solo_la_consulta(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->other);

        $this->historial($tecnico)->assertOk();

        $this->assertSame(1, AuditLog::where('user_id', $tecnico->id)->where('action', 'PATIENT_HISTORY_VIEW')->count());
        $this->assertSame(0, AuditLog::where('user_id', $tecnico->id)->where('action', CrossBranchAccess::ACTION)->count());
    }

    public function test_sin_ver_pacientes_sigue_siendo_403_y_la_pantalla_no_pinta_importes(): void
    {
        $this->historial($this->staff(UserRole::MEDICO, $this->main))->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', 'PATIENT_HISTORY_VIEW')->count());

        // La ventana ya no tiene «Costo Total» (pintaba «$NaN»: el estudio no tiene `total_price`).
        $vue = (string) file_get_contents(resource_path('js/Pages/Patients.vue'));
        $this->assertStringNotContainsString('total_price', $vue);
        $this->assertStringNotContainsString('Costo Total', $vue);
    }
}
