<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * BX-24: «Compartir WhatsApp» (Procedimientos) y la entrega por WhatsApp (Lista de trabajo) usan el mismo
 * diálogo: precarga el celular registrado del paciente (phone_primary, si no phone_secondary), lo muestra y
 * deja corregirlo antes de abrir wa.me. Antes Procedimientos leía `patient.phone`, que no existe.
 */
class WhatsAppCelularRegistradoTest extends TestCase
{
    public function test_un_solo_dialogo_con_el_celular_registrado(): void
    {
        $helper = (string) file_get_contents(resource_path('js/composables/useWhatsApp.js'));
        $this->assertStringContainsString('patient?.phone_primary || patient?.phone_secondary', $helper);
        $this->assertStringContainsString("value: registered || '+52'", $helper);

        $interp = (string) file_get_contents(resource_path('js/Pages/Interpretations.vue'));
        $this->assertStringNotContainsString('patient?.phone ||', $interp);
        $this->assertStringContainsString('askWhatsAppDigits(registeredPhone(selectedStudy.value.patient))', $interp);

        $worklist = (string) file_get_contents(resource_path('js/Pages/Worklist.vue'));
        $this->assertStringContainsString('askWhatsAppDigits((data.patient_phone', $worklist);
        $this->assertStringNotContainsString('wa.me/52${phone}', $worklist);
    }

    public function test_bx27_el_mensaje_no_termina_en_doble_punto(): void
    {
        // toLocaleString('es-MX') termina en «p.m.»; el mensaje le agrega su propio punto.
        $interp = (string) file_get_contents(resource_path('js/Pages/Interpretations.vue'));
        $this->assertStringContainsString("vence el \${expira.replace(/\\.+$/, '')}.", $interp);
    }
}
