<?php

namespace App\Domain\Informes;

use App\Enums\StudyStatus;
use App\Models\Interpretation;
use App\Models\InterpretationReading;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doble lectura (cédula 127). Dos médicos distintos registran su categoría BI-RADS; el reporte del
 * servicio solo se aprueba si las dos concuerdan, o si un tercer médico, distinto de ambos, valida una
 * de las dos cuando no concuerdan. Las lecturas viven aparte de la interpretación, así que la regla de
 * una interpretación vigente por (estudio, tipo) no cambia.
 *
 * Quién lee y quién dirime: App\Domain\Informes\SigningProfile (dos médicos distintos con perfil de
 * firma; el tercero, un radiólogo maestro). Detalle en la nota de diseño interna.
 */
class DoubleReading
{
    /** Categorías BI-RADS de evaluación (App\Domain\Informes\Birads) y su grupo para medir la discrepancia. */
    public const CATEGORIES = [
        '0' => 'incompleto', '1' => 'benigno', '2' => 'benigno', '3' => 'benigno',
        '4' => 'sospechoso', '4A' => 'sospechoso', '4B' => 'sospechoso', '4C' => 'sospechoso',
        '5' => 'sospechoso', '6' => 'sospechoso',
    ];

    public const LABELS = [
        'no_aplica' => 'No requiere doble lectura',
        'pendiente' => 'Faltan lecturas',
        'concordante' => 'Lecturas concordantes',
        'discrepancia' => 'Discrepancia menor',
        'discrepancia_severa' => 'Discrepancia severa',
        'dirimida' => 'Validada por tercer lector',
    ];

    public static function required(int $studyTypeId): bool
    {
        return (bool) StudyType::whereKey($studyTypeId)->value('double_reading');
    }

    /** Severidad entre dos categorías: null si concuerdan, 'menor' en el mismo grupo, 'severa' si cambia el grupo. */
    public static function severity(string $a, string $b): ?string
    {
        if ($a === $b) {
            return null;
        }

        return (self::CATEGORIES[$a] ?? $a) === (self::CATEGORIES[$b] ?? $b) ? 'menor' : 'severa';
    }

    /** @return Collection<int, InterpretationReading> lecturas vigentes, en orden de ronda */
    public static function currentReadings(int $studyId, int $studyTypeId): Collection
    {
        return InterpretationReading::with('user:id,name')
            ->where('study_id', $studyId)->where('study_type_id', $studyTypeId)
            ->where('is_current', true)->orderBy('round')->orderBy('id')->get();
    }

    /**
     * Estado de la doble lectura de un servicio.
     *
     * @return array{required: bool, state: string, label: string, final_category: ?string, readings: array, can_sign: bool}
     */
    public static function state(int $studyId, int $studyTypeId): array
    {
        if (! self::required($studyTypeId)) {
            return ['required' => false, 'state' => 'no_aplica', 'label' => self::LABELS['no_aplica'],
                'final_category' => null, 'readings' => [], 'can_sign' => true];
        }
        $readings = self::currentReadings($studyId, $studyTypeId);
        $pair = $readings->whereIn('round', [1, 2])->values();
        $third = $readings->firstWhere('round', 3);
        $final = null;

        if ($pair->count() < 2) {
            $state = 'pendiente';
        } elseif (($sev = self::severity($pair[0]->category, $pair[1]->category)) === null) {
            $state = 'concordante';
            $final = $pair[0]->category;
        } elseif ($third && $pair->contains('id', $third->validates_reading_id)) {
            $state = 'dirimida';
            $final = $pair->firstWhere('id', $third->validates_reading_id)->category;
        } else {
            $state = $sev === 'severa' ? 'discrepancia_severa' : 'discrepancia';
        }

        return [
            'required' => true,
            'state' => $state,
            'label' => self::LABELS[$state],
            'final_category' => $final,
            'readings' => $readings->map(fn (InterpretationReading $r) => [
                'id' => $r->id, 'round' => $r->round, 'category' => $r->category, 'note' => $r->note,
                'validates_reading_id' => $r->validates_reading_id, 'user' => $r->user?->only(['id', 'name']),
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values()->all(),
            'can_sign' => in_array($state, ['concordante', 'dirimida'], true),
        ];
    }

    /** Registra (o reemplaza) la lectura del usuario. Lanza ValidationException con el motivo si no procede. */
    public static function record(User $user, int $studyId, int $studyTypeId, string $category, ?string $note, ?int $validatesId): InterpretationReading
    {
        $fail = fn (string $msg) => throw ValidationException::withMessages(['category' => $msg]);

        if (! SigningProfile::isPhysicianSigner($user)) {
            $fail('La lectura la firma un médico con perfil de firma.');
        }
        if (! self::required($studyTypeId)) {
            $fail('Este servicio no requiere doble lectura.');
        }
        if (! array_key_exists($category, self::CATEGORIES)) {
            $fail('Categoría BI-RADS no válida.');
        }
        $approved = Interpretation::where('study_id', $studyId)->where('study_type_id', $studyTypeId)
            ->where('kind', 'oficial')->where('is_current', true)
            ->where('status', StudyStatus::APROBADO->value)->exists();
        if ($approved) {
            $fail('El reporte ya está firmado: para cambiar el diagnóstico se corrige con una versión nueva.');
        }

        return DB::transaction(function () use ($user, $studyId, $studyTypeId, $category, $note, $validatesId, $fail) {
            $readings = self::currentReadings($studyId, $studyTypeId);
            $mine = $readings->firstWhere('user_id', $user->id);
            $pair = $readings->whereIn('round', [1, 2])->values();

            if ($mine) {
                // El lector cambia su lectura: la anterior se conserva en el historial (is_current = NULL).
                $round = $mine->round;
                if ($round === 3) {
                    $category = self::validatedCategory($pair, $validatesId, $fail);
                }
                $mine->update(['is_current' => null]);
            } elseif ($pair->count() < 2) {
                $round = $pair->isEmpty() ? 1 : (3 - $pair[0]->round);
            } else {
                if (self::severity($pair[0]->category, $pair[1]->category) === null) {
                    $fail('Ya hay dos lecturas concordantes; no hace falta un tercer lector.');
                }
                if ($readings->firstWhere('round', 3)) {
                    $fail('Ya hay un tercer lector en este estudio.');
                }
                if (! SigningProfile::canArbitrate($user)) {
                    $fail('Las lecturas no concuerdan: dirime un radiólogo maestro distinto de los dos lectores.');
                }
                $round = 3;
                $category = self::validatedCategory($pair, $validatesId, $fail);
            }

            return InterpretationReading::create([
                'study_id' => $studyId, 'study_type_id' => $studyTypeId, 'user_id' => $user->id,
                'round' => $round, 'category' => $category, 'note' => $note,
                'validates_reading_id' => $round === 3 ? $validatesId : null, 'is_current' => true,
            ]);
        });
    }

    /** El tercero no escribe categoría propia: adopta la de la lectura que valida. */
    private static function validatedCategory(Collection $pair, ?int $validatesId, callable $fail): string
    {
        $target = $pair->firstWhere('id', $validatesId);
        if (! $target) {
            $fail('El tercer lector debe elegir cuál de las dos lecturas valida.');
        }

        return $target->category;
    }
}
