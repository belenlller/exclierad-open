<?php

namespace App\Http\Controllers\Matriz2;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyAccessGrant;
use App\Models\User;
use App\Support\ReferrerImaging;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Matriz 2, renglón 15: conceder a otra cuenta acceso temporal a un estudio y revocarlo. El acceso vive en el
 * servidor (StudyAccessGrant), vence solo, se revoca en el acto y cada alta o baja queda en audit_log. Solo
 * agrega visibilidad: ver el estudio y sus imágenes (StudyPolicy::view, ImagingScope, ReferrerImaging); nunca
 * editar, firmar ni cobrar.
 *
 * Conceden: Administrador, Administrativo, Médico Radiólogo y Radiólogo Maestro, sobre estudios que ellos ven.
 * Reciben: cuentas activas del personal y médicos referentes; no la Dependencia (cuenta externa de convenio).
 */
class StudyAccessGrantController extends Controller
{
    public const GRANTER_ROLES = [UserRole::ADMIN, UserRole::ADMINISTRATIVO, UserRole::MEDICO, UserRole::RADIOLOGO_MAESTRO];

    /** Tope del acceso temporal: 30 días. */
    public const MAX_HOURS = 720;

    public static function canGrant(?User $user, Study $study): bool
    {
        return $user !== null && in_array($user->role, self::GRANTER_ROLES, true) && $user->can('view', $study);
    }

    public function index(Request $request, Study $study): JsonResponse
    {
        abort_unless(self::canGrant($request->user(), $study), 403);

        return response()->json([
            'grants' => StudyAccessGrant::with(['user:id,name,role', 'grantor:id,name', 'revoker:id,name'])
                ->where('study_id', $study->id)->latest('id')->limit(50)->get()
                ->map(fn (StudyAccessGrant $g) => $this->row($g))->values(),
            'users' => User::query()->where('active', true)->where('id', '!=', $request->user()->id)
                ->where('role', '!=', UserRole::DEPENDENCIA->value)->orderBy('name')->limit(500)->get(['id', 'name', 'role'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->label()])->values(),
            'max_hours' => self::MAX_HOURS,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, Study $study): JsonResponse
    {
        abort_unless(self::canGrant($request->user(), $study), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('active', true)],
            'hours' => ['required', 'integer', 'min:1', 'max:'.self::MAX_HOURS],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $grantee = User::findOrFail($data['user_id']);
        abort_if($grantee->id === $request->user()->id, 422, 'No se concede acceso a uno mismo.');
        abort_if($grantee->role === UserRole::DEPENDENCIA, 422, 'La cuenta de convenio no recibe accesos temporales.');

        $grant = StudyAccessGrant::create([
            'study_id' => $study->id,
            'user_id' => $grantee->id,
            'granted_by' => $request->user()->id,
            'reason' => isset($data['reason']) ? trim($data['reason']) : null,
            'expires_at' => Carbon::now()->addHours((int) $data['hours']),
        ]);
        $this->audit($request, $study, 'STUDY_ACCESS_GRANTED', "Acceso temporal al estudio #{$study->id} para {$grantee->name} hasta el "
            .$grant->expires_at->format('d-m-Y H:i').($grant->reason ? ": {$grant->reason}" : '.'), ['grant_id' => $grant->id, 'grantee_id' => $grantee->id]);

        return response()->json(['grant' => $this->row($grant->load(['user:id,name,role', 'grantor:id,name']))], 201);
    }

    public function revoke(Request $request, Study $study, StudyAccessGrant $grant): JsonResponse
    {
        abort_unless($grant->study_id === $study->id, 404);
        abort_unless(self::canGrant($request->user(), $study), 403);
        if ($grant->revoked_at === null) {
            $grant->forceFill(['revoked_at' => Carbon::now(), 'revoked_by' => $request->user()->id])->save();
            $this->audit($request, $study, 'STUDY_ACCESS_REVOKED', "Acceso temporal al estudio #{$study->id} de "
                .($grant->user?->name ?? 'otra cuenta').' revocado.', ['grant_id' => $grant->id, 'grantee_id' => $grant->user_id]);
        }

        return response()->json(['grant' => $this->row($grant->fresh(['user:id,name,role', 'grantor:id,name', 'revoker:id,name']))]);
    }

    /** GET /estudios-compartidos: los estudios a los que esta cuenta tiene acceso temporal vigente. */
    public function mine(Request $request): Response
    {
        $user = $request->user();
        $grants = StudyAccessGrant::active()->where('user_id', $user->id)
            ->with(['study.patient', 'study.studyTypes:id,name', 'study.branch:id,name', 'grantor:id,name'])
            ->orderBy('expires_at')->get();

        return Inertia::render('Matriz2/EstudiosCompartidos', [
            'grants' => $grants->map(fn (StudyAccessGrant $g) => [
                'id' => $g->id,
                'study_id' => $g->study_id,
                'patient' => Patient::lastFirst($g->study?->patient),
                'services' => $g->study?->studyTypes->pluck('name')->implode(', '),
                'branch' => $g->study?->branch?->name,
                'study_date' => $g->study?->study_date?->toIso8601String(),
                'expires_at' => $g->expires_at->toIso8601String(),
                'granted_by' => $g->grantor?->name,
                'reason' => $g->reason,
                'images_url' => $g->study && $g->study->pacsUids() !== [] ? $this->imagesUrl($user, $g->study) : null,
            ])->values(),
        ]);
    }

    private function imagesUrl(User $user, Study $study): ?string
    {
        if (Gate::forUser($user)->allows('ver-imagenes')) {
            return route('imagenes.ver', $study);
        }

        return ReferrerImaging::allowsStudy($user, $study) && \Illuminate\Support\Facades\Route::has('referente.imagenes.ver')
            ? route('referente.imagenes.ver', $study) : null;
    }

    /** @return array<string, mixed> */
    private function row(StudyAccessGrant $g): array
    {
        return [
            'id' => $g->id,
            'user' => ['id' => $g->user_id, 'name' => $g->user?->name, 'role' => $g->user?->role?->label()],
            'granted_by' => $g->grantor?->name,
            'reason' => $g->reason,
            'created_at' => $g->created_at?->toIso8601String(),
            'expires_at' => $g->expires_at->toIso8601String(),
            'revoked_at' => $g->revoked_at?->toIso8601String(),
            'revoked_by' => $g->revoker?->name,
            'active' => $g->isActive(),
        ];
    }

    private function audit(Request $request, Study $study, string $action, string $description, array $values): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'description' => $description,
            'new_values' => $values,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
