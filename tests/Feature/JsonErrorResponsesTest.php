<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DiscountReason;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Errores para los `fetch` de la app (bootstrap/app.php): si la petición pide JSON, un error de
 * validación responde 422 con los errores por campo, no un 302 que el navegador seguía en silencio
 * (la Agenda mostraba "Error de red"). Las visitas de Inertia y los formularios normales siguen
 * redirigiendo con los errores en la sesión.
 */
class JsonErrorResponsesTest extends TestCase
{
    use RefreshDatabase;

    private const FETCH = ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => Branch::firstOrCreate(['name' => 'Sucursal Centro'])->id,
        ]);
    }

    public function test_alta_rapida_con_validacion_fallida_responde_422_json_con_errores_por_campo(): void
    {
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->withHeaders(self::FETCH)
            ->post('/patients/quick', ['first_name' => '', 'paternal_last_name' => 'Salinas', 'phone_primary' => '5550142233'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['first_name', 'birth_date'])
            ->assertJsonPath('errors.first_name.0', 'Falta el nombre.')
            ->assertJsonPath('errors.birth_date.0', 'Falta la fecha de nacimiento.');

        $this->assertSame(0, Patient::count());
    }

    public function test_alta_rapida_sin_fecha_de_nacimiento_ya_no_termina_en_500(): void
    {
        // patients.birth_date es NOT NULL: antes la regla `nullable` dejaba pasar el alta y la base la rechazaba.
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->withHeaders(['Accept' => 'application/json']) // fetch con solo Accept: también es JSON
            ->post('/patients/quick', ['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'phone_primary' => '5550142233'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['birth_date']);

        $this->flushHeaders()
            ->postJson('/patients/quick', ['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'phone_primary' => '5550142233',
                'birth_date' => now()->addDay()->toDateString()])
            ->assertStatus(422)
            ->assertJsonPath('errors.birth_date.0', 'La fecha de nacimiento no puede ser posterior a hoy.');

        $this->postJson('/patients/quick', ['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'phone_primary' => '5550142233',
            'birth_date' => '1979-03-14'])->assertCreated();
    }

    public function test_las_rutas_inertia_y_los_formularios_siguen_redirigiendo_con_errores_de_sesion(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $invalid = ['first_name' => '', 'paternal_last_name' => ''];

        // Visita de Inertia (lo que manda router.post): redirección + errores en sesión.
        $this->actingAs($recepcion)
            ->from('/patients')
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'])
            ->post('/patients', $invalid)
            ->assertRedirect('/patients')
            ->assertSessionHasErrors(['first_name', 'paternal_last_name']);

        // Aunque una visita de Inertia trajera Accept JSON, sigue siendo una visita: no se cambia a 422.
        $this->flushHeaders()->from('/patients')
            ->withHeaders(['X-Inertia' => 'true', 'Accept' => 'application/json'])
            ->post('/patients', $invalid)
            ->assertRedirect('/patients')
            ->assertSessionHasErrors('first_name');

        // Formulario normal del navegador.
        $this->flushHeaders()->from('/patients')->post('/patients', $invalid)->assertRedirect('/patients')->assertSessionHasErrors('first_name');
    }

    public function test_otros_fetch_de_la_app_reciben_422_json(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        DiscountReason::create(['name' => 'Convenio escolar']);

        // Configuración de facturación: motivo repetido.
        $this->actingAs($admin)->withHeaders(self::FETCH)
            ->post('/discount-reasons', ['name' => 'Convenio escolar'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        // Diagnóstico personal demasiado largo (DiagnosisManager).
        $this->withHeaders(self::FETCH)
            ->post('/medical-catalogs', ['description' => str_repeat('x', 300)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('description');

        // Aviso de duplicados con una fecha inválida.
        $this->withHeaders(self::FETCH)
            ->post('/patients/duplicates', ['birth_date' => 'no-es-fecha'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('birth_date');
    }

    public function test_sesion_vencida_y_permisos_responden_json_al_fetch_y_redireccion_al_navegador(): void
    {
        // Sin sesión: el fetch recibe 401 JSON (la pantalla lo explica); el navegador va al login.
        $this->withHeaders(self::FETCH)->post('/patients/quick', [])->assertStatus(401)->assertJsonStructure(['message']);
        $this->flushHeaders()->post('/patients/quick', [])->assertRedirect(route('login'));

        // Sin permiso: 403 JSON.
        $this->actingAs($this->user(UserRole::MEDICO))->withHeaders(self::FETCH)
            ->post('/patients/quick', [])
            ->assertForbidden()
            ->assertJsonStructure(['message']);
    }
}
