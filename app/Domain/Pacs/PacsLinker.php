<?php

namespace App\Domain\Pacs;

use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\PacsStudyLink;
use App\Models\Study;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Escribe el resultado del emparejamiento: la foto DICOM en `pacs_studies`, las ligas en
 * `pacs_study_links` y el StudyInstanceUID principal en `studies.pacs_study_uid` (el que ya usan el visor,
 * el portal y la unificación de expedientes). Idempotente: aplicar dos veces lo mismo no cambia nada.
 *
 * Lo que decide una persona en la bandeja (`reviewed_at`) manda: el comando actualiza la foto DICOM de ese
 * estudio, pero no vuelve a emparejarlo ni toca sus ligas.
 */
class PacsLinker
{
    public function __construct(private readonly StudyMatcher $matcher) {}

    /** Guarda la foto DICOM y empareja. Devuelve el estado final. */
    public function sync(DicomStudyData $d): PacsStudy
    {
        return DB::transaction(function () use ($d) {
            $pacs = PacsStudy::where('orthanc_id', $d->orthancId)->lockForUpdate()->first()
                ?? PacsStudy::where('study_instance_uid', $d->studyInstanceUid)->lockForUpdate()->first()
                ?? new PacsStudy(['orthanc_id' => $d->orthancId]);
            $pacs->fill($d->snapshot() + ['orthanc_id' => $d->orthancId, 'synced_at' => now()]);
            $pacs->save();

            if (! $pacs->isHumanDecision()) {
                $this->apply($pacs, $this->matcher->match($d));
            }

            return $pacs;
        });
    }

    /**
     * Vuelve a emparejar, con la foto guardada, lo que quedó por revisar o sin coincidencia en los
     * últimos días (p. ej. el estudio se registró en la app después de que llegaron las imágenes).
     *
     * @return array<string, int> conteo por estado final
     */
    public function retryPending(int $days): array
    {
        $counts = [];
        PacsStudy::query()
            ->whereIn('state', [PacsStudy::REVIEW, PacsStudy::UNMATCHED])
            ->whereNull('reviewed_at')
            ->where('study_date', '>=', now()->subDays($days)->toDateString())
            ->orderBy('id')
            ->each(function (PacsStudy $pacs) use (&$counts) {
                DB::transaction(fn () => $this->apply($pacs, $this->matcher->match(DicomStudyData::fromSnapshot($pacs))));
                $counts[$pacs->state] = ($counts[$pacs->state] ?? 0) + 1;
            });

        return $counts;
    }

    /** Aplica una decisión automática: estado, nota y ligas `auto` (las confirmadas no se tocan). */
    public function apply(PacsStudy $pacs, MatchResult $r): void
    {
        $pacs->fill([
            'state' => $r->state,
            'matched_by' => $r->matchedBy,
            'match_note' => mb_substr($r->note, 0, 191),
            'candidate_patient_id' => $r->patientId,
            'candidate_study_ids' => $r->candidateStudyIds ?: null,
            // Sede del estudio DICOM (código del Accession); null si no se pudo asegurar.
            'branch_id' => $r->branchId,
            'site_code' => $r->siteCode,
            'equipment_id' => $r->equipmentId,
        ])->save();

        $this->replaceLinks($pacs, $r->studyIds, $r->matchedBy ?? MatchResult::BY_PATIENT_ID, PacsStudyLink::AUTO, null);
    }

    // ── Decisiones del personal (bandeja de revisión) ────────────────────────

