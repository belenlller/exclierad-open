<?php

namespace App\Domain\Informes;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\ReportGroup;
use App\Models\ReportGroupMember;
use App\Models\Study;
use App\Models\User;
use App\Services\DocumentSealService;
use App\Services\SealVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Combinar dos o más servicios (del mismo estudio, de otros estudios o de otras modalidades del mismo
 * paciente) bajo un solo informe, y dividirlos (matriz 2, renglones 14 y 25; casos oncológicos).
 *
 * - El informe se escribe, se firma y se versiona en el servicio principal. Los demás quedan como
 *   miembros: mientras estén combinados no se escribe en ellos por separado.
 * - Al aprobar el principal, cada miembro recibe su propia versión vigente y aprobada con el mismo
 *   contenido (combined_from_id apunta al informe firmado) y su sello. Así sigue habiendo una sola
 *   interpretación vigente por (estudio, servicio) y el PDF, el portal, HL7 y el PACS de cada
 *   estudio funcionan igual.
 * - Separar un servicio o deshacer la combinación no borra nada: lo ya firmado se conserva (NOM-004)
 *   y lo que siga se informa por separado. Todo queda en la bitácora.
 */
final class ReportGroups
{
    /** Grupo activo donde está este servicio, como principal o como miembro. */
    public static function activeFor(int $studyId, int $studyTypeId): ?ReportGroup
    {
        $asPrimary = ReportGroup::whereNull('dissolved_at')->where('primary_study_id', $studyId)
            ->where('primary_study_type_id', $studyTypeId)->first();
        if ($asPrimary) {
            return $asPrimary;
        }
        $member = ReportGroupMember::whereNull('removed_at')->where('study_id', $studyId)->where('study_type_id', $studyTypeId)
            ->whereHas('group', fn ($q) => $q->whereNull('dissolved_at'))->first();

        return $member?->group;
    }

    /** ¿Este servicio es miembro (no principal) de una combinación activa? Devuelve el grupo. */
    public static function memberGroup(int $studyId, int $studyTypeId): ?ReportGroup
    {
        $group = self::activeFor($studyId, $studyTypeId);

        return $group && ! ((int) $group->primary_study_id === $studyId && (int) $group->primary_study_type_id === $studyTypeId) ? $group : null;
    }

    /** Estudios cuyas imágenes clave caben en el informe de este servicio (el suyo y los combinados). */
    public static function studyIdsFor(int $studyId, int $studyTypeId): array
    {
        $group = self::activeFor($studyId, $studyTypeId);
        if (! $group) {
            return [$studyId];
        }

        return array_values(array_unique(array_map('intval', [$studyId, (int) $group->primary_study_id,
            ...$group->activeMembers()->pluck('study_id')->all()])));
    }

    /** Estudios del informe ya firmado (el principal y los que recibieron copia). */
    public static function studyIdsForInterpretation(Interpretation $interpretation): array
    {
        $ids = [(int) $interpretation->study_id];
        $source = $interpretation->combined_from_id ? Interpretation::find($interpretation->combined_from_id) : $interpretation;
        if ($source) {
            $ids[] = (int) $source->study_id;
            $ids = [...$ids, ...Interpretation::where('combined_from_id', $source->id)->pluck('study_id')->map(fn ($i) => (int) $i)->all()];
        }
        $group = self::activeFor((int) $interpretation->study_id, (int) $interpretation->study_type_id);
        if ($group) {
            $ids = [...$ids, (int) $group->primary_study_id, ...$group->activeMembers()->pluck('study_id')->map(fn ($i) => (int) $i)->all()];
        }

        return array_values(array_unique($ids));
    }

