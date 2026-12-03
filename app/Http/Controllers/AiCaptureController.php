<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\PatientIdExtractorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Endpoints de captura asistida por IA. Hoy: foto de identificación → borrador de datos del paciente.
 * Devuelve JSON (lo consume el front por fetch/axios, no es navegación Inertia). El permiso lo pide la
 * ruta (Gate `capturar-identificacion`) y el saldo, el middleware 'ai.balance'.
 */
class AiCaptureController extends Controller
{
    public function scanPatientId(Request $request, PatientIdExtractorService $extractor): JsonResponse
    {
        $request->validate([
            // Foto del documento. HEIC/HEIF por fotos de iPhone.
            'image' => ['required', 'file', 'mimes:jpeg,jpg,png,webp,heic,heif', 'max:10240'], // 10 MB
        ]);

        $file = $request->file('image');
        $user = Auth::user();

        try {
            $result = $extractor->extract(
                imageBase64: base64_encode((string) file_get_contents($file->getRealPath())),
                mime: $file->getMimeType() ?: 'image/jpeg',
                userId: $user?->id,
                branchId: $user?->branch_id,
            );
        } catch (AiProviderException $e) {
            // El detalle del proveedor solo va al log; al navegador va un mensaje genérico.
            Log::warning('Captura de identificación: el proveedor de IA falló', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'No se pudo leer la identificación. Intenta con una foto más clara.'], 422);
        }

        return response()->json($result);
    }
}
