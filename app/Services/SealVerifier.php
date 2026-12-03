<?php

namespace App\Services;

use App\Models\AnesthesiaRecord;
use App\Models\ClinicalNote;
use App\Models\DocumentSeal;
use App\Models\Interpretation;
use App\Models\PatientMergeItem;
use App\Models\Prescription;
use App\Models\RadpathCorrelation;
use App\Models\SurgicalNote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Verificación del sello de un documento clínico finalizado (NOM-004), consciente de la unificación
 * de expedientes.
 *
 * El sello ata el documento al paciente al momento de firmar (`patient_id` va en el payload) y eso no
 * se cambia: nunca se re-sella ni se edita un documento finalizado. Unificar expedientes reasigna el
 * `patient_id` con rastro en patient_merge_items; aquí se verifica contra el expediente con el que se
 * firmó cuando el movimiento está en ese rastro, y el resultado lo dice ("reasignado del expediente X
 * por la unificación #N"). Un cambio de contenido sigue saliendo como alterado, con o sin unificación.
 */
class SealVerifier
{
    public const INTACT = 'integro';
    public const ALTERED = 'alterado';
    public const UNSEALED = 'sin_sello';

    /**
     * Llaves selladas por tipo de documento: las mismas que pasan a DocumentSealService::seal() los
     * controladores al finalizar. Un tipo con método propio (RadpathCorrelation::sealPayload) se nombra
     * por el método. Si cambia un payload al sellar, cambia aquí (las pruebas sellan por el flujo real).
     *
     * @see \App\Http\Controllers\ExpedienteController::finalizeNote()
     * @see \App\Http\Controllers\BiopsyController (nota del procedimiento: mismas llaves)
     * @see \App\Http\Controllers\ProcedureClinicalController (receta, anestesia, nota quirúrgica)
     * @see \App\Http\Controllers\InterpretationController (aprobación)
     */
    public const PAYLOAD_KEYS = [
        ClinicalNote::class => ['patient_id', 'study_id', 'user_id', 'type', 'content', 'version', 'approved_by'],
        Prescription::class => ['patient_id', 'study_id', 'user_id', 'diagnosis', 'indications', 'items', 'version', 'approved_by'],
        Interpretation::class => ['study_id', 'study_type_id', 'user_id', 'text', 'version', 'approved_by'],
        AnesthesiaRecord::class => [
            'study_id', 'asa', 'mallampati', 'fasting_hours', 'pre_assessment',
            'trans_events', 'aldrete', 'aldrete_total', 'post_notes', 'approved_by',
        ],
        SurgicalNote::class => [
            'study_id', 'surgeon_id', 'assistant_surgeon_id', 'anesthesiologist_id', 'instrumentista_id',
            'circulante_id', 'diagnosis_pre_op', 'diagnosis_post_op', 'operacion_planeada', 'operacion_realizada',
            'surgery_time', 'findings', 'procedure_description', 'gauze_count', 'bleeding_ml',
            'pathology_specimens', 'incidents', 'plan_postoperatorio', 'pronostico', 'approved_by',
        ],
        RadpathCorrelation::class => 'sealPayload',
        // Hemodiálisis: nota de sesión cerrada con la firma médica (HemodialysisNoteController).
        \App\Models\HemodialysisNote::class => 'sealPayload',
    ];

    public function __construct(private readonly DocumentSealService $seals) {}

    /** Payload canónico del documento tal como está hoy en la base. */
    public function payloadFor(Model $document): array
    {
        $keys = self::PAYLOAD_KEYS[$document::class] ?? null;
        if ($keys === null) {
            throw new \InvalidArgumentException('Tipo de documento sin sello registrado: '.$document::class);
        }

        return is_string($keys) ? $document->{$keys}() : $document->only($keys);
    }

    /**
     * Estado del sello de un documento.
     *
     * @return array{status: string, intact: ?bool, label: string, seal_hash: ?string, sealed_at: ?string, reassigned: ?array}
     */
    public function verifyDocument(Model $document): array
    {
        return $this->verifyMany([$document])[$document->getKey()];
    }

    /**
     * Varios documentos del MISMO tipo con dos consultas (sellos y rastro de unificación).
     *
     * @param  iterable<Model>  $documents
     * @return array<int|string, array> por id del documento
     */
    public function verifyMany(iterable $documents): array
    {
        $documents = collect($documents)->values();
        if ($documents->isEmpty()) {
            return [];
        }
        $class = $documents->first()::class;
        $ids = $documents->map->getKey()->all();

        // Último sello de cada documento.
        $seals = DocumentSeal::where('sealable_type', $class)->whereIn('sealable_id', $ids)
            ->orderBy('id')->get()->keyBy('sealable_id');

        // Rastro de movimientos por unificación (solo importa si el payload ata al paciente).
        $moves = collect();
        if (in_array('patient_id', (array) (self::PAYLOAD_KEYS[$class] ?? []), true)) {
            $moves = PatientMergeItem::query()
                ->with('merge:id,is_active,source_patient_id,target_patient_id')
                ->where('table_name', $documents->first()->getTable())
                ->whereIn('record_id', $ids)
                ->where('mode', PatientMergeItem::DIRECT)
                ->orderBy('id')
                ->get()
                ->groupBy('record_id');
        }

        $out = [];
        foreach ($documents as $document) {
            $out[$document->getKey()] = $this->check($document, $seals->get($document->getKey()), $moves->get($document->getKey(), collect()));
        }

        return $out;
    }

    private function check(Model $document, ?DocumentSeal $seal, Collection $moves): array
    {
        if (! $seal) {
            return $this->result(self::UNSEALED, null, 'Sin sello', null);
        }

        $payload = $this->payloadFor($document);
        if ($this->matches($seal, $payload)) {
            return $this->result(self::INTACT, $seal, 'Íntegro', null);
        }

        if (array_key_exists('patient_id', $payload) && $moves->isNotEmpty()) {
            if ($reassigned = $this->viaMerge($seal, $payload, $document, $moves)) {
                return $this->result(self::INTACT, $seal, $reassigned['label'], $reassigned);
            }
        }

        return $this->result(self::ALTERED, $seal, 'Alterado: el documento no coincide con su sello', null);
    }

    /**
     * ¿El documento coincide con su sello si se usa el expediente con el que se firmó, según el rastro
     * de unificaciones? Solo se aceptan expedientes que aparecen en ese rastro.
     */
    private function viaMerge(DocumentSeal $seal, array $payload, Model $document, Collection $moves): ?array
    {
        $current = (int) $document->patient_id;

        // 1. Movido por unificaciones ACTIVAS (incluye cadenas A → B → C): se firmó en el primer origen.
        $active = $moves->filter(fn (PatientMergeItem $i) => $i->reverted_at === null && $i->merge?->is_active)->values();
        if ($active->isNotEmpty() && (int) $active->last()->to_patient_id === $current) {
            $origin = (int) $active->first()->from_patient_id;
            if ($this->matches($seal, $this->withPatient($payload, $origin))) {
                $mergeIds = $active->pluck('patient_merge_id')->map(fn ($id) => (int) $id)->all();

                return [
                    'kind' => 'unificacion',
                    'signed_patient_id' => $origin,
                    'merge_ids' => $mergeIds,
                    'label' => "Íntegro · reasignado del expediente #{$origin} por "
                        .(count($mergeIds) > 1 ? 'las unificaciones #'.implode(', #', $mergeIds) : "la unificación #{$mergeIds[0]}"),
                ];
            }
        }

        // 2. Se finalizó mientras estaba en el expediente final y luego la unificación se revirtió: el
        //    documento regresó a su expediente original, pero se firmó en el otro.
        foreach ($moves->filter(fn (PatientMergeItem $i) => $i->reverted_at !== null)->reverse() as $item) {
            $signedIn = (int) $item->to_patient_id;
            if ((int) $item->from_patient_id === $current && $this->matches($seal, $this->withPatient($payload, $signedIn))) {
                return [
                    'kind' => 'reversion',
                    'signed_patient_id' => $signedIn,
                    'merge_ids' => [(int) $item->patient_merge_id],
                    'label' => "Íntegro · firmado en el expediente #{$signedIn}; regresó a este al revertir la unificación #{$item->patient_merge_id}",
                ];
            }
        }

        return null;
    }

    /** Sustituye patient_id conservando su tipo (el hash depende de cómo se serializó al sellar). */
    private function withPatient(array $payload, int $patientId): array
    {
        $payload['patient_id'] = is_string($payload['patient_id']) ? (string) $patientId : $patientId;

        return $payload;
    }

    private function matches(DocumentSeal $seal, array $payload): bool
    {
        return hash_equals($seal->content_hash, $this->seals->contentHash($payload));
    }

    private function result(string $status, ?DocumentSeal $seal, string $label, ?array $reassigned): array
    {
        return [
            'status' => $status,
            'intact' => $status === self::UNSEALED ? null : $status === self::INTACT,
            'label' => $label,
            'seal_hash' => $seal?->seal_hash,
            'sealed_at' => $seal?->sealed_at?->toIso8601String(),
            'reassigned' => $reassigned,
        ];
    }
}
