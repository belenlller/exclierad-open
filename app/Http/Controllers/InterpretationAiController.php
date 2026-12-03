<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Exceptions\LocalDictationAudioException;
use App\Domain\Ai\Exceptions\LocalDictationUnavailableException;
use App\Domain\Ai\Exceptions\NoDictationException;
use App\Domain\Ai\Services\DictationGrounding;
use App\Domain\Ai\Services\LocalAudioConverter;
use App\Domain\Ai\Services\LocalDictationService;
use App\Domain\Ai\Services\RadiologyDictationService;
use App\Domain\Ai\Services\ResidentChatService;
use App\Domain\Ai\Services\SpeechPresence;
use App\Domain\Clinical\Services\MedGemmaService;
use App\Models\AuditLog;
use App\Models\Study;
use App\Models\StudyAiAnalysis;
use App\Models\StudyImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Endpoints de IA del módulo de Interpretaciones (dictado por voz, apoyo de interpretación con
 * imagen/MedGemma, residente/asistente). Devuelven JSON (los consume el front por fetch). El saldo
 * de créditos se valida con el middleware 'ai.balance' (el dictado local no consume créditos y lo
 * salta: 'ai.balance:dictation'). Ninguno PERSISTE la interpretación: solo devuelven
 * borradores/sugerencias que el médico confirma (inmutabilidad NOM-004).
 */
class InterpretationAiController extends Controller
{
    private const MSG_IMAGE_GONE = 'La imagen del estudio ya no existe.';

