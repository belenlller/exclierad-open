<?php

namespace App\Http\Controllers;

use App\Domain\Billing\PaymentMethodCatalog;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use Illuminate\Http\Request;

/**
 * Catálogo de formas de pago (Catálogos → Formas de pago): solo RENOMBRAR u OCULTAR.
 *
 * No hay alta ni baja: las 8 claves son del dominio (App\Enums\PaymentMethod) y los cobros
 * registrados apuntan a ellas. Ocultar una forma la quita del selector del POS; los cobros que
 * ya la usan se siguen viendo con su nombre.
 */
class PaymentMethodSettingController extends Controller
{
    public function update(Request $request, string $method, PaymentMethodCatalog $catalog)
    {
        $case = PaymentMethod::tryFrom($method);
        abort_unless($case !== null, 404);

        $validated = $request->validate([
            'label' => 'required|string|max:80',
            'active' => 'required|boolean',
        ]);

        // Efectivo es la forma que da cambio y la base del cajón: no se oculta.
        if ($case === PaymentMethod::EFECTIVO && ! $validated['active']) {
            return redirect()->back()->withErrors(['label' => 'Efectivo no se puede ocultar: es la forma que da cambio.']);
        }

        [$before, $after] = $catalog->update($case, $validated['label'], (bool) $validated['active']);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'PAYMENT_METHOD_UPDATE',
            'description' => "Forma de pago '{$method}': «{$before['label']}» → «{$after['label']}»"
                .($before['active'] !== $after['active'] ? ($after['active'] ? ' (visible)' : ' (oculta)') : ''),
            'old_values' => $before,
            'new_values' => $after,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Forma de pago actualizada.');
    }
}
