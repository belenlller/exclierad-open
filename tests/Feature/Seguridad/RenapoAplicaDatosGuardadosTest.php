<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\CurpValidation;
use App\Models\Patient;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-02. «Aplicar datos de RENAPO» (`identity.apply-renapo`) escribía en el expediente
 * lo que mandara el navegador en `fields` (nombre, apellidos, fecha de nacimiento, sexo) y sellaba la CURP como
 * verificada, con solo `ver-pacientes`. Ahora pide la capacidad de editar Pacientes, toma los valores de una
 * validación guardada en el servidor (válida, de esa CURP, de quien aplica y reciente) y deja el cambio en
 * audit_log. CURP de ejemplo público de RENAPO; nombres ficticios. No sale ninguna petición a la red.
 */
class RenapoAplicaDatosGuardadosTest extends TestCase
{
    use RefreshDatabase;

    private const CURP = 'HEGG560427MVZRRL04';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.verificamex.simulated' => false]);
        Http::preventStrayRequests();
        Http::fake();
    }

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value,
        ]);
    }

    private function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Capturado', 'paternal_last_name' => 'Amano', 'maternal_last_name' => 'Ficticio',
            'gender' => 'M', 'birth_date' => '1990-01-01', 'state' => 'NO ESPECIFICADO',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000',
        ]);
    }

    /** Respuesta de Verificamex con un registro válido, tal como queda guardada en curp_validations.response. */
    private function respuestaRenapo(): array
    {
        return ['status' => true, 'data' => ['citizen' => [
            'status' => true, 'mensaje' => 'CURP válida',
            'registros' => [[
                'curp' => self::CURP, 'nombres' => 'NOMBRE OFICIAL', 'primerApellido' => 'PATERNO OFICIAL',
                'segundoApellido' => 'MATERNO OFICIAL', 'sexo' => 'MUJER', 'fechaNacimiento' => '27/04/1956',
                'nacionalidad' => 'MEXICO', 'entidad' => 'VERACRUZ', 'claveEntidad' => 'VZ', 'statusCurp' => 'RCN',
            ]],
        ]]];
    }

    private function validacion(User $by, array $overrides = []): CurpValidation
    {
        return CurpValidation::create(array_merge([
            'user_id' => $by->id, 'curp' => self::CURP, 'status' => 'valid', 'response' => $this->respuestaRenapo(),
        ], $overrides));
    }

    private function aplicar(User $user, Patient $patient, array $fields): TestResponse
    {
        return $this->actingAs($user)->postJson(route('identity.apply-renapo'), [
            'patient_id' => $patient->id, 'curp' => self::CURP, 'fields' => $fields,
        ]);
    }

    private function assertSinCambios(Patient $patient): void
    {
        $fresh = $patient->fresh();
        $this->assertSame('Capturado', $fresh->first_name);
        $this->assertSame('Amano', $fresh->paternal_last_name);
        $this->assertSame('1990-01-01', $fresh->birth_date->format('Y-m-d'));
        $this->assertSame('M', $fresh->gender);
        $this->assertNull($fresh->curp);
        $this->assertNull($fresh->curp_verified_at);
        $this->assertSame(0, AuditLog::where('action', 'PATIENT_RENAPO_APPLIED')->count());
    }

    public function test_recepcion_aplica_los_datos_de_la_validacion_guardada_y_queda_en_la_bitacora(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $patient = $this->patient();
        $validacion = $this->validacion($recepcion);

        $this->aplicar($recepcion, $patient, ['first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date', 'sex'])
            ->assertOk()->assertExactJson(['success' => true]);

        $fresh = $patient->fresh();
        $this->assertSame('NOMBRE OFICIAL', $fresh->first_name);
        $this->assertSame('PATERNO OFICIAL', $fresh->paternal_last_name);
        $this->assertSame('MATERNO OFICIAL', $fresh->maternal_last_name);
        $this->assertSame('1956-04-27', $fresh->birth_date->format('Y-m-d'), 'La fecha «dd/mm/aaaa» se guarda como aaaa-mm-dd.');
        $this->assertSame('F', $fresh->gender);
        $this->assertSame(self::CURP, $fresh->curp);
        $this->assertNotNull($fresh->curp_verified_at);
        $this->assertSame('5500000000', $fresh->phone_primary, 'Lo que no viene de RENAPO no se toca.');

        $audit = AuditLog::where('action', 'PATIENT_RENAPO_APPLIED')->sole();
        $this->assertSame($recepcion->id, $audit->user_id);
        $this->assertSame($patient->id, $audit->patient_id);
        $this->assertSame('Capturado', $audit->old_values['first_name']);
        $this->assertSame('1990-01-01', $audit->old_values['birth_date']);
        $this->assertNull($audit->old_values['curp']);
        $this->assertSame('NOMBRE OFICIAL', $audit->new_values['first_name']);
        $this->assertSame('1956-04-27', $audit->new_values['birth_date']);
        $this->assertSame(self::CURP, $audit->new_values['curp']);
        $this->assertSame($validacion->id, $audit->new_values['curp_validation_id']);
        Http::assertNothingSent();
    }

    public function test_el_navegador_solo_elige_campos_y_sus_valores_inventados_no_se_escriben(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $patient = $this->patient();
        $this->validacion($recepcion);

        // Forma anterior del contrato (objeto con valores): se toman las llaves y se ignoran los valores.
        $this->aplicar($recepcion, $patient, [
            'first_name' => 'INVENTADO', 'birth_date' => '2001-01-01', 'sex' => 'M',
            'phone_primary' => '5599999999', 'curp_verified_at' => '2000-01-01',
        ])->assertOk();

        $fresh = $patient->fresh();
        $this->assertSame('NOMBRE OFICIAL', $fresh->first_name);
        $this->assertSame('1956-04-27', $fresh->birth_date->format('Y-m-d'));
        $this->assertSame('F', $fresh->gender);
        $this->assertSame('Amano', $fresh->paternal_last_name, 'Un campo que no se pidió no cambia.');
        $this->assertSame('5500000000', $fresh->phone_primary, 'Un campo fuera de la lista no se escribe.');
        $this->assertNotSame('2000-01-01', $fresh->curp_verified_at?->format('Y-m-d'));
        $this->assertStringNotContainsString('INVENTADO', json_encode(AuditLog::where('action', 'PATIENT_RENAPO_APPLIED')->sole()->new_values));
    }

    public function test_sin_una_validacion_guardada_valida_reciente_y_propia_no_se_escribe_nada(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $otra = $this->user(UserRole::RECEPCION);
        $patient = $this->patient();
        $campos = ['first_name' => 'INVENTADO', 'birth_date' => '2001-01-01'];

        // Ninguna validación.
        $this->aplicar($recepcion, $patient, $campos)->assertStatus(422)->assertJsonValidationErrors('curp');
        // La validación es de otra persona.
        $this->validacion($otra);
        $this->aplicar($recepcion, $patient, $campos)->assertStatus(422);
        // Propia, pero RENAPO no la encontró.
        $this->validacion($recepcion, ['status' => 'invalid', 'response' => ['status' => false]]);
        $this->aplicar($recepcion, $patient, $campos)->assertStatus(422);
        // Propia y válida, pero de otra CURP.
        $this->validacion($recepcion, ['curp' => 'ZZZZ010101HDFZZZ01']);
        $this->aplicar($recepcion, $patient, $campos)->assertStatus(422);
        // Propia y válida, pero vencida.
        $vieja = $this->validacion($recepcion);
        $vieja->forceFill(['created_at' => now()->subMinutes(CurpValidation::VIGENCIA_MINUTOS + 5)])->save();
        $this->aplicar($recepcion, $patient, $campos)->assertStatus(422);
        // Propia y reciente, marcada válida, pero sin datos que aplicar (sin respuesta guardada ni simulación).
        $this->validacion($recepcion, ['response' => null]);
        $this->aplicar($recepcion, $patient, $campos)->assertStatus(422);

        $this->assertSinCambios($patient);
        Http::assertNothingSent();
    }

    public function test_sin_la_capacidad_de_editar_pacientes_responde_403_y_no_escribe(): void
    {
        $patient = $this->patient();
        $campos = ['first_name', 'birth_date', 'sex'];

        // Recepción a la que Configuración le quitó «editar» en Pacientes (puede dar de alta, no modificar).
        $recepcion = $this->user(UserRole::RECEPCION);
        UserViewOverride::create(['user_id' => $recepcion->id, 'view_key' => 'menu.pacientes', 'capability' => 'editar', 'enabled' => false]);
        $this->validacion($recepcion);
        $this->aplicar($recepcion, $patient, $campos)->assertForbidden();

        // El Capturista solo da de alta; el médico no tiene Pacientes.
        foreach ([UserRole::CAPTURISTA, UserRole::MEDICO] as $role) {
            $user = $this->user($role);
            $this->validacion($user);
            $this->aplicar($user, $patient, $campos)->assertForbidden();
        }

        $this->assertSinCambios($patient);
        Http::assertNothingSent();
    }

    public function test_tecnico_y_administrativo_con_la_capacidad_siguen_aplicando(): void
    {
        foreach ([UserRole::TECNICO, UserRole::ADMINISTRATIVO, UserRole::ADMIN] as $role) {
            $user = $this->user($role);
            $patient = $this->patient();
            $this->validacion($user);

            $this->aplicar($user, $patient, ['first_name'])->assertOk();
            $this->assertSame('NOMBRE OFICIAL', $patient->fresh()->first_name, $role->name);
        }
    }

    public function test_con_la_validacion_simulada_los_datos_salen_de_la_curp_sin_salir_a_la_red(): void
    {
        config(['services.verificamex.simulated' => true]);
        $recepcion = $this->user(UserRole::RECEPCION);
        $patient = $this->patient();
        // La validación simulada no guarda respuesta de Verificamex.
        $this->validacion($recepcion, ['response' => null]);

        $this->aplicar($recepcion, $patient, ['birth_date', 'sex'])->assertOk();

        $fresh = $patient->fresh();
        $this->assertSame('1956-04-27', $fresh->birth_date->format('Y-m-d'));
        $this->assertSame('F', $fresh->gender);
        $this->assertSame('Capturado', $fresh->first_name);
        Http::assertNothingSent();
    }
}
