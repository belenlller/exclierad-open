<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\LegalDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LegalDocumentController extends Controller
{
    /**
     * Display the legal documents editor.
     */
    public function index(): Response
    {
        // Default documents to ensure database has the required files
        $defaults = [
            [
                'code' => 'privacy_notice',
                'title' => 'Aviso de Privacidad',
                // Aviso simplificado (LFPDPPP art. 16) con la URL del integral; solo si no existe ya uno en la base.
                'content' => trim(brand('privacy_summary').(brand('privacy_url') !== '' ? ' Aviso de privacidad integral: '.brand('privacy_url') : '')),
            ],
            [
                'code' => 'terms_conditions',
                'title' => 'Términos y Condiciones',
                'content' => 'Los servicios de radiología, ultrasonido, resonancia y tomografía brindados en '.brand('clinic_name').' están sujetos a las políticas vigentes de cobro y de programación de citas. Las citas programadas deben respetarse con puntualidad, y las cancelaciones deben realizarse con al menos 24 horas de anticipación. Los resultados clínicos se entregarán exclusivamente al paciente o su médico tratante autorizado previa validación del token de acceso clínico seguro.',
            ],
            [
                'code' => 'liability_release',
                'title' => 'Liberación de Responsabilidad',
                'content' => 'El paciente o tutor legal declara estar enterado de los procedimientos de contraste clínicos requeridos para los estudios diagnósticos seleccionados, aceptando los riesgos mínimos asociados e informando de manera honesta al personal técnico y médico radiólogo sobre cualquier antecedente alérgico relevante, asumiendo la responsabilidad del consentimiento debidamente firmado antes de la ejecución.',
            ]
        ];

        foreach ($defaults as $def) {
            LegalDocument::firstOrCreate(
                ['code' => $def['code']],
                [
                    'title' => $def['title'],
                    'content' => $def['content'],
                    'version' => 1,
                    'active' => true,
                ]
            );
        }

        $documents = LegalDocument::orderBy('title')->get();

        return Inertia::render('LegalDocuments', [
            'documents' => $documents,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Update an existing legal document.
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'content' => 'required|string',
            'title' => 'required|string|max:255',
            'active' => 'boolean',
        ]);

        $doc = LegalDocument::findOrFail($id);

        // Track changes and versioning
        $oldContent = $doc->content;
        $doc->title = $validated['title'];
        $doc->content = $validated['content'];
        $doc->active = $validated['active'] ?? true;

        if ($oldContent !== $doc->content) {
            $doc->version += 1; // Auto-increment clinical version auditing
        }

        $doc->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LEGAL_DOCUMENT_UPDATE',
            'description' => "Se actualizó el documento legal: {$doc->title} a la versión v{$doc->version}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Documento legal guardado correctamente.');
    }
}
