<?php

namespace Tests\Feature;

use App\Domain\Illustration\Services\IllustrationService;
use App\Models\Branch;
use App\Models\ConsentForm;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyIllustration;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Demo público: lo que un visitante genera en la ilustración para paciente (consentimiento, filas y archivos)
 * desaparece con `demo:restablecer`, también si la foto base se capturó antes de que existiera la tabla
 * `study_illustrations` (DemoSnapshot no toca tablas nuevas; `demo.restablecer.vaciar` la vacía).
 */
class IllustrationDemoResetTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(DemoUsersSeeder::class);
        Setting::flushCache();
        $this->dir = sys_get_temp_dir().'/demo-base-ilu-'.uniqid();
        $this->files = storage_path('app/private/illustrations/demo-prueba-'.uniqid());
        config([
            'demo.publico' => true,
            'demo.restablecer.base' => ':memory:',
            'demo.restablecer.dir' => $this->dir,
            'demo.restablecer.pacs' => ['url' => '', 'user' => '', 'password' => ''],
            'cache.default' => 'array',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory($this->dir.'.anterior');
        @unlink($this->dir.'.estado.json');
        @unlink($this->dir.'.estado.json.lock');
        File::deleteDirectory($this->files);
        parent::tearDown();
    }

    /** Lo que deja un visitante: estudio, consentimiento firmado, ilustración aprobada y su archivo. */
    private function visitorIllustration(): array
    {
        $patient = Patient::create(['first_name' => 'Visitante', 'paternal_last_name' => 'Ficticia', 'birth_date' => '1970-01-01',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000']);
        $study = Study::create(['patient_id' => $patient->id, 'payer_id' => Payer::orderBy('id')->value('id'),
            'branch_id' => Branch::orderBy('id')->value('id'), 'study_date' => now()]);
        $consent = ConsentForm::create(['patient_id' => $patient->id, 'study_id' => $study->id,
            'type' => IllustrationService::CONSENT_TYPE, 'content' => 'Ficticio.', 'signed_at' => now()]);
        File::ensureDirectoryExists($this->files);
        file_put_contents($this->files.'/rotulada.jpg', 'imagen ficticia');
        $ill = StudyIllustration::create([
            'study_id' => $study->id, 'patient_id' => $patient->id, 'consent_form_id' => $consent->id,
            'batch_uid' => (string) Str::uuid(), 'finding_key' => 'masa', 'finding_label' => 'Masa o nódulo',
            'stage_key' => 'inicial', 'stage_label' => 'Etapa inicial', 'source' => ['key' => 'x'], 'region' => ['cx' => 0.5],
            'status' => StudyIllustration::STATUS_APPROVED, 'stamped_path' => 'illustrations/x.jpg',
        ]);

        return [$study, $consent, $ill];
    }

    public function test_con_una_foto_anterior_a_la_tabla_la_limpieza_vacia_las_ilustraciones_y_sus_archivos(): void
    {
        // Foto «vieja»: no trae study_illustrations (como la del servidor, capturada antes de esta migración).
        config(['demo.restablecer.tablas_fuera' => ['study_illustrations']]);
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();

        [, $consent, $ill] = $this->visitorIllustration();

        $this->artisan('demo:restablecer')->assertSuccessful()
            ->expectsOutputToContain('study_illustrations (1)');

        $this->assertSame(0, StudyIllustration::count(), 'Ni la aprobada sobrevive: era de un visitante.');
        $this->assertNull(ConsentForm::find($consent->id));
        $this->assertFileDoesNotExist($this->files.'/rotulada.jpg');
    }

    public function test_con_la_foto_al_dia_la_restauracion_normal_retira_lo_del_visitante(): void
    {
        $this->artisan('demo:restablecer --capturar')->assertSuccessful();

        $this->visitorIllustration();
        $this->artisan('demo:restablecer')->assertSuccessful();

        $this->assertSame(0, StudyIllustration::count());
        $this->assertFileDoesNotExist($this->files.'/rotulada.jpg');
    }
}
