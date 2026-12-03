<?php

namespace App\Services;

use App\Models\BiopsyProcedure;
use App\Models\ClinicalNote;
use App\Models\DocumentSeal;
use App\Models\RadpathCorrelation;
use App\Models\ResultToken;
use App\Models\Study;
use App\Support\Impresos\Pdf;
use App\Support\Impresos\PrintBrand;
use App\Support\Impresos\Qr;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Support\Collection;

/**
 * Biopsias: el RESULTADO que se entrega al paciente (correo, WhatsApp y portal), equivalente al
 * reporte radiológico de un estudio interpretable: la nota del procedimiento FINALIZADA con el
 * resultado histopatológico y la correlación radio-patológica firmada, en PDF con la marca.
 *
 * Entregable = nota finalizada + correlación vigente firmada sobre el resultado VIGENTE (si el
 * resultado se corrigió, no se entrega hasta firmar la correlación de nuevo).
 */
class BiopsyResultPdfService
{
    /**
     * LA condición de entrega de una biopsia (un solo lugar): de los estudios dados, los que tienen
     * nota finalizada y correlación vigente firmada sobre el resultado vigente.
     */
    public function readyStudyIds(array $studyIds): array
    {
        if ($studyIds === []) {
            return [];
        }

        $correlated = BiopsyProcedure::whereIn('study_id', $studyIds)
            ->with(['currentResult', 'currentCorrelation'])->get()
            ->filter(fn (BiopsyProcedure $p) => $this->correlationOnCurrentResult($p) !== null)
            ->pluck('study_id')->all();

        if ($correlated === []) {
            return [];
        }

        return ClinicalNote::whereIn('study_id', $correlated)
            ->where('type', BiopsyProcedure::NOTE_TYPE)
            ->whereNotNull('finalized_at')
            ->distinct()->pluck('study_id')
            ->map(fn ($id) => (int) $id)->all();
    }

    public function isReady(Study $study): bool
    {
        return $this->readyStudyIds([$study->id]) !== [];
    }

    /**
     * ¿Por qué NO se puede entregar este estudio? null = se puede: no es biopsia, o cumple la MISMA
     * condición que correo, WhatsApp y portal (readyStudyIds: nota finalizada + correlación vigente
     * firmada sobre el resultado vigente). Aquí solo se explica cuál parte falta. Lo usa
     * WorklistController::deliver para TODOS los canales, en persona incluida; sin transiciones
     * nuevas en StudyStatus.
     */
    public function deliveryBlockReason(Study $study): ?string
    {
        if (! $study->studyTypes()->where('is_interventional', true)->exists() || $this->isReady($study)) {
            return null;
        }

        $procedure = $study->biopsyProcedure()->with(['currentResult', 'currentCorrelation'])->first();
        if (! $procedure?->currentCorrelation) {
            return 'La biopsia aún no tiene la correlación radio-patológica firmada: no se puede entregar.';
        }
        if (! $this->correlationOnCurrentResult($procedure)) {
            return 'El resultado de patología cambió: falta firmar la correlación nueva antes de entregar.';
        }

        return 'La nota del procedimiento aún no está finalizada: no se puede entregar el resultado de la biopsia.';
    }

    /** Marca `has_biopsy_result` en los estudios (portales del paciente): una consulta por lote. */
    public function mark(Collection $studies): Collection
    {
        $ready = $this->readyStudyIds($studies->pluck('id')->all());

        return $studies->each(fn (Study $s) => $s->setAttribute('has_biopsy_result', in_array($s->id, $ready, true)));
    }

    /** Última versión FINALIZADA de la nota (un borrador de corrección no se entrega). */
    public function finalizedNote(Study $study): ?ClinicalNote
    {
        return ClinicalNote::where('study_id', $study->id)
            ->where('type', BiopsyProcedure::NOTE_TYPE)
            ->whereNotNull('finalized_at')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Datos de la vista pdf.biopsy-note para una versión dada de la nota. El RESULTADO que se entrega al
     * paciente lleva además el QR al portal (result_tokens, igual que el reporte de interpretación),
     * solo si la sede del estudio tiene el módulo de portal.
     */
    public function viewData(Study $study, ClinicalNote $note, string $docType = 'Nota del procedimiento'): array
    {
        $study->loadMissing(['patient', 'branch', 'doctor', 'studyTypes']);
        $note->loadMissing(['author', 'approver']);
        $procedure = $study->biopsyProcedure()->with(['specimens', 'currentResult', 'currentCorrelation.signer'])->firstOrFail();
        $correlation = $this->correlationOnCurrentResult($procedure);
        $token = ($docType === 'Resultado de biopsia' && $study->portalEnabled())
            ? ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_PDF) : null;

        return [
            'docType' => $docType,
            'doc' => PrintBrand::for($study->branch),
            'emitidoAt' => now(),
            'qrDataUri' => $token ? Qr::dataUri($token->url()) : null,
            'tokenExpiresAt' => $token?->expires_at,
            'study' => $study,
            'patient' => $study->patient,
            'procedure' => $procedure,
            'note' => $note,
            'specimens' => $procedure->specimens,
            'consent' => $procedure->signedConsent(),
            'sealHash' => $note->finalized_at ? $this->sealHash($note) : null,
            'result' => $procedure->currentResult,
            'correlation' => $correlation,
            'correlationSealHash' => $correlation ? $this->sealHash($correlation) : null,
        ];
    }

    /** PDF del resultado para el paciente. El estudio debe estar listo (isReady). */
    public function build(Study $study): PdfDocument
    {
        $note = $this->finalizedNote($study);
        abort_unless($note && $this->isReady($study), 404, 'El resultado de la biopsia aún no está firmado.');

        return Pdf::fromView('pdf.biopsy-note', $this->viewData($study, $note, 'Resultado de biopsia'));
    }

    /** Mismo criterio de nombre que el reporte radiológico: "AAAA-MM-DD Apellidos Nombre - biopsia.pdf". */
    public function filename(Study $study): string
    {
        $p = $study->patient;
        $name = trim("{$p->paternal_last_name} {$p->maternal_last_name} {$p->first_name}");

        return ($study->study_date?->format('Y-m-d') ?? now()->format('Y-m-d'))." {$name} - biopsia.pdf";
    }

    private function correlationOnCurrentResult(BiopsyProcedure $p): ?RadpathCorrelation
    {
        $result = $p->currentResult;
        $correlation = $p->currentCorrelation;

        return ($result && $correlation && $correlation->pathology_result_id === $result->id) ? $correlation : null;
    }

    private function sealHash($document): ?string
    {
        return DocumentSeal::where('sealable_type', $document::class)->where('sealable_id', $document->getKey())
            ->latest('id')->value('seal_hash');
    }
}