    /** Liga a los estudios escogidos (de un mismo paciente) y deja la decisión fija. */
    public function confirm(PacsStudy $pacs, array $studyIds, User $user, string $action = 'PACS_LINK_CONFIRMED'): void
    {
        DB::transaction(function () use ($pacs, $studyIds, $user, $action) {
            $studies = Study::whereKey($studyIds)->get(['id', 'patient_id', 'branch_id']);
            $before = $pacs->links()->pluck('study_id')->sort()->values()->all();
            $matchedBy = $action === 'PACS_LINK_CONFIRMED' ? ($pacs->matched_by ?? MatchResult::BY_MANUAL) : MatchResult::BY_MANUAL;

            $this->replaceLinks($pacs, $studies->pluck('id')->all(), $matchedBy, PacsStudyLink::CONFIRMED, $user->id);
            $pacs->fill([
                'state' => PacsStudy::LINKED,
                'matched_by' => $matchedBy,
                'candidate_patient_id' => $studies->first()?->patient_id,
                // Lo que decidió una persona manda: la sede es la del folio ligado.
                'branch_id' => $studies->first()?->branch_id ?? $pacs->branch_id,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit($action, $pacs, $user, $studies->first()?->patient_id, $studies->first()?->id,
                ['study_ids' => $before], ['study_ids' => $studies->pluck('id')->sort()->values()->all()]);
        });
    }

    /** No es de ningún estudio de la app (prueba, fantoma, otro centro): se quita de la bandeja y sin ligas. */
    public function discard(PacsStudy $pacs, User $user, string $reason): void
    {
        DB::transaction(function () use ($pacs, $user, $reason) {
            $before = $pacs->links()->pluck('study_id')->sort()->values()->all();
            $this->replaceLinks($pacs, [], MatchResult::BY_MANUAL, PacsStudyLink::CONFIRMED, $user->id);
            $pacs->fill([
                'state' => PacsStudy::IGNORED,
                'match_note' => mb_substr('Descartado: '.$reason, 0, 191),
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit('PACS_LINK_DISCARDED', $pacs, $user, $pacs->candidate_patient_id, null,
                ['study_ids' => $before], ['study_ids' => [], 'reason' => $reason]);
        });
    }

    /** Devuelve la decisión al comando: vuelve a emparejar desde la foto guardada. */
    public function reopen(PacsStudy $pacs, User $user): void
    {
        DB::transaction(function () use ($pacs, $user) {
            $before = $pacs->links()->pluck('study_id')->sort()->values()->all();
            $pacs->links()->update(['status' => PacsStudyLink::AUTO]);
            $pacs->fill(['reviewed_by' => null, 'reviewed_at' => null])->save();
            $this->apply($pacs, $this->matcher->match(DicomStudyData::fromSnapshot($pacs)));

            $this->audit('PACS_LINK_REOPENED', $pacs, $user, $pacs->candidate_patient_id, null,
                ['study_ids' => $before], ['study_ids' => $pacs->links()->pluck('study_id')->sort()->values()->all(), 'state' => $pacs->state]);
        });
    }

    /**
     * Deja exactamente esas ligas. Los estudios que ganan o pierden una liga recalculan su UID principal.
     *
     * @param  list<int>  $studyIds
     */
    private function replaceLinks(PacsStudy $pacs, array $studyIds, string $matchedBy, string $status, ?int $userId): void
    {
        $current = $pacs->links()->get();
        if ($status === PacsStudyLink::AUTO && $current->contains('status', PacsStudyLink::CONFIRMED)) {
            return; // una persona ya decidió sobre este estudio del PACS
        }

        $touched = [];
        foreach ($current as $link) {
            if (! in_array((int) $link->study_id, $studyIds, true)) {
                $link->delete();
                $touched[] = (int) $link->study_id;
            }
        }
        foreach ($studyIds as $studyId) {
            $link = $current->firstWhere('study_id', $studyId);
            if ($link) {
                $link->fill(['matched_by' => $matchedBy, 'status' => $status, 'linked_by' => $userId ?? $link->linked_by]);
                if ($link->isDirty()) {
                    $link->save();
                }
            } else {
                PacsStudyLink::create(['pacs_study_id' => $pacs->id, 'study_id' => $studyId,
                    'matched_by' => $matchedBy, 'status' => $status, 'linked_by' => $userId]);
                $touched[] = $studyId;
            }
        }

        foreach (array_unique($touched) as $studyId) {
            $this->syncPrimaryUid($studyId);
        }
    }

    /**
     * `studies.pacs_study_uid` = el UID ligado más antiguo. Un UID vinculado a mano que no viene del PACS
     * indexado (`linkPacsUid`) se respeta; uno que sí viene de aquí se quita cuando ya no hay liga.
     */
    public function syncPrimaryUid(int $studyId): void
    {
        $study = Study::find($studyId, ['id', 'pacs_study_uid']);
        if (! $study) {
            return;
        }
        $uids = PacsStudy::query()
            ->join('pacs_study_links', 'pacs_study_links.pacs_study_id', '=', 'pacs_studies.id')
            ->where('pacs_study_links.study_id', $studyId)
            ->orderBy('pacs_studies.study_date')->orderBy('pacs_studies.id')
            ->pluck('pacs_studies.study_instance_uid')->all();

        $current = $study->pacs_study_uid;
        $managed = $current !== null && PacsStudy::where('study_instance_uid', $current)->exists();
        $next = $current;
        if ($uids !== [] && ($current === null || ($managed && ! in_array($current, $uids, true)))) {
            $next = $uids[0];
        } elseif ($uids === [] && $managed) {
            $next = null;
        }

        if ($next !== $current) {
            Study::whereKey($studyId)->update(['pacs_study_uid' => $next]);
            \App\Support\ImagingScope::forgetUid($current, $next);
        }
    }

    private function audit(string $action, PacsStudy $pacs, User $user, ?int $patientId, ?int $studyId, array $old, array $new): void
    {
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $action,
            'description' => "Ligado PACS: estudio DICOM #{$pacs->id}",
            'patient_id' => $patientId,
            'study_id' => $studyId,
            'model_type' => PacsStudy::class,
            'model_id' => $pacs->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }
}
