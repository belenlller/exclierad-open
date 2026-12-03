<?php

namespace App\Domain\Patients\Services;

use App\Models\Patient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Candidatos a expediente duplicado, con puntaje y razones.
 *
 * Dos pasos, sin funciones SQL exclusivas de un motor (corre igual en SQLite y MySQL 8):
 *  1. Preselección ACOTADA en SQL (cada criterio con LIMIT): misma fecha de nacimiento, misma CURP,
 *     teléfono que termina igual, y dos fragmentos del nombre en cualquier columna de nombre. En los
 *     fragmentos, vocales y "n" se vuelven el comodín `_` de LIKE (un carácter): así "lopez" encuentra
 *     "López" y "nunez" encuentra "Núñez" sin depender de la intercalación del motor.
 *  2. Puntaje en PHP sobre esa preselección (nombre igual, permutado, error de captura, fecha,
 *     teléfono, CURP). Cada criterio suma puntos y deja su razón; el total se topa en 100.
 */
class DuplicateFinder
{
    /** Puntaje mínimo para proponer un candidato. */
    public const SCORE_SHOW = 40;

    /** Puntaje alto: dar de alta de todos modos exige confirmar; en la UI se marca "coincidencia alta". */
    public const SCORE_HIGH = 75;

    /** Renglones por criterio en la preselección (acota el trabajo en PHP). */
    private const PRESELECT_LIMIT = 60;

    /** Puntos por criterio. El nombre suma solo su mejor criterio (son excluyentes). */
    public const POINTS = [
        // Primer criterio (sedes y enlace con Exclie): la CURP verificada en RENAPO identifica a la persona.
        'curp_verificada' => 100,
        'curp' => 75,
        'nombre_igual' => 45,
        'nombre_sin_acentos' => 40,
        'nombre_permutado' => 35,
        'error_captura_1' => 30,
        'error_captura_2' => 25,
        'nombre_incompleto' => 25,
        'fecha_nacimiento' => 30,
        'telefono' => 25,
        'telefono_un_digito' => 10,
    ];

    /**
     * Candidatos para unos datos de paciente (alta nueva) o para un expediente existente.
     *
     * @param  array<string, mixed>  $data  first_name, paternal_last_name, maternal_last_name, birth_date, phone_primary, phone_secondary, curp
     * @return Collection<int, array{patient: Patient, score: int, level: string, reasons: array<int, array{key: string, label: string, points: int}>}>
     */
    public function find(array $data, ?int $excludeId = null, int $limit = 10): Collection
    {
        $ids = $this->preselect($data, $excludeId);
        if ($ids === []) {
            return collect();
        }

        return Patient::whereIn('id', $ids)
            ->vigentes()
            ->withCount('studies')
            ->get()
            ->map(fn (Patient $p) => ['patient' => $p] + $this->score($data, $p))
            ->filter(fn ($c) => $c['score'] >= self::SCORE_SHOW)
            ->sort(fn ($a, $b) => [$b['score'], $a['patient']->id] <=> [$a['score'], $b['patient']->id])
            ->values()
            ->take($limit);
    }

    /** Candidatos de un expediente existente (excluye al propio expediente y a los alias). */
    public function findForPatient(Patient $patient, int $limit = 10): Collection
    {
        return $this->find(self::attributesOf($patient), $patient->id, $limit);
    }

    /**
     * Alta nueva: si hay un candidato de puntaje ALTO y no se confirmó, se rechaza con un error de
     * validación en `duplicate_confirmed`. Devuelve los candidatos altos (para la bitácora).
     *
     * @return Collection<int, array{patient: Patient, score: int, level: string, reasons: array}>
     */
    public function guardNewPatient(array $data, bool $confirmed): Collection
    {
        $high = $this->find($data, null, 5)->filter(fn ($c) => $c['score'] >= self::SCORE_HIGH)->values();

        if ($high->isNotEmpty() && ! $confirmed) {
            $top = $high->first();
            throw ValidationException::withMessages([
                'duplicate_confirmed' => sprintf(
                    'Ya existe un expediente muy parecido (#%d %s, coincidencia %d). Ábrelo o confirma que es otra persona.',
                    $top['patient']->id,
                    $top['patient']->full_name,
                    $top['score'],
                ),
            ]);
        }

        return $high;
    }

