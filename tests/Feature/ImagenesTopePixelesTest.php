<?php

namespace Tests\Feature;

use App\Domain\Media\NonDicom\Encapsulator;
use App\Domain\Media\NonDicom\ObjectContext;
use App\Domain\Pacs\Viewer\SecondaryCaptureWriter;
use App\Domain\Pacs\Viewer\ViewerObjectException;
use App\Enums\UserRole;
use App\Models\ReportImage;
use App\Models\Setting;
use App\Support\UploadQuota;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Segunda revisión de seguridad 2.0, bomba de descompresión de imagen (prueba de InformesSegundaTest invertida).
 * GD decodifica todo el lienzo que declara la cabecera y la libgd de Homebrew reserva fuera de `memory_limit`: un
 * PNG de 1 MB que declara 20000x20000 dejaba un proceso de PHP-FPM en 2.5 GB. Ahora la cabecera se lee antes
 * (App\Support\ImageGuard) y lo que pasa de `medios.imagen_max_megapixeles` se rechaza sin decodificar, en las
 * imágenes del informe, las capturas del visor y los objetos no DICOM. Y la cuota diaria del demo se reserva
 * de forma atómica antes de procesar (UploadQuota). Datos ficticios.
 */
class ImagenesTopePixelesTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local', 'medios.min_free_mb' => 0]);
        Setting::flushCache();
    }

    /** PNG en escala de grises, todo en cero, del lado dado: pesa poco y declara muchos píxeles. */
    public static function pngBomb(int $side): string
    {
        $chunk = fn (string $t, string $d) => pack('N', strlen($d)).$t.$d.pack('N', crc32($t.$d));
        $z = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $row = str_repeat("\0", $side + 1);
        $idat = '';
        for ($i = 0; $i < $side; $i++) {
            $idat .= deflate_add($z, $row, ZLIB_NO_FLUSH);
        }
        $idat .= deflate_add($z, '', ZLIB_FINISH);

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $side, $side, 8, 0, 0, 0, 0)).$chunk('IDAT', $idat).$chunk('IEND', '');
    }

    /** Solo la cabecera: declara el lado dado y no trae píxeles. Si alguien la decodificara, GD fallaría. */
    private static function pngHeaderOnly(int $side): string
    {
        $chunk = fn (string $t, string $d) => pack('N', strlen($d)).$t.$d.pack('N', crc32($t.$d));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $side, $side, 8, 2, 0, 0, 0)).$chunk('IEND', '');
    }

    private function demoMedico()
    {
        config(['demo.publico' => true]);
        $demo = $this->user(UserRole::MEDICO);
        $demo->forceFill(['is_demo' => true])->save();

        return $demo;
    }

    private function upload($user, $study, string $bytes)
    {
        return $this->actingAs($user)->post(route('informes.images.store', $study->id),
            ['image' => UploadedFile::fake()->createWithContent('clave.png', $bytes)], ['Accept' => 'application/json']);
    }

    public function test_una_imagen_del_informe_que_declara_cien_millones_de_pixeles_se_rechaza_sin_decodificarla(): void
    {
        $demo = $this->demoMedico();
        $study = $this->study([$this->service('Tórax PA')], $demo);

        $bytes = self::pngBomb(10000);
        $this->assertLessThan(200_000, strlen($bytes));
        $this->upload($demo, $study, $bytes)->assertStatus(422)
            ->assertJsonPath('errors.image.0', 'La imagen pasa de 40 megapíxeles; redúcela antes de subirla.');
        $this->assertSame(0, ReportImage::count());

        // Lo decide la cabecera: 20000x20000 sin píxeles da el mismo motivo, no «no es una imagen».
        $this->upload($demo, $study, self::pngHeaderOnly(20000))->assertStatus(422)
            ->assertJsonPath('errors.image.0', 'La imagen pasa de 40 megapíxeles; redúcela antes de subirla.');
    }

    public function test_debajo_del_tope_se_acepta_y_se_reduce_y_el_tope_se_configura(): void
    {
        $demo = $this->demoMedico();
        $study = $this->study([$this->service('Tórax PA')], $demo);

        $this->upload($demo, $study, self::pngBomb(3000))->assertCreated();
        $this->assertSame(2400, (int) ReportImage::firstOrFail()->width);

        config(['medios.imagen_max_megapixeles' => 5]);
        $this->upload($demo, $study, self::pngBomb(3000))->assertStatus(422)
            ->assertJsonPath('errors.image.0', 'La imagen pasa de 5 megapíxeles; redúcela antes de subirla.');
        $this->assertSame(1, ReportImage::count());
    }

    public function test_la_captura_secundaria_del_visor_rechaza_la_bomba_antes_de_decodificar(): void
    {
        try {
            app(SecondaryCaptureWriter::class)->write([], self::pngHeaderOnly(20000), '1.2.3', 1, sys_get_temp_dir(), 'PRUEBA', 9005);
            $this->fail('La captura de 400 megapíxeles debía rechazarse');
        } catch (ViewerObjectException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('40 megapíxeles', $e->getMessage());
        }
    }

    public function test_el_objeto_no_dicom_rechaza_la_bomba_antes_de_decodificar(): void
    {
        $src = tempnam(sys_get_temp_dir(), 'bomba').'.png';
        file_put_contents($src, self::pngHeaderOnly(20000));
        $ctx = new ObjectContext('EXP-0001', 'FICTICIO^PACIENTE', null, null, '1.2.826.0.1.3680043.10.9999.1', null, null, null, null);
        try {
            app(Encapsulator::class)->encapsulate($src, 'image/png', $ctx, 'Foto', sys_get_temp_dir().'/nd-'.uniqid());
            $this->fail('La imagen de 400 megapíxeles debía rechazarse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('40 megapíxeles', $e->getMessage());
        } finally {
            @unlink($src);
        }
    }

    public function test_la_cuota_del_dia_se_reserva_de_forma_atomica(): void
    {
        // Simula subidas simultáneas: esta petición leyó el contador en 0 y, entretanto, otras de la misma cuenta
        // ya reservaron 1,000,000 de bytes. Revisar y después sumar dejaba pasar esta también (tope de 1 MB).
        config(['demo.publico' => true, 'demo.publico_limites.archivos_mb_dia' => 1, 'demo.publico_limites.archivos_total_mb_dia' => 10]);
        $demo = $this->user(UserRole::MEDICO);
        $demo->forceFill(['is_demo' => true])->save();
        $key = 'subidas:'.UploadQuota::ARCHIVOS.':'.now()->format('Ymd').':u'.$demo->id;
        $real = new CacheRateLimiter(app('cache')->store());
        $real->increment($key, 86400, 1_000_000);
        RateLimiter::swap(new class(app('cache')->store()) extends CacheRateLimiter
        {
            public function attempts($key)
            {
                return 0; // lectura vieja, anterior a las reservas de las demás peticiones
            }
        });

        try {
            UploadQuota::consume($demo, UploadQuota::ARCHIVOS, 700_000);
            $this->fail('La subida que ya no cabe debía dar 429');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->getStatusCode());
        }
        // Lo rechazado se devuelve: el contador queda como estaba y lo que sí cabe pasa.
        $this->assertSame(1_000_000, $real->attempts($key));
        UploadQuota::consume($demo, UploadQuota::ARCHIVOS, 40_000);
        $this->assertSame(1_040_000, $real->attempts($key));
    }
}
