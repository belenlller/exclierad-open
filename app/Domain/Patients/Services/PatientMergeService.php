<?php

namespace App\Domain\Patients\Services;

use App\Domain\Patients\Contracts\PatientMergeParticipant;
use App\Domain\Patients\Contracts\SummarizesPatientMerge;
use App\Models\AuditLog;
use App\Models\PacsRelocation;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\PatientMergeItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Unificar = el expediente absorbido queda como ALIAS del que se conserva. Nada se borra.
 *
 * - Se reasigna SOLO la columna patient_id de los registros del alias (ni su contenido ni su
 *   updated_at): los documentos clínicos finalizados (NOM-004) no cambian, solo de expediente.
 * - Cada registro movido queda anotado en patient_merge_items; revertir regresa exactamente esa lista.
 * - Lo que cuelga de un estudio (interpretaciones, pagos, tokens del portal, imágenes) viaja con él:
 *   se anota como `derived` para el resumen, sin tocarlo.
 * - El PACS no se toca: los estudios con DICOM entran a la cola pacs_relocations (pendiente).
 * - Bitácora en audit_log (append-only) para ambos expedientes.
 */
class PatientMergeService
{
    /**
     * Tablas con patient_id que se reasignan. Valor = columna que, junto con patient_id, es única:
     * si el expediente final ya tiene ese vínculo, el del alias se omite (skipped) y se queda ahí.
     */
    public const DIRECT_TABLES = [
        'studies' => null,              // estudios y citas (una cita es un estudio AGENDADO)
        'clinical_notes' => null,
        'clinical_files' => null,
        'patient_allergies' => null,
        'patient_antecedents' => null,
        'prescriptions' => null,
        'consent_forms' => null,
        'nursing_kardexes' => null,
        'surgeries' => null,
        'bed_assignments' => null,
        'clients' => null,
        'patient_user_links' => 'patient_user_id',
        'user_pinned_patients' => 'user_id',
        // Hemodiálisis: esquemas recurrentes (sus sesiones y notas viajan con cada estudio).
        'dialysis_schedules' => null,
    ];

    public const LABELS = [
        'studies' => 'Estudios y citas',
        'clinical_notes' => 'Notas clínicas',
        'clinical_files' => 'Documentos adjuntos',
        'patient_allergies' => 'Alergias',
        'patient_antecedents' => 'Antecedentes',
        'prescriptions' => 'Recetas',
        'consent_forms' => 'Consentimientos',
        'nursing_kardexes' => 'Kárdex de enfermería',
        'surgeries' => 'Procedimientos',
        'bed_assignments' => 'Asignaciones de cama',
        'clients' => 'Datos de facturación',
        'patient_user_links' => 'Accesos al portal del paciente',
        'user_pinned_patients' => 'Seguimientos fijados por el personal',
        'dialysis_schedules' => 'Esquemas de hemodiálisis',
        // Viajan con su estudio.
        'interpretations' => 'Interpretaciones',
        'payments' => 'Pagos',
        'result_tokens' => 'Enlaces del portal',
        'study_images' => 'Imágenes DICOM',
    ];

    /** Validación de negocio: ni consigo mismo ni con un alias (en ningún sentido). */
    public function assertMergeable(Patient $source, Patient $target): void
    {
        if ($source->is($target)) {
            throw ValidationException::withMessages([
                'candidate_id' => 'No se puede unificar un expediente consigo mismo.',
            ]);
        }

        foreach ([$source, $target] as $patient) {
            if ($merge = $patient->activeMergeAsSource()) {
                throw ValidationException::withMessages([
                    'candidate_id' => "El expediente #{$patient->id} ya es alias del #{$merge->target_patient_id}: unifica con el expediente vigente.",
                ]);
            }
        }
    }

    /**
     * Resumen previo de lo que se movería del alias al final.
     *
     * @return array{moves: array, derived: array, pacs: int, warnings: array}
     */
    public function preview(Patient $source, Patient $target): array
    {
        $moves = [];
        $warnings = [];
        foreach (self::DIRECT_TABLES as $table => $uniqueWith) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $count = DB::table($table)->where('patient_id', $source->id)->count();
            if ($count === 0) {
                continue;
            }
            $skipped = $uniqueWith ? count($this->collisions($table, $uniqueWith, $source->id, $target->id)) : 0;
            $moves[] = ['table' => $table, 'label' => self::LABELS[$table], 'count' => $count - $skipped];
            if ($skipped > 0) {
                $warnings[] = "{$skipped} de «".self::LABELS[$table].'» ya existen en el expediente final: se quedan en el alias.';
            }
        }

