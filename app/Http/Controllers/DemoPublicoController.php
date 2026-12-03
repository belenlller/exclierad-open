<?php

namespace App\Http\Controllers;

use App\Support\DemoDicomNode;
use App\Support\DemoImageCredits;
use App\Support\DemoLegend;
use App\Support\PublicDemo;
use App\Support\PublicDemoNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Páginas del demo público (DEMO_PUBLICO): créditos de las imágenes, estado del aviso (para el visor, que no es
 * Inertia) y datos de conexión del nodo DICOM del demo con lo que ha llegado. Fuera del demo, 404.
 */
class DemoPublicoController extends Controller
{
    /** GET /creditos-imagenes: público y sin sesión (también en la red de demostración). */
    public function credits(): Response
    {
        abort_unless(PublicDemo::enabled() || DemoLegend::enabled(), 404);

        return response()
            ->view('demo.creditos', ['colecciones' => DemoImageCredits::collections(), 'repositorios' => DemoImageCredits::repositories()])
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** GET /demo/estado: el aviso para el visor. Fuera del demo responde {activo: false} (sin error en la consola). */
    public function state(): JsonResponse
    {
        $notice = PublicDemoNotice::shared();

        return response()->json($notice === null ? ['activo' => false] : ['activo' => true] + $notice, 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /demo/nodo-dicom: cómo conectar una estación al PACS del demo y qué ha llegado. */
    public function dicomNode(): InertiaResponse
    {
        abort_unless(DemoDicomNode::enabled(), 404);

        return Inertia::render('DemoNodoDicom', [
            'conexion' => DemoDicomNode::connection(),
            'llegadas' => DemoDicomNode::arrivals(),
            'puedeLigar' => \App\Support\ViewAccess::allows(request()->user(), 'menu.pacs'),
        ]);
    }
}
