<?php

namespace App\Domain\Identity\Services;

use App\Models\CurpValidation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Validación oficial de CURP contra RENAPO vía Verificamex.
 *
 * Recibe una CURP completa (18) y devuelve los datos oficiales del ciudadano. NO calcula
 * la CURP a partir de datos: para el candidato local ver CurpService.
 */
class VerificamexCurpService
{
    public function __construct(
        private readonly ?string $token = null,
        private readonly ?string $baseUrl = null,
    ) {}

    /**
     * @return array{status:string,citizen:?array,message:string,raw:?array}
     *         status: 'valid' | 'invalid' | 'error'
     */
    public function validate(string $curp): array
    {
        $curp = strtoupper(trim($curp));

        if (! preg_match('/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/', $curp)) {
            return ['status' => 'invalid', 'citizen' => null, 'message' => 'Formato de CURP inválido', 'raw' => null];
        }

        if (config('services.verificamex.simulated')) {
            return $this->simulated($curp);
        }

        $token = $this->token ?? config('services.verificamex.token');
        $baseUrl = rtrim($this->baseUrl ?? config('services.verificamex.base_url', 'https://api.verificamex.com'), '/');

        if (empty($token)) {
            return ['status' => 'error', 'citizen' => null, 'message' => 'Servicio de validación no configurado', 'raw' => null];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()->asJson()->timeout(20)
                ->post("{$baseUrl}/identity/v1/scraping/renapo", ['curp' => $curp]);

            $raw = $response->json();

            // Verificamex responde 422 con {status:false} cuando la CURP NO existe en RENAPO:
            // eso es 'invalid' (no encontrada), no 'error' (servicio caído).
            if ($response->status() === 422 || ($raw['status'] ?? null) === false) {
                return ['status' => 'invalid', 'citizen' => null, 'message' => $raw['message'] ?? 'CURP no encontrada en RENAPO', 'raw' => $raw];
            }

            if (! $response->successful()) {
                return ['status' => 'error', 'citizen' => null, 'message' => $raw['message'] ?? 'Error HTTP '.$response->status(), 'raw' => $raw];
            }

            $data = $raw['data']['citizen'] ?? null;
            $isValid = ($data['status'] ?? false) === true && ! empty($data['registros']);

            if (! $isValid) {
                return ['status' => 'invalid', 'citizen' => null, 'message' => $data['mensaje'] ?? 'CURP no encontrado en RENAPO', 'raw' => $raw];
            }

            return [
                'status' => 'valid',
                'citizen' => $this->citizenFromRecord($data['registros'][0], $curp),
                'message' => $data['mensaje'] ?? 'CURP válida',
                'raw' => $raw,
            ];
        } catch (\Throwable $e) {
            // Sin la CURP completa: el registro de errores no es lugar para un identificador del paciente.
            Log::warning('Verificamex CURP validation failed', ['curp' => mb_substr($curp, 0, 4).'…', 'error' => $e->getMessage()]);

            return ['status' => 'error', 'citizen' => null, 'message' => 'No se pudo contactar el servicio de validación', 'raw' => null];
        }
    }

    /**
     * Demo: «Validación de CURP con RENAPO simulada en esta demostración». Solo revisa estructura y dígito
     * verificador (CurpService) y toma el nombre del expediente ficticio que ya tenga esa CURP. No sale
     * ninguna petición a Verificamex ni a RENAPO.
     *
     * @return array{status:string,citizen:?array,message:string,raw:?array}
     */
    private function simulated(string $curp): array
    {
        if (! app(CurpService::class)->isStructurallyValid($curp)) {
            return ['status' => 'invalid', 'citizen' => null, 'message' => 'CURP inválida (validación simulada en esta demostración)', 'raw' => null];
        }

        $patient = \App\Models\Patient::query()->where('curp', $curp)->first();
        $birth = \DateTime::createFromFormat('ymd', substr($curp, 4, 6));
        $year = $birth ? (int) $birth->format('Y') : null;
        if ($year !== null && ctype_digit($curp[16]) && $year >= 2000) {
            $birth->modify('-100 years'); // diferenciador numérico = nacido antes de 2000
        }

        return [
            'status' => 'valid',
            'citizen' => [
                'curp' => $curp,
                'first_name' => $patient?->first_name,
                'paternal_last_name' => $patient?->paternal_last_name,
                'maternal_last_name' => $patient?->maternal_last_name,
                'sex' => $curp[10] === 'H' ? 'M' : 'F',
                'birth_date' => $birth?->format('Y-m-d'),
                'nationality' => null,
                'birth_state' => null,
                'birth_state_code' => substr($curp, 11, 2),
                'status_curp' => 'SIMULADA',
                'status_curp_desc' => 'Validación de CURP con RENAPO simulada en esta demostración',
            ],
            'message' => 'Validación de CURP con RENAPO simulada en esta demostración',
            'raw' => null,
        ];
    }

    /**
     * Datos oficiales de una validación ya guardada en `curp_validations`, para aplicarlos al expediente sin
     * tomar nada del navegador. Salen de la respuesta de Verificamex que quedó como evidencia. La validación
     * simulada no guarda respuesta: se recalcula igual que al validar, sin salir a la red. Fuera de esos dos
     * casos no hay datos que aplicar.
     *
     * @return array<string,mixed>|null  null si la validación no es válida o no trae los datos
     */
    public function citizenFromValidation(CurpValidation $validation): ?array
    {
        if ($validation->status !== 'valid') {
            return null;
        }
        $curp = strtoupper((string) $validation->curp);

        if (is_array($validation->response)) {
            return $this->citizenFromResponse($validation->response, $curp);
        }

        if (config('services.verificamex.simulated')) {
            $simulated = $this->simulated($curp);

            return $simulated['status'] === 'valid' ? $simulated['citizen'] : null;
        }

        return null;
    }

    /** Misma lectura que validate() sobre una respuesta de Verificamex: sin registro válido, null. */
    private function citizenFromResponse(array $raw, string $curp): ?array
    {
        if (($raw['status'] ?? null) === false) {
            return null;
        }
        $data = $raw['data']['citizen'] ?? null;
        if (! is_array($data) || ($data['status'] ?? false) !== true || ! is_array($data['registros'][0] ?? null)) {
            return null;
        }

        return $this->citizenFromRecord($data['registros'][0], $curp);
    }

    private function citizenFromRecord(array $r, string $curp): array
    {
        return [
            'curp' => $r['curp'] ?? $curp,
            'first_name' => $r['nombres'] ?? null,
            'paternal_last_name' => $r['primerApellido'] ?? null,
            'maternal_last_name' => $r['segundoApellido'] ?? null,
            'sex' => $this->mapSex($r['sexo'] ?? null),
            'birth_date' => $r['fechaNacimiento'] ?? null,
            'nationality' => $r['nacionalidad'] ?? null,
            'birth_state' => $r['entidad'] ?? null,
            'birth_state_code' => $r['claveEntidad'] ?? null,
            'status_curp' => $r['statusCurp'] ?? null,
            'status_curp_desc' => $r['statusCurpDesc'] ?? null,
        ];
    }

    private function mapSex(?string $sexo): ?string
    {
        return match (strtolower($sexo ?? '')) {
            'hombre', 'h', 'm (masculino)' => 'M',
            'mujer', 'm', 'f' => 'F',
            default => null,
        };
    }
}
