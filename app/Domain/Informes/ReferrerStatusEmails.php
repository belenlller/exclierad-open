<?php

namespace App\Domain\Informes;

use App\Enums\StudyStatus;
use App\Mail\ReferrerStatusMail;
use App\Models\Doctor;
use App\Models\Setting;
use App\Models\Study;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Correo automático al médico remitente con el estatus de los estudios que refirió (matriz 2,
 * renglón 33). Apagado por omisión; lo enciende y redacta el administrador.
 *
 * - Un resumen por médico con los estudios cuyo estatus cambió y no se le ha avisado (cada estatus
 *   de cada estudio se avisa una vez: referrer_status_notices).
 * - Solo lo indispensable: folio, fecha, servicio, estatus e iniciales del paciente. Nunca el
 *   informe, diagnósticos, el nombre completo ni enlaces al resultado.
 * - Cada correo trae su enlace de baja firmado; el médico dado de baja ya no recibe avisos.
 */
final class ReferrerStatusEmails
{
    public const KEY = 'referrer_status_emails';

    /** Estatus que se pueden avisar, con el texto que lee el médico. */
    public const STATUSES = [
        StudyStatus::AGENDADO->value => 'Citado',
        StudyStatus::EN_PROCESO->value => 'En estudio',
        StudyStatus::APROBADO->value => 'Informe firmado',
        StudyStatus::ENTREGADO->value => 'Resultados entregados',
        StudyStatus::CANCELADO->value => 'Cancelado',
    ];

    public const DEFAULTS = [
        'enabled' => false,
        'subject' => 'Estatus de los estudios de sus pacientes',
        'intro' => 'Le compartimos el estatus de los estudios que nos refirió. Para cualquier duda, comuníquese con nosotros.',
        'statuses' => [11, 4],
        'lookback_days' => 7,
    ];

    public static function settings(): array
    {
        $saved = Setting::get(self::KEY);
        $s = array_merge(self::DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : []);
        $s['enabled'] = (bool) $s['enabled'];
        $s['statuses'] = array_values(array_intersect(array_map('intval', (array) $s['statuses']), array_keys(self::STATUSES)));
        $s['lookback_days'] = max(1, min(30, (int) $s['lookback_days']));

        return $s;
    }

    public static function enabled(): bool
    {
        return self::settings()['enabled'];
    }

    public static function rules(): array
    {
        return [
            'enabled' => 'required|boolean',
            'subject' => 'required|string|max:120',
            'intro' => 'required|string|max:1000',
            'statuses' => 'required|array|min:1',
            'statuses.*' => 'integer|in:'.implode(',', array_keys(self::STATUSES)),
            'lookback_days' => 'required|integer|min:1|max:30',
        ];
    }

    /** Iniciales del paciente («A. L. E.»): basta para que el médico lo reconozca con el folio. */
    public static function initials(?\App\Models\Patient $patient): string
    {
        if (! $patient) {
            return '';
        }
        $parts = preg_split('/\s+/u', trim("{$patient->first_name} {$patient->paternal_last_name} {$patient->maternal_last_name}"));

        return implode(' ', array_map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)).'.', array_filter($parts)));
    }

    /**
     * Pendientes por médico: estudios recientes cuyo estatus actual está en la lista y no se ha avisado.
     *
     * @return Collection<int, array{doctor: Doctor, rows: list<array>}>
     */
    public static function pending(): Collection
    {
        $s = self::settings();
        $studies = Study::with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'studyTypes:id,name', 'doctor'])
            ->whereNotNull('doctor_id')
            ->whereIn('status', $s['statuses'])
            ->where('updated_at', '>=', now()->subDays($s['lookback_days']))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('referrer_status_notices')
                ->whereColumn('referrer_status_notices.study_id', 'studies.id')
                ->whereColumn('referrer_status_notices.status', 'studies.status'))
            ->orderBy('study_date')->limit(5000)->get()
            ->filter(fn (Study $st) => $st->doctor && $st->doctor->active !== false && filter_var($st->doctor->email, FILTER_VALIDATE_EMAIL)
                && ! $st->doctor->status_emails_opt_out_at);

        return $studies->groupBy('doctor_id')->map(fn (Collection $group) => [
            'doctor' => $group->first()->doctor,
            'rows' => $group->map(fn (Study $st) => [
                'study_id' => $st->id,
                'status' => $st->status->value,
                'folio' => '#'.$st->id,
                'date' => $st->study_date?->format('d/m/Y'),
                'services' => $st->studyTypes->pluck('name')->implode(', '),
                'status_label' => self::STATUSES[$st->status->value] ?? $st->status->label(),
                'initials' => self::initials($st->patient),
            ])->values()->all(),
        ])->values();
    }

    /** Envía los resúmenes y registra lo avisado. Devuelve [médicos, estudios]. */
    public static function send(bool $dryRun = false): array
    {
        if (! self::enabled()) {
            return [0, 0];
        }
        $s = self::settings();
        $doctors = 0;
        $rows = 0;
        foreach (self::pending() as $batch) {
            $doctors++;
            $rows += count($batch['rows']);
            if ($dryRun) {
                continue;
            }
            Mail::to($batch['doctor']->email)->send(new ReferrerStatusMail($batch['doctor'], $batch['rows'], $s['subject'], $s['intro']));
            $now = now();
            foreach ($batch['rows'] as $r) {
                DB::table('referrer_status_notices')->insertOrIgnore([
                    'doctor_id' => $batch['doctor']->id, 'study_id' => $r['study_id'], 'status' => $r['status'],
                    'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        return [$doctors, $rows];
    }
}
