<?php

namespace App\Http\Controllers;

use App\Domain\Hl7\Inbound\InboundProcessor;
use App\Domain\Hl7\Outbound\Dispatcher;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use App\Models\Hl7ServiceCode;
use App\Models\Payer;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pantalla de la interfaz HL7 v2.x (docs/HL7.md): orígenes y destinos, equivalencias de códigos de
 * servicio y bitácora de mensajes con reenvío. Infraestructura: mismo permiso que DICOM (gestionar-dicom).
 */
class Hl7AdminController extends Controller
{
    public function index(Request $request): Response
    {
        $f = $request->validate([
            'direccion' => ['nullable', Rule::in([Hl7Message::IN, Hl7Message::OUT])],
            'estado' => 'nullable|string|max:12',
            'sistema' => 'nullable|integer',
            'buscar' => 'nullable|string|max:64',
        ]);

        $page = Hl7Message::with('endpoint:id,name')
            ->when($f['direccion'] ?? null, fn ($q, $d) => $q->where('direction', $d))
            ->when($f['estado'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['sistema'] ?? null, fn ($q, $e) => $q->where('endpoint_id', $e))
            ->when($f['buscar'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('control_id', 'like', "%{$t}%")
                ->orWhere('message_type', 'like', "%{$t}%")
                ->orWhere('study_id', ctype_digit($t) ? (int) $t : -1)
                ->orWhere('patient_id', ctype_digit($t) ? (int) $t : -1)))
            ->orderByDesc('id')
            ->paginate(50)->withQueryString();

        return Inertia::render('Hl7Admin', [
            'config' => [
                'enabled' => (bool) config('hl7.enabled'),
                'listen' => config('hl7.listen_host').':'.config('hl7.listen_port'),
                'application' => config('hl7.sending_application'),
                'facility' => config('hl7.sending_facility'),
                'authority' => config('hl7.assigning_authority'),
                'version' => config('hl7.version'),
            ],
            'endpoints' => Hl7Endpoint::orderBy('direction')->orderBy('name')->get()->map(fn (Hl7Endpoint $e) => [
                'id' => $e->id, 'name' => $e->name, 'direction' => $e->direction, 'enabled' => $e->enabled,
                'host' => $e->host, 'port' => $e->port, 'remote_application' => $e->remote_application,
                'remote_facility' => $e->remote_facility, 'allowed_ips' => $e->allowed_ips, 'events' => $e->events ?? [],
                'hl7_version' => $e->hl7_version, 'assigning_authority' => $e->assigning_authority,
                'default_branch_id' => $e->default_branch_id, 'default_payer_id' => $e->default_payer_id,
                'system_user_id' => $e->system_user_id, 'max_attempts' => $e->max_attempts, 'timeout_seconds' => $e->timeout_seconds,
                'allow_merge' => $e->allow_merge, 'allow_internal_ids' => $e->allow_internal_ids,
                'pending' => $e->messages()->where('status', Hl7Message::PENDING)->count(),
                'failed' => $e->messages()->whereIn('status', [Hl7Message::FAILED, Hl7Message::ERROR, Hl7Message::REJECTED])->count(),
            ])->values(),
            'codes' => Hl7ServiceCode::with(['studyType:id,name', 'endpoint:id,name'])->orderBy('code')->get()->map(fn (Hl7ServiceCode $c) => [
                'id' => $c->id, 'code' => $c->code, 'coding_system' => $c->coding_system,
                'study_type' => $c->studyType?->name, 'endpoint' => $c->endpoint?->name,
            ])->values(),
            'messages' => collect($page->items())->map(fn (Hl7Message $m) => [
                'id' => $m->id,
                'at' => $m->created_at?->format('Y-m-d H:i:s'),
                'direction' => $m->direction,
                'endpoint' => $m->endpoint?->name,
                'type' => $m->message_type,
                'control_id' => $m->control_id,
                'status' => $m->status,
                'ack_code' => $m->ack_code,
                'attempts' => $m->attempts,
                'next_attempt_at' => $m->next_attempt_at?->format('Y-m-d H:i'),
                'error' => $m->last_error,
                'note' => $m->note,
                'patient_id' => $m->patient_id,
                'study_id' => $m->study_id,
                'peer' => $m->peer,
                'payload' => str_replace("\r", "\n", rtrim($m->payload, "\r")),
                'ack' => $m->ack_payload ? str_replace("\r", "\n", rtrim($m->ack_payload, "\r")) : null,
                'can_resend' => $m->payloadIsComplete() && ($m->direction === Hl7Message::OUT
                    ? $m->status !== Hl7Message::PENDING
                    : in_array($m->status, [Hl7Message::ERROR, Hl7Message::REJECTED], true)),
            ])->values(),
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
            'filters' => [
                'direccion' => $f['direccion'] ?? '',
                'estado' => $f['estado'] ?? '',
                'sistema' => $f['sistema'] ?? '',
                'buscar' => $f['buscar'] ?? '',
            ],
            'options' => [
                'branches' => Branch::orderBy('name')->get(['id', 'name']),
                'payers' => Payer::orderBy('name')->get(['id', 'name']),
                'users' => User::orderBy('name')->get(['id', 'name']),
                'studyTypes' => StudyType::orderBy('name')->get(['id', 'name']),
                'events' => Hl7Endpoint::EVENTS,
            ],
        ]);
    }

    public function storeEndpoint(Request $request): RedirectResponse
    {
        $endpoint = Hl7Endpoint::create($this->validated($request));
        $this->audit('HL7_ENDPOINT_CREATED', "Alta del sistema HL7 «{$endpoint->name}».", $endpoint);

        return back()->with('success', 'Sistema HL7 dado de alta.');
    }

    public function updateEndpoint(Request $request, Hl7Endpoint $endpoint): RedirectResponse
    {
        $old = $endpoint->only(array_keys($this->rules()));
        $endpoint->update($this->validated($request));
        $this->audit('HL7_ENDPOINT_UPDATED', "Cambio del sistema HL7 «{$endpoint->name}».", $endpoint, $old);

        return back()->with('success', 'Sistema HL7 guardado.');
    }

    public function storeCode(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'endpoint_id' => 'nullable|exists:hl7_endpoints,id',
            'code' => 'required|string|max:80',
            'coding_system' => 'nullable|string|max:40',
            'study_type_id' => 'required|exists:study_types,id',
        ]);
        $exists = Hl7ServiceCode::where('code', $v['code'])->where('endpoint_id', $v['endpoint_id'] ?? null)->exists();
        if ($exists) {
            return back()->withErrors(['code' => 'Ese código ya tiene equivalencia para ese origen.']);
        }
        $code = Hl7ServiceCode::create($v);
        $this->audit('HL7_CODE_CREATED', "Equivalencia HL7 {$code->code} agregada.", $code);