        $studyIds = DB::table('studies')->where('patient_id', $source->id)->pluck('id')->all();
        $derived = [];
        foreach ($this->derivedIds($studyIds) as $table => $ids) {
            if ($ids !== []) {
                $derived[] = ['table' => $table, 'label' => self::LABELS[$table], 'count' => count($ids)];
            }
        }

        foreach ($this->participants() as $participant) {
            foreach ($participant->preview($source, $target) as $row) {
                $moves[] = $row;
            }
        }

        return [
            'moves' => $moves,
            'derived' => $derived,
            'pacs' => count($this->studiesWithDicom($studyIds)),
            'warnings' => $warnings,
        ];
    }

    /**
     * Unifica: $source queda como alias de $target.
     *
     * @param  array{score?: int, reasons?: array}|null  $match  puntaje con que se propuso (evidencia)
     */
    public function merge(Patient $source, Patient $target, User $by, string $reason, ?array $match = null): PatientMerge
    {
        $merge = DB::transaction(function () use ($source, $target, $by, $reason, $match) {
            // Revalida dentro de la transacción: dos personas pudieron unificar a la vez.
            $source = Patient::lockForUpdate()->findOrFail($source->id);
            $target = Patient::lockForUpdate()->findOrFail($target->id);
            $this->assertMergeable($source, $target);

            $merge = PatientMerge::create([
                'source_patient_id' => $source->id,
                'target_patient_id' => $target->id,
                'is_active' => true,
                'reason' => $reason,
                'score' => $match['score'] ?? null,
                'match_reasons' => $match['reasons'] ?? null,
                'source_snapshot' => [
                    'full_name' => $source->full_name,
                    'birth_date' => $source->birth_date?->toDateString(),
                    'phone_primary' => $source->phone_primary,
                    'phone_secondary' => $source->phone_secondary,
                    'email' => $source->email,
                    'curp' => $source->curp,
                ],
                'merged_by' => $by->id,
            ]);

            $summary = [];
            foreach (self::DIRECT_TABLES as $table => $uniqueWith) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $ids = DB::table($table)->where('patient_id', $source->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
                if ($ids === []) {
                    continue;
                }
                $skip = $uniqueWith ? $this->collisions($table, $uniqueWith, $source->id, $target->id) : [];
                $move = array_values(array_diff($ids, $skip));

                foreach (array_chunk($move, 500) as $chunk) {
                    DB::table($table)->whereIn('id', $chunk)->update(['patient_id' => $target->id]);
                }
                $merge->recordItems($table, $move);
                $merge->recordItems($table, $skip, PatientMergeItem::SKIPPED, 'El expediente final ya tenía este vínculo; se queda en el alias.');

                $summary[$table] = ['label' => self::LABELS[$table], 'moved' => count($move), 'skipped' => count($skip)];
            }

            $studyIds = $merge->pendingDirectIds('studies');
            foreach ($this->derivedIds($studyIds) as $table => $ids) {
                if ($ids !== []) {
                    $merge->recordItems($table, $ids, PatientMergeItem::DERIVED, 'Viaja con su estudio.');
                    $summary[$table] = ['label' => self::LABELS[$table], 'moved' => count($ids), 'skipped' => 0, 'derived' => true];
                }
            }

            foreach ($this->studiesWithDicom($studyIds) as $study) {
                PacsRelocation::create([
                    'patient_merge_id' => $merge->id,
                    'study_id' => $study->id,
                    'study_instance_uid' => $study->pacs_study_uid,
                    'from_patient_id' => $source->id,
                    'to_patient_id' => $target->id,
                    'direction' => 'merge',
                    'status' => PacsRelocation::PENDING,
                ]);
            }

            foreach ($this->participants() as $participant) {
                // Lo que aporta al resumen: su summary() si lo implementa (lo real, después de mover);
                // si no, su preview() tomado ANTES de mover (lo que mostró la ventana de unificar).
                $summarizes = $participant instanceof SummarizesPatientMerge;
                $rows = $summarizes ? [] : $participant->preview($source, $target);
                $participant->merge($merge, $source, $target);
                if ($summarizes) {
                    $rows = $participant->summary($merge, $source, $target);
                }
                $this->addParticipantRows($summary, $rows, $participant);
            }

            $merge->update(['summary' => $summary]);

            $this->audit($by, 'PATIENT_MERGE', $target->id, $merge,
                "Expediente #{$source->id} unificado en #{$target->id} (queda como alias). Motivo: {$reason}",
                ['source_patient_id' => $source->id],
                ['target_patient_id' => $target->id, 'summary' => $summary, 'score' => $merge->score]);
            $this->audit($by, 'PATIENT_MERGED_AS_ALIAS', $source->id, $merge,
                "Este expediente quedó como alias del #{$target->id}. Motivo: {$reason}",
                null,
                ['target_patient_id' => $target->id]);

            return $merge;
        });

        $this->syncSearch($source->fresh(), false);

        return $merge->fresh();
    }

    /** Revierte: regresa cada registro anotado a su expediente original y reactiva el alias. */
    public function revert(PatientMerge $merge, User $by, string $reason): PatientMerge
    {
        $merge = DB::transaction(function () use ($merge, $by, $reason) {
            $merge = PatientMerge::lockForUpdate()->findOrFail($merge->id);

            if (! $merge->is_active) {
                throw ValidationException::withMessages(['reason' => 'Esta unificación ya fue revertida.']);
            }
            // Orden inverso obligatorio: si el expediente final se unificó después en otro, primero
            // se revierte esa unificación (los registros están allá, no aquí).
            $later = PatientMerge::active()->where('source_patient_id', $merge->target_patient_id)->first();
            if ($later) {
                throw ValidationException::withMessages([
                    'reason' => "El expediente #{$merge->target_patient_id} se unificó después en #{$later->target_patient_id}: revierte primero esa unificación.",
                ]);
            }

            $summary = [];
            foreach (array_keys(self::DIRECT_TABLES) as $table) {
                $ids = $merge->pendingDirectIds($table);
                if ($ids === []) {
                    continue;
                }
                // Solo regresa lo que sigue en el expediente final (si alguien lo movió después, se
                // deja donde está y se anota).
                $back = [];
                foreach (array_chunk($ids, 500) as $chunk) {
                    $back = array_merge($back, DB::table($table)->whereIn('id', $chunk)
                        ->where('patient_id', $merge->target_patient_id)->pluck('id')->map(fn ($id) => (int) $id)->all());
                }
                foreach (array_chunk($back, 500) as $chunk) {
                    DB::table($table)->whereIn('id', $chunk)->update(['patient_id' => $merge->source_patient_id]);
                }
                $merge->markItemsReverted($table, $back);

                $missing = array_values(array_diff($ids, $back));
                foreach (array_chunk($missing, 500) as $chunk) {
                    $merge->items()->where('table_name', $table)->where('mode', PatientMergeItem::DIRECT)
                        ->whereIn('record_id', $chunk)
                        ->update(['note' => 'Al revertir ya no estaba en el expediente final; no se movió.']);
                }

                $summary[$table] = ['label' => self::LABELS[$table] ?? $table, 'returned' => count($back), 'not_found' => count($missing)];
            }

            foreach ($this->participants() as $participant) {
                $participant->revert($merge);
            }

            // PACS: lo pendiente se cancela; lo ya reubicado pide la reubicación inversa.
            foreach ($merge->pacsRelocations()->where('direction', 'merge')->get() as $relocation) {
                if ($relocation->status === PacsRelocation::PENDING) {
                    $relocation->update(['status' => PacsRelocation::CANCELLED, 'notes' => 'Cancelada: la unificación se revirtió antes de reubicar.']);
                } elseif ($relocation->status === PacsRelocation::DONE) {
                    PacsRelocation::create([
                        'patient_merge_id' => $merge->id,
                        'study_id' => $relocation->study_id,
                        'study_instance_uid' => $relocation->study_instance_uid,
                        'from_patient_id' => $merge->target_patient_id,
                        'to_patient_id' => $merge->source_patient_id,
                        'direction' => 'revert',
                        'status' => PacsRelocation::PENDING,
                    ]);
                }
            }

            $merge->update([
                'is_active' => null, // NULL, nunca false: el unique admite varios revertidos
                'reverted_at' => now(),
                'reverted_by' => $by->id,
                'revert_reason' => $reason,
            ]);

            $this->audit($by, 'PATIENT_MERGE_REVERT', $merge->target_patient_id, $merge,
                "Se revirtió la unificación del #{$merge->source_patient_id} en este expediente. Motivo: {$reason}",
                ['source_patient_id' => $merge->source_patient_id], ['summary' => $summary]);
            $this->audit($by, 'PATIENT_MERGE_REVERT', $merge->source_patient_id, $merge,
                "El expediente vuelve a estar vigente (se revirtió su unificación en #{$merge->target_patient_id}). Motivo: {$reason}",
                null, ['summary' => $summary]);

            return $merge;
        });

        $this->syncSearch($merge->source, true);

        return $merge->fresh();
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /** Ids del alias cuyo vínculo único ya existe en el expediente final. */
    private function collisions(string $table, string $uniqueWith, int $sourceId, int $targetId): array
    {
        return DB::table("{$table} as s")
            ->where('s.patient_id', $sourceId)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from("{$table} as t")
                ->where('t.patient_id', $targetId)
                ->whereColumn("t.{$uniqueWith}", "s.{$uniqueWith}"))
            ->pluck('s.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Lo que cuelga de los estudios (viaja con ellos).
     *
     * @return array<string, array<int, int>>
     */
    private function derivedIds(array $studyIds): array
    {
        $out = ['interpretations' => [], 'payments' => [], 'result_tokens' => [], 'study_images' => []];
        foreach (array_chunk($studyIds, 500) as $chunk) {
            $out['interpretations'] = array_merge($out['interpretations'], DB::table('interpretations')->whereIn('study_id', $chunk)->pluck('id')->all());
            $out['payments'] = array_merge($out['payments'], DB::table('payment_study')->whereIn('study_id', $chunk)->pluck('payment_id')->all());
            $out['result_tokens'] = array_merge($out['result_tokens'], DB::table('result_tokens')->whereIn('study_id', $chunk)->pluck('id')->all());
            $out['study_images'] = array_merge($out['study_images'], DB::table('study_images')->whereIn('study_id', $chunk)->pluck('id')->all());
        }

        // Un pago puede cubrir varios estudios: se anota una sola vez.
        return array_map(fn ($ids) => array_values(array_unique(array_map('intval', $ids))), $out);
    }

    /** Estudios con DICOM (UID del PACS o imágenes cargadas): entran a la cola de reubicación. */
    private function studiesWithDicom(array $studyIds): array
    {
        $out = [];
        foreach (array_chunk($studyIds, 500) as $chunk) {
            $withImages = DB::table('study_images')->whereIn('study_id', $chunk)->pluck('study_id')->all();
            $rows = DB::table('studies')->whereIn('id', $chunk)
                ->where(fn ($q) => $q->whereNotNull('pacs_study_uid')->orWhereIn('id', $withImages ?: [0]))
                ->orderBy('id')
                ->get(['id', 'pacs_study_uid']);
            $out = array_merge($out, $rows->all());
        }

        return $out;
    }

    /**
     * Renglones de un participante en el resumen (misma forma que los de las tablas propias). Un
     * renglón sin conteo no se anota; si la tabla ya está en el resumen, no la pisa.
     */
    private function addParticipantRows(array &$summary, array $rows, PatientMergeParticipant $participant): void
    {
        foreach ($rows as $row) {
            $count = (int) ($row['count'] ?? 0);
            if ($count <= 0 || empty($row['table'])) {
                continue;
            }
            $key = (string) $row['table'];
            for ($n = 2; isset($summary[$key]); $n++) {
                $key = "{$row['table']}#{$n}";
            }
            $summary[$key] = [
                'label' => (string) ($row['label'] ?? $row['table']),
                'moved' => $count,
                'skipped' => 0,
                'participant' => class_basename($participant),
            ];
        }
    }

    /** @return array<int, PatientMergeParticipant> */
    private function participants(): array
    {
        return array_map(fn (string $class) => app($class), (array) config('patient_merge.participants', []));
    }

    private function audit(User $by, string $action, int $patientId, PatientMerge $merge, string $description, ?array $old, ?array $new): void
    {
        AuditLog::create([
            'user_id' => $by->id,
            'action' => $action,
            'description' => $description,
            'patient_id' => $patientId,
            'model_type' => PatientMerge::class,
            'model_id' => $merge->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    /** El alias sale del índice del buscador; al revertir vuelve. Sin Scout configurado no bloquea. */
    private function syncSearch(?Patient $patient, bool $searchable): void
    {
        if (! $patient) {
            return;
        }
        try {
            $searchable ? $patient->searchable() : $patient->unsearchable();
        } catch (\Throwable $e) {
            Log::warning('No se pudo sincronizar el buscador tras unificar/revertir', ['patient_id' => $patient->id, 'error' => $e->getMessage()]);
        }
    }
}