    /**
     * Puntaje de un candidato contra unos datos.
     *
     * @return array{score: int, level: string, reasons: array<int, array{key: string, label: string, points: int}>}
     */
    public function score(array $data, Patient $candidate): array
    {
        $other = self::attributesOf($candidate);
        $reasons = [];

        if ($name = $this->nameReason($data, $other)) {
            $reasons[] = $name;
        }

        $birthA = $this->dateKey($data['birth_date'] ?? null);
        if ($birthA !== null && $birthA === $this->dateKey($other['birth_date'])) {
            $reasons[] = $this->reason('fecha_nacimiento', 'Misma fecha de nacimiento');
        }

        if ($phone = $this->phoneReason($data, $other)) {
            $reasons[] = $phone;
        }

        $curpA = strtoupper(trim((string) ($data['curp'] ?? '')));
        if ($curpA !== '' && $curpA === strtoupper(trim((string) $other['curp']))) {
            $reasons[] = $candidate->curp_verified_at
                ? $this->reason('curp_verificada', 'Misma CURP, verificada en RENAPO')
                : $this->reason('curp', 'Misma CURP');
        }

        $score = min(100, array_sum(array_column($reasons, 'points')));

        return ['score' => $score, 'level' => self::level($score), 'reasons' => $reasons];
    }

    public static function level(int $score): string
    {
        return match (true) {
            $score >= self::SCORE_HIGH => 'alto',
            $score >= 55 => 'medio',
            default => 'bajo',
        };
    }

    /** Datos de un expediente en la forma que espera el buscador. */
    public static function attributesOf(Patient $patient): array
    {
        return [
            'first_name' => $patient->first_name,
            'paternal_last_name' => $patient->paternal_last_name,
            'maternal_last_name' => $patient->maternal_last_name,
            'birth_date' => $patient->birth_date?->toDateString(),
            'phone_primary' => $patient->phone_primary,
            'phone_secondary' => $patient->phone_secondary,
            'curp' => $patient->curp,
        ];
    }

    // ── Preselección (SQL portable y acotado) ────────────────────────────────

    /** @return array<int, int> */
    private function preselect(array $data, ?int $excludeId): array
    {
        $base = fn (): Builder => Patient::query()
            ->vigentes()
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->orderByDesc('id')
            ->limit(self::PRESELECT_LIMIT);

        $ids = collect();

        if ($birth = $this->dateKey($data['birth_date'] ?? null)) {
            $ids = $ids->merge($base()->whereDate('birth_date', $birth)->pluck('id'));
        }

        $curp = strtoupper(trim((string) ($data['curp'] ?? '')));
        if (strlen($curp) === 18) {
            $ids = $ids->merge($base()->where('curp', $curp)->pluck('id'));
        }

        // Teléfono: los últimos 4 dígitos suelen ir juntos aunque el número se haya capturado con
        // guiones o espacios. El PHP decide después si es el mismo número o difiere en un dígito.
        foreach ($this->phones($data) as $digits) {
            $tail = substr($digits, -4);
            $ids = $ids->merge($base()->where(fn ($q) => $q
                ->where('phone_primary', 'like', '%'.$tail)
                ->orWhere('phone_secondary', 'like', '%'.$tail))->pluck('id'));
        }

        // Nombre: dos fragmentos presentes en cualquier columna de nombre (cubre el orden permutado).
        $first = $this->firstToken($data['first_name'] ?? null);
        $paternal = $this->firstToken($data['paternal_last_name'] ?? null);
        $maternal = $this->firstToken($data['maternal_last_name'] ?? null);
        $pairs = array_filter([[$paternal, $first], [$maternal, $first], [$paternal, $maternal]], fn ($p) => $p[0] && $p[1]);

        foreach ($pairs as [$a, $b]) {
            $ids = $ids->merge($base()
                ->where(fn ($q) => $this->anyNameColumnLike($q, $a))
                ->where(fn ($q) => $this->anyNameColumnLike($q, $b))
                ->pluck('id'));
        }

        return $ids->unique()->map(fn ($id) => (int) $id)->values()->all();
    }

    private function anyNameColumnLike(Builder $q, string $token): void
    {
        $pattern = '%'.$this->likeFragment($token).'%';
        $q->where('first_name', 'like', $pattern)
            ->orWhere('paternal_last_name', 'like', $pattern)
            ->orWhere('maternal_last_name', 'like', $pattern);
    }

    /**
     * Fragmento LIKE insensible a acentos sin depender del motor: hasta 5 letras del token
     * normalizado, con vocales y "n" como `_` (un carácter cualquiera: á, é, ñ, ü...). El token solo
     * trae [a-z] tras normalizar, así que no hay comodines del usuario que escapar.
     */
    private function likeFragment(string $token): string
    {
        return preg_replace('/[aeioun]/', '_', substr($token, 0, 5));
    }

