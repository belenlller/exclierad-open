<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ClinicalFile;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DL-6: un adjunto del expediente cuyo archivo ya no está en el almacenamiento responde «Archivo no
 * disponible» (404 legible), no un archivo vacío ni un 500; el que sí está se descarga. Datos ficticios.
 */
class ArchivoClinicoNoDisponibleTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_adjunto_sin_archivo_avisa_sin_error_y_el_que_existe_se_descarga(): void
    {
        $disk = config('filesystems.uploads_disk');
        Storage::fake($disk);
        Storage::disk($disk)->put('adjuntos/existe.pdf', '%PDF-1.4 ficticio');
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN->value, 'branch_id' => Branch::create(['name' => 'Sucursal'])->id]);
        $patient = Patient::create(['first_name' => 'Paciente', 'paternal_last_name' => 'Ficticio', 'gender' => 'F',
            'birth_date' => '1985-06-15', 'state' => '', 'municipality' => '', 'phone_primary' => '']);
        $make = fn (string $path) => ClinicalFile::create(['patient_id' => $patient->id, 'uploaded_by' => $admin->id,
            'kind' => 'orden', 'title' => 'Orden médica', 'file_path' => $path, 'mime' => 'application/pdf', 'size' => 10])->id;
        $missing = $make('adjuntos/borrada.pdf');
        $present = $make('adjuntos/existe.pdf');

        $this->actingAs($admin)->get("/clinical-files/{$missing}")
            ->assertNotFound()
            ->assertSee('Archivo no disponible')
            ->assertSee('no se encontró en el almacenamiento');
        $this->get("/clinical-files/{$present}")->assertOk();
    }
}
