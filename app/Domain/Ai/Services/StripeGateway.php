<?php

namespace App\Domain\Ai\Services;

use App\Models\AiRechargePackage;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envoltura mínima de la API de Stripe vía HTTP (sin SDK). Solo lo necesario para recargas de créditos:
 * crear un PaymentIntent y verificar la firma del webhook. Inerte si no hay STRIPE_SECRET configurado.
 */
class StripeGateway
{
    public function enabled(): bool
    {
        return ! empty(config('services.stripe.secret'));
    }

    /**
     * Crea un PaymentIntent por el precio del paquete (MXN). Devuelve [id, client_secret].
     *
     * @return array{id:string,client_secret:string}
     */
    public function createPaymentIntent(AiRechargePackage $package): array
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Stripe no está configurado (STRIPE_SECRET vacío).');
        }

        $response = Http::asForm()
            ->withToken(config('services.stripe.secret'))
            ->post('https://api.stripe.com/v1/payment_intents', [
                'amount' => (int) round(((float) $package->price_mxn) * 100), // centavos
                'currency' => 'mxn',
                'description' => 'Recarga créditos IA '.brand('product').": {$package->name} ({$package->credits} créditos)",
                'metadata[package_slug]' => $package->slug,
                'metadata[app]' => \Illuminate\Support\Str::slug((string) brand('product')),
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Stripe rechazó la creación del PaymentIntent: '.$response->status());
        }

        return [
            'id' => (string) $response->json('id'),
            'client_secret' => (string) $response->json('client_secret'),
        ];
    }

    /**
     * Verifica la firma del webhook de Stripe (esquema t=...,v1=...) con el webhook secret.
     * Implementación manual del HMAC para no depender del SDK.
     */
    public function verifyWebhookSignature(string $payload, ?string $sigHeader, int $toleranceSeconds = 300): bool
    {
        $secret = config('services.stripe.webhook_secret');
        if (empty($secret) || empty($sigHeader)) {
            return false;
        }

        $parts = [];
        foreach (explode(',', $sigHeader) as $kv) {
            [$k, $v] = array_pad(explode('=', trim($kv), 2), 2, null);
            $parts[$k][] = $v;
        }

        $timestamp = $parts['t'][0] ?? null;
        $signatures = $parts['v1'] ?? [];
        if (! $timestamp || empty($signatures)) {
            return false;
        }

        // Tolerancia de tiempo para evitar replays (timestamp viene del header firmado).
        if (abs((int) (microtime(true)) - (int) $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        foreach ($signatures as $sig) {
            if (is_string($sig) && hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }
}
