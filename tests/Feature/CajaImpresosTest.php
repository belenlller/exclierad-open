<?php

namespace Tests\Feature;

use App\Domain\Reports\CorteService;
use App\Enums\UserRole;
use App\Models\Emisor;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * IMPRESOS DE CAJA por empresa (la app corre una instancia por empresa, con su marca y su emisor):
 *  - Nota de venta: ORIGINAL y COPIA en una hoja carta, con folio, membrete de la instancia (nombre,
 *    logo, razón social, RFC, domicilio y teléfono desde brand() y el emisor), quién paga y su
 *    teléfono, paciente, médico tratante, renglones, subtotal, descuento, IVA, total y forma de pago.
 *  - Hoja del corte del día para imprimir y firmar: columnas por forma de pago, entregado y cambio.
 * Todo ficticio.
 */
class CajaImpresosTest extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
    }

    /** Marca de una instancia (lo que pone su archivo de marca en el servidor). */
    private function useInstanceBrand(string $name, string $legal, string $rfc, string $address, string $phone): void
    {
        config([
            'brand.clinic_name' => $name,
            'brand.legal_name' => $legal,
            'brand.tax_id' => $rfc,
            'brand.address' => $address,
            'brand.contact_phone' => $phone,
            'brand.logo_path' => '',
        ]);
    }

    public function test_la_nota_sale_en_original_y_copia_con_todos_sus_datos(): void
    {
        $this->useInstanceBrand('Clínica Ficticia Norte', 'Ficticia Norte SA de CV', 'FNO010101AA1', 'Calle Uno 100, Centro', '6140000001');
        $cajero = $this->makeUser();
        $patient = $this->makePatient('Ana');
        $patient->forceFill(['phone_primary' => '6145550101'])->save();
        $study = $this->makeStudy([[$this->makeType('Tomografía ficticia'), 1000]], patient: $patient);
        $this->pay($cajero, $study, ['payment_method' => 'efectivo', 'amount_tendered' => 1200])->assertSessionHasNoErrors();
        $payment = Payment::latest('id')->firstOrFail();

        $html = $this->actingAs($cajero)->get(route('payments.receipt', $payment->id))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '>ORIGINAL<'));
        $this->assertSame(1, substr_count($html, '>COPIA<'));
        $this->assertSame(2, substr_count($html, 'No. '.$payment->receipt_folio));
        foreach (['Clínica Ficticia Norte', 'Ficticia Norte SA de CV · RFC FNO010101AA1', 'Calle Uno 100, Centro', 'Tel. 6140000001',
            'Nombre (quien paga)', '6145550101', 'Prueba, Ana', 'Médico tratante', 'Tomografía ficticia',
            'Subtotal', 'Descuento', 'IVA (16%)', 'TOTAL', '$1,160.00', 'Efectivo', 'Recibí', '$1,200.00', '$40.00'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('size:letter', $html);
    }

    public function test_cada_instancia_imprime_lo_suyo_y_el_emisor_manda_sobre_la_marca(): void
    {
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([500]), ['payment_method' => 'debito'])->assertSessionHasNoErrors();
        $id = Payment::latest('id')->value('id');

        $this->useInstanceBrand('Imagen Ficticia Uno', 'Uno Ficticia SA', 'UNO010101AA1', 'Avenida Uno 1', '6141111111');
        $uno = $this->actingAs($cajero)->get(route('payments.receipt', $id))->assertOk()->getContent();
        $this->useInstanceBrand('Hemodiálisis Ficticia Dos', 'Dos Ficticia SA', 'DOS010101AA2', 'Avenida Dos 2', '6142222222');
        $dos = $this->actingAs($cajero)->get(route('payments.receipt', $id))->assertOk()->getContent();

        $this->assertStringContainsString('Imagen Ficticia Uno', $uno);
        $this->assertStringContainsString('Uno Ficticia SA · RFC UNO010101AA1', $uno);
        $this->assertStringNotContainsString('Ficticia Dos', $uno);
        $this->assertStringContainsString('Hemodiálisis Ficticia Dos', $dos);
        $this->assertStringContainsString('Dos Ficticia SA · RFC DOS010101AA2', $dos);
        $this->assertStringContainsString('Avenida Dos 2', $dos);
        $this->assertStringNotContainsString('Uno Ficticia', $dos);

        // Con un emisor activo en Facturapi, su razón social, RFC y domicilio fiscal mandan.
        Emisor::create([
            'name' => 'Emisor Ficticio', 'razon_social' => 'Emisor Ficticio Dos SA de CV', 'rfc' => 'EFD010101AA3',
            'regimen_fiscal' => '601', 'codigo_postal' => '31000', 'calle' => 'Fiscal', 'num_ext' => '9', 'municipio' => 'Ficticio',
            'telefono' => '6143333333', 'facturapi_organization_id' => 'org_ficticia', 'active' => true,
        ]);
        $fiscal = $this->actingAs($cajero)->get(route('payments.receipt', $id))->assertOk()->getContent();
        $this->assertStringContainsString('Emisor Ficticio Dos SA de CV · RFC EFD010101AA3', $fiscal);
        $this->assertStringContainsString('Fiscal 9, Ficticio, C.P. 31000', $fiscal);
        $this->assertStringContainsString('Tel. 6143333333', $fiscal);
        $this->assertStringNotContainsString('DOS010101AA2', $fiscal);
    }

    public function test_quien_paga_es_el_convenio_cuando_todo_es_credito_y_el_cancelado_se_marca(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN);
        $this->pay($admin, $this->makeStudy([700], $this->insurer), ['payment_method' => 'credito_convenio'])->assertSessionHasNoErrors();
        $payment = Payment::latest('id')->firstOrFail();

        $html = $this->actingAs($admin)->get(route('payments.receipt', $payment->id))->getContent();
        $this->assertMatchesRegularExpression('/Nombre \(quien paga\)<\/div><div class="val">Aseguradora Demo</', $html);

        $this->actingAs($admin)->post(route('payments.cancel', $payment), ['reason' => 'Convenio equivocado'])->assertSessionHasNoErrors();
        $html = $this->actingAs($admin)->get(route('payments.receipt', $payment->id))->getContent();
        $this->assertSame(2, substr_count($html, 'COBRO CANCELADO'));
        $this->assertStringContainsString('Convenio equivocado', $html);
    }

    public function test_la_hoja_del_corte_del_dia_suma_por_forma_de_pago_entregado_y_cambio(): void
    {
        $this->useInstanceBrand('Clínica Ficticia Norte', 'Ficticia Norte SA de CV', 'FNO010101AA1', 'Calle Uno 100', '6140000001');
        $cajero = $this->makeUser();
        $otro = $this->makeUser();
        $a = $this->makeStudy([1000]);
        $this->pay($cajero, $a, ['tenders' => [
            ['method' => 'efectivo', 'amount' => 800, 'covers' => $this->coverKeys($a)],
            ['method' => 'debito', 'amount' => 460, 'covers' => $this->coverKeys($a)],
        ]])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([500]), ['payment_method' => 'transferencia'])->assertSessionHasNoErrors();
        $this->pay($cajero, $this->makeStudy([300], $this->insurer), ['payment_method' => 'credito_convenio'])->assertSessionHasNoErrors();
        $this->pay($otro, $this->makeStudy([9000]), ['payment_method' => 'efectivo'])->assertSessionHasNoErrors();

        // Columnas del renglón mixto: efectivo neto del cambio, tarjeta y lo entregado en efectivo.
        $today = now()->toDateString();
        $detail = app(CorteService::class)->build($today, $today, $cajero->id)['detail'];
        $this->assertSame(
            ['efectivo' => 700.0, 'tarjeta' => 460.0, 'otros_banco' => 0.0, 'no_cobrado' => 0.0, 'entregado' => 800.0],
            CorteService::sheetColumns($detail[0]),
        );

        $html = $this->actingAs($cajero)->get(route('corte.sheet', ['fecha' => $today, 'usuario' => $otro->id]))
            ->assertOk()->getContent();
        // Sin «ver todos los cortes», cada cajero imprime solo el suyo.
        $this->assertStringContainsString($cajero->name, $html);
        $this->assertStringNotContainsString('$10,440.00', $html);
        foreach (['Corte del día', 'Clínica Ficticia Norte', 'Ficticia Norte SA de CV · RFC FNO010101AA1', 'TOTAL · 3 cobros',
            '$700.00', '$460.00', '$580.00', '$348.00', '$2,088.00', 'Entregado (efectivo recibido)', '$800.00', '$100.00', 'Cuadra',
            'Recibe (supervisor de caja)', 'window.print()', 'data-imprimir', 'toolbar no-print'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        // MF-05: vista imprimible normal, sin el diálogo de impresión automático.
        $this->assertStringNotContainsString("addEventListener('load'", $html);
    }
}
