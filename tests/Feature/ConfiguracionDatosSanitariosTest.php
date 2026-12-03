<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Services\InterpretationPdfService;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Datos sanitarios COFEPRIS en Configuración › Empresa (decisión de producto, 2026-10-24): por sede, con fechas de
 * emisión y vencimiento; mismas columnas que Catálogos › Unidades y que el pie del PDF; aviso a 30 días
 * y «Vencida» después; cada cambio queda en audit_log con el valor anterior. Todo ficticio.
 */
class ConfiguracionDatosSanitariosTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private function datos(array $extra = []): array
    {
        return array_merge([
            'sanitary_license_kind' => 'aviso',
            'sanitary_license' => 'AV-FICTICIO-2026',
            'sanitary_license_issued_at' => '2026-01-15',
            'sanitary_license_expires_at' => '2027-01-15',
            'sanitary_responsible' => 'Dra. Responsable Ficticia',
            'sanitary_responsible_license' => '7654321',
            'sanitary_responsible_specialty' => 'Radiología Ficticia',
            'sanitary_responsible_specialty_license' => '1234567',
            'sanitary_responsible_notice_at' => '2026-02-01',
            'sanitary_responsible_notice_expires_at' => null,
        ], $extra);
    }

    private function guardar($user, array $datos)
    {
        return $this->actingAs($user)->put("/configuracion/datos-sanitarios/{$this->branch->id}", $datos);
    }

    public function test_solo_admin_y_administrativo_guardan_y_queda_en_bitacora_con_el_valor_anterior(): void
    {
        $this->branch->update(['sanitary_license' => 'LIC-ANTERIOR']);

        foreach ([UserRole::CAPTURISTA, UserRole::RECEPCION, UserRole::MEDICO] as $role) {
            $this->guardar($this->user($role), $this->datos())->assertForbidden();
        }
        $this->assertSame('LIC-ANTERIOR', $this->branch->fresh()->sanitary_license);

        $this->guardar($this->user(UserRole::ADMIN), $this->datos())->assertSessionHasNoErrors()->assertRedirect();
        $b = $this->branch->fresh();
        $this->assertSame('AV-FICTICIO-2026', $b->sanitary_license);
        $this->assertSame('2027-01-15', $b->sanitary_license_expires_at->format('Y-m-d'));

        $log = AuditLog::where('action', 'SETTINGS_SANITARY_UPDATE')->sole();
        $this->assertSame('LIC-ANTERIOR', $log->old_values['sanitary_license']);
        $this->assertSame('AV-FICTICIO-2026', $log->new_values['sanitary_license']);
        $this->assertSame((int) $this->branch->id, (int) $log->model_id);

        // Guardar lo mismo no ensucia la bitácora.
        $this->guardar($this->user(UserRole::ADMIN), $this->datos())->assertRedirect();
        $this->assertSame(1, AuditLog::where('action', 'SETTINGS_SANITARY_UPDATE')->count());

        // El Administrativo también los captura (decisión de producto, 2026-10-24).
        $this->guardar($this->user(UserRole::ADMINISTRATIVO), $this->datos(['sanitary_license' => 'AV-FICTICIO-2027']))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('AV-FICTICIO-2027', $this->branch->fresh()->sanitary_license);
    }

    public function test_el_vencimiento_no_va_antes_de_la_emision(): void
    {
        $this->guardar($this->user(UserRole::ADMIN), $this->datos(['sanitary_license_expires_at' => '2025-12-31']))
            ->assertSessionHasErrors('sanitary_license_expires_at');
    }

    public function test_aviso_a_30_dias_y_vencida_en_rojo(): void
    {
        $this->travelTo('2026-10-24 09:00:00');
        $this->branch->update([
            'is_main' => true, // primera en la lista de la sección
            'sanitary_license_expires_at' => '2026-11-20',          // 27 días: aviso
            'sanitary_responsible_notice_expires_at' => '2026-10-01', // vencida
        ]);
        $otra = Branch::create(['name' => 'Sede sin vencer', 'sanitary_license_expires_at' => '2027-06-01']);

        $alerts = collect($this->branch->fresh()->sanitaryAlerts())->keyBy('field');
        $this->assertFalse($alerts['sanitary_license_expires_at']['expired']);
        $this->assertSame(27, $alerts['sanitary_license_expires_at']['days']);
        $this->assertSame('20/11/2026', $alerts['sanitary_license_expires_at']['date'], 'Fecha local dd/mm/aaaa (BM-21).');
        $this->assertSame('licencia o aviso de funcionamiento', $alerts['sanitary_license_expires_at']['label']);
        $this->assertTrue($alerts['sanitary_responsible_notice_expires_at']['expired']);
        $this->assertSame('Vencida: capture los datos nuevos', $alerts['sanitary_responsible_notice_expires_at']['message']);
        $this->assertSame([], $otra->sanitaryAlerts());

        // La sección de Configuración y el tablero del Admin lo muestran; el de los demás, no.
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->get('/configuracion')->assertInertia(fn (Assert $page) => $page
            ->where('canEditSanitary', true)
            ->has('sanitary', 2)
            ->where('sanitary.0.alerts.1.message', 'Vencida: capture los datos nuevos'));
        $this->actingAs($admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->has('sanitaryAlerts', 2));
        $this->actingAs($this->user(UserRole::RECEPCION))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->has('sanitaryAlerts', 0));
        $this->actingAs($this->user(UserRole::CAPTURISTA))->get('/configuracion')
            ->assertInertia(fn (Assert $page) => $page->where('canEditSanitary', false));
    }

    public function test_el_pie_del_pdf_toma_los_datos_nuevos_aunque_esten_vencidos(): void
    {
        $this->travelTo('2026-10-24 09:00:00');
        $this->guardar($this->user(UserRole::ADMIN), $this->datos([
            'sanitary_license_issued_at' => '2025-01-01',
            'sanitary_license_expires_at' => '2026-01-01', // ya vencida: se sigue imprimiendo
        ]))->assertSessionHasNoErrors();

        $radiologist = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $radiologist);
        $report = $this->htmlReport($study, $service, '<p>Sin hallazgos.</p>', $radiologist);
        $html = app(InterpretationPdfService::class)->html($study->fresh(), collect([$report]));
        $foot = preg_replace('/\s+/u', ' ', HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('pie')->textContent);

        $this->assertStringContainsString('AV-FICTICIO-2026', $foot);
        $this->assertStringContainsString('Aviso de funcionamiento COFEPRIS', $foot);
        $this->assertStringContainsString('Dra. Responsable Ficticia', $foot);
        $this->assertStringContainsString('7654321', $foot);
    }
}
