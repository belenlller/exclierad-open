<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\PacsReportSender;
use App\Http\Controllers\Controller;
use App\Models\Interpretation;
use App\Models\ReportPacsSend;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;

/** Envío del informe firmado al PACS (cédula 52): historial y reenvío manual. */
class PacsSendController extends Controller
{
    public function index(Request $request, Interpretation $interpretation)
    {
        abort_unless($interpretation->study && StudyScope::allows($request->user(), $interpretation->study), 404);

        return response()->json([
            'enabled' => PacsReportSender::enabled(),
            'sends' => ReportPacsSend::where('interpretation_id', $interpretation->id)->latest('id')->limit(20)
                ->get(['id', 'kind', 'status', 'detail', 'sop_instance_uid', 'created_at']),
        ]);
    }

    public function store(Request $request, Interpretation $interpretation, PacsReportSender $sender)
    {
        abort_unless($interpretation->study && StudyScope::allows($request->user(), $interpretation->study), 404);
        abort_unless(PacsReportSender::enabled(), 422, 'El envío al PACS no está configurado en esta instalación.');
        abort_unless((int) $interpretation->status === 11 && $interpretation->is_current, 422, 'Solo se envía el informe firmado vigente.');
        $sends = $sender->send($interpretation, $request->user()->id);

        return response()->json(['sends' => $sends]);
    }
}
