<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\ReferrerStatusEmails;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Correos automáticos al médico remitente (matriz 2, renglón 33). La configuración (encendido,
 * plantilla y estatus) la hace el administrador; la baja la hace el médico con el enlace firmado.
 */
class ReferrerEmailController extends Controller
{
    public function edit()
    {
        return Inertia::render('Informes/AvisosRemitente', [
            'settings' => ReferrerStatusEmails::settings(),
            'statuses' => collect(ReferrerStatusEmails::STATUSES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'pending' => ReferrerStatusEmails::pending()->map(fn ($b) => ['doctor' => $b['doctor']->name, 'count' => count($b['rows'])])->values(),
            'optedOut' => Doctor::whereNotNull('status_emails_opt_out_at')->count(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate(ReferrerStatusEmails::rules());
        $before = ReferrerStatusEmails::settings();
        Setting::set(ReferrerStatusEmails::KEY, array_intersect_key($data, ReferrerStatusEmails::DEFAULTS));
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'REFERRER_STATUS_EMAILS_CONFIG',
            'description' => 'Avisos al médico remitente: '.($data['enabled'] ? 'encendidos' : 'apagados'),
            'old_values' => $before, 'new_values' => ReferrerStatusEmails::settings(),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Configuración guardada.');
    }

    public function unsubscribeForm(Request $request, Doctor $doctor)
    {
        return response()->view('referrer-unsubscribe', ['done' => (bool) $doctor->status_emails_opt_out_at, 'action' => $request->fullUrl()]);
    }

    public function unsubscribe(Request $request, Doctor $doctor)
    {
        if (! $doctor->status_emails_opt_out_at) {
            $doctor->forceFill(['status_emails_opt_out_at' => now()])->save();
            AuditLog::create([
                'action' => 'REFERRER_STATUS_EMAILS_OPT_OUT', 'description' => 'El médico remitente se dio de baja de los avisos de estatus',
                'model_type' => Doctor::class, 'model_id' => $doctor->id,
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->view('referrer-unsubscribe', ['done' => true, 'action' => '']);
    }
}
