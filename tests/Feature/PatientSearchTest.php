<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Support\PatientSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * BM-01: los buscadores de pacientes encuentran por nombre completo, en cualquier orden y sin importar acentos.
 */
class PatientSearchTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private Patient $beta;
    private Patient $garcia;
    private Patient $otro;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'database']);

        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->beta = $this->patient(['first_name' => 'PRUEBA', 'paternal_last_name' => 'BETA', 'maternal_last_name' => null]);
        $this->garcia = $this->patient(['first_name' => 'José María', 'paternal_last_name' => 'García', 'maternal_last_name' => 'Peña']);
        $this->otro = $this->patient(['first_name' => 'PRUEBA', 'paternal_last_name' => 'GAMMA', 'maternal_last_name' => null]);
    }

    public function test_el_scope_busca_cada_palabra_en_cualquier_orden(): void
    {
        foreach (['PRUEBA BETA', 'BETA PRUEBA', 'beta  prueba', 'Beta, Prueba', 'BETA'] as $term) {
            $this->assertSame([$this->beta->id], Patient::buscar($term)->pluck('id')->all(), $term);
        }
        $this->assertEqualsCanonicalizing([$this->beta->id, $this->otro->id], Patient::buscar('prueba')->pluck('id')->all());
        $this->assertSame([], Patient::buscar('PRUEBA DELTA')->pluck('id')->all());
    }

    public function test_el_scope_no_distingue_acentos_ni_mayusculas(): void
    {
        foreach (['jose garcia', 'GARCÍA JOSÉ', 'maria pena', 'Peña José García', 'garcía'] as $term) {
            $this->assertSame([$this->garcia->id], Patient::buscar($term)->pluck('id')->all(), $term);
        }
    }

    public function test_los_comodines_de_like_se_escapan(): void
    {
        $this->assertSame([], Patient::buscar('%')->pluck('id')->all());
        $this->assertSame([], Patient::buscar('_')->pluck('id')->all());
        $this->assertSame([], PatientSearch::words('   '));
    }

    public function test_listado_de_pacientes_busca_por_nombre_completo(): void
    {
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->get('/patients?search='.urlencode('BETA PRUEBA'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Patients')
                ->has('patients.data', 1)
                ->where('patients.data.0.id', $this->beta->id));
    }

    public function test_autocompletado_busca_por_nombre_completo_y_sin_acentos(): void
    {
        $user = $this->user(UserRole::RECEPCION);
        $this->actingAs($user)->getJson('/patients/autocomplete?q='.urlencode('PRUEBA BETA'))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->beta->id);
        $this->actingAs($user)->getJson('/patients/autocomplete?q='.urlencode('garcia jose'))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->garcia->id);
    }

    public function test_lista_de_trabajo_busca_por_nombre_completo(): void
    {
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $type = StudyType::create(['modality_id' => $modality->id, 'name' => 'Tórax PA']);
        $payer = Payer::create(['name' => 'Público en General']);
        foreach ([$this->beta, $this->otro] as $p) {
            Study::create(['patient_id' => $p->id, 'branch_id' => $this->branch->id, 'payer_id' => $payer->id,
                'study_date' => now(), 'status' => StudyStatus::EN_PROCESO])->studyTypes()->attach($type->id);
        }

        $this->actingAs($this->user(UserRole::RECEPCION))
            ->get('/main?search='.urlencode('BETA PRUEBA'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('studies', fn ($studies) => collect($studies['data'] ?? $studies)->pluck('patient_id')->unique()->values()->all() === [$this->beta->id]));
    }

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $this->branch->id,
        ]);
    }

    private function patient(array $attrs): Patient
    {
        return Patient::create($attrs + [
            'gender' => 'F',
            'birth_date' => '1990-05-05',
            'state' => 'NO ESPECIFICADO',
            'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '5550000000',
        ]);
    }
}