    /**
     * Combina: el primer par es el principal. Todos del mismo paciente, cada servicio de su estudio, sin
     * informe aprobado y fuera de otra combinación activa.
     *
     * @param  list<array{study_id: int, study_type_id: int}>  $members
     */
    public static function combine(User $user, array $primary, array $members, Request $request): ReportGroup
    {
        $pairs = collect([$primary, ...$members])->map(fn ($p) => ['study_id' => (int) $p['study_id'], 'study_type_id' => (int) $p['study_type_id']]);
        if ($pairs->unique(fn ($p) => $p['study_id'].'-'.$p['study_type_id'])->count() !== $pairs->count() || $pairs->count() < 2) {
            throw ValidationException::withMessages(['members' => 'Elige al menos dos servicios distintos.']);
        }

        return DB::transaction(function () use ($user, $pairs, $request) {
            $studies = Study::whereIn('id', $pairs->pluck('study_id'))->lockForUpdate()->get()->keyBy('id');
            $patientIds = $studies->pluck('patient_id')->unique();
            if ($studies->count() !== $pairs->pluck('study_id')->unique()->count() || $patientIds->count() !== 1) {
                throw ValidationException::withMessages(['members' => 'Solo se combinan estudios del mismo paciente.']);
            }
            foreach ($pairs as $p) {
                $study = $studies[$p['study_id']];
                if (! \App\Support\Informes\StudyScope::allows($user, $study)) {
                    abort(404);
                }
                if (in_array($study->status, [StudyStatus::CANCELADO, StudyStatus::AGENDADO], true)) {
                    throw ValidationException::withMessages(['members' => "El folio #{$study->id} está cancelado o aún no se registra."]);
                }
                if (! $study->studyTypes()->whereKey($p['study_type_id'])->exists()) {
                    throw ValidationException::withMessages(['members' => "El servicio no pertenece al folio #{$study->id}."]);
                }
                if (self::activeFor($p['study_id'], $p['study_type_id'])) {
                    throw ValidationException::withMessages(['members' => "Un servicio del folio #{$study->id} ya está en otra combinación: sepáralo primero."]);
                }
                $approved = Interpretation::where('study_id', $p['study_id'])->where('study_type_id', $p['study_type_id'])
                    ->where('kind', 'oficial')->where('is_current', true)->where('status', StudyStatus::APROBADO->value)->exists();
                if ($approved) {
                    throw ValidationException::withMessages(['members' => "El informe de un servicio del folio #{$study->id} ya está firmado: no se combina."]);
                }
            }

            $first = $pairs->first();
            $group = ReportGroup::create([
                'patient_id' => $patientIds->first(), 'primary_study_id' => $first['study_id'],
                'primary_study_type_id' => $first['study_type_id'], 'created_by' => $user->id,
            ]);
            foreach ($pairs->slice(1) as $p) {
                $group->members()->create($p + ['added_by' => $user->id]);
            }
            self::audit($request, $user, $group, 'REPORT_GROUP_CREATED', 'Estudios combinados bajo un mismo informe', [
                'primary' => $first, 'members' => $pairs->slice(1)->values()->all(),
            ]);

            return $group;
        });
    }

    /** Separa un servicio de la combinación. Si solo queda el principal, la combinación se deshace. */
    public static function removeMember(User $user, ReportGroup $group, int $studyId, int $studyTypeId, Request $request): void
    {
        DB::transaction(function () use ($user, $group, $studyId, $studyTypeId, $request) {
            $member = $group->activeMembers()->where('study_id', $studyId)->where('study_type_id', $studyTypeId)->lockForUpdate()->first();
            if (! $member) {
                throw ValidationException::withMessages(['member' => 'Ese servicio no está en la combinación.']);
            }
            $member->update(['removed_at' => now(), 'removed_by' => $user->id]);
            self::audit($request, $user, $group, 'REPORT_GROUP_MEMBER_REMOVED', "Folio #{$studyId} separado del informe combinado",
                ['study_id' => $studyId, 'study_type_id' => $studyTypeId]);
            if (! $group->activeMembers()->exists()) {
                self::dissolve($user, $group, $request);
            }
        });
    }

    public static function dissolve(User $user, ReportGroup $group, Request $request): void
    {
        if ($group->dissolved_at) {
            return;
        }
        $group->update(['dissolved_at' => now(), 'dissolved_by' => $user->id]);
        self::audit($request, $user, $group, 'REPORT_GROUP_DISSOLVED', 'Combinación deshecha: cada servicio se informa por separado', []);
    }

