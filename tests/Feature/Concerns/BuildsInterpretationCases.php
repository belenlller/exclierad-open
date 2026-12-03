<?php

namespace Tests\Feature\Concerns;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Interpretaciones: andamiaje de las pruebas (estudios con uno o varios servicios, usuarios por rol
 * y reportes con marcado HTML). Todo ficticio.
 */
trait BuildsInterpretationCases
{
    protected Branch $branch;

    /** Laravel lo llama solo al montar la prueba (convención setUp<NombreDelTrait>). */
    protected function setUpBuildsInterpretationCases(): void
    {
        $this->branch = Branch::create(['name' => 'Sucursal de prueba']);
    }

    protected function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name.' '.uniqid(),
            'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $this->branch->id,
        ]);
    }

    protected function service(string $name, bool $interpretable = true): StudyType
    {
        $modality = Modality::firstOrCreate(['code' => 'CT'], ['name' => 'Tomografía']);

        return StudyType::create([
            'modality_id' => $modality->id,
            'name' => $name,
            'is_interpretable' => $interpretable,
            'active' => true,
        ]);
    }

    /** Estudio EN_PROCESO con los servicios dados, en ese orden. */
    protected function study(array $services, ?User $radiologist = null): Study
    {
        $patient = Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticio', 'maternal_last_name' => 'Prueba',
            'birth_date' => '1975-05-05', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000',
            'email' => 'paciente'.uniqid().'@test.local',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => Payer::firstOrCreate(['name' => 'Particular de prueba'])->id,
            'radiologist_id' => $radiologist?->id,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
        ]);
        foreach ($services as $service) {
            $study->studyTypes()->attach($service->id);
        }

        return $study;
    }

    /** Guarda un borrador por HTTP (como la pantalla). */
    protected function saveReport(User $user, Study $study, StudyType $service, string $text): TestResponse
    {
        return $this->actingAs($user)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $service->id,
            'text' => $text,
        ]);
    }

    /** Aprueba por HTTP confirmando que la firma queda impresa. */
    protected function approveReport(User $user, Interpretation $interpretation, bool $ack = true): TestResponse
    {
        return $this->actingAs($user)->post(
            route('interpretations.approve', $interpretation->id),
            $ack ? ['signature_ack' => 1] : [],
        );
    }

    protected function current(Study $study, StudyType $service): ?Interpretation
    {
        return Interpretation::where('study_id', $study->id)->where('study_type_id', $service->id)
            ->where('is_current', true)->first();
    }

    /** Reporte guardado con marcado HTML, aprobado y sin sello (como llega de otro sistema o de un editor enriquecido). */
    protected function htmlReport(Study $study, StudyType $service, string $html, User $author, bool $approved = true): Interpretation
    {
        return Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $service->id,
            'user_id' => $author->id,
            'text' => $html,
            'is_current' => true,
            'version' => 1,
            'status' => $approved ? StudyStatus::APROBADO->value : StudyStatus::EN_REVISION->value,
            'approved_at' => $approved ? '2024-06-10 12:30:00' : null,
            'approved_by' => $approved ? $author->id : null,
            'kind' => 'oficial',
        ]);
    }
}
