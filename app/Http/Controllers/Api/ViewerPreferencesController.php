<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Pacs\Viewer\ViewerStudy;
use App\Enums\StudyStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use App\Models\ViewerPreference;
use App\Support\ImagingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Lo que pide la extensión de la segunda matriz (public/ohif/exclie/visor-m2.js):
 *  - ajustes del visor y preferencias de disposición y monitor de quien lo usa (renglones 19, 28 y 34);
 *  - la línea de tiempo de estudios del paciente con imágenes (renglón 29).
 * Solo personal con `ver-imagenes`. Cada quien lee y cambia solo sus preferencias. El interruptor «sin
 * compresión con pérdida» lo cambia solo el administrador (`es-admin`) y queda en la bitácora.
 */
class ViewerPreferencesController extends Controller
{
    /** Ajuste de la instalación: el visor nunca recibe cuadros con compresión con pérdida (renglón 28). */
    public const LOSSLESS_SETTING = 'viewer_lossless_only';

    private const SCOPE = 'regex:/^(\*|[A-Z]{2,4})$/';

    /** Modalidades con preferencias por persona (las DICOM son unas 40). */
    private const MAX_SCOPES = 64;

    public static function losslessOnly(): bool
    {
        return (bool) Setting::get(self::LOSSLESS_SETTING, false);
    }

    /** GET /api/viewer/settings: ajustes de la instalación y preferencias del usuario. */
    public function settings(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('ver-imagenes'), 403);
        $prefs = ViewerPreference::query()->where('user_id', $request->user()->id)->get()
            ->mapWithKeys(fn (ViewerPreference $p) => [$p->scope => ['layout' => $p->layout, 'screen' => $p->screen, 'learn' => $p->learn]]);

