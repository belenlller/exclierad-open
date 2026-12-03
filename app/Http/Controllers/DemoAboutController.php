<?php

namespace App\Http\Controllers;

use App\Support\DemoLegend;
use Illuminate\Http\Response;

/** «Acerca de este demo» de la red de demostración. Fuera de ella, 404. */
class DemoAboutController extends Controller
{
    public function __invoke(): Response
    {
        abort_unless(DemoLegend::enabled(), 404);

        return response()
            ->view('demo.acerca', ['creditos' => DemoLegend::dicomCredits(), 'fuentes' => DemoLegend::sources()])
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
