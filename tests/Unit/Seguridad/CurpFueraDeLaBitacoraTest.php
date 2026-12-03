<?php

namespace Tests\Unit\Seguridad;

use App\Domain\Identity\Services\VerificamexCurpService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23: si Verificamex fallaba, el registro de errores guardaba la CURP completa del
 * paciente. Ahora solo sus primeras cuatro letras. CURP ficticia (ejemplo público de RENAPO).
 */
class CurpFueraDeLaBitacoraTest extends TestCase
{
    public function test_un_fallo_del_servicio_no_deja_la_curp_en_el_registro(): void
    {
        config(['services.verificamex.simulated' => false, 'services.verificamex.token' => 'token-de-prueba',
            'services.verificamex.base_url' => 'https://verificamex.prueba']);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('sin red'));
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = json_encode([$event->message, $event->context], JSON_UNESCAPED_UNICODE);
        });

        $result = app(VerificamexCurpService::class)->validate('HEGG560427MVZRRL04');

        $this->assertSame('error', $result['status']);
        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('HEGG560427MVZRRL04', $line);
        }
    }
}
