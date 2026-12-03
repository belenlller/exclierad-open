<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * MF-01: la firma digitalizada del médico se sube desde Mi cuenta (el propio médico) o al editar el
 * usuario (Admin), va al disco privado y la usa el PDF de interpretación. Las firmas de antes (disco
 * público) se siguen leyendo. Todo ficticio.
 */
class FirmaDigitalizadaTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function png(int $kb = 10): UploadedFile
    {
        return UploadedFile::fake()->image('firma.png', 300, 100)->size($kb);
    }

    public function test_el_medico_sube_su_firma_desde_mi_cuenta_al_disco_privado(): void
    {
        $medico = $this->user(UserRole::MEDICO);

        $this->actingAs($medico)->post(route('settings.signature'), ['signature' => $this->png()])
            ->assertSessionHasNoErrors();

        $path = $medico->fresh()->signature_path;
        $this->assertNotNull($path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->assertSame(1, AuditLog::where('action', 'USER_SIGNATURE_SET')->count());

        // Mi cuenta la muestra y la ruta autenticada la sirve sin caché.
        $this->actingAs($medico)->get('/configuracion')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('profile.can_sign', true)->where('profile.has_signature', true));
        $this->actingAs($medico)->get(route('users.signature.show', $medico->id))->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        $this->actingAs($medico)->delete(route('settings.signature.destroy'))->assertSessionHasNoErrors();
        $this->assertNull($medico->fresh()->signature_path);
        Storage::disk('local')->assertExists($path); // quitarla no borra el archivo
    }

    public function test_valida_tipo_y_tamano(): void
    {
        $medico = $this->user(UserRole::MEDICO);

        $this->actingAs($medico)->post(route('settings.signature'), ['signature' => $this->png(1500)])
            ->assertSessionHasErrors('signature');
        $this->actingAs($medico)->post(route('settings.signature'), [
            'signature' => UploadedFile::fake()->create('firma.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('signature');
        $this->actingAs($medico)->post(route('settings.signature'), [
            'signature' => UploadedFile::fake()->image('firma.gif'),
        ])->assertSessionHasErrors('signature');

        $this->assertNull($medico->fresh()->signature_path);
    }

    public function test_quien_no_firma_no_sube_firma_ni_ve_la_de_otros(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $this->actingAs($medico)->post(route('settings.signature'), ['signature' => $this->png()]);

        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::DEPENDENCIA, UserRole::RADIOLOGO_RESIDENTE] as $role) {
            $otro = $this->user($role);
            $this->actingAs($otro)->post(route('settings.signature'), ['signature' => $this->png()])->assertForbidden();
            $this->actingAs($otro)->get(route('users.signature.show', $medico->id))->assertForbidden();
        }
        // La firma no está en el disco público: no hay URL pública que adivinar.
        Storage::disk('public')->assertMissing($medico->fresh()->signature_path);
    }

    public function test_el_admin_sube_reemplaza_y_quita_la_firma_al_editar_el_usuario(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $medico = $this->user(UserRole::MEDICO);
        $base = [
            'id' => $medico->id, 'name' => $medico->name, 'email' => $medico->email,
            'role' => UserRole::MEDICO->value, 'show_kpis' => 0, 'active' => 1,
        ];

        $this->actingAs($admin)->post(route('settings.users.store'), $base + ['signature' => $this->png()])
            ->assertSessionHasNoErrors();
        $first = $medico->fresh()->signature_path;
        Storage::disk('local')->assertExists($first);

        $this->actingAs($admin)->get('/configuracion')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('users', fn ($users) => collect($users)
                ->firstWhere('id', $medico->id)['has_signature'] === true));
        $this->actingAs($admin)->get(route('users.signature.show', $medico->id))->assertOk();

        $this->actingAs($admin)->post(route('settings.users.store'), $base + ['signature' => $this->png()])
            ->assertSessionHasNoErrors();
        $this->assertNotSame($first, $medico->fresh()->signature_path);

        // Guardar sin archivo no toca la firma; con remove_signature la quita.
        $this->actingAs($admin)->post(route('settings.users.store'), $base)->assertSessionHasNoErrors();
        $this->assertNotNull($medico->fresh()->signature_path);
        $this->actingAs($admin)->post(route('settings.users.store'), $base + ['remove_signature' => 1])
            ->assertSessionHasNoErrors();
        $this->assertNull($medico->fresh()->signature_path);
    }

    public function test_u_lleva_al_admin_a_usuarios_y_permisos(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))->get('/u')
            ->assertRedirect(route('settings.index', ['tab' => 'usuarios']));
    }

    public function test_el_pdf_usa_la_firma_privada_y_la_anterior(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('TC de prueba');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, 'Hallazgos ficticios.');
        $this->approveReport($medico, $this->current($study, $service))->assertSessionHasNoErrors();
        $pdf = app(InterpretationPdfService::class);

        // Firma anterior: disco público, misma columna.
        Storage::disk('public')->put('signatures/anterior-99.png', $this->png()->getContent());
        $medico->forceFill(['signature_path' => 'signatures/anterior-99.png'])->save();
        $html = $pdf->html($study->fresh(), collect([$this->current($study, $service)]));
        // Como data URI (dompdf no lee archivos fuera de la raíz de la app): el contenido es el de la firma anterior.
        $this->assertStringContainsString('data:image/png;base64,'.base64_encode(Storage::disk('public')->get('signatures/anterior-99.png')), $html);

        // Firma nueva: disco privado.
        $this->actingAs($medico)->post(route('settings.signature'), ['signature' => $this->png()]);
        $path = $medico->fresh()->signature_path;
        $html = $pdf->html($study->fresh(), collect([$this->current($study, $service)]));
        $this->assertStringContainsString('data:image/png;base64,'.base64_encode(Storage::disk('local')->get($path)), $html);

    }

    public function test_firmas_privadas_copia_las_del_disco_publico_sin_borrarlas(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        Storage::disk('public')->put('signatures/anterior-7.png', $this->png()->getContent());
        $medico->forceFill(['signature_path' => 'signatures/anterior-7.png'])->save();

        $this->artisan('rad:firmas-privadas', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('local')->assertMissing('signatures/anterior-7.png');

        $this->artisan('rad:firmas-privadas')->assertSuccessful();
        Storage::disk('local')->assertExists('signatures/anterior-7.png');
        Storage::disk('public')->assertExists('signatures/anterior-7.png');
        $this->assertSame('signatures/anterior-7.png', $medico->fresh()->signature_path);
    }
}
