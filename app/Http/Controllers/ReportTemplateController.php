<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FormDefinition;
use App\Models\ReportTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Plantillas y frases de reporte de interpretación: institucionales (las da de alta el Admin) y del
 * médico, que él mismo administra sin administrador y decide si son privadas o públicas (cédula 124).
 * Se ordenan en árbol por carpeta (117), llevan códigos BI-RADS, CIE-10 o ACR que se cargan al
 * aplicarlas (125) y pueden ligar una plantilla estructurada del generador de formularios (120).
 */
class ReportTemplateController extends Controller
{
    /** Plantillas y frases que el médico puede usar: institucionales, propias y públicas de otros. */
    public function index(Request $request)
    {
        $studyTypeId = $request->integer('study_type_id') ?: null;
        $uid = Auth::id();

        $templates = ReportTemplate::with('user:id,name')->where('active', true)
            ->where(function ($q) use ($uid) {
                $q->where('scope', 'global')
                    ->orWhere(fn ($p) => $p->where('scope', 'personal')->where(fn ($o) => $o->where('user_id', $uid)->orWhere('is_public', true)));
            })
            // Las del tipo de estudio primero; las generales (sin tipo) también aplican.
            ->orderByRaw('CASE WHEN study_type_id = ? THEN 0 WHEN study_type_id IS NULL THEN 1 ELSE 2 END', [$studyTypeId])
            ->orderBy('scope')
            ->orderBy('folder')
            ->orderBy('name')
            ->get(['id', 'name', 'folder', 'kind', 'scope', 'is_public', 'user_id', 'study_type_id', 'tecnica', 'body', 'impresion', 'codes', 'form_definition_id', 'is_normal'])
            ->map(fn (ReportTemplate $t) => $t->toArray() + [
                'owner' => $t->user?->name,
                'mine' => $t->scope === 'personal' && (int) $t->user_id === (int) $uid,
            ]);

        return response()->json(['templates' => $templates]);
    }

    /** Guarda una plantilla o frase (personal por defecto; institucional solo admin). */
    public function store(Request $request)
    {
        $data = $this->validated($request);
        $scope = ($data['scope'] ?? 'personal') === 'global' && $this->isAdmin() ? 'global' : 'personal';

        $template = ReportTemplate::create($this->payload($data) + [
            'scope' => $scope,
            'user_id' => $scope === 'personal' ? Auth::id() : null,
            'active' => true,
        ]);
        $this->audit($request, 'REPORT_TEMPLATE_SAVED', $template);

        return $request->wantsJson()
            ? response()->json(['template' => $template], 201)
            : back()->with('success', $template->kind === 'frase' ? 'Frase guardada.' : 'Plantilla guardada.');
    }

    /** Edita: el dueño la suya; el Admin las institucionales. */
    public function update(Request $request, int $id)
    {
        $template = ReportTemplate::findOrFail($id);
        $this->authorizeOwner($template);
        $data = $this->validated($request);
        $template->update($this->payload($data));
        $this->audit($request, 'REPORT_TEMPLATE_UPDATED', $template);

        return $request->wantsJson() ? response()->json(['template' => $template]) : back()->with('success', 'Guardado.');
    }

    public function destroy(Request $request, int $id)
    {
        $template = ReportTemplate::findOrFail($id);
        $this->authorizeOwner($template);
        $template->delete();
        $this->audit($request, 'REPORT_TEMPLATE_DELETED', $template);

        return $request->wantsJson() ? response()->noContent() : back()->with('success', 'Plantilla eliminada.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'folder' => ['nullable', 'string', 'max:191', 'regex:/^[^\/]+(\/[^\/]+)*$/'],
            'kind' => 'nullable|in:plantilla,frase',
            'scope' => 'nullable|in:global,personal',
            'is_public' => 'nullable|boolean',
            'study_type_id' => 'nullable|exists:study_types,id',
            'tecnica' => 'nullable|string',
            'body' => 'nullable|string',
            'impresion' => 'nullable|string',
            'codes' => 'nullable|array|max:20',
            'codes.*.system' => 'required|string|in:BIRADS,CIE10,CIE11,ACR,LOCAL',
            'codes.*.code' => 'required|string|max:50',
            'codes.*.description' => 'nullable|string|max:500',
            'form_definition_id' => 'nullable|integer|exists:form_definitions,id',
            'is_normal' => 'nullable|boolean', // matriz 2, renglón 63
        ], ['folder.regex' => 'La carpeta se escribe como «Mama/Tamizaje», sin diagonales al inicio ni al final.']);
    }

    private function payload(array $data): array
    {
        if (! empty($data['form_definition_id'])) {
            abort_unless(FormDefinition::whereKey($data['form_definition_id'])->where('purpose', 'estructurada')->exists(), 422,
                'Solo se liga una plantilla estructurada.');
        }

        return [
            'name' => $data['name'],
            'folder' => isset($data['folder']) ? trim($data['folder']) ?: null : null,
            'kind' => $data['kind'] ?? 'plantilla',
            'is_public' => (bool) ($data['is_public'] ?? false),
            'study_type_id' => $data['study_type_id'] ?? null,
            'tecnica' => $data['tecnica'] ?? null,
            'body' => $data['body'] ?? null,
            'impresion' => $data['impresion'] ?? null,
            'codes' => $data['codes'] ?? null,
            'form_definition_id' => $data['form_definition_id'] ?? null,
            // Matriz 2, renglón 63: solo una plantilla (no una frase) es el informe normal de un clic.
            'is_normal' => (bool) ($data['is_normal'] ?? false) && ($data['kind'] ?? 'plantilla') === 'plantilla',
        ];
    }

    private function isAdmin(): bool
    {
        return (Auth::user()->role?->value ?? Auth::user()->role) === 1;
    }

    /** Solo el dueño administra su plantilla personal; las institucionales, el Admin. */
    private function authorizeOwner(ReportTemplate $template): void
    {
        abort_unless($this->isAdmin() || ($template->scope === 'personal' && (int) $template->user_id === (int) Auth::id()), 403);
    }

    private function audit(Request $request, string $action, ReportTemplate $t): void
    {
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => $action,
            'description' => ($t->kind === 'frase' ? 'Frase' : 'Plantilla')." «{$t->name}»".($t->is_public ? ' (pública)' : ''),
            'model_type' => ReportTemplate::class, 'model_id' => $t->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