        return response()->json([
            'lossless_only' => self::losslessOnly(),
            'preferences' => (object) $prefs->all(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** PUT /api/viewer/preferences/{scope}: guarda la disposición, el monitor o el aprendizaje de una modalidad. */
    public function save(Request $request, string $scope): JsonResponse
    {
        abort_unless(Gate::allows('ver-imagenes'), 403);
        validator(['scope' => $scope], ['scope' => ['required', self::SCOPE]])->validate();
        $data = $request->validate([
            'layout' => ['sometimes', 'nullable', 'array'],
            'layout.protocol_id' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9@\/._-]+$/'],
            'layout.stage' => ['nullable', 'integer', 'min:0', 'max:20'],
            'layout.rows' => ['nullable', 'integer', 'min:1', 'max:4'],
            'layout.columns' => ['nullable', 'integer', 'min:1', 'max:4'],
            'screen' => ['sometimes', 'nullable', 'array'],
            'screen.label' => ['nullable', 'string', 'max:80'],
            'screen.left' => ['required_with:screen', 'integer', 'between:-20000,20000'],
            'screen.top' => ['required_with:screen', 'integer', 'between:-20000,20000'],
            'screen.width' => ['required_with:screen', 'integer', 'between:200,20000'],
            'screen.height' => ['required_with:screen', 'integer', 'between:200,20000'],
            'learn' => ['sometimes', 'boolean'],
        ]);
        $pref = ViewerPreference::firstOrNew(['user_id' => $request->user()->id, 'scope' => $scope]);
        // Una fila por modalidad: con un tope por persona, nadie llena la tabla con alcances inventados (las cuentas
        // del demo público las comparten visitantes anónimos).
        abort_if(! $pref->exists && ViewerPreference::query()->where('user_id', $request->user()->id)->count() >= self::MAX_SCOPES, 422,
            'Ya hay preferencias guardadas para demasiadas modalidades.');
        if (array_key_exists('layout', $data)) {
            $pref->layout = $data['layout'] === null ? null : array_intersect_key($data['layout'], array_flip(['protocol_id', 'stage', 'rows', 'columns']));
        }
        if (array_key_exists('screen', $data)) {
            $pref->screen = $data['screen'] === null ? null : array_intersect_key($data['screen'], array_flip(['label', 'left', 'top', 'width', 'height']));
        }
        if (array_key_exists('learn', $data)) {
            $pref->learn = (bool) $data['learn'];
        }
        $pref->save();

        return response()->json(['scope' => $scope, 'layout' => $pref->layout, 'screen' => $pref->screen, 'learn' => $pref->learn]);
    }

    /** DELETE /api/viewer/preferences/{scope}: olvida lo aprendido para esa modalidad. */
    public function forget(Request $request, string $scope): JsonResponse
    {
        abort_unless(Gate::allows('ver-imagenes'), 403);
        validator(['scope' => $scope], ['scope' => ['required', self::SCOPE]])->validate();
        ViewerPreference::query()->where('user_id', $request->user()->id)->where('scope', $scope)->delete();

        return response()->json(['scope' => $scope, 'deleted' => true]);
    }

    /**
     * GET /api/viewer/timeline?study=: todos los estudios con imágenes del paciente del estudio abierto, del más
     * viejo al más reciente, de los que el usuario puede ver. Marca el actual y dice si tiene informe firmado.
     */
    public function timeline(Request $request): JsonResponse
    {
        $study = ViewerStudy::resolve((string) $request->query('study'));
        abort_if($study === null, 404, 'Estudio no válido.');
        abort_unless($study->allows($request->user()), 403, 'No autorizado para este estudio.');
        $app = $study->firstStudy();
        if ($app === null || ! $app->patient_id) {
            return response()->json(['entries' => [], 'patient' => false], 200, ['Cache-Control' => 'no-store']);
        }
        $user = $request->user();
        $uids = PacsStudy::uidsForPatient($app->patient_id)->all();
        $entries = PacsStudy::query()->whereIn('study_instance_uid', $uids)->get()
            ->filter(fn (PacsStudy $p) => ImagingScope::allowsUid($user, $p->study_instance_uid))
            ->map(function (PacsStudy $p) use ($study) {
                $appIds = Study::withPacsUid($p->study_instance_uid)->pluck('id');
                $signed = $appIds->isNotEmpty() && Interpretation::query()->whereIn('study_id', $appIds)->where('is_current', true)
                    ->where(fn ($q) => $q->where('status', StudyStatus::APROBADO->value)->orWhereNotNull('approved_at'))->exists();

                return [
                    'study_uid' => $p->study_instance_uid,
                    'date' => $p->study_date ? (is_string($p->study_date) ? $p->study_date : $p->study_date->format('Y-m-d')) : null,
                    'modalities' => array_values(array_diff($p->modalityList(), ['SR', 'PR', 'KO'])),
                    'description' => $p->description,
                    'images' => (int) $p->instances_count,
                    'current' => $p->study_instance_uid === $study->uid,
                    'signed_report' => $signed,
                ];
            })
            ->sortBy(fn ($e) => ($e['date'] ?? '').'|'.$e['study_uid'])->values();

        return response()->json(['entries' => $entries, 'patient' => true], 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /configuracion/visor: el interruptor del administrador (renglón 28). */
    public function adminShow(): JsonResponse
    {
        return response()->json(['lossless_only' => self::losslessOnly()], 200, ['Cache-Control' => 'no-store']);
    }

    /** PUT /configuracion/visor: el administrador enciende o apaga «sin compresión con pérdida». */
    public function adminUpdate(Request $request): JsonResponse
    {
        $data = $request->validate(['lossless_only' => ['required', 'boolean']]);
        $before = self::losslessOnly();
        $after = (bool) $data['lossless_only'];
        Setting::set(self::LOSSLESS_SETTING, $after);
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'VIEWER_SETTINGS_CHANGED',
            'description' => $after ? 'Visor: todos los estudios sin compresión con pérdida' : 'Visor: se permite la compresión configurada',
            'old_values' => ['lossless_only' => $before],
            'new_values' => ['lossless_only' => $after],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['lossless_only' => $after]);
    }
}
