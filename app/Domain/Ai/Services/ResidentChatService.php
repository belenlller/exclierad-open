<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;
use App\Models\Study;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * "El Residente": asistente clínico que revisa el histórico y los datos del paciente para apoyar al
 * médico durante la interpretación (chatbot). NO diagnostica ni firma: resume, compara y señala
 * antecedentes. Lee SOLO datos del paciente del estudio activo y, de sus estudios previos, solo los que
 * quien pregunta puede ver, y de cada uno solo una interpretación que esa persona puede ver (los borradores,
 * solo para quien escribe interpretaciones). Cobra créditos del monedero.
 */
class ResidentChatService
{
    /** Estudios previos del paciente que entran al contexto. */
    private const MAX_PREVIOUS = 8;

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @param  array<int,array{role:string,text:string}>  $history  turnos previos del chat
     * @return array{reply:string,balance:float,log_id:int}
     *
     * @throws AiProviderException
     */
    public function chat(int $studyId, string $message, array $history = [], ?int $userId = null, ?int $branchId = null, ?User $viewer = null): array
    {
        $feature = AiFeature::RESIDENTE_CHAT;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        $study = Study::with(['patient', 'studyTypes:id,name'])->findOrFail($studyId);
        $context = $this->buildContext($study, $viewer);

        $convo = '';
        foreach (array_slice($history, -12) as $m) {
            $who = (($m['role'] ?? 'user') === 'assistant') ? 'Residente' : 'Médico';
            $convo .= "{$who}: ".trim((string) ($m['text'] ?? ''))."\n";
        }
        $convo .= 'Médico: '.trim($message)."\nResidente:";

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: [['text' => $convo]],
                generationConfig: ['temperature' => 0.3, 'maxOutputTokens' => 1500],
                systemInstruction: $this->systemPrompt($context),
            );
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                userId: $userId, branchId: $branchId, context: 'residente', isError: true,
            );
            throw $e;
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model, inputTokens: $result['input_tokens'], outputTokens: $result['output_tokens'],
            feature: $feature->value, userId: $userId, branchId: $branchId, context: 'residente',
            responseMs: $result['response_ms'],
        );

        return [
            'reply' => trim($result['text']),
            'balance' => $this->credits->balance(),
            'log_id' => $log->id,
        ];
    }

    private function buildContext(Study $study, ?User $viewer): string
    {
        $lines = [];
        $p = $study->patient;
        if ($p) {
            $sex = $p->gender === 'F' ? 'Femenino' : ($p->gender === 'M' ? 'Masculino' : 'Otro');
            $age = $p->age !== null ? $p->age.' años' : 'edad desconocida';
            $lines[] = "PACIENTE: {$p->full_name} · {$age} · {$sex}";
        }
        $lines[] = 'ESTUDIO ACTUAL: '.$study->studyTypes->pluck('name')->join(', ')
            .' ('.(optional($study->study_date)->format('Y-m-d') ?: 's/fecha').')';

        if ($p) {
            $prev = $this->visiblePreviousStudies($study, $p->id, $viewer);

            if ($prev->count()) {
                $lines[] = "\nESTUDIOS PREVIOS DEL PACIENTE (más reciente primero):";
                foreach ($prev as $s) {
                    $date = optional($s->study_date)->format('Y-m-d') ?: 's/fecha';
                    $types = $s->studyTypes->pluck('name')->join(', ');
                    $interp = $this->visibleInterpretation($s, $viewer);
                    $txt = match (true) {
                        $interp !== null => trim(mb_substr(strip_tags((string) $interp->text), 0, 700)),
                        $s->interpretations->isEmpty() => '(sin interpretación registrada)',
                        default => '(sin interpretación aprobada)',
                    };
                    $lines[] = "- [{$date}] {$types}: {$txt}";
                }
            } else {
                $lines[] = "\nESTUDIOS PREVIOS: ninguno registrado para este paciente.";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Hasta MAX_PREVIOUS estudios previos del paciente, del más reciente al más antiguo, que quien pregunta
     * puede ver con la misma regla que el estudio abierto (StudyPolicy::viewResults): al contexto no entra ningún
     * estudio que esa persona no pueda abrir. Para quien ve todos, son los MAX_PREVIOUS más recientes. Sin
     * usuario, ninguno.
     */
    private function visiblePreviousStudies(Study $study, int $patientId, ?User $viewer): Collection
    {
        $visible = new Collection;
        if ($viewer === null) {
            return $visible;
        }

        $candidates = Study::where('patient_id', $patientId)
            ->where('id', '!=', $study->id)
            ->orderByDesc('study_date')
            ->orderByDesc('id') // desempate estable: lazy() pagina y con fechas iguales podía saltar o repetir
            ->lazy(50);
        foreach ($candidates as $candidate) {
            if (Gate::forUser($viewer)->allows('viewResults', $candidate)) {
                $visible->push($candidate);
                if ($visible->count() >= self::MAX_PREVIOUS) {
                    break;
                }
            }
        }

        return $visible->load(['studyTypes:id,name', 'interpretations:id,study_id,text,is_current,status,version']);
    }

    /**
     * La interpretación de un estudio previo que entra al contexto: la vigente o, si no, la de versión más alta,
     * pero solo entre las que quien pregunta puede ver (InterpretationPolicy::view). Un borrador no es resultado
     * oficial y solo lo ve quien escribe interpretaciones; para los demás (técnico, administrativo, dependencia)
     * cuenta la última versión aprobada, y si no hay ninguna, ninguna. Sin usuario, ninguna.
     */
    private function visibleInterpretation(Study $study, ?User $viewer): ?\App\Models\Interpretation
    {
        if ($viewer === null) {
            return null;
        }
        $gate = Gate::forUser($viewer);
        $visible = $study->interpretations->filter(fn ($i) => $gate->allows('view', $i));

        return $visible->firstWhere('is_current', true) ?? $visible->sortByDesc('version')->first();
    }

    private function systemPrompt(string $context): string
    {
        return "Eres \"El Residente\", un asistente clínico para médicos radiólogos de ".brand('clinic_name')." (México). "
            ."Tu función es ayudar al médico a revisar el HISTÓRICO y los datos del paciente para apoyar su interpretación. Reglas:\n"
            ."- Responde en español, claro y conciso, con criterio clínico.\n"
            ."- Apóyate ÚNICAMENTE en el contexto provisto abajo; si un dato no está, dilo. NO inventes hallazgos, estudios ni fechas.\n"
            ."- NO emites un diagnóstico definitivo ni firmas el reporte: resumes, comparas con estudios previos y señalas antecedentes relevantes. La decisión y la firma son del médico tratante.\n"
            ."- Si te piden comparar con estudios previos, usa las fechas y hallazgos del contexto.\n\n"
            ."CONTEXTO DEL PACIENTE:\n".$context;
    }
}
