<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\CurpValidation;
use App\Models\Patient;
use App\Support\CrossBranchAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Expediente compartido entre unidades (D-16): un solo paciente para todas las sedes; abrir el de otra
 * sede queda en audit_log con nombre estable; la CURP (opcional) se ofrece en el alta rápida y se verifica
 * en el servidor. Datos ficticios.
 */
class SharedPatientTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const CURP = 'GOAA800315MCHMNN09';

    public function test_abrir_un_paciente_de_otra_sede_queda_en_la_bitacora_con_nombre_estable(): void
    {
        $deMatriz = $this->studyIn($this->main)->patient_id;
        $propio = $this->studyIn($this->other)->patient_id;
        $recepcionNorte = $this->staff(UserRole::RECEPCION, $this->other);

        $this->actingAs($recepcionNorte)->get(route('expediente.show', $deMatriz))->assertOk();
        $this->actingAs($recepcionNorte)->get(route('expediente.show', $propio))->assertOk();
        $this->actingAs($this->staff(UserRole::ADMIN, $this->main))->get(route('expediente.show', $propio))->assertOk();

        $logs = AuditLog::where('action', CrossBranchAccess::ACTION)->get();
        $this->assertSame('PATIENT_OTHER_BRANCH_VIEW', CrossBranchAccess::ACTION);
        $this->assertCount(1, $logs);
        $this->assertSame($deMatriz, (int) $logs->first()->patient_id);
        $this->assertSame([$this->main->id], $logs->first()->new_values['patient_branch_ids']);
    }

    public function test_el_alta_rapida_acepta_curp_opcional_y_la_verifica_en_el_servidor(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->other);
        $base = ['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'phone_primary' => '6140000000', 'birth_date' => '1980-03-15'];

        $this->actingAs($recepcion)->postJson(route('patients.quick'), [...$base, 'curp' => 'NO-ES-CURP'])->assertStatus(422)->assertJsonValidationErrors('curp');
        $this->actingAs($recepcion)->postJson(route('patients.quick'), $base)->assertSuccessful();
        $this->assertNull(Patient::latest('id')->first()->curp);

        // Con una validación RENAPO reciente de quien captura, la CURP queda verificada.
        CurpValidation::create(['user_id' => $recepcion->id, 'curp' => self::CURP, 'status' => 'valid']);
        $this->actingAs($recepcion)->postJson(route('patients.quick'), [...$base, 'first_name' => 'Beatriz', 'curp' => strtolower(self::CURP), 'duplicate_confirmed' => true])
            ->assertSuccessful();
        $patient = Patient::latest('id')->first();
        $this->assertSame(self::CURP, $patient->curp);
        $this->assertNotNull($patient->curp_verified_at);
    }

    public function test_la_curp_verificada_es_el_primer_criterio_de_coincidencia(): void
    {
        // Un homónimo con misma fecha (sin CURP) y otra persona con la CURP verificada: gana la CURP.
        $homonimo = Patient::create(['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '6140000001']);
        $porCurp = Patient::create(['first_name' => 'Ana María', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '6140000002', 'curp' => self::CURP]);
        $porCurp->forceFill(['curp_verified_at' => now()])->save();

        $candidates = app(\App\Domain\Patients\Services\DuplicateFinder::class)
            ->find(['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15', 'curp' => self::CURP]);

        $this->assertSame($porCurp->id, $candidates->first()['patient']->id);
        $this->assertSame(100, $candidates->first()['score']);
        $this->assertContains($homonimo->id, $candidates->pluck('patient.id')->all());
    }
}
