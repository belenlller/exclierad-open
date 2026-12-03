<?php

namespace Tests\Feature\Concerns;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Datos ficticios para las pruebas del portal de resultados: pacientes, estudios con interpretación
 * aprobada, personal y el recorrido "abrir enlace + 2º factor".
 */
trait BuildsPortalFixtures
{
    protected Branch $branch;

    protected Payer $payer;

    protected StudyType $studyType;

    protected function setUpPortalFixtures(): void
    {
        $modality = Modality::create(['name' => 'Resonancia', 'code' => 'MR']);
        $this->studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Resonancia de rodilla']);
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->payer = Payer::create(['name' => 'Público en General']);
    }

    protected function staff(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $this->branch->id,
        ]);
    }

    protected function patient(array $attrs = []): Patient
    {
        return Patient::create($attrs + [
            'first_name' => 'Paciente',
            'paternal_last_name' => 'Ficticio',
            'maternal_last_name' => null,
            'gender' => 'F',
            'birth_date' => '1985-04-12',
            'state' => 'NO ESPECIFICADO',
            'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '5550000000',
        ]);
    }

    protected function study(Patient $patient, array $attrs = []): Study
    {
        $study = Study::create($attrs + [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => now()->subDay(),
            'status' => StudyStatus::APROBADO,
        ]);
        $study->studyTypes()->attach($this->studyType->id);

        return $study;
    }

    protected function approvedReport(Study $study, string $text = '<p>Sin alteraciones ficticias.</p>'): Interpretation
    {
        $author = $this->staff(UserRole::MEDICO);

        return Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $this->studyType->id,
            'user_id' => $author->id,
            'text' => $text,
            'impresion' => 'Estudio normal (ficticio).',
            'is_current' => true,
            'version' => 1,
            'status' => StudyStatus::APROBADO->value,
            'approved_at' => now(),
            'approved_by' => $author->id,
        ]);
    }

    /** Abre el enlace y pasa el 2º factor con la fecha correcta. */
    protected function openWithBirthDate(ResultToken $token, string $birthDate = '1985-04-12'): \Illuminate\Testing\TestResponse
    {
        $this->get('/resultados/ver/'.$token->plainToken())->assertRedirect(route('results.verify'));

        return $this->post('/resultados/verificar', ['birth_date' => $birthDate]);
    }
}
