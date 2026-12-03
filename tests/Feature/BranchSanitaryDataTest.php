<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Doctor;
use App\Services\InterpretationPdfService;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Datos sanitarios y membrete por sede (decisión de producto, 2026-10-24): el PDF de interpretación y la
 * carta al médico llevan la licencia o el aviso COFEPRIS y el responsable sanitario (nombre, especialidad
 * y cédulas) de la sede donde se hizo el estudio, con su logotipo, dirección y teléfono. Sin datos propios,
 * la Matriz usa los de la marca y las demás sedes salen en blanco (BX-17); Catálogos avisa lo que falta.
 * Todos los datos son ficticios.
 */
class BranchSanitaryDataTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const LOGO_DIR = 'brands/prueba-sede-ficticia';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'brand.clinic_name' => 'Clínica Ficticia',
            'brand.address' => 'Av. Marca 1, Ciudad Ficticia',
            'brand.contact_phone' => '(000) 000 0000',
            'brand.sanitary_license' => '00 RX 00 000 000',
            'brand.sanitary_responsible' => 'Dra. Responsable de la Marca',
            'brand.sanitary_responsible_specialty' => 'Especialidad de la Marca',
            'brand.sanitary_responsible_license' => '1111111',
            'brand.sanitary_responsible_specialty_license' => '2222222',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path(self::LOGO_DIR));
        parent::tearDown();
    }

    private function pdf(bool $toDoctor = false): string
    {
        $radiologist = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $radiologist);
        $study->update(['doctor_id' => Doctor::create(['name' => 'Dra. Referente Ficticia', 'active' => true])->id]);
        $report = $this->htmlReport($study, $service, '<p>Campos pulmonares limpios.</p>', $radiologist);

        return app(InterpretationPdfService::class)->html($study->fresh(), collect([$report]), toDoctor: $toDoctor);
    }

    private function foot(string $html): string
    {
        return preg_replace('/\s+/u', ' ', HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('pie')->textContent);
    }

    public function test_sin_datos_propios_la_matriz_usa_los_de_la_marca(): void
    {
        $this->branch->update(['is_main' => true]);
        $foot = $this->foot($this->pdf());

        $this->assertStringContainsString('Licencia sanitaria 00 RX 00 000 000', $foot);
        $this->assertStringContainsString('Responsable sanitario: Dra. Responsable de la Marca, Especialidad de la Marca, cédula profesional 1111111, cédula de especialidad 2222222', $foot);
        $this->assertStringContainsString('Av. Marca 1, Ciudad Ficticia', $foot);
    }

    public function test_sin_datos_propios_otra_sede_no_hereda_los_de_la_matriz(): void
    {
        // BX-17: el PDF de la sucursal secundaria salía con la licencia y el responsable de la Matriz.
        Branch::create(['name' => 'Matriz ficticia', 'is_main' => true, 'sanitary_license' => 'LIC-MATRIZ-FICTICIA',
            'sanitary_responsible' => 'Dr. Responsable de la Matriz']);

        foreach ([false, true] as $toDoctor) {
            $foot = $this->foot($this->pdf($toDoctor));
            $this->assertStringNotContainsString('Licencia sanitaria', $foot);
            $this->assertStringNotContainsString('Responsable sanitario', $foot);
            $this->assertStringNotContainsString('00 RX 00 000 000', $foot);
            $this->assertStringNotContainsString('Responsable de la Marca', $foot);
            $this->assertStringNotContainsString('Responsable de la Matriz', $foot);
            // El resto del pie (contacto de la marca) sigue saliendo.
            $this->assertStringContainsString('Av. Marca 1, Ciudad Ficticia', $foot);
        }
    }

    public function test_con_datos_propios_el_pdf_y_la_carta_llevan_los_de_la_sede(): void
    {
        $this->branch->update([
            'address' => 'Calle Sede 2, Ciudad Ficticia', 'phone' => '(111) 111 1111',
            'sanitary_license_kind' => 'aviso', 'sanitary_license' => 'AVISO-FICTICIO-9',
            'sanitary_responsible' => 'Dr. Responsable de la Sede', 'sanitary_responsible_specialty' => 'Especialidad Ficticia',
            'sanitary_responsible_license' => '3333333', 'sanitary_responsible_specialty_license' => '4444444',
        ]);

        foreach ([false, true] as $toDoctor) {
            $foot = $this->foot($this->pdf($toDoctor));
            $this->assertStringContainsString('Aviso de funcionamiento COFEPRIS AVISO-FICTICIO-9', $foot);
            $this->assertStringContainsString('Responsable sanitario: Dr. Responsable de la Sede, Especialidad Ficticia, cédula profesional 3333333, cédula de especialidad 4444444', $foot);
            $this->assertStringContainsString('Calle Sede 2, Ciudad Ficticia', $foot);
            $this->assertStringContainsString('Tel. (111) 111 1111', $foot);
            // Los datos sanitarios no se mezclan con los de la marca.
            $this->assertStringNotContainsString('Responsable de la Marca', $foot);
            $this->assertStringNotContainsString('1111111', $foot);
        }
    }

    public function test_el_membrete_usa_el_logotipo_de_la_sede(): void
    {
        File::ensureDirectoryExists(public_path(self::LOGO_DIR));
        File::put(public_path(self::LOGO_DIR.'/logo.png'), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $this->branch->update(['logo_path' => self::LOGO_DIR.'/logo.png']);

        $this->assertStringContainsString(public_path(self::LOGO_DIR.'/logo.png'), $this->pdf());
    }

    public function test_catalogos_captura_los_datos_y_avisa_lo_que_falta(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $otra = Branch::create(['name' => 'Otra sede ficticia']);

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'id' => $otra->id, 'name' => $otra->name, 'sanitary_license_kind' => 'licencia', 'sanitary_license' => 'LIC-FICTICIA',
            'sanitary_responsible' => 'Dra. Ficticia', 'sanitary_responsible_license' => '555 555',
        ])->assertSessionHasErrors('sanitary_responsible_license');
        $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'id' => $otra->id, 'name' => $otra->name, 'sanitary_license_kind' => 'licencia', 'sanitary_license' => 'LIC-FICTICIA',
            'sanitary_responsible' => 'Dra. Ficticia', 'sanitary_responsible_license' => '5555555',
        ])->assertSessionHasNoErrors();

        // Completo = tipo, número y responsable (BX): la especialidad y su cédula no marcan la sede.
        $this->actingAs($admin)->get(route('catalogs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('branches', fn ($branches) => collect($branches)->firstWhere('id', $otra->id)['missing_sanitary'] === []));

        $otra->update(['sanitary_responsible' => null]);
        $this->actingAs($admin)->get(route('catalogs.index'))->assertInertia(fn (Assert $page) => $page
            ->where('branches', fn ($branches) => collect($branches)->firstWhere('id', $otra->id)['missing_sanitary'] === ['responsable sanitario']));
    }

    public function test_catalogos_y_configuracion_usan_el_mismo_criterio_y_la_fila_de_la_sede(): void
    {
        // BX: Catálogos › Unidades decía «Faltan datos sanitarios» y Configuración › Empresa mostraba los de la
        // marca. Los dos leen la fila de la sede, después de rad:sanitarios-desde-marca.
        config(['brand.sanitary_responsible_specialty_license' => '']);
        $admin = $this->user(UserRole::ADMIN);
        $main = $this->branch;
        $main->update(['is_main' => true]);
        $otra = Branch::create(['name' => 'Otra sede ficticia', 'active' => true]);
        $missing = function () use ($admin) {
            $catalog = $settings = null;
            $this->actingAs($admin)->get(route('catalogs.index'))->assertInertia(function (Assert $page) use (&$catalog) {
                $catalog = collect($page->toArray()['props']['branches'])->pluck('missing_sanitary', 'id')->all();
            });
            $this->actingAs($admin)->get('/configuracion')->assertInertia(function (Assert $page) use (&$settings) {
                $settings = collect($page->toArray()['props']['sanitary'])->pluck('missing', 'id')->all();
            });

            return [$catalog, $settings];
        };

        [$catalog, $settings] = $missing();
        $this->assertSame(3, count($settings[$main->id]), 'Sin copiar la marca, la fila está vacía en las dos pantallas.');
        $this->assertSame($catalog[$main->id], $settings[$main->id]);

        $this->artisan('rad:sanitarios-desde-marca')->assertSuccessful();
        [$catalog, $settings] = $missing();
        $this->assertSame([], $catalog[$main->id], 'Con tipo, número y responsable ya no falta nada, aunque no haya cédula de especialidad.');
        $this->assertSame([], $settings[$main->id]);
        $this->assertSame($catalog[$otra->id], $settings[$otra->id]);
        $this->assertCount(3, $settings[$otra->id]);
        $this->assertStringContainsString("sanitary_license_kind: 'tipo de documento (licencia o aviso)'",
            (string) file_get_contents(resource_path('js/Pages/Catalogs.vue')));
    }
}