        return back()->with('success', 'Equivalencia agregada.');
    }

    public function destroyCode(Hl7ServiceCode $code): RedirectResponse
    {
        $this->audit('HL7_CODE_REMOVED', "Equivalencia HL7 {$code->code} quitada.", $code, $code->only(['code', 'coding_system', 'study_type_id', 'endpoint_id']));
        $code->delete();

        return back()->with('success', 'Equivalencia quitada.');
    }

    /** Salida: copia nueva a la cola. Entrada con error: se vuelve a procesar (p. ej. tras agregar una equivalencia). */
    public function resend(Hl7Message $message, InboundProcessor $processor): RedirectResponse
    {
        if (! $message->payloadIsComplete()) {
            // Recortado al guardarse (rechazado sin origen conocido, I7) o vaciado por hl7:depurar.
            return back()->withErrors(['resend' => 'De ese mensaje ya no se guarda el texto completo: pide al otro sistema que lo reenvíe.']);
        }
        if ($message->direction === Hl7Message::OUT) {
            if ($message->status === Hl7Message::PENDING) {
                return back()->withErrors(['resend' => 'Ese mensaje sigue en la cola.']);
            }
            $copy = Dispatcher::requeue($message);
            $this->audit('HL7_MESSAGE_RESENT', "Mensaje HL7 #{$message->id} puesto otra vez en la cola (#{$copy->id}).", $copy);

            return back()->with('success', "Mensaje en la cola como #{$copy->id}.");
        }
        if (! in_array($message->status, [Hl7Message::ERROR, Hl7Message::REJECTED], true)) {
            return back()->withErrors(['resend' => 'Solo se vuelven a procesar mensajes de entrada con error.']);
        }
        $ack = $processor->handle($message->payload, $message->peer);
        $this->audit('HL7_MESSAGE_REPROCESSED', "Mensaje HL7 de entrada #{$message->id} procesado otra vez.", $message);
        $code = preg_match('/MSA\|([A-Z]{2})/', $ack, $m) ? $m[1] : '?';

        return $code === 'AA'
            ? back()->with('success', 'Mensaje procesado sin error.')
            : back()->withErrors(['resend' => "El mensaje volvió a dar {$code}; revisa el detalle en la bitácora."]);
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'direction' => ['required', Rule::in([Hl7Endpoint::INBOUND, Hl7Endpoint::OUTBOUND])],
            'enabled' => 'boolean',
            'host' => 'nullable|required_if:direction,outbound|string|max:255',
            'port' => 'nullable|required_if:direction,outbound|integer|min:1|max:65535',
            'remote_application' => 'nullable|required_if:direction,inbound|string|max:180',
            'remote_facility' => 'nullable|string|max:180',
            // Obligatoria para un origen: MSH-3/MSH-4 los escribe quien manda (revisión de seguridad 2.0, H1).
            'allowed_ips' => 'nullable|required_if:direction,inbound|string|max:500',
            'allow_merge' => 'boolean',
            'allow_internal_ids' => 'boolean',
            'events' => 'nullable|array',
            'events.*' => Rule::in(Hl7Endpoint::EVENTS),
            'hl7_version' => ['required', Rule::in(['2.3', '2.3.1', '2.4', '2.5', '2.5.1', '2.6', '2.7', '2.7.1', '2.8'])],
            'assigning_authority' => 'nullable|string|max:60',
            'default_branch_id' => 'nullable|exists:branches,id',
            'default_payer_id' => 'nullable|exists:payers,id',
            'system_user_id' => 'nullable|exists:users,id',
            'max_attempts' => 'required|integer|min:1|max:100',
            'timeout_seconds' => 'required|integer|min:1|max:120',
        ];
    }

    private function validated(Request $request): array
    {
        $v = $request->validate($this->rules());
        if (! empty($v['allowed_ips'])) {
            foreach (array_filter(array_map('trim', explode(',', $v['allowed_ips']))) as $ip) {
                $base = explode('/', $ip)[0];
                if (! filter_var($base, FILTER_VALIDATE_IP)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['allowed_ips' => "IP no válida: {$ip}"]);
                }
            }
        }
        $v['enabled'] = (bool) ($v['enabled'] ?? false);
        $inbound = $v['direction'] === Hl7Endpoint::INBOUND;
        $v['allow_merge'] = $inbound && (bool) ($v['allow_merge'] ?? false);
        $v['allow_internal_ids'] = $inbound && (bool) ($v['allow_internal_ids'] ?? false);
        $v['events'] = $v['direction'] === Hl7Endpoint::OUTBOUND ? array_values($v['events'] ?? []) : null;

        return $v;
    }

    private function audit(string $action, string $description, $model, ?array $old = null): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $description,
            'model_type' => $model::class,
            'model_id' => $model->id,
            'old_values' => $old,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