    /**
     * Tras aprobar el informe principal: cada miembro activo recibe su versión vigente y aprobada con el
     * mismo contenido, sellada, y su estudio avanza a APROBADO si ya no le falta ningún servicio.
     * Corre dentro de la transacción de la aprobación.
     */
    public static function propagateApproval(Interpretation $approved, User $user, Request $request): void
    {
        $group = ReportGroup::whereNull('dissolved_at')->where('primary_study_id', $approved->study_id)
            ->where('primary_study_type_id', $approved->study_type_id)->first();
        if (! $group) {
            return;
        }
        foreach ($group->activeMembers()->get() as $member) {
            $existing = Interpretation::where('study_id', $member->study_id)->where('study_type_id', $member->study_type_id)
                ->where('kind', 'oficial')->where('is_current', true)->lockForUpdate()->first();
            $version = $existing ? $existing->version + 1
                : (int) Interpretation::where('study_id', $member->study_id)->where('study_type_id', $member->study_type_id)->where('kind', 'oficial')->max('version') + 1;
            $existing?->update(['is_current' => null]);

            $copy = Interpretation::create([
                'study_id' => $member->study_id, 'study_type_id' => $member->study_type_id, 'user_id' => $approved->user_id,
                'text' => $approved->text, 'tecnica' => $approved->tecnica, 'impresion' => $approved->impresion,
                'diagnoses' => $approved->diagnoses, 'kind' => 'oficial', 'is_current' => true, 'version' => $version,
                'status' => StudyStatus::APROBADO->value, 'approved_at' => $approved->approved_at, 'approved_by' => $approved->approved_by,
            ]);
            $copy->forceFill(['combined_from_id' => $approved->id])->save();
            app(DocumentSealService::class)->seal($copy, app(SealVerifier::class)->payloadFor($copy));

            $study = Study::with(['studyTypes', 'interpretations' => fn ($q) => $q->where('kind', '!=', 'practica')->where('is_current', true)->with('studyType')])
                ->find($member->study_id);
            $required = $study->reportTypes()->pluck('id');
            $done = $study->interpretations->where('status', StudyStatus::APROBADO->value)->pluck('study_type_id');
            if ($required->isNotEmpty() && $required->diff($done)->isEmpty()
                && ! in_array($study->status, [StudyStatus::ENTREGADO, StudyStatus::CANCELADO], true)) {
                $study->update(['status' => StudyStatus::APROBADO]);
            }
            AuditLog::create([
                'user_id' => $user->id, 'action' => 'REPORT_GROUP_APPROVED_COPY',
                'description' => "Informe combinado del folio #{$approved->study_id} firmado también para el folio #{$member->study_id}",
                'patient_id' => $study->patient_id, 'study_id' => $study->id,
                'model_type' => Interpretation::class, 'model_id' => $copy->id,
                'new_values' => ['combined_from_id' => $approved->id, 'version' => $version, 'report_group_id' => $group->id],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }
    }

    /** Lo que muestra la pantalla y el impreso: principal y miembros activos con folio y servicio. */
    public static function describe(ReportGroup $group): array
    {
        $group->loadMissing(['primaryStudy:id,study_date', 'primaryStudyType:id,name', 'activeMembers.study:id,study_date', 'activeMembers.studyType:id,name']);
        $row = fn ($studyId, $study, $type) => ['study_id' => (int) $studyId, 'study_type_id' => (int) $type?->id,
            'folio' => '#'.$studyId, 'service' => $type?->name, 'date' => $study?->study_date?->toDateString()];

        return [
            'id' => $group->id,
            'primary' => $row($group->primary_study_id, $group->primaryStudy, $group->primaryStudyType),
            'members' => $group->activeMembers->map(fn (ReportGroupMember $m) => $row($m->study_id, $m->study, $m->studyType))->values()->all(),
            'created_at' => $group->created_at?->toIso8601String(),
        ];
    }

    /** Servicios combinados con este informe, para imprimir «Informe combinado con…». @return list<string> */
    public static function printLines(Interpretation $interpretation): array
    {
        $source = $interpretation->combined_from_id ? Interpretation::with('studyType:id,name')->find($interpretation->combined_from_id) : $interpretation;
        $lines = collect();
        if ($source && $source->id !== $interpretation->id) {
            $lines->push("Folio #{$source->study_id} · {$source->studyType?->name}");
        }
        foreach (Interpretation::with('studyType:id,name')->where('combined_from_id', $source?->id ?? 0)->where('id', '!=', $interpretation->id)->get() as $copy) {
            $lines->push("Folio #{$copy->study_id} · {$copy->studyType?->name}");
        }
        if ($lines->isEmpty() && (int) $interpretation->status !== StudyStatus::APROBADO->value) {
            // Borrador del principal: todavía no hay copias; se listan los miembros activos.
            $group = self::activeFor((int) $interpretation->study_id, (int) $interpretation->study_type_id);
            foreach ($group?->activeMembers()->with('studyType:id,name')->get() ?? [] as $m) {
                $lines->push("Folio #{$m->study_id} · {$m->studyType?->name}");
            }
        }

        return $lines->unique()->values()->all();
    }

    private static function audit(Request $request, User $user, ReportGroup $group, string $action, string $description, array $values): void
    {
        AuditLog::create([
            'user_id' => $user->id, 'action' => $action, 'description' => $description,
            'patient_id' => $group->patient_id, 'study_id' => $group->primary_study_id,
            'model_type' => ReportGroup::class, 'model_id' => $group->id,
            'new_values' => $values + ['report_group_id' => $group->id],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}
