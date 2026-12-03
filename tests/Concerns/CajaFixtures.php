<?php

namespace Tests\Concerns;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Grafo mínimo de caja para las pruebas de cobro, corte y tarjeta: unidad, convenios
 * (Público en General y uno institucional), servicios y estudios con costos. Todo ficticio.
 */
trait CajaFixtures
{
    protected Branch $branch;

    protected Payer $publicPayer;

    protected Payer $insurer;

    protected Modality $modality;

    private int $userSeq = 0;

    private int $typeSeq = 0;

    protected function setUpCaja(): void
    {
        $this->branch = Branch::create(['name' => 'Unidad Prueba']);
        $this->modality = Modality::create(['name' => 'Radiografía', 'code' => 'RX']);
        $this->publicPayer = Payer::create(['name' => 'Público en General', 'active' => true]);
        $this->insurer = Payer::create(['name' => 'Aseguradora Demo', 'active' => true]);
    }

    protected function makeUser(UserRole $role = UserRole::RECEPCION, ?string $pin = null, ?Branch $branch = null): User
    {
        $n = ++$this->userSeq;

        return User::create([
            'name' => "{$role->label()} {$n}",
            'email' => "usuario{$n}@caja.test",
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => ($branch ?? $this->branch)->id,
            'pin' => $pin,
        ]);
    }

    protected function makeType(?string $name = null, ?float $pointsPercent = null): StudyType
    {
        $n = ++$this->typeSeq;
        $data = ['modality_id' => $this->modality->id, 'name' => $name ?? "Servicio {$n}", 'active' => true];
        $type = StudyType::create($data);
        if ($pointsPercent !== null) {
            $type->forceFill(['points_percent' => $pointsPercent])->save();
        }

        return $type;
    }

    protected function makePatient(string $name = 'Paciente'): Patient
    {
        return Patient::create([
            'first_name' => $name,
            'paternal_last_name' => 'Prueba',
            'birth_date' => '1985-05-05',
            'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '5500000000',
        ]);
    }

    /**
     * Estudio con un costo por servicio.
     *
     * @param  list<float|array{0:StudyType,1:float}>  $prices  precio s/IVA (servicio nuevo) o [servicio, precio]
     */
    protected function makeStudy(
        array $prices = [1000.0],
        ?Payer $payer = null,
        ?Patient $patient = null,
        StudyStatus $status = StudyStatus::EN_PROCESO,
        ?Branch $branch = null,
        ?string $date = null,
    ): Study {
        $study = Study::create([
            'patient_id' => ($patient ?? $this->makePatient())->id,
            'branch_id' => ($branch ?? $this->branch)->id,
            'payer_id' => ($payer ?? $this->publicPayer)->id,
            'study_date' => $date ?? now(),
            'status' => $status,
        ]);

        foreach ($prices as $line) {
            [$type, $price] = is_array($line) ? $line : [$this->makeType(), $line];
            $study->studyTypes()->attach($type->id);
            StudyCost::create(['study_id' => $study->id, 'study_type_id' => $type->id, 'price' => $price]);
        }

        return $study->load('costs');
    }

    /** Claves "estudio:servicio" de los servicios de un estudio (para "qué ampara"). */
    protected function coverKeys(Study $study): array
    {
        return $study->costs->map(fn ($c) => $study->id.':'.$c->study_type_id)->values()->all();
    }

    /** Cobra por el POS con valores por defecto sensatos. */
    protected function pay(User $cashier, Study $study, array $payload = []): TestResponse
    {
        return $this->actingAs($cashier)->post(route('payments.store'), array_merge([
            'study_ids' => [$study->id],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ], $payload));
    }
}
