<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Datos sanitarios (COFEPRIS) de cada sede, en Configuración › Empresa (decisión de producto, 2026-10-24). Son las
 * mismas columnas de `branches` que edita Catálogos › Unidades y que lee BranchBrand para el pie de los
 * PDF: un solo origen. Cada cambio queda en audit_log con el valor anterior (historial de licencias).
 */
class SanitaryDataController extends Controller
{
    /** Campos que se capturan aquí (los de Branch::SANITARY_FIELDS, el tipo y las fechas). */
    public const FIELDS = [
        'sanitary_license_kind',
        'sanitary_license',
        'sanitary_license_issued_at',
        'sanitary_license_expires_at',
        'sanitary_responsible',
        'sanitary_responsible_license',
        'sanitary_responsible_specialty',
        'sanitary_responsible_specialty_license',
        'sanitary_responsible_notice_at',
        'sanitary_responsible_notice_expires_at',
    ];

    /** Lo que muestra la sección por sede activa. */
    public static function forSettings(): array
    {
        return Branch::active()->ordered()->get()->map(fn (Branch $b) => [
            'id' => $b->id,
            'name' => $b->name,
            'is_main' => (bool) $b->is_main,
            'data' => collect(self::FIELDS)->mapWithKeys(fn ($f) => [$f => $b->{$f} instanceof \DateTimeInterface
                ? $b->{$f}->format('Y-m-d') : $b->{$f}])->all(),
            'alerts' => $b->sanitaryAlerts(),
            // Mismo criterio y misma fuente (la fila de la sede) que el aviso de Catálogos › Unidades.
            'missing' => $b->missingSanitaryFields(),
        ])->all();
    }

    public function update(Request $request, Branch $branch): RedirectResponse
    {
        $data = $request->validate([
            'sanitary_license_kind' => 'nullable|in:licencia,aviso',
            'sanitary_license' => 'nullable|string|max:120',
            'sanitary_license_issued_at' => 'nullable|date',
            'sanitary_license_expires_at' => 'nullable|date|after_or_equal:sanitary_license_issued_at',
            'sanitary_responsible' => 'nullable|string|max:160',
            'sanitary_responsible_license' => ['nullable', 'string', 'max:30', 'regex:/^[0-9A-Za-z-]+$/'],
            'sanitary_responsible_specialty' => 'nullable|string|max:120',
            'sanitary_responsible_specialty_license' => ['nullable', 'string', 'max:30', 'regex:/^[0-9A-Za-z-]+$/'],
            'sanitary_responsible_notice_at' => 'nullable|date',
            'sanitary_responsible_notice_expires_at' => 'nullable|date|after_or_equal:sanitary_responsible_notice_at',
        ], [
            'sanitary_license_expires_at.after_or_equal' => 'El vencimiento no puede ser antes de la emisión.',
            'sanitary_responsible_notice_expires_at.after_or_equal' => 'La vigencia no puede ser antes de la fecha del aviso.',
            'sanitary_responsible_license.regex' => 'La cédula va sin espacios (números y letras).',
            'sanitary_responsible_specialty_license.regex' => 'La cédula va sin espacios (números y letras).',
        ]);

        $values = collect(self::FIELDS)->mapWithKeys(fn ($f) => [$f => self::clean($data[$f] ?? null)])->all();
        $before = self::snapshot($branch);

        DB::transaction(function () use ($request, $branch, $values, $before) {
            $branch->update($values);
            $after = self::snapshot($branch->fresh());
            if ($after === $before) {
                return;
            }
            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'SETTINGS_SANITARY_UPDATE',
                'description' => "Datos sanitarios (COFEPRIS) de la unidad #{$branch->id} ({$branch->name}) actualizados",
                'model_type' => Branch::class,
                'model_id' => $branch->id,
                'old_values' => $before,
                'new_values' => $after,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('success', "Datos sanitarios de {$branch->name} guardados.");
    }

    private static function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @return array<string, string|null> valores comparables (fechas como Y-m-d) */
    private static function snapshot(Branch $branch): array
    {
        return collect(self::FIELDS)->mapWithKeys(function ($f) use ($branch) {
            $v = $branch->{$f};

            return [$f => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($v === null ? null : (string) $v)];
        })->all();
    }
}