    /** Primer fragmento del campo con 3+ letras ("de la Garza" → "garza"). */
    private function firstToken(?string $value): ?string
    {
        foreach (self::tokens($value) as $token) {
            if (strlen($token) >= 3) {
                return $token;
            }
        }

        return null;
    }

    // ── Criterios ────────────────────────────────────────────────────────────

    private function nameReason(array $a, array $b): ?array
    {
        $rawA = self::lowerName($a);
        $rawB = self::lowerName($b);
        if ($rawA === '' || $rawB === '') {
            return null;
        }
        if ($rawA === $rawB) {
            return $this->reason('nombre_igual', 'Mismo nombre completo');
        }

        $asciiA = implode(' ', self::nameTokens($a));
        $asciiB = implode(' ', self::nameTokens($b));
        if ($asciiA === $asciiB) {
            return $this->reason('nombre_sin_acentos', 'Error de captura: el nombre solo cambia en acentos o mayúsculas');
        }

        $sortedA = self::nameTokens($a);
        $sortedB = self::nameTokens($b);
        sort($sortedA);
        sort($sortedB);
        if ($sortedA === $sortedB) {
            return $this->reason('nombre_permutado', 'Mismo nombre en otro orden (nombres y apellidos intercambiados)');
        }

        // Error de captura: distancia de edición pequeña sobre el nombre sin acentos (en orden o
        // con los fragmentos ordenados, por si además está permutado). Solo en nombres de 8+ letras.
        if (strlen($asciiA) >= 8 && strlen($asciiB) >= 8) {
            $distance = min(levenshtein($asciiA, $asciiB), levenshtein(implode(' ', $sortedA), implode(' ', $sortedB)));
            if ($distance === 1) {
                return $this->reason('error_captura_1', 'Error de captura: el nombre difiere en 1 letra');
            }
            if ($distance === 2) {
                return $this->reason('error_captura_2', 'Error de captura: el nombre difiere en 2 letras');
            }
        }

        // Falta un nombre o apellido en uno de los dos (al menos nombre + un apellido en común).
        $common = array_intersect(self::nameTokens($a), self::nameTokens($b));
        $smaller = min(count($sortedA), count($sortedB));
        if (count($common) >= 2 && count($common) === $smaller) {
            return $this->reason('nombre_incompleto', 'Nombre contenido en el otro (falta un nombre o apellido)');
        }

        return null;
    }

    private function phoneReason(array $a, array $b): ?array
    {
        $phonesA = $this->phones($a);
        $phonesB = $this->phones($b);

        foreach ($phonesA as $pa) {
            foreach ($phonesB as $pb) {
                if ($pa === $pb) {
                    return $this->reason('telefono', 'Mismo teléfono');
                }
            }
        }
        foreach ($phonesA as $pa) {
            foreach ($phonesB as $pb) {
                if (strlen($pa) === strlen($pb) && levenshtein($pa, $pb) === 1) {
                    return $this->reason('telefono_un_digito', 'Teléfono con un dígito distinto');
                }
            }
        }

        return null;
    }

    private function reason(string $key, string $label): array
    {
        return ['key' => $key, 'label' => $label, 'points' => self::POINTS[$key]];
    }

    // ── Normalización ────────────────────────────────────────────────────────

    /** Nombre completo en minúsculas, con acentos (para "mismo nombre" literal). */
    private static function lowerName(array $d): string
    {
        $full = trim(implode(' ', [$d['first_name'] ?? '', $d['paternal_last_name'] ?? '', $d['maternal_last_name'] ?? '']));

        return (string) preg_replace('/\s+/u', ' ', mb_strtolower($full));
    }

    /** Fragmentos del nombre completo sin acentos ni mayúsculas, en orden. */
    private static function nameTokens(array $d): array
    {
        return self::tokens(implode(' ', [$d['first_name'] ?? '', $d['paternal_last_name'] ?? '', $d['maternal_last_name'] ?? '']));
    }

    /** "Núñez de la O" → ['nunez', 'de', 'la', 'o']. */
    private static function tokens(?string $value): array
    {
        $ascii = strtolower(Str::ascii((string) $value));
        $clean = trim((string) preg_replace('/[^a-z]+/', ' ', $ascii));

        return $clean === '' ? [] : explode(' ', $clean);
    }

    /** Teléfonos como dígitos (últimos 10), solo los de 7+ dígitos. */
    private function phones(array $d): array
    {
        $out = [];
        foreach ([$d['phone_primary'] ?? null, $d['phone_secondary'] ?? null] as $phone) {
            $digits = preg_replace('/\D+/', '', (string) $phone);
            if (strlen($digits) >= 7) {
                $out[] = substr($digits, -10);
            }
        }

        return array_values(array_unique($out));
    }

    private function dateKey(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
