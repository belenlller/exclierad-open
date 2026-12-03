<?php

namespace App\Domain\Hl7;

/**
 * Acuse general (ACK) en modo original: AA aceptado, AE error de aplicación, AR rechazado.
 * Con error lleva ERR (v2.5: ERR-3 código de la tabla 0357, ERR-4 severidad, ERR-8 texto).
 */
final class Ack
{
    public static function controlId(): string
    {
        return now()->format('ymdHis').strtoupper(bin2hex(random_bytes(3)));
    }

    public static function for(?Message $msg, string $code, ?string $text = null, ?string $errorCode = null, ?string $location = null): string
    {
        $enc = $msg?->encoding ?? Encoding::default();
        $version = $msg?->version() ?: (string) config('hl7.version', '2.5.1');
        $trigger = $msg?->get('MSH-9.2') ?? '';

        $b = new MessageBuilder($enc);
        $b->segment('MSH', [
            3 => $msg?->get('MSH-5') ?: (string) config('hl7.sending_application'),
            4 => $msg?->get('MSH-6') ?: (string) config('hl7.sending_facility'),
            5 => $msg?->get('MSH-3'),
            6 => $msg?->get('MSH-4'),
            7 => now()->format('YmdHis'),
            9 => ['ACK', $trigger, 'ACK'],
            10 => self::controlId(),
            11 => $msg?->get('MSH-11.1') ?: 'P',
            12 => $version,
        ]);
        $b->segment('MSA', [
            1 => $code,
            2 => $msg?->controlId(),
            3 => $code === 'AA' ? null : mb_substr((string) $text, 0, 80),
        ]);
        if ($code !== 'AA') {
            $b->segment('ERR', [
                2 => self::location($location),
                3 => [$errorCode ?? '207', self::errorText($errorCode ?? '207'), 'HL70357'],
                4 => 'E',
                8 => (string) $text,
            ]);
        }

        return $b->build();
    }

    /** «PID-7» → ERL: segmento ^ secuencia ^ campo. */
    private static function location(?string $location): ?array
    {
        if ($location === null || ! preg_match('/^([A-Z0-9]{3})(?:-(\\d+))?$/', $location, $m)) {
            return null;
        }

        return [$m[1], '1', $m[2] ?? null];
    }

    private static function errorText(string $code): string
    {
        return match ($code) {
            '100' => 'Segment sequence error',
            '101' => 'Required field missing',
            '102' => 'Data type error',
            '103' => 'Table value not found',
            '200' => 'Unsupported message type',
            '201' => 'Unsupported event code',
            '202' => 'Unsupported processing id',
            '203' => 'Unsupported version id',
            '204' => 'Unknown key identifier',
            '205' => 'Duplicate key identifier',
            '206' => 'Application record locked',
            default => 'Application internal error',
        };
    }
}
