<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Mensajes del framework en español (lang/es): validación, autenticación, contraseñas y paginación.
 * Los mensajes a la medida que ya pasan los controladores siguen mandando.
 */
class SpanishMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function recepcion(): User
    {
        return User::create([
            'name' => 'Recepción', 'email' => 'recepcion.'.Str::random(6).'@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::RECEPCION->value, 'branch_id' => Branch::create(['name' => 'Sucursal Centro'])->id,
        ]);
    }

    public function test_el_idioma_es_espanol_con_respaldo_en_ingles(): void
    {
        $this->assertSame('es', app()->getLocale());
        $this->assertSame('en', config('app.fallback_locale'));
        // Sin APP_LOCALE en el entorno, el valor por defecto también es español.
        preg_match("/'locale' => env\\('APP_LOCALE', '(\\w+)'\\)/", (string) file_get_contents(config_path('app.php')), $m);
        $this->assertSame('es', $m[1] ?? null);
    }

    public function test_el_alta_completa_sin_nombre_responde_en_espanol(): void
    {
        $form = [
            'first_name' => '', 'paternal_last_name' => 'Salinas', 'gender' => 'M', 'birth_date' => '1979-03-14',
            'state' => 'NO ESPECIFICADO', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5550142233',
            'email' => 'no-es-correo',
        ];

        // Visita de Inertia (formulario de Pacientes): errores en la sesión.
        $this->actingAs($this->recepcion())->from('/patients')->post('/patients', $form)
            ->assertRedirect('/patients')
            ->assertSessionHasErrors([
                'first_name' => 'El campo nombre es obligatorio.',
                'email' => 'El campo correo electrónico debe ser un correo electrónico válido.',
            ]);

        // Por fetch: el mismo mensaje en el 422.
        $this->postJson('/patients', $form)
            ->assertStatus(422)
            ->assertJsonPath('errors.first_name.0', 'El campo nombre es obligatorio.');

        $this->assertSame(0, Patient::count());
    }

    public function test_las_reglas_con_tamanos_y_los_campos_sin_nombre_legible(): void
    {
        $v = Validator::make(
            ['paternal_last_name' => str_repeat('x', 120), 'birth_date' => 'mañana', 'campo_raro' => null],
            ['paternal_last_name' => 'max:100', 'birth_date' => 'date', 'campo_raro' => 'required'],
        );

        $this->assertSame('El campo apellido paterno no puede tener más de 100 caracteres.', $v->errors()->first('paternal_last_name'));
        $this->assertSame('El campo fecha de nacimiento debe ser una fecha válida.', $v->errors()->first('birth_date'));
        $this->assertSame('El campo campo raro es obligatorio.', $v->errors()->first('campo_raro'));
    }

    public function test_los_mensajes_a_la_medida_siguen_mandando(): void
    {
        $this->actingAs($this->recepcion());

        // Alta rápida de la Agenda: mensajes propios del controlador.
        $this->postJson('/patients/quick', ['paternal_last_name' => 'Salinas', 'phone_primary' => '5550142233'])
            ->assertStatus(422)
            ->assertJsonPath('errors.first_name.0', 'Falta el nombre.')
            ->assertJsonPath('errors.birth_date.0', 'Falta la fecha de nacimiento.');

        // Unificación: motivo obligatorio con su propio texto.
        $a = Patient::create(['first_name' => 'Ana', 'paternal_last_name' => 'Ruiz', 'birth_date' => '1990-01-01', 'municipality' => 'X', 'phone_primary' => '5550000001']);
        $b = Patient::create(['first_name' => 'Anna', 'paternal_last_name' => 'Ruiz', 'birth_date' => '1990-01-01', 'municipality' => 'X', 'phone_primary' => '5550000001']);
        $this->post("/patients/{$a->id}/merge", ['candidate_id' => $b->id, 'keep' => 'current', 'reason' => ''])
            ->assertSessionHasErrors(['reason' => 'El motivo de la unificación es obligatorio.']);
    }

    public function test_autenticacion_contrasenas_y_paginacion_en_espanol(): void
    {
        $this->assertSame('El correo o la contraseña no coinciden con nuestros registros.', __('auth.failed'));
        $this->assertSame('Intenta de nuevo en 30 segundos.', Str::after(__('auth.throttle', ['seconds' => 30]), 'sesión. '));
        $this->assertSame('El enlace para restablecer la contraseña no es válido o ya caducó.', __('passwords.token'));

        // Paginación del listado de pacientes.
        $this->actingAs($this->recepcion())->get('/patients')->assertInertia(fn (Assert $page) => $page
            ->where('patients.links.0.label', '&laquo; Anterior')
            ->where('patients.links', fn ($links) => collect($links)->last()['label'] === 'Siguiente &raquo;'));
    }
}
