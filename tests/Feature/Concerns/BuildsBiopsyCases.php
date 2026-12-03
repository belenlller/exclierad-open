<?php

namespace Tests\Feature\Concerns;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\Branch;
use App\Models\ConsentForm;
use App\Models\Modality;
use App\Models\PathologyLab;
use App\Models\PathologyResult;
use App\Models\PathologyShipment;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\SurgicalChecklist;
use App\Models\User;

/**
 * Biopsias: andamiaje de las pruebas del módulo (unidad, laboratorio, estudios intervencionistas,
 * usuarios por rol y casos llevados por HTTP hasta cada paso, como en la pantalla).
 */
trait BuildsBiopsyCases
{
    protected Branch $branch;

    protected PathologyLab $lab;

    /** Laravel lo llama solo al montar la prueba (convención setUp<NombreDelTrait>). */
    protected function setUpBuildsBiopsyCases(): void
    {
        $this->branch = Branch::create(['name' => 'Sucursal de prueba']);
        $this->lab = PathologyLab::create(['name' => 'Laboratorio de prueba', 'turnaround_days' => 7]);
    }

    protected function user(UserRole $role, ?Branch $branch = null): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => ($branch ?? $this->branch)->id,
        ]);
    }

    protected function biopsyStudy(?Branch $branch = null, bool $interventional = true): Study
    {
        $modality = Modality::firstOrCreate(['code' => 'US'], ['name' => 'Ultrasonido']);
        $type = StudyType::create([
            'modality_id' => $modality->id,
            'name' => $interventional ? 'BAAF de prueba '.uniqid() : 'Ultrasonido de prueba '.uniqid(),
            'is_interventional' => $interventional,
            'is_interpretable' => ! $interventional,
            'active' => true,
        ]);
        $patient = Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'De Prueba', 'birth_date' => '1980-01-01',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => ($branch ?? $this->branch)->id,
            'payer_id' => Payer::firstOrCreate(['name' => 'Convenio de prueba'])->id,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($type->id);

        return $study;
    }

    protected function preprocedure(): array
    {
        return [
            'indication' => 'Nódulo sólido sospechoso.',
            'target_organ' => 'tiroides',
            'target_site' => 'Lóbulo, tercio medio',
            'laterality' => 'derecha',
            'prior_classification_system' => 'TI-RADS',
            'prior_classification' => 'TR4',
            'anticoagulant_status' => 'ninguno',
        ];
    }

    /** Lleva el caso hasta la pausa de seguridad completa, por HTTP (como en la pantalla). */
    protected function readyForSampling(Study $study, User $medico): BiopsyProcedure
    {
        $this->actingAs($medico)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure())->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.consent.store', $study->id))->assertSessionHasNoErrors();
        $consent = ConsentForm::where('study_id', $study->id)->firstOrFail();
        $this->actingAs($medico)->post(route('biopsias.consent.sign', [$study->id, $consent->id]), ['witness' => 'Testigo'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), [
            'items' => array_fill_keys(array_keys(SurgicalChecklist::BIOPSY_TIME_OUT), true),
        ])->assertSessionHasNoErrors();

        return BiopsyProcedure::where('study_id', $study->id)->firstOrFail();
    }

    protected function noteFields(array $overrides = []): array
    {
        return ['structured' => [
            'guia' => 'US', 'tecnica' => 'Punción con aguja fina bajo guía ecográfica.', 'aguja' => '22G', 'pases' => 3,
            'hallazgos' => 'Material adecuado.', 'complicaciones' => 'Ninguna', 'indicaciones' => 'Compresión local.',
            ...$overrides,
        ]];
    }

    /** Caso con muestra enviada y resultado capturado (listo para correlacionar). */
    protected function withResult(Study $study, User $medico, string $category = 'benigno'): BiopsyProcedure
    {
        $p = $this->readyForSampling($study, $medico);
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'alcohol', 'site' => 'Nódulo'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.shipments.store', $study->id), ['pathology_lab_id' => $this->lab->id])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.result.store', $study->id), [
            'diagnosis' => 'Resultado de prueba.', 'category' => $category, 'pathologist_name' => 'Patólogo de prueba',
            'reported_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        return $p->fresh();
    }

    /** Caso con un envío hace $daysAgo días; opcionalmente con resultado o estudio cancelado. */
    protected function shippedCase(int $daysAgo, bool $withResult = false, bool $cancelled = false, ?Branch $branch = null): BiopsyProcedure
    {
        $study = $this->biopsyStudy($branch);
        if ($cancelled) {
            $study->update(['status' => StudyStatus::CANCELADO]);
        }
        $p = BiopsyProcedure::openFor($study);
        $shipment = PathologyShipment::create([
            'biopsy_procedure_id' => $p->id, 'pathology_lab_id' => $this->lab->id,
            'folio' => BiopsyProcedure::nextFolio(PathologyShipment::class, 'ENV'),
            'sent_at' => now()->subDays($daysAgo),
        ]);
        BiopsySpecimen::create([
            'biopsy_procedure_id' => $p->id, 'pathology_shipment_id' => $shipment->id, 'sequence' => 1,
            'code' => "{$p->folio}-1", 'fixative' => 'formol_10', 'site' => 'Lesión', 'collected_at' => now()->subDays($daysAgo),
        ]);
        $p->update(['performed_at' => now()->subDays($daysAgo)]);
        if ($withResult) {
            PathologyResult::create([
                'biopsy_procedure_id' => $p->id, 'pathology_shipment_id' => $shipment->id, 'diagnosis' => 'Benigno.',
                'category' => 'benigno', 'pathologist_name' => 'Patólogo', 'reported_on' => now()->toDateString(),
                'received_at' => now(), 'is_current' => true, 'version' => 1,
            ]);
        }

        return $p;
    }
}
