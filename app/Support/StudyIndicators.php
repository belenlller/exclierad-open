<?php

namespace App\Support;

use App\Domain\Pacs\NameMatcher;
use App\Enums\StudyStatus;
use App\Enums\WorkflowStage;
use App\Models\PacsStudy;
use App\Models\Study;
use Illuminate\Support\Collection;

/**
 * Indicadores que las listas pintan por estudio (cédula 80, 132, 134 y 140): etapa del flujo con ícono,
 * estado de las imágenes y banderas. Se calculan en lote para no hacer una consulta por fila.
 *
 * Imágenes: «sin imágenes», «recibidas» o «no corresponden» (el nombre del DICOM no es el del paciente,
 * con la misma regla de NameMatcher que usa el ligado del PACS).
 */
class StudyIndicators
{
    /** Minutos después de «terminado» sin imágenes antes de levantar la bandera. */
    public const MISSING_IMAGES_AFTER_MINUTES = 30;

    /** Relaciones que conviene precargar antes de llamar a apply(). */
    public const EAGER = ['patient', 'pacsStudies:pacs_studies.id,study_instance_uid,dicom_patient_name,instances_count'];

    /** @param  Collection<int, Study>  $studies */
    public static function apply(Collection $studies): Collection
    {
        if ($studies->isEmpty()) {
            return $studies;
        }

        // UID principal sin liga (vinculado a mano): su nombre DICOM sale de pacs_studies.
        $primary = $studies->pluck('pacs_study_uid')->filter()->unique()->values();
        $byUid = $primary->isEmpty() ? collect() : PacsStudy::whereIn('study_instance_uid', $primary)
            ->get(['id', 'study_instance_uid', 'dicom_patient_name'])->keyBy('study_instance_uid');
        $patientIds = $studies->pluck('patient_id')->unique()->values();
        $allergic = \App\Models\PatientAllergy::whereIn('patient_id', $patientIds)->distinct()->pluck('patient_id')->flip();
        $localImages = \App\Models\StudyImage::whereIn('study_id', $studies->pluck('id'))
            ->selectRaw('study_id, COUNT(*) as total')->groupBy('study_id')->pluck('total', 'study_id');

        return $studies->each(function (Study $study) use ($byUid, $allergic, $localImages) {
            $stage = WorkflowStage::for($study);
            $images = self::images($study, $byUid, (int) ($localImages[$study->id] ?? 0));
            $study->setAttribute('stage', ['value' => $stage->value, 'label' => $stage->label(), 'icon' => $stage->icon(), 'tone' => $stage->tone()]);
            // Estado de la prueba con el vocabulario obligatorio de la matriz 2 (renglón 44).
            $study->setAttribute('test_state', \App\Enums\TestState::for($study)->toArray());
            $study->setAttribute('images_state', $images);
            $study->setAttribute('flags', self::flags($study, $stage, $images, isset($allergic[$study->patient_id])));
        });
    }

    /** @return array{state: string, label: string, count: int, dicom_names: list<string>} */
    public static function images(Study $study, ?Collection $byUid = null, int $localCount = 0): array
    {
        $pacs = $study->relationLoaded('pacsStudies') ? $study->pacsStudies : $study->pacsStudies()->get();
        $names = $pacs->pluck('dicom_patient_name');
        if ($study->pacs_study_uid) {
            $names->push(($byUid ?? collect())->get($study->pacs_study_uid)?->dicom_patient_name
                ?? ($byUid === null ? PacsStudy::where('study_instance_uid', $study->pacs_study_uid)->value('dicom_patient_name') : null));
        }
        $names = $names->filter()->unique()->values();
        $count = $pacs->count() + ($study->pacs_study_uid && ! $pacs->contains('study_instance_uid', $study->pacs_study_uid) ? 1 : 0) + $localCount;

        if ($count === 0) {
            return ['state' => 'none', 'label' => 'Sin imágenes', 'count' => 0, 'dicom_names' => []];
        }

        $patientTokens = $study->patient ? NameMatcher::patientTokens($study->patient) : [];
        $mismatch = $names->first(fn ($n) => ! NameMatcher::agrees(NameMatcher::tokens($n), $patientTokens));
        $display = $names->map(fn ($n) => trim(str_replace('^', ' ', $n)))->all();

        return $mismatch !== null
            ? ['state' => 'mismatch', 'label' => 'Las imágenes no corresponden al paciente', 'count' => $count, 'dicom_names' => $display]
            : ['state' => 'received', 'label' => 'Imágenes recibidas', 'count' => $count, 'dicom_names' => $display];
    }

    /** @return list<array{code: string, label: string, tone: string}> */
    public static function flags(Study $study, WorkflowStage $stage, array $images, bool $hasAllergies): array
    {
        $flags = [];
        if ($study->priority === 'urgente') {
            $flags[] = ['code' => 'urgente', 'label' => 'Urgente', 'tone' => 'rose'];
        }
        if ($images['state'] === 'mismatch') {
            $flags[] = ['code' => 'imagenes', 'label' => 'Imágenes de otro paciente', 'tone' => 'rose'];
        }
        if ($hasAllergies) {
            $flags[] = ['code' => 'alergias', 'label' => 'Alergias', 'tone' => 'amber'];
        }
        if ($study->patient?->is_unidentified) {
            $flags[] = ['code' => 'no_identificado', 'label' => 'Paciente no identificado', 'tone' => 'amber'];
        }
        if ($stage === WorkflowStage::TERMINADO && $images['state'] === 'none' && $study->exam_completed_at
            && $study->exam_completed_at->lt(now()->subMinutes(self::MISSING_IMAGES_AFTER_MINUTES))) {
            $flags[] = ['code' => 'sin_imagenes', 'label' => 'Terminado sin imágenes', 'tone' => 'amber'];
        }
        if ($study->status === StudyStatus::RETRASO) {
            $flags[] = ['code' => 'retraso', 'label' => 'Entrega con retraso', 'tone' => 'rose'];
        }
        if ($stage === WorkflowStage::DIFERIDO) {
            $flags[] = ['code' => 'diferido', 'label' => 'Por reprogramar', 'tone' => 'amber'];
        }

        return $flags;
    }
}