    /**
     * Dictado por voz → texto de interpretación (el médico lo edita y guarda aparte).
     *
     * Sin dictado no se llena nada (2026-11-20: un tono devolvió un informe completo de otro estudio).
     * Capas: 1) ¿hay voz en el audio? (SpeechPresence, antes de mandarlo a la nube); 2) ¿la transcripción
     * trae palabras dictadas? (DictationGrounding); 3) la instrucción del modelo solo separa, nunca
     * completa; 4) lo que devuelve se valida contra la transcripción. El tipo de estudio sale del estudio
     * abierto (study_id / study_type_id), con la misma autorización que para verlo.
     */
    public function dictate(
        Request $request,
        RadiologyDictationService $svc,
        LocalDictationService $local,
        DictationGrounding $grounding,
        LocalAudioConverter $converter,
        SpeechPresence $speech,
    ): JsonResponse {
        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:25600'], // 25 MB
            'study_id' => ['nullable', 'integer', 'exists:studies,id'],
            'study_type_id' => ['nullable', 'integer', 'exists:study_types,id'],
        ]);

        $file = $request->file('audio');
        $user = Auth::user();
        $studyType = $this->dictationStudyType($validated);

        // DICTATION_PROVIDER=local: whisper.cpp en el mismo servidor. Sin créditos y sin nube.
        if (LocalDictationService::enabled()) {
            return $this->dictateLocally($request, $file, $local);
        }

        // 1) ¿Hay voz? Un tono, unos pitidos, ruido o silencio no se mandan a transcribir (ni se cobran).
        if (! $this->audioMayHaveSpeech($file, $converter, $speech)) {
            return $this->noDictation('audio');
        }

        // 2) Transcripción del audio (Gemini multimodal).
        try {
            $result = $svc->transcribe(
                audioBase64: base64_encode((string) file_get_contents($file->getRealPath())),
                mime: $this->audioMime($file),
                userId: $user?->id,
                branchId: $user?->branch_id,
            );
        } catch (AiProviderException $e) {
            // El detalle del proveedor solo va al log.
            Log::warning('Dictado: la transcripción falló', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'No se pudo transcribir el dictado. Intenta de nuevo.'], 422);
        }

        // 3) Sin palabras dictadas (vacío, «sin voz», muletillas, descripción del audio): no se estructura.
        if (! $grounding->hasDictation($result['text'])) {
            return $this->noDictation('transcripcion', $result['text']);
        }

        // 4) Separa el texto en secciones (Claude Opus o Gemini) y lo valida contra la transcripción. Si
        //    el proveedor falla, NO se pierde el dictado: se devuelve el texto crudo para colocarlo a mano.
        try {
            $structured = $svc->structure($result['text'], $user?->id, $user?->branch_id, $studyType);
            $result['structured'] = $structured['structured'];
            $result['balance'] = $structured['balance'];
        } catch (NoDictationException $e) {
            return $this->noDictation($e->stage, $result['text']);
        } catch (AiProviderException $e) {
            Log::warning('Dictado: la separación en secciones falló', ['error' => $e->getMessage()]);
            $result['structured'] = null;
            $result['structure_error'] = 'No se pudo separar el dictado en secciones; se devolvió el texto completo.';
        }

        return response()->json($result);
    }

    /**
     * Tipo del estudio abierto, para dárselo al modelo como contexto. Pide poder ver el estudio
     * (StudyPolicy::view): un técnico de otra sede no lee el tipo de un estudio ajeno por aquí.
     */
    private function dictationStudyType(array $validated): ?string
    {
        if (empty($validated['study_id'])) {
            return null;
        }

        $study = Study::with('studyTypes:id,name')->findOrFail((int) $validated['study_id']);
        $this->authorize('view', $study);

        if (! empty($validated['study_type_id'])) {
            $type = $study->studyTypes->firstWhere('id', (int) $validated['study_type_id']);
            abort_unless($type !== null, 422, 'El tipo de estudio no pertenece al estudio abierto.');

            return $type->name;
        }

        return $study->studyTypes->pluck('name')->join(', ') ?: null;
    }

    /**
     * ¿Puede haber voz? Sin ffmpeg o con un audio que ffmpeg no lee no se bloquea: siguen la revisión
     * de la transcripción y la de la salida.
     */
    private function audioMayHaveSpeech(UploadedFile $file, LocalAudioConverter $converter, SpeechPresence $speech): bool
    {
        try {
            $pcm = $converter->pcm($file->getRealPath(), SpeechPresence::MAX_SECONDS);
        } catch (LocalDictationUnavailableException $e) {
            Log::notice('Dictado: sin ffmpeg no se revisó si el audio trae voz', ['error' => $e->getMessage()]);

            return true;
        } catch (LocalDictationAudioException) {
            return true;
        }

        $analysis = $speech->analyze($pcm);
        if (! $analysis['speech']) {
            Log::info('Dictado: el audio no trae voz', ['analysis' => $analysis]);
        }

        return $analysis['speech'];
    }

    /** 422 sin campos: la pantalla avisa y no llena nada. Al log, la etapa y el largo; nunca el texto. */
    private function noDictation(string $stage, string $transcription = ''): JsonResponse
    {
        Log::info('Dictado sin contenido: no se estructuró', ['stage' => $stage, 'chars' => mb_strlen($transcription)]);

        return response()->json(['error' => NoDictationException::MESSAGE, 'reason' => 'no_dictation'], 422);
    }

    /**
     * Dictado en vivo (proveedor local): el navegador manda fragmentos de hasta 30 s, cortados en las
     * pausas, y va mostrando el texto mientras el médico dicta. Un fragmento en silencio no es error:
     * devuelve texto vacío. Si whisper.cpp no responde, 503 y NO se cae a la nube.
     */
    public function dictateSegment(Request $request, LocalDictationService $local): JsonResponse
    {
        abort_unless(LocalDictationService::enabled(), 404);

        $validated = $request->validate([
            'audio' => ['required', 'file', 'max:5120'], // 5 MB; 30 s de opus pesan ~200 KB
            'segment' => ['required', 'integer', 'min:0', 'max:9999'],
            'dictation' => ['required', 'uuid'],
        ]);
        $file = $request->file('audio');
        $context = ['mode' => 'segment', 'dictation' => $validated['dictation'], 'segment' => (int) $validated['segment']];

        try {
            $result = $local->transcribe($file->getRealPath(), LocalDictationService::SEGMENT_MAX_SECONDS);
        } catch (LocalDictationUnavailableException|LocalDictationAudioException $e) {
            return $this->localDictationFailed($request, $file, $e, $context);
        }

        $this->auditLocalDictation($request, $file, 'DICTATION_LOCAL', 'Fragmento de dictado transcrito en el servidor local (whisper.cpp). No se guarda audio ni texto.', $context + [
            'seconds' => $result['seconds'],
            'response_ms' => $result['response_ms'],
            'chars' => mb_strlen($result['text']),
        ]);

        return response()->json(['segment' => $context['segment'], 'text' => $result['text']]);
    }

    /** Dictado en vivo: separa el texto completo (los fragmentos ya unidos) por comandos de voz. Sin audio. */
    public function dictateStructure(Request $request, LocalDictationService $local): JsonResponse
    {
        abort_unless(LocalDictationService::enabled(), 404);

        $validated = $request->validate(['text' => ['required', 'string', 'max:30000']]);

        return response()->json(['structured' => $local->structure($validated['text']), 'provider' => 'local']);
    }

    /**
     * Dictado local de una sola subida (sin fragmentos): transcribe y separa por comandos de voz. La
     * pantalla usa el dictado en vivo; esto queda para clientes que suban la grabación completa.
     */
    private function dictateLocally(Request $request, UploadedFile $file, LocalDictationService $local): JsonResponse
    {
        try {
            $result = $local->transcribe($file->getRealPath(), LocalDictationService::MAX_SECONDS);
        } catch (LocalDictationUnavailableException|LocalDictationAudioException $e) {
            return $this->localDictationFailed($request, $file, $e, ['mode' => 'single']);
        }

        $structured = $local->structure($result['text']);
        $this->auditLocalDictation($request, $file, 'DICTATION_LOCAL', 'Dictado transcrito en el servidor local (whisper.cpp). No se guarda audio ni texto.', [
            'mode' => 'single',
            'seconds' => $result['seconds'],
            'response_ms' => $result['response_ms'],
            'chars' => mb_strlen($result['text']),
            'sections' => array_keys(array_filter([
                'tecnica' => $structured['tecnica'] !== '',
                'hallazgos' => $structured['hallazgos'] !== '',
                'impresion' => $structured['impresion'] !== '',
            ])),
        ]);

        if ($result['text'] === '') {
            return response()->json(['error' => 'No se detectó voz en la grabación. Intenta de nuevo, más cerca del micrófono.'], 422);
        }

        return response()->json([
            'text' => $result['text'],
            'structured' => $structured,
            'provider' => 'local',
        ]);
    }

    /** 503 si el servicio local no está; 422 si ese audio no se pudo leer. Nunca cae a la nube. */
    private function localDictationFailed(Request $request, UploadedFile $file, \Throwable $e, array $context): JsonResponse
    {
        $unavailable = $e instanceof LocalDictationUnavailableException;
        if ($unavailable) {
            Log::warning('Dictado local no disponible', ['error' => $e->getMessage()]);
        }
        $this->auditLocalDictation($request, $file, 'DICTATION_LOCAL_FAILED',
            $unavailable ? 'El servicio de dictado local no respondió.' : 'El audio del dictado no se pudo leer.',
            $context + ['reason' => $unavailable ? 'unavailable' : 'audio'],
        );

        return $unavailable
            ? response()->json([
                'error' => 'El dictado local no está disponible en este momento. Escribe la interpretación o avisa '
                    .'a sistemas. El audio no se envió a ningún servicio externo.',
            ], 503)
            : response()->json(['error' => $e->getMessage()], 422);
    }

    /** Bitácora del dictado local: la acción y sus medidas, nunca el audio ni el texto. */
    private function auditLocalDictation(Request $request, UploadedFile $file, string $action, string $description, array $values): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $description,
            'new_values' => ['provider' => 'local', 'audio_bytes' => (int) $file->getSize()] + $values,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * Normaliza el MIME a uno de AUDIO: el navegador graba webm y PHP a veces lo detecta como
     * 'video/webm', que Gemini rechaza para entender audio. Mapea los contenedores comunes a audio/*.
     */
    private function audioMime(UploadedFile $file): string
    {
        $detected = $file->getMimeType() ?: 'audio/webm';

        return match (true) {
            str_contains($detected, 'webm') => 'audio/webm',
            str_contains($detected, 'ogg') => 'audio/ogg',
            str_contains($detected, 'mp4'), str_contains($detected, 'm4a'), str_contains($detected, 'aac') => 'audio/mp4',
            str_starts_with($detected, 'audio/') => $detected,
            default => 'audio/webm',
        };
    }

    /**
     * Residente / asistente clínico: chat sobre el histórico del paciente del estudio. Pide poder ver el
     * estudio y sus resultados (StudyPolicy::viewResults) ANTES de llamar al servicio: el resumen lleva datos
     * del paciente e interpretaciones, y nada de eso sale hacia el modelo sin esa comprobación. El
     * servicio aplica la misma regla a cada estudio previo que entra al contexto. Con el interruptor
     * `residente_ia_enabled` apagado la ruta responde 404 (middleware `feature.residente`).
     */
    public function residentChat(Request $request, ResidentChatService $svc): JsonResponse
    {
        $validated = $request->validate([
            'study_id' => ['required', 'integer', 'exists:studies,id'],
            'message' => ['required', 'string', 'max:2000'],
            'history' => ['nullable', 'array'],
            'history.*.role' => ['nullable', 'string'],
            'history.*.text' => ['nullable', 'string'],
        ]);

        $this->authorize('viewResults', Study::findOrFail((int) $validated['study_id']));

        $user = Auth::user();

        try {
            $result = $svc->chat(
                studyId: (int) $validated['study_id'],
                message: $validated['message'],
                history: $validated['history'] ?? [],
                userId: $user?->id,
                branchId: $user?->branch_id,
                viewer: $user,
            );
        } catch (AiProviderException $e) {
            // El detalle del proveedor solo va al log; al navegador va un mensaje genérico.
            Log::warning('Residente: el proveedor de IA falló', ['error' => $e->getMessage()]);

            return response()->json(['error' => 'El Residente no pudo responder. Intenta de nuevo.'], 422);
        }

        return response()->json($result);
    }

    /**
     * Pre-calienta MedGemma (dispara el scale-from-zero) cuando el médico abre la pestaña Imágenes,
     * ANTES de pedir el análisis. Best-effort y rápido (no cobra créditos). Así el primer análisis
     * del día encuentra el endpoint ya despierto o en camino, evitando el "atorado" por arranque frío.
     * Si el modelo no se puede usar (sin credencial, sin permiso), lo dice con un mensaje llano para que
     * la pantalla deje de esperar; el detalle técnico queda en el log.
     */
    public function warmUp(MedGemmaService $svc): JsonResponse
    {
        $state = $svc->warmUp();
        if (! $state['available']) {
            $state['message'] = MedGemmaService::MSG_UNAVAILABLE;
        }

        return response()->json($state);
    }

    /**
     * Apoyo IA radiológico (MedGemma) — PASO 1: encola el análisis (no bloquea).
     * Crea el registro en estado 'processing' y devuelve su id. El front dispara luego
     * el runner y hace polling; así el médico no se queda esperando el arranque en frío.
     */
    public function aiAssist(Request $request, Study $study): JsonResponse
    {
        // Apoyo IA solo sobre un estudio a su cargo (regla de la bandeja de Procedimientos, StudyAccess).
        abort_unless(\App\Support\StudyAccess::canAttend($request->user(), $study), 403, 'Este estudio no está a su cargo.');
        $validated = $request->validate([
            'study_image_id' => ['required', 'integer', 'exists:study_images,id'],
            'clinical_info' => ['nullable', 'string', 'max:1000'],
        ]);

        $image = StudyImage::where('id', $validated['study_image_id'])
            ->where('study_id', $study->id)
            ->firstOrFail();

        $analysis = StudyAiAnalysis::create([
            'study_id' => $study->id,
            'study_image_id' => $image->id,
            'feature' => 'apoyo_interpretacion',
            'model' => 'medgemma-radiology',
            'status' => 'processing',
            'clinical_info' => $validated['clinical_info'] ?? null,
            'created_by' => Auth::id(),
        ]);

        return response()->json(['analysis' => $this->presentAnalysis($analysis)]);
    }

    /**
     * Apoyo IA — PASO 2 (runner): ejecuta la llamada a MedGemma y PERSISTE el texto.
     * ignore_user_abort: si el médico cierra la pestaña, el servidor termina y guarda igual.
     */
    public function runAiAssist(Study $study, StudyAiAnalysis $analysis, MedGemmaService $svc): JsonResponse
    {
        abort_unless($analysis->study_id === $study->id, 404);
        abort_unless(\App\Support\StudyAccess::canAttend(request()->user(), $study), 403, 'Este estudio no está a su cargo.');

        if ($analysis->status === 'ready') {
            return response()->json(['analysis' => $this->presentAnalysis($analysis)]);
        }

        // Que el proceso sobreviva aunque el cliente se desconecte (cierre de pestaña).
        @ignore_user_abort(true);
        @set_time_limit(0);

        $image = $analysis->study_image_id
            ? StudyImage::find($analysis->study_image_id)
            : null;

        if (! $image) {
            $analysis->update(['status' => 'error', 'error_message' => self::MSG_IMAGE_GONE]);

            return response()->json(['analysis' => $this->presentAnalysis($analysis)], 422);
        }

        $study->loadMissing('studyTypes:id,name');
        $studyName = $study->studyTypes->pluck('name')->join(', ') ?: 'Estudio radiológico';
        $user = $analysis->creator;
        $started = microtime(true);

        try {
            $result = $svc->generateReport(
                image: $image,
                studyName: $studyName,
                clinicalInfo: $analysis->clinical_info,
                userId: $analysis->created_by,
                branchId: $user?->branch_id,
                extendedColdStart: true,
            );

            $analysis->update([
                'status' => 'ready',
                'result_text' => $result['report'] ?? '',
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            ]);
        } catch (\Throwable $e) {
            // El detalle (token, Vertex, rutas, estado y tipo de error; nunca el cuerpo, ThirdPartyLog) solo va al
            // log; en la base y en la pantalla queda el mensaje llano.
            Log::warning('MedGemma análisis falló', ['analysis_id' => $analysis->id, 'error' => $e->getMessage()]);
            $analysis->update([
                'status' => 'error',
                'error_message' => MedGemmaService::publicMessage($e->getMessage()),
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            ]);

            return response()->json(['analysis' => $this->presentAnalysis($analysis)], 422);
        }

        return response()->json(['analysis' => $this->presentAnalysis($analysis->fresh())]);
    }

    /** Lista los análisis IA de un estudio (para mostrar al cargar y para el polling de estado). */
    public function aiAnalyses(Study $study): JsonResponse
    {
        // Los hallazgos de la IA son del estudio: los ve quien lo atiende, no cualquier id (antes, de cualquier unidad).
        abort_unless(\App\Support\StudyAccess::canAttend(request()->user(), $study), 404);
        $items = StudyAiAnalysis::where('study_id', $study->id)
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (StudyAiAnalysis $a) => $this->presentAnalysis($a));

        return response()->json(['analyses' => $items]);
    }

    private function presentAnalysis(StudyAiAnalysis $a): array
    {
        return [
            'id' => $a->id,
            'study_image_id' => $a->study_image_id,
            'status' => $a->status,
            'result_text' => $a->result_text,
            // Los análisis fallidos de antes de este cambio guardaron el error técnico: se resume igual.
            'error_message' => $a->status === 'error' ? $this->analysisErrorMessage($a->error_message) : null,
            'created_by_name' => $a->creator?->name,
            'created_at' => optional($a->created_at)->toIso8601String(),
        ];
    }

    private function analysisErrorMessage(?string $stored): string
    {
        return $stored === self::MSG_IMAGE_GONE ? $stored : MedGemmaService::publicMessage($stored);
    }
}
