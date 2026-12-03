<?php

namespace Tests\Feature\Concerns;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;

/**
 * Dos unidades ficticias (la principal y otra) con lo mínimo para agendar y registrar estudios en
 * cada una. Sirve para probar el aislamiento por unidad aunque la instalación real tenga una sola.
 */
trait BuildsBranchFixtures
{
    protected Branch $main;

    protected Branch $other;

    protected Modality $modality;

    protected StudyType $studyType;

    protected Payer $payer;

    /** Laravel lo llama solo al montar la prueba (convención setUp<NombreDelTrait>). */
    protected function setUpBuildsBranchFixtures(): void
    {
        $this->main = Branch::create(['name' => 'Unidad principal de prueba']);
        $this->other = Branch::create(['name' => 'Otra unidad de prueba']);
        $this->modality = Modality::firstOrCreate(['code' => 'MR'], ['name' => 'Resonancia']);
        $this->studyType = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'RM de prueba', 'active' => true]);
        $this->payer = Payer::firstOrCreate(['name' => 'Convenio de prueba']);
    }

    protected function staff(UserRole $role, ?Branch $branch): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branch?->id,
        ]);
    }

    protected function equipmentIn(Branch $branch, string $name = 'RM-1'): Equipment
    {
        return Equipment::create([
            'branch_id' => $branch->id, 'modality_id' => $this->modality->id, 'name' => $name,
            'code' => $name, 'capacity' => 1, 'sort_order' => 10, 'active' => true,
        ]);
    }

    protected function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'De Prueba', 'birth_date' => '1980-01-01',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000',
        ]);
    }

    protected function studyIn(Branch $branch, StudyStatus $status = StudyStatus::AGENDADO, ?string $at = null): Study
    {
        $study = Study::create([
            'patient_id' => $this->patient()->id,
            'branch_id' => $branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => $at ?? now()->setTime(10, 0),
            'status' => $status,
        ]);
        $study->studyTypes()->attach($this->studyType->id);

        return $study;
    }

    /** Datos de una cita válida en esa unidad (el horario por omisión es mañana a las 10:00). */
    protected function appointment(Branch $branch, array $overrides = []): array
    {
        $start = now()->addDay()->setTime(10, 0);

        return array_merge([
            'patient_id' => $this->patient()->id,
            'branch_id' => $branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => $start->toDateTimeString(),
            'scheduled_end' => $start->copy()->addMinutes(30)->toDateTimeString(),
            'study_type_ids' => [$this->studyType->id],
            'doctor_id' => null,
        ], $overrides);
    }
}
