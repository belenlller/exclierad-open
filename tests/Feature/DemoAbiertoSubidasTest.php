<?php

namespace Tests\Feature;

use App\Domain\Clinical\Services\LocalDicomService;
use App\Domain\Informes\Documents\PatientDocuments;
use App\Domain\Pacs\Viewer\ViewerObjectException;
use App\Domain\Pacs\Viewer\ViewerQuota;
use App\Enums\UserRole;
use App\Models\ClinicalFile;
use App\Models\PatientDocument;
use App\Models\ProcedureCode;
use App\Models\ReportImage;
use App\Models\Setting;
use App\Models\User;
use App\Support\QuotaLedger;
use App\Support\UploadQuota;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Demo abierto (rad.exclie.com): los visitantes sí suben archivos de prueba, siempre con tope por cuenta, por IP y
 * en toda la instalación, con tope por archivo y con la reserva atómica de QuotaLedger. Cada vía de subida pasa
 * dentro del tope y da 429 fuera de él sin dejar el registro. Datos ficticios.
 */
class DemoAbiertoSubidasTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const IP_A = '203.0.113.10';

    private const IP_B = '198.51.100.20';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'filesystems.uploads_disk' => 'local', 'medios.min_free_mb' => 0, 'demo.publico' => true,
            // 1 MB por cuenta, 1 MB por IP y 10 MB en total: dos archivos de 600 KB no caben juntos.
            'demo.publico_limites.archivos_mb_dia' => 1, 'demo.publico_limites.archivos_ip_mb_dia' => 1,
            'demo.publico_limites.archivos_total_mb_dia' => 10,
        ]);
        Setting::flushCache();
    }

    private function demo(UserRole $role): User
    {
        $u = $this->user($role);
        $u->forceFill(['is_demo' => true])->save();

        return $u;
    }

    private function pdf(int $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('orden.pdf', '%PDF-1.4'."\n".str_repeat('0', $bytes - 9));
    }

    private function png(int $padBytes): UploadedFile
    {
        $img = imagecreatetruecolor(64, 64);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 90, 160));
        ob_start();
        imagepng($img);
        // Un PNG válido con un bloque de texto que lo hace pesar lo que se pide (GD ignora tEXt).
        $png = (string) ob_get_clean();
        $text = 'Comment'."\0".str_repeat('x', $padBytes);
        $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));

        return UploadedFile::fake()->createWithContent('clave.png', substr($png, 0, 33).$chunk.substr($png, 33));
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_imagen_del_informe_dentro_y_fuera_del_tope(): void
    {
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);
        $send = fn () => $this->actingAs($demo)->fromIp(self::IP_A)->post(route('informes.images.store', $study->id), ['image' => $this->png(600_000)], ['Accept' => 'application/json']);

        $send()->assertCreated();
        $send()->assertStatus(429);
        $this->assertSame(1, ReportImage::count());
    }

    public function test_documento_del_paciente_dentro_fuera_del_tope_y_tope_por_archivo(): void
    {
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);
        $url = route('informes.documents.store', $study->patient_id);
        $txt = fn (int $n) => UploadedFile::fake()->createWithContent('nota.txt', str_repeat('Texto ficticio. ', intdiv($n, 16)));

        $this->actingAs($demo)->fromIp(self::IP_A)->post($url, ['file' => $txt(600_000)], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs($demo)->fromIp(self::IP_A)->post($url, ['file' => $txt(600_000)], ['Accept' => 'application/json'])->assertStatus(429);
        // Un documento de más de 5 MB no entra en el demo aunque haya cuota (se lee entero al convertirlo).
        config(['demo.publico_limites.archivos_mb_dia' => 50, 'demo.publico_limites.archivos_ip_mb_dia' => 50]);
        $this->actingAs($demo)->fromIp(self::IP_B)->post($url, ['file' => $txt(5_300_000)], ['Accept' => 'application/json'])->assertStatus(413);
        $this->assertSame(1, PatientDocument::count());
    }

    public function test_adjuntos_del_expediente_y_de_la_solicitud_cuentan_contra_el_tope(): void
    {
        $admin = $this->demo(UserRole::ADMIN);
        $study = $this->study([$this->service('Tórax PA')], $admin);

        $this->actingAs($admin)->fromIp(self::IP_A)->post(route('expediente.files.store', $study->patient_id), ['kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Laboratorio ficticio', 'file' => $this->pdf(600_000)])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->fromIp(self::IP_A)->post(route('expediente.files.store', $study->patient_id), ['kind' => array_key_first(ClinicalFile::KINDS), 'title' => 'Otro', 'file' => $this->pdf(600_000)])
            ->assertStatus(429);
        $this->actingAs($admin)->fromIp(self::IP_A)->post(route('studies.request-files.store', $study->id), ['file' => $this->pdf(600_000)])
            ->assertStatus(429);
        $this->assertSame(1, ClinicalFile::count());
    }

    public function test_catalogo_cie_por_csv_cuenta_contra_el_tope(): void
    {
        $admin = $this->demo(UserRole::ADMIN);
        $system = array_key_first(ProcedureCode::SYSTEMS);
        $csv = fn (string $code, int $pad) => UploadedFile::fake()->createWithContent('codigos.csv', "{$code},Procedimiento ficticio\n".str_repeat("#,\n", intdiv($pad, 3)));

        $this->actingAs($admin)->fromIp(self::IP_A)->post(route('procedure-codes.import'), ['system' => $system, 'file' => $csv('ZZ001', 600_000)])->assertSessionHasNoErrors();
        $this->actingAs($admin)->fromIp(self::IP_A)->post(route('procedure-codes.import'), ['system' => $system, 'file' => $csv('ZZ002', 600_000)])->assertStatus(429);
        $this->assertSame(['ZZ001'], ProcedureCode::where('system', $system)->pluck('code')->all());
    }

    public function test_adjuntar_dicom_abierto_con_tope_por_archivo_y_por_dia(): void
    {
        config(['demo.publico_limites.adjuntar_dicom_mb_dia' => 2, 'demo.publico_limites.adjuntar_dicom_ip_mb_dia' => 2, 'demo.publico_limites.adjuntar_dicom_archivo_mb' => 1]);
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);
        $init = fn (int $bytes) => $this->actingAs($demo)->fromIp(self::IP_A)->postJson("/studies/{$study->id}/dicom/init", ['file_name' => 'e.zip', 'size_bytes' => $bytes, 'total_chunks' => 1]);

        $init(900_000)->assertOk();
        $init(1_200_000)->assertStatus(413);  // un solo ZIP pasa del tope por archivo del demo
        // Por partes: cuenta lo que de verdad llega.
        $uuid = $init(900_000)->json('upload_uuid');
        $chunk = fn () => $this->actingAs($demo)->fromIp(self::IP_A)->post("/studies/{$study->id}/dicom/chunk", ['upload_uuid' => $uuid, 'chunk_index' => 0, 'chunk' => UploadedFile::fake()->create('p0', 900)], ['Accept' => 'application/json']);
        $chunk()->assertOk();
        $chunk()->assertOk();
        $chunk()->assertStatus(429); // 3 x 900 KB > 2 MB del día
        // Una parte fuera del número declarado no se guarda.
        $this->actingAs($demo)->fromIp(self::IP_A)->post("/studies/{$study->id}/dicom/chunk", ['upload_uuid' => $uuid, 'chunk_index' => 5, 'chunk' => UploadedFile::fake()->create('p5', 1)], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_el_tope_por_ip_separa_a_los_visitantes_de_un_mismo_perfil(): void
    {
        config(['demo.publico_limites.archivos_mb_dia' => 2]);
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);
        $send = fn (string $ip) => $this->actingAs($demo)->fromIp($ip)->post(route('informes.images.store', $study->id), ['image' => $this->png(600_000)], ['Accept' => 'application/json']);

        $send(self::IP_A)->assertCreated();
        $send(self::IP_A)->assertStatus(429)->assertJsonPath('message', 'Ya subiste lo permitido por hoy en el demo desde esta conexión.');
        // Otro visitante con el mismo perfil sigue pudiendo subir; el tope de la cuenta sigue contando a los dos.
        $send(self::IP_B)->assertCreated();
        $send('192.0.2.30')->assertCreated();
        $send('192.0.2.40')->assertStatus(429)->assertJsonPath('message', 'Este perfil del demo ya subió lo permitido por hoy; prueba con otro perfil o mañana.');
        $this->assertSame(3, ReportImage::count());
    }

    public function test_ipv6_cuenta_por_prefijo_de_64_y_la_ip_no_se_guarda(): void
    {
        $a = QuotaLedger::ipKey('2001:db8:1:2::1');
        $this->assertSame($a, QuotaLedger::ipKey('2001:db8:1:2:ffff:ffff:ffff:9'));
        $this->assertNotSame($a, QuotaLedger::ipKey('2001:db8:1:3::1'));
        $this->assertNotSame(QuotaLedger::ipKey('203.0.113.10'), QuotaLedger::ipKey('203.0.113.11'));
        $this->assertStringNotContainsString('203', QuotaLedger::ipKey('203.0.113.10'));
    }

    public function test_cuota_del_visor_reserva_atomica_por_ip_y_devuelve_si_falla(): void
    {
        config(['demo.publico_limites.viewer_user_mb_day' => 5, 'demo.publico_limites.viewer_ip_mb_day' => 1]);
        $demo = $this->demo(UserRole::TECNICO);
        $day = now()->format('Ymd');
        $mine = "visor-bytes:{$day}:u{$demo->id}";
        $real = new CacheRateLimiter(app('cache')->store());

        // Carrera (ViewerQuota.php:26-37 de la segunda revisión): esta petición leyó el contador en 0 mientras otras
        // de la misma cuenta y conexión ya reservaron 1,000,000 de bytes. Revisar y sumar después la dejaba pasar.
        $real->increment("visor-bytes:{$day}:ip:".QuotaLedger::ipKey(), 86400, 1_000_000);
        RateLimiter::swap(new class(app('cache')->store()) extends CacheRateLimiter
        {
            public function attempts($key)
            {
                return 0;
            }
        });
        try {
            ViewerQuota::consume($demo, 300_000);
            $this->fail('El objeto que ya no cabe en el tope por IP debía dar 429');
        } catch (ViewerObjectException $e) {
            $this->assertSame(429, $e->getCode());
        }
        $this->assertSame(0, $real->attempts($mine), 'Lo rechazado no queda descontado de la cuenta');

        // Lo que cabe se reserva en los tres contadores y se devuelve si el guardado falla.
        $keys = ViewerQuota::consume($demo, 40_000);
        $this->assertCount(3, $keys);
        $this->assertSame(40_000, $real->attempts($mine));
        ViewerQuota::release($keys, 40_000);
        $this->assertSame(0, $real->attempts($mine));
    }

    public function test_el_zip_del_demo_se_descomprime_con_tope_menor(): void
    {
        $mb = 1048576;
        config(['demo.publico' => false]);
        $this->assertSame(200 * $mb, LocalDicomService::expansionBudget(10 * $mb)); // 20 veces fuera del demo
        $this->assertSame(256 * $mb, LocalDicomService::maxEntryBytes());
        config(['demo.publico' => true]);
        $this->assertSame(64 * $mb, LocalDicomService::expansionBudget(5 * $mb));   // piso de 64 MB
        $this->assertSame(120 * $mb, LocalDicomService::expansionBudget(20 * $mb)); // 6 veces en el demo
        $this->assertSame(200 * $mb, LocalDicomService::expansionBudget(100 * $mb)); // y nunca más de 200 MB
        $this->assertSame(64 * $mb, LocalDicomService::maxEntryBytes());
    }

    public function test_un_objeto_no_dicom_en_video_no_se_convierte_en_el_demo(): void
    {
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);
        $video = UploadedFile::fake()->create('clip.mp4', 20, 'video/mp4');

        $this->actingAs($demo)->fromIp(self::IP_A)->post(route('medios.nodicom.objeto', $study->id), ['title' => 'Clip', 'file' => $video], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    /**
     * S8 con las subidas abiertas: un RTF se convierte con `textutil` una sola vez; las vistas siguientes leen el HTML
     * ya saneado. Y nunca corren dos conversiones a la vez.
     */
    public function test_un_rtf_se_convierte_una_sola_vez_y_de_uno_en_uno(): void
    {
        $dir = sys_get_temp_dir().'/textutil-'.uniqid();
        mkdir($dir);
        $counter = "{$dir}/llamadas";
        $fake = "{$dir}/textutil";
        // Un `textutil` de prueba que cuenta cuántas veces lo llaman y responde HTML.
        file_put_contents($fake, "#!/bin/sh\necho x >> '{$counter}'\necho '<html><body><p>Documento ficticio</p></body></html>'\n");
        chmod($fake, 0755);
        config(['informes.documentos.textutil' => $fake]);
        try {
            $demo = $this->demo(UserRole::MEDICO);
            $study = $this->study([$this->service('Tórax PA')], $demo);
            $doc = $this->actingAs($demo)->fromIp(self::IP_A)->post(route('informes.documents.store', $study->patient_id),
                ['file' => UploadedFile::fake()->createWithContent('nota.rtf', '{\rtf1\ansi Documento ficticio}')], ['Accept' => 'application/json'])
                ->assertCreated()->json('document.id');

            foreach (range(1, 3) as $_) {
                $this->actingAs($demo)->getJson(route('informes.documents.show', $doc))->assertOk()
                    ->assertJsonPath('view.kind', 'html')->assertSee('Documento ficticio');
            }
            $this->assertSame(1, count(file($counter)), 'textutil corrió una sola vez');
            $this->assertTrue(Storage::disk('local')->exists(PatientDocuments::viewPath(PatientDocument::findOrFail($doc))));

            // Con otra conversión en curso (candado tomado), la vista lo dice en lugar de lanzar otro textutil.
            Storage::disk('local')->delete(PatientDocuments::viewPath(PatientDocument::findOrFail($doc)));
            $lock = Cache::lock('documentos:textutil', 30);
            $this->assertTrue($lock->get());
            $this->actingAs($demo)->getJson(route('informes.documents.show', $doc))->assertOk()->assertJsonPath('view.kind', 'unavailable');
            $lock->release();
            $this->assertSame(1, count(file($counter)));
        } finally {
            @unlink($counter);
            @unlink($fake);
            @rmdir($dir);
        }
    }
}
