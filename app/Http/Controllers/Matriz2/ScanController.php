<?php

namespace App\Http\Controllers\Matriz2;

use App\Domain\Matriz2\ScanResolver;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Matriz 2, renglones 41 y 58: lo que lee el lector de códigos (tipo teclado o cámara) se traduce aquí en la
 * búsqueda de la lista de trabajo. Solo para quien ve la lista; cada lectura reconocida queda en bitácora.
 */
class ScanController extends Controller
{
    public function resolve(Request $request, ScanResolver $resolver): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:500']]);
        $result = $resolver->resolve($data['code']);
        if ($result['kind'] !== 'none') {
            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'SCAN_RESOLVED',
                'description' => 'Lectura de código: '.$result['label'],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json($result, 200, ['Cache-Control' => 'no-store']);
    }
}
