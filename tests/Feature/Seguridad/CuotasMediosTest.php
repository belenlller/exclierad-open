<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Media\Disc\DiscJobProcessor;
use App\Enums\UserRole;
use App\Models\DiscJob;
use App\Models\MediaImport;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\User;
use App\Support\UsageLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, B2 y modo demostración: cuotas por persona y por instalación, limpieza programada
 * de importaciones y discos, armado de discos acotado y topes del demo público para las cuentas sin contraseña.
 * Antes del arreglo, 4 importaciones de ~1 MB de la misma persona pasaban con un tope de 1 MB y seguían en disco
 * tras rad:discos --limpiar. Datos ficticios.
 */
class CuotasMediosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        Storage::fake('local');
    }

    private function sendChunk(int $importId, int $index, string $bytes)
    {
        return $this->post("/medios/importar/{$importId}/parte", [
            'index' => $index, 'offset' => 0, 'path' => 'CD/f'.$index,
            'chunk' => UploadedFile::fake()->createWithContent('parte', $bytes),
        ], ['Accept' => 'application/json']);
    }

    private function filesOf(int $id): array
    {
        return glob(Storage::disk('local')->path(MediaImport::find($id)->workDir().'/archivos').'/*') ?: [];
    }

    private function demoAccount(UserRole $role): User
    {
        $u = $this->staff($role, $this->main);
        $u->forceFill(['is_demo' => true])->save();

        return $u;
    }

    /** Administrador real de la instalación (DEMO_PUBLICO_ADMINS): fuera de los topes del demo público. */
    private function realAdmin(User $u): User
    {
        $u->forceFill(['username' => 'real.'.$u->id])->save();
        config(['demo.publico_admins' => [...(array) config('demo.publico_admins', []), $u->username]]);

        return $u;
    }

    public function test_b2_importaciones_con_cuota_por_persona_y_limpieza_programada(): void
    {
        config(['medios.import.max_mb' => 1, 'medios.quota.import_user_mb' => 2, 'medios.quota.import_open_per_user' => 5]);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $mb = str_repeat('x', 1024 * 1024 - 1);

        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $ids[] = $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
            $this->sendChunk($id, 0, $mb)->assertOk();
        }
        // La tercera ya no cabe en la cuota de la persona (2 MB entre todas sus importaciones abiertas).
        $third = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($third, 0, $mb)->assertStatus(422)
            ->assertJsonPath('message', 'Tus importaciones sin terminar ya ocupan lo permitido: envía o descarta alguna.');
        $this->assertSame([], $this->filesOf($third));
        $this->assertLessThanOrEqual(2 * 1024 * 1024, MediaImport::openBytes(auth()->id()));

        // Importaciones abiertas por persona.
        config(['medios.quota.import_open_per_user' => 3]);
        $this->postJson('/medios/importar')->assertStatus(429);

        // Limpieza: pasadas las horas de la cuota se borran los archivos y la importación queda con error.
        $this->artisan('rad:medios-limpiar')->expectsOutput('limpiadas=0 caducadas=0')->assertSuccessful();
        $this->travel(25)->hours();
        $this->artisan('rad:medios-limpiar')->assertSuccessful();
        foreach ([...$ids, $third] as $id) {
            $this->assertSame([], $this->filesOf($id));
            $this->assertSame(MediaImport::FAILED, MediaImport::find($id)->status);
            $this->assertSame(0, (int) MediaImport::find($id)->bytes);
        }
        $this->assertSame(0, MediaImport::openBytes());
    }

    public function test_b2_cuota_de_toda_la_instalacion_y_reserva_de_disco(): void
    {
        config(['medios.import.max_mb' => 1, 'medios.quota.import_total_mb' => 1]);
        $mb = str_repeat('x', 700 * 1024);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $a = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($a, 0, $mb)->assertOk();

        // Otra persona: su propia cuota está libre, la de la instalación no.
        $this->actingAs($this->staff(UserRole::TECNICO, $this->main));
        $b = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($b, 0, $mb)->assertStatus(422)
            ->assertJsonPath('message', 'El servidor tiene demasiadas importaciones sin terminar; intenta más tarde.');

        // Reserva de disco: con «menos libre que la reserva», ninguna parte se escribe.
        config(['medios.quota.import_total_mb' => 100, 'medios.min_free_mb' => PHP_INT_MAX >> 21]);
        $this->sendChunk($b, 0, 'abc')->assertStatus(422);
        $this->assertSame([], $this->filesOf($b));
    }

    public function test_b2_un_medio_sin_dicom_no_deja_archivos(): void
    {
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, 'no es dicom')->assertOk();
        $this->postJson("/medios/importar/{$id}/analizar")->assertOk()->assertJsonPath('import.status', MediaImport::FAILED);
        $this->assertSame([], $this->filesOf($id));
    }

    public function test_demo_publico_acota_la_importacion_de_las_cuentas_sin_contrasena(): void
    {
        config(['demo.publico' => true, 'demo.publico_limites.import_mb' => 1, 'demo.publico_limites.import_user_mb' => 1]);
        $demo = $this->demoAccount(UserRole::RECEPCION);
        $this->actingAs($demo);
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, str_repeat('x', 1024 * 1024 + 10))->assertStatus(422)
            ->assertJsonPath('message', 'La importación rebasa el tamaño permitido.');
        // Una sola importación abierta por cuenta demo.
        $this->postJson('/medios/importar')->assertStatus(429);

        // Una cuenta normal que no está en DEMO_PUBLICO_ADMINS es visitante y lleva los topes del demo; un
        // administrador real conserva los suyos.
        $this->assertTrue(UsageLimits::for($this->staff(UserRole::RECEPCION, $this->main))->demo);
        $real = $this->realAdmin($this->staff(UserRole::RECEPCION, $this->main));
        $this->assertFalse(UsageLimits::for($real)->demo);
        $this->assertSame(2048, UsageLimits::for($real)->importMb);

        // Apagada (0 MB): la importación ni se abre.
        config(['demo.publico_limites.import_mb' => 0]);
        MediaImport::query()->update(['status' => MediaImport::FAILED]);
        $this->postJson('/medios/importar')->assertForbidden()
            ->assertJsonPath('message', 'La importación de medios está apagada en este demo.');

        // Sin DEMO_PUBLICO, la cuenta demo usa los topes normales.
        config(['demo.publico' => false]);
        $this->assertFalse(UsageLimits::for($demo)->demo);
    }

    public function test_demo_publico_valores_por_omision(): void
    {
        config(['demo.publico' => true]);
        $l = UsageLimits::for($this->demoAccount(UserRole::TECNICO));
        $this->assertTrue($l->demo);
        $this->assertSame([50, 1, 50, 500, 2], [$l->importMb, $l->importOpenPerUser, $l->importUserMb, $l->importTotalMb, $l->importHours]);
        $this->assertSame([true, 700, 1, 2, 6], [$l->discEnabled, $l->discCapacityMb, $l->discActivePerUser, $l->discActiveTotal, $l->discKeepHours]);
        // Demo abierto: las capturas del visor se encienden con tope de imágenes por serie y cuota diaria.
        $this->assertSame([20, 200, true, 40], [$l->viewerUserMbDay, $l->viewerTotalMbDay, $l->viewerCaptures, $l->viewerCaptureImages]);
    }

    private function pendingDisc(User $user, string $status = DiscJob::PENDING, int $bytes = 0): DiscJob
    {
        return DiscJob::create([
            'uuid' => (string) Str::uuid(), 'patient_id' => $this->patient()->id, 'requested_by' => $user->id,
            'status' => $status, 'publisher' => 'descarga', 'copies' => 1, 'pacs_study_ids' => [], 'report_study_ids' => [],
            'size_bytes' => $bytes, 'iso_path' => $status === DiscJob::READY ? 'medios/discos/x/x.iso' : null,
        ]);
    }

    public function test_b2_discos_con_cuota_en_cola_e_iso_y_apagados_en_el_demo(): void
    {
        config(['medios.disc.build_in_request' => false, 'medios.quota.disc_active_per_user' => 1, 'medios.quota.disc_active_total' => 2]);
        $tec = $this->staff(UserRole::TECNICO, $this->main);
        $body = ['patient_id' => Patient::query()->value('id') ?? $this->patient()->id, 'uids' => ['1.2.3']];

        // Ya tiene uno en cola: el segundo se rechaza antes de tocar el PACS.
        $this->pendingDisc($tec);
        $this->actingAs($tec)->postJson('/medios/discos', $body)->assertStatus(429)
            ->assertJsonPath('message', 'Ya tienes discos en cola: espera a que terminen.');
        // En toda la instalación.
        $otro = $this->staff(UserRole::TECNICO, $this->main);
        $this->pendingDisc($this->staff(UserRole::TECNICO, $this->main), DiscJob::BUILDING);
        $this->actingAs($otro)->postJson('/medios/discos', $body)->assertStatus(429)
            ->assertJsonPath('message', 'Hay muchos discos en cola; intenta en unos minutos.');

        // ISO guardadas por persona.
        DiscJob::query()->delete();
        config(['medios.quota.disc_ready_user_mb' => 1]);
        $this->pendingDisc($tec, DiscJob::READY, 2 * 1024 * 1024);
        $this->actingAs($tec)->postJson('/medios/discos', $body)->assertStatus(429);

        // Demo público con discos apagados.
        config(['demo.publico' => true, 'demo.publico_limites.discs' => false]);
        $this->actingAs($this->demoAccount(UserRole::TECNICO))->postJson('/medios/discos', $body)->assertForbidden();
    }

    public function test_b2_armado_de_discos_uno_a_la_vez_y_limpieza_por_cuenta(): void
    {
        $tec = $this->staff(UserRole::TECNICO, $this->main);
        $job = $this->pendingDisc($tec);

        // Con el único lugar de armado ocupado, el trabajo se queda en cola (no se arma un segundo a la vez).
        $lock = Cache::lock('rad-discos-armado-0', 60);
        $this->assertTrue($lock->get());
        $after = app(DiscJobProcessor::class)->process($job);
        $this->assertSame(DiscJob::PENDING, $after->status);
        $lock->release();

        // Limpieza: ISO de una cuenta demo a las 6 horas; la de un administrador real, a los 7 días.
        config(['demo.publico' => true]);
        $this->realAdmin($tec);
        $demoJob = $this->pendingDisc($this->demoAccount(UserRole::TECNICO), DiscJob::READY, 10);
        $normalJob = $this->pendingDisc($tec, DiscJob::READY, 10);
        foreach ([$demoJob, $normalJob] as $j) {
            Storage::disk('local')->put($j->workDir().'/x.iso', 'iso');
        }
        $this->travel(7)->hours();
        $this->artisan('rad:discos', ['--limpiar' => true, '--max' => 0])->assertSuccessful();
        $this->assertFalse(Storage::disk('local')->exists($demoJob->workDir()));
        $this->assertTrue(Storage::disk('local')->exists($normalJob->workDir()));
        $this->assertNull($demoJob->fresh()->iso_path);
    }
}
